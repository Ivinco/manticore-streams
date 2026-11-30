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

/**
 * Runs alter.php in a child process: it ends with exit(0), which must not end replica.php
 * before the node is verified (alter.php re-creates pq and adds it to the cluster again).
 */
function runAlter($needAlter)
{
    if ($needAlter) {
        Analog::log("SHA mismatch. Run alter");
        $code = 'chdir('.var_export(__DIR__, true).'); require "vendor/autoload.php"; '
            .'\\Analog\\Analog::handler(\\Analog\\Handler\\EchoConsole::init()); '
            .'include "alter.php";';
        passthru(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($code), $exitCode);
        Analog::log("alter.php exited with $exitCode");
    }
}

require_once __DIR__.'/recovery.php';

/* Written once this node is verified; r_probe.sh keeps the pod NotReady until then */
const READY_MARKER = '/tmp/replica.ready';
const GRASTATE     = '/var/lib/manticore/grastate.dat';
/* Seconds between recovery attempts, and between repeated alerts while recovery waits */
const RECOVERY_RETRY = 10;
const ALERT_REPEAT   = 600;
/* Document id used to check that replicated writes work; deleted right after */
const PROBE_ID = 9223372036854775806;

function readGrastate(): ?string
{
    return is_readable(GRASTATE) ? (string)file_get_contents(GRASTATE) : null;
}

/**
 * SQL connection with short timeouts, unlike ManticoreStreamsConnector whose -1 attempts mean
 * 999999 retries; null if searchd is not reachable.
 */
function sqlConnect(string $host, $port): ?mysqli
{
    try {
        $connection = mysqli_init();
        $connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
        $connection->options(MYSQLI_OPT_READ_TIMEOUT, 10);
        if ( ! @$connection->real_connect($host, '', '', '', (int)$port)) {
            return null;
        }

        return $connection;
    } catch (Throwable $exception) {
        return null;
    }
}

function clusterStatus(?mysqli $connection): array
{
    if ($connection === null) {
        return [];
    }
    try {
        $result = $connection->query("SHOW STATUS LIKE 'cluster%'");
    } catch (Throwable $exception) {
        return [];
    }
    if ( ! $result) {
        return [];
    }
    $status = [];
    while ($row = $result->fetch_row()) {
        $status[$row[0]] = $row[1];
    }

    return $status;
}

function isPrimaryNode(string $host, $port, string $clusterName): bool
{
    $connection = sqlConnect($host, $port);
    $status     = clusterStatus($connection);
    if ($connection !== null) {
        $connection->close();
    }

    return ($status['cluster_name'] ?? '') === $clusterName
        && ($status['cluster_'.$clusterName.'_status'] ?? '') === 'primary';
}

/**
 * All other pods of the statefulset, read fresh from the Kubernetes API, whatever their readiness
 * (Resources::getPods() drops NotReady pods and caches the list). null if the API failed.
 */
function listOtherPods(ApiClient $api, array $labels, string $hostname): ?array
{
    if (defined('DEV') && DEV === true) {
        return [];
    }
    try {
        return ClusterRecovery::otherPods($api->getManticorePods($labels), $hostname);
    } catch (Throwable $exception) {
        Analog::log("Can't list pods: ".$exception->getMessage());

        return null;
    }
}

function primaryPeers(array $pods, $hostAppend, $port, string $clusterName): array
{
    $primary = [];
    foreach ($pods as $pod) {
        if (isPrimaryNode($pod.$hostAppend, $port, $clusterName)) {
            $primary[] = $pod;
        }
    }

    return $primary;
}

function waitForPrimary($port, string $clusterName, int $seconds): bool
{
    $deadline = microtime(true) + $seconds;
    do {
        if (isPrimaryNode('127.0.0.1', $port, $clusterName)) {
            return true;
        }
        sleep(1);
    } while (microtime(true) < $deadline);

    return false;
}

/** Drop the dead cluster and create it again from the local tables. The data stays. */
function bootstrapCluster($port, $pipeline): bool
{
    try {
        $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, 3);
        if ( ! $connection->deleteCluster()) {
            Analog::log("Can't delete cluster: ".$connection->getConnectionError());

            return false;
        }

        $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, 3);

        return $connection->createCluster()
            && $connection->addTableToCluster('pq')
            && $connection->addTableToCluster('tests');
    } catch (RuntimeException $exception) {
        Analog::log("Bootstrap failed: ".$exception->getMessage());

        return false;
    }
}

