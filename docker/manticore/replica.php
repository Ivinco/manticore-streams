<?php

use Analog\Analog;
use Analog\Handler\EchoConsole;
use Core\K8s\ApiClient;
use Core\K8s\Resources;
use Core\Manticore\ManticoreStreamsJson;
use Core\Manticore\ManticoreStreamsConnector;
use Core\Notifications\NotificationStub;
use Core\Notifications\Telegram;

require 'vendor/autoload.php';

Analog::handler(EchoConsole::init());

//Analog::handler (function ($info) {
//    vprintf (\Analog\Analog::$format, $info);
//
//    static $f = null;
//
//    if ($f == null) {
//        $f = fopen ('/var/lib/manticore/searchd.log', 'a+');
//
//        if (! $f) {
//            throw new \LogicException ('Could not open file for writing');
//        }
//
//        register_shutdown_function (function () use ($f) {
//            if ($f != null) {
//                fclose ($f);
//                $f = null;
//            }
//        });
//    }
//
//    if (! flock ($f, LOCK_EX)) {
//        throw new \RuntimeException ('Could not lock file');
//    }
//
//    fwrite ($f, vsprintf (\Analog\Analog::$format, $info));
//    flock ($f, LOCK_UN);
//});

$telegramToken  = null;
$telegramChatId = null;
$port           = null;
$pipeline       = null;
$hostAppend     = null;
$dev            = null;
$fields         = null;
$instance       = null;
$clusterName    = null;
$labels         = null;

include('env_reader.php');

$configmapAppendPath = '/etc/manticoresearch/conf_mount/';
$filesCheckHash      = ['rt_include.conf', 'stopwords.txt', 'exceptions.txt'];

$oldSHA1     = '';
$oldSHA1Path = '/var/lib/manticore/sha1.txt';
if (file_exists($oldSHA1Path)) {
    $oldSHA1 = file_get_contents($oldSHA1Path);
}

$mixedContent = $fields;
foreach ($filesCheckHash as $filename) {
    $fullPath = $configmapAppendPath.$filename;
    if (file_exists($fullPath)) {
        $mixedContent .= file_get_contents($fullPath);
    }
}

$needAlter = false;
if ($mixedContent !== $fields) {
    $newSHA1 = sha1($mixedContent);
    if ($newSHA1 !== $oldSHA1) {
        $needAlter = true;
        file_put_contents($oldSHA1Path, $newSHA1);
    }
}

function runAlter($needAlter)
{
    if ($needAlter) {
        Analog::log("SHA mismatch. Run alter");
        include_once 'alter.php';
    }
}

/**
 * Other pods whose manticore is up and has our cluster: ['reachable' => [...], 'primary' => [...]].
 */
function getClusterPeers(Resources $resources, $hostname, $hostAppend, $port, $pipeline): array
{
    $peers = ['reachable' => [], 'primary' => []];
    foreach ($resources->getPodsHostnames() as $node) {
        if ($node === $hostname) {
            continue;
        }
        try {
            $connection = new ManticoreStreamsConnector($node.$hostAppend, $port, $pipeline, 3);
            if ( ! $connection->checkClusterName()) {
                continue;
            }
            $peers['reachable'][] = $node;
            if ($connection->isClusterPrimary()) {
                $peers['primary'][] = $node;
            }
        } catch (RuntimeException $exception) {
            Analog::log("Peer $node is not available: ".$exception->getMessage());
        }
    }

    return $peers;
}

/**
 * Waits until the local node is in the primary component of our cluster.
 * "Has cluster" in manticore.json is not enough: after all pods are replaced the stored node
 * list has only dead IPs and searchd starts with the cluster in recovery-required / closed
 * state ("no clusters to start"), see manticoresoftware/streams#20.
 */
function waitForPrimary($port, $pipeline, $seconds): bool
{
    for ($i = 0; $i < $seconds; $i++) {
        $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
        if ($connection->checkClusterName() && $connection->isClusterPrimary()) {
            return true;
        }
        sleep(1);
    }

    return false;
}

/**
 * Replica 0 with no peer up to join: drop the dead cluster and create it again from the
 * local tables. The data stays; other replicas then join this node.
 */
function bootstrapCluster($port, $pipeline): bool
{
    $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
    if ( ! $connection->deleteCluster()) {
        Analog::log("Can't delete cluster: ".$connection->getConnectionError());

        return false;
    }

    $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);

    return $connection->createCluster()
        && $connection->addTableToCluster('pq')
        && $connection->addTableToCluster('tests');
}

