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


const GRASTATE = '/var/lib/manticore/grastate.dat';

/**
 * Like manticoresearch-helm, the cluster nodes are checked with a real connection before searchd
 * starts, so a running peer is found even if its pod is NotReady (manticoresoftware/streams#20).
 * Unlike helm, Manticore stores node IPs here and they change on every pod restart, so the
 * candidates are the stored nodes plus every pod of the statefulset by DNS name (the pipeline
 * service publishes not-ready addresses). Live peers become the node list and searchd joins them.
 * With no live peer, replica 0 starts the cluster from its local data: Galera only does that with
 * safe_to_bootstrap: 1, which is what an operator would set by hand after a full stop.
 */
function refreshClusterNodes(
    ManticoreStreamsJson $manticoreJson,
    ApiClient $api,
    array $labels,
    string $hostname,
    $hostAppend,
    $port,
    $pipeline,
    bool $isZeroReplica,
    $notification
): void {
    // A dead IP would otherwise cost default_socket_timeout (60 s) per connection attempt
    $socketTimeout = ini_set('default_socket_timeout', '3');
    try {
        $candidates = [];
        foreach ($manticoreJson->getClusterNodes() as $node) {
            $host = explode(':', trim($node))[0];
            if ($host !== '') {
                $candidates[$host] = true;
            }
        }
        if ( ! (defined('DEV') && DEV === true)) {
            try {
                foreach ($api->getManticorePods($labels)['items'] ?? [] as $pod) {
                    $name = $pod['metadata']['name'] ?? '';
                    if ($name !== '' && $name !== $hostname) {
                        $candidates[$name.$hostAppend] = true;
                    }
                }
            } catch (Throwable $exception) {
                Analog::log("Can't list pods: ".$exception->getMessage());
            }
        }

        $alive = [];
        foreach (array_keys($candidates) as $host) {
            try {
                $connection = new ManticoreStreamsConnector($host, $port, $pipeline, 2);
                if ($connection->checkClusterName()) {
                    $alive[] = $host.':9312';
                }
            } catch (RuntimeException $exception) {
                Analog::log("Node $host is not available");
            }
        }
        Analog::log("Live cluster nodes: ".json_encode($alive));

        if ($alive !== []) {
            $manticoreJson->updateNodesList($alive);

            return;
        }

        // No live peer: drop the dead nodes (all stored ones failed above)
        $manticoreJson->filterClusterNodesByAvailability($port, $pipeline, 1);
    } finally {
        ini_set('default_socket_timeout', $socketTimeout);
    }

    if ($isZeroReplica && is_writable(GRASTATE)) {
        $grastate = (string)file_get_contents(GRASTATE);
        if (preg_match('/^safe_to_bootstrap:\s*0\s*$/m', $grastate)) {
            file_put_contents(GRASTATE, preg_replace('/^safe_to_bootstrap:\s*0\s*$/m', 'safe_to_bootstrap: 1', $grastate));
            Analog::log("No live cluster node: start the cluster from local data (safe_to_bootstrap: 1)");
            $notification->sendMessage('Zero node ('.$hostname.') starts cluster '.$pipeline
                .' from local data: no other node of the cluster is alive');
        }
    }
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
        refreshClusterNodes($manticoreJson, $api, $labels, $hostname, $hostAppend, $port, $pipeline, true, $notification);
        Analog::log("Checked nodes availability ".json_encode($manticoreJson->getConf()));
        $manticoreJson->startManticore();
        Analog::log("Start manticore");
        $manticoreConnection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
        $manticoreConnection->setMaxAttempts(60);
        $manticoreConnection->setFields($fields);

        if ($manticoreConnection->connectAndCreate()) {
            runAlter($needAlter);
            Analog::log("Replication connection success");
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
        refreshClusterNodes($manticoreJson, $api, $labels, $hostname, $hostAppend, $port, $pipeline, false, $notification);
        Analog::log("Checked nodes availability ".json_encode($manticoreJson->getConf()));
        $manticoreJson->startManticore();
        Analog::log("Start manticore");

        $manticoreConnection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
        $manticoreConnection->setMaxAttempts(60);

        if ($manticoreConnection->checkClusterName()) {
            runAlter($needAlter);
            Analog::log("Replication connection success");
            exit(0);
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