/** Leave the dead cluster and join the primary one on $node. */
function rejoinCluster($node, $port, $pipeline): bool
{
    try {
        $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, 3);
        if ( ! $connection->deleteCluster()) {
            Analog::log("Can't delete cluster: ".$connection->getConnectionError());

            return false;
        }

        $connection = new ManticoreStreamsConnector('localhost', $port, $pipeline, 3);

        return $connection->joinCluster($node);
    } catch (RuntimeException $exception) {
        Analog::log("Rejoin failed: ".$exception->getMessage());

        return false;
    }
}

/**
 * Brings a node whose cluster is not primary after start back into a primary cluster
 * (manticoresoftware/streams#20). Returns once the local node is primary; keeps retrying
 * otherwise, the pod stays NotReady meanwhile.
 */
function recoverCluster(
    bool $isZeroReplica,
    ApiClient $api,
    array $labels,
    string $hostname,
    $hostAppend,
    $port,
    $pipeline,
    string $clusterName,
    ?bool $safeAtStart,
    $notification
): void {
    $lastAlert = 0;
    for (;;) {
        if (isPrimaryNode('127.0.0.1', $port, $clusterName)) {
            Analog::log("Cluster is primary");

            return;
        }

        $pods = listOtherPods($api, $labels, $hostname);
        if ($pods === null) {
            [$action, $reason] = [ClusterRecovery::WAIT, "can't list the pods of the statefulset"];
        } else {
            $primary = primaryPeers($pods, $hostAppend, $port, $clusterName);
            // searchd may rewrite grastate.dat on start, so the value read before it counts too;
            // an operator can allow the bootstrap by setting safe_to_bootstrap: 1 by hand
            $safeNow = ClusterRecovery::safeToBootstrap(readGrastate());
            $safe    = ($safeAtStart === true || $safeNow === true) ? true : ($safeAtStart ?? $safeNow);
            [$action, $reason] = ClusterRecovery::decide($isZeroReplica, $pods, $primary, $safe);
        }
        Analog::log("Cluster recovery: $action, $reason");

        if ($action === ClusterRecovery::REJOIN) {
            if (rejoinCluster($primary[0].$hostAppend, $port, $pipeline) && waitForPrimary($port, $clusterName, 60)) {
                return;
            }
            $reason = 'rejoin to '.$primary[0].' failed';
        } elseif ($action === ClusterRecovery::BOOTSTRAP) {
            // Last check right before DELETE CLUSTER: no pod may have appeared meanwhile
            $again = listOtherPods($api, $labels, $hostname);
            if ($again === []) {
                if (bootstrapCluster($port, $pipeline) && waitForPrimary($port, $clusterName, 60)) {
                    $notification->sendMessage('Zero node ('.$hostname.') re-created cluster '.$clusterName
                        .' from local data: '.$reason);

                    return;
                }
                $reason = 'bootstrap failed';
            } else {
                $reason = 'pods appeared before DELETE CLUSTER: '.json_encode($again);
            }
        }

        if (time() - $lastAlert >= ALERT_REPEAT) {
            $notification->sendMessage('Node '.$hostname.': cluster '.$clusterName.' is not primary, '.$reason);
            $lastAlert = time();
        }
        sleep(RECOVERY_RETRY);
    }
}

/** Checks that a replicated write goes through: it must advance the cluster's applied seqno. */
function probeWrite(mysqli $connection, string $clusterName): ?string
{
    $key    = 'cluster_'.$clusterName.'_last_applied';
    $before = (int)(clusterStatus($connection)[$key] ?? 0);
    try {
        $ok = $connection->query("REPLACE INTO $clusterName:tests (id) VALUES (".PROBE_ID.")")
            && $connection->query("DELETE FROM $clusterName:tests WHERE id = ".PROBE_ID);
        if ( ! $ok) {
            return 'replicated write failed: '.$connection->error;
        }
    } catch (Throwable $exception) {
        return 'replicated write failed: '.$exception->getMessage();
    }
    $after = (int)(clusterStatus($connection)[$key] ?? 0);

    return $after > $before ? null : "replicated write did not advance $key ($before)";
}