/**
 * Non-zero replica that has the cluster in manticore.json but is not in the primary component:
 * leave the dead cluster and join the one on $zeroNode.
 */
function rejoinCluster($zeroNode, $port, $pipeline): bool
{
    $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
    if ( ! $connection->deleteCluster()) {
        Analog::log("Can't delete cluster: ".$connection->getConnectionError());

        return false;
    }

    $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);

    return $connection->joinCluster($zeroNode);
}


if ( ! empty($telegramChatId) && ! empty($telegramToken)) {
    $notification = new Telegram($telegramChatId, $telegramToken);
} else {
    $notification = new NotificationStub();
}

$api           = new ApiClient();
$resources     = new Resources($api, $labels, $notification);
$manticoreJson = new ManticoreStreamsJson($clusterName, $notification);


$replica  = $resources->getCurrentReplica();
$hostname = gethostname();

Analog::log("Replica: $replica");
if ($replica === 0) {
    if ($manticoreJson->hasCluster()) {
        Analog::log("Has cluster");
        $peers = getClusterPeers($resources, $hostname, $hostAppend, $port, $pipeline);
        Analog::log("Cluster peers: ".json_encode($peers));
        $manticoreJson->checkNodesAvailability($resources, $port, $pipeline, 5);
        Analog::log("Checked nodes availability ".json_encode($manticoreJson->getConf()));
        $manticoreJson->startManticore();
        Analog::log("Start manticore");
        $manticoreConnection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
        $manticoreConnection->setMaxAttempts(60);
        $manticoreConnection->setFields($fields);

        $created = $manticoreConnection->connectAndCreate();
        if ($created && waitForPrimary($port, $pipeline, 20)) {
            runAlter($needAlter);
            Analog::log("Replication connection success");
            exit(0);
        }

        if ($peers['reachable'] === []) {
            // Every other pod is gone (e.g. all pods were replaced), so nobody can be a donor:
            // this node's data is the cluster now.
            Analog::log("Cluster is not primary and no peer is up: bootstrap it from local data");
            if (bootstrapCluster($port, $pipeline) && waitForPrimary($port, $pipeline, 20)) {
                $notification->sendMessage('Zero node ('.$hostname.') re-created cluster '.$clusterName
                    .' from local data: no peer was up after restart');
                runAlter($needAlter);
                Analog::log("Replication connection success");
                exit(0);
            }
        } elseif ($peers['primary'] !== []) {
            Analog::log("Cluster is not primary here but primary at ".$peers['primary'][0].", rejoin");
            if (rejoinCluster($peers['primary'][0].$hostAppend, $port, $pipeline) && waitForPrimary($port, $pipeline, 20)) {
                runAlter($needAlter);
                Analog::log("Replication connection success");
                exit(0);
            }
        } else {
            // Peers are up but nobody is primary: leave it to quorum.php (pc.bootstrap on this node).
            Analog::log("Cluster is not primary on any node, quorum_recover will restore it");
            runAlter($needAlter);
            exit(0);
        }

        $notification->sendMessage('Error #1 in zero  node ('.$hostname.'). Can\'t create cluster cause '
            .$manticoreConnection->getConnectionError());
    } else {
        Analog::log("No cluster");
        $manticoreJson->startManticore();
        Analog::log("Start manticore");
        $manticoreConnection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
        $manticoreConnection->setMaxAttempts(60);
        $manticoreConnection->setFields($fields);

        if ($manticoreConnection->isTableExist('pq')) {
            Analog::log('Table exists');
            if ($manticoreConnection->createCluster()
                && $manticoreConnection->addTableToCluster('pq')
                && $manticoreConnection->addTableToCluster('tests')
            ) {
                runAlter($needAlter);
                Analog::log("Replication connection success");
                exit(0);
            }
            $notification->sendMessage('Error #2 in zero node ('.$hostname.'). Can\'t create cluster cause '
                .$manticoreConnection->getConnectionError());
        } else {
            Analog::log('Table not exists');
            $nodes = $resources->getPodsHostnames();
            Analog::log("Get pods hostname: ".json_encode($nodes));

            if ($nodes !== [] && $nodes !== [gethostname()]) {
                foreach ($nodes as $node) {
                    // Skip current node
                    if ($node === $hostname) {
                        continue;
                    }

                    try {
                        $remoteNodeConnection = new ManticoreStreamsConnector($node.$hostAppend, $port, $pipeline, 5);
                        if ( ! $remoteNodeConnection->checkClusterName()) {
                            $notification->sendMessage("Cluster name mismatch at $node\n");
                            Analog::log("Cluster name mismatch at $node");
                            continue;
                        }

                        if ($manticoreConnection->joinCluster($node.$hostAppend)) {
                            runAlter($needAlter);
                            Analog::log("Replication connection success");
                            exit(0);
                        }

                        $notification->sendMessage('Error #3 in zero node ('.$hostname.'). Cant join to '.$node.' Cause '
                            .$manticoreConnection->getConnectionError());
                    } catch (RuntimeException $exception) {
                        $notification->sendMessage('Error #4 in zero node ('.$hostname.'). Join at '.$node.' RuntimeException  '
                            .$exception->getMessage());
                    }
                }

                $notification->sendMessage('Error #5 in zero node ('.$hostname.'). Here no any available nodes to join. Nodes:'
                    .json_encode($nodes));
            } elseif ($manticoreConnection->connectAndCreate()) {
                runAlter($needAlter);
                Analog::log("Replication connection success");
                exit(0);
            }
        }
    }

    $notification->sendMessage('Error #6 in zero node ('.$hostname.'). Create or join error: '.$manticoreConnection->getConnectionError());
    exit(1);
} else {
    $zeroReplicaName = $resources->getMinReplicaName();

    if ($manticoreJson->hasCluster()) {
        Analog::log("Has cluster");
        $manticoreJson->checkNodesAvailability($resources, $port, $pipeline, 5);
        Analog::log("Checked nodes availability ".json_encode($manticoreJson->getConf()));
        $manticoreJson->startManticore();
        Analog::log("Start manticore");

        $manticoreConnection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
        $manticoreConnection->setMaxAttempts(60);

        if ($manticoreConnection->checkClusterName()) {
            if (waitForPrimary($port, $pipeline, 20)) {
                runAlter($needAlter);
                Analog::log("Replication connection success");
                exit(0);
            }

            $zeroNodeConnection = new ManticoreStreamsConnector($zeroReplicaName.$hostAppend, $port, $pipeline, -1);
            if ($zeroNodeConnection->isClusterPrimary()) {
                Analog::log("Cluster is not primary here but primary at $zeroReplicaName, rejoin");
                if (rejoinCluster($zeroReplicaName.$hostAppend, $port, $pipeline) && waitForPrimary($port, $pipeline, 20)) {
                    runAlter($needAlter);
                    Analog::log("Replication connection success");
                    exit(0);
                }
            }

            $notification->sendMessage('Error #10 in node ('.$hostname.'). Cluster is not primary: '
                .$manticoreConnection->getConnectionError());
        } else {
            $zeroNodeConnection = new ManticoreStreamsConnector($zeroReplicaName.$hostAppend, $port, $pipeline, -1);

            if ($zeroNodeConnection->isClusterPrimary()) {
                Analog::log("Cluster at $zeroReplicaName in primary state");

                if ($manticoreConnection->joinCluster($zeroReplicaName.$hostAppend)) {
                    runAlter($needAlter);
                    Analog::log("Replication connection success");
                    exit(0);
                }

                $notification->sendMessage('Error #7 in node ('.$hostname.'). Can\'t join cluster to '
                    .$manticoreConnection->getConnectionError());
            } else {
                Analog::log("Cluster at $zeroReplicaName in NOT primary state");
                $zeroNodeConnection->setMaxAttempts(60);
                $zeroNodeConnection->restoreCluster();
                Analog::log("Restore cluster at $zeroReplicaName");

                if ($manticoreConnection->joinCluster($zeroReplicaName.$hostAppend)) {
                    Analog::log("Run alter");
                    runAlter($needAlter);
                    Analog::log("Replication connection success");
                    exit(0);
                }

                $notification->sendMessage('Error #8 in node ('.$hostname.'). Can\'t join cluster to '
                    .$manticoreConnection->getConnectionError());
            }
        }
    } else {
        Analog::log("No cluster");
        $manticoreJson->startManticore();
        Analog::log("Start manticore");
        $manticoreConnection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);


        Analog::log("Join to $zeroReplicaName$hostAppend");
        if ($manticoreConnection->joinCluster($zeroReplicaName.$hostAppend)) {
            Analog::log("Run alter");
            runAlter($needAlter);
            Analog::log("Replication connection success");
            exit(0);
        }

        $notification->sendMessage('Error #8 in node ('.$hostname.'). Can\'t join cluster to '.$manticoreConnection->getConnectionError());
    }

    $notification->sendMessage('Error #9 in node ('.$hostname.'). Create or join error '.$manticoreConnection->getConnectionError());
    exit(1);
}
?>