/** null when the node is primary, synced, has pq and tests in the cluster and replicates writes. */
function verifyNode($port, string $clusterName, int $seconds): ?string
{
    $deadline = microtime(true) + $seconds;
    $problem  = 'searchd is not reachable';
    do {
        $connection = sqlConnect('127.0.0.1', $port);
        if ($connection !== null) {
            $problem = ClusterRecovery::nodeProblem(clusterStatus($connection), $clusterName)
                ?? probeWrite($connection, $clusterName);
            $connection->close();
            if ($problem === null) {
                return null;
            }
        }
        sleep(2);
    } while (microtime(true) < $deadline);

    return $problem;
}

/**
 * Successful end of replica.php: the node counts as ready only once it is fully operational,
 * so a failed recovery leaves the pod NotReady instead of serving a broken cluster.
 */
function finish($needAlter, $port, string $clusterName, string $hostname, $notification): void
{
    runAlter($needAlter);
    $problem = verifyNode($port, $clusterName, 60);
    if ($problem !== null) {
        Analog::log("Node is not operational: $problem");
        $notification->sendMessage('Node '.$hostname.' is not operational after start: '.$problem);
        exit(1);
    }
    touch(READY_MARKER);
    Analog::log("Replication connection success");
    exit(0);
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

@unlink(READY_MARKER);
// Read before searchd starts: searchd may rewrite grastate.dat
$safeAtStart = ClusterRecovery::safeToBootstrap(readGrastate());
Analog::log("grastate.dat safe_to_bootstrap: ".json_encode($safeAtStart));

Analog::log("Replica: $replica");
if ($replica === 0) {
    if ($manticoreJson->hasCluster()) {
        Analog::log("Has cluster");
        $manticoreJson->checkNodesAvailability($resources, $port, $pipeline, 5);
        Analog::log("Checked nodes availability ".json_encode($manticoreJson->getConf()));
        $manticoreJson->startManticore();
        Analog::log("Start manticore");
        $manticoreConnection = new ManticoreStreamsConnector('localhost', $port, $pipeline, -1);
        $manticoreConnection->setMaxAttempts(60);
        $manticoreConnection->setFields($fields);

        if ( ! ($manticoreConnection->connectAndCreate() && waitForPrimary($port, $clusterName, 20))) {
            recoverCluster(true, $api, $labels, $hostname, $hostAppend, $port, $pipeline, $clusterName,
                $safeAtStart, $notification);
        }
        finish($needAlter, $port, $clusterName, $hostname, $notification);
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
                finish($needAlter, $port, $clusterName, $hostname, $notification);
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
                            finish($needAlter, $port, $clusterName, $hostname, $notification);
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
                finish($needAlter, $port, $clusterName, $hostname, $notification);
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
            if ( ! waitForPrimary($port, $clusterName, 20)) {
                recoverCluster(false, $api, $labels, $hostname, $hostAppend, $port, $pipeline, $clusterName,
                    $safeAtStart, $notification);
            }
            finish($needAlter, $port, $clusterName, $hostname, $notification);
        } else {
            $zeroNodeConnection = new ManticoreStreamsConnector($zeroReplicaName.$hostAppend, $port, $pipeline, -1);

            if ($zeroNodeConnection->isClusterPrimary()) {
                Analog::log("Cluster at $zeroReplicaName in primary state");

                if ($manticoreConnection->joinCluster($zeroReplicaName.$hostAppend)) {
                    finish($needAlter, $port, $clusterName, $hostname, $notification);
                }

                $notification->sendMessage('Error #7 in node ('.$hostname.'). Can\'t join cluster to '
                    .$manticoreConnection->getConnectionError());
            } else {
                Analog::log("Cluster at $zeroReplicaName in NOT primary state");
                $zeroNodeConnection->setMaxAttempts(60);
                $zeroNodeConnection->restoreCluster();
                Analog::log("Restore cluster at $zeroReplicaName");

                if ($manticoreConnection->joinCluster($zeroReplicaName.$hostAppend)) {
                    finish($needAlter, $port, $clusterName, $hostname, $notification);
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
            finish($needAlter, $port, $clusterName, $hostname, $notification);
        }

        $notification->sendMessage('Error #8 in node ('.$hostname.'). Can\'t join cluster to '.$manticoreConnection->getConnectionError());
    }

    $notification->sendMessage('Error #9 in node ('.$hostname.'). Create or join error '.$manticoreConnection->getConnectionError());
    exit(1);
}
?>
