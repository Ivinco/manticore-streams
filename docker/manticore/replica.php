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

/** Exposes setting the stored cluster node list, including to an empty list */
class StreamsClusterJson extends ManticoreStreamsJson
{
    public function setNodes(array $nodes): void
    {
        $this->replaceNodesList($nodes);
    }
}

/** Kubernetes API errors are thrown, not exit(1): replica.php must not die on a temporary API error */
class StreamsApiClient extends ApiClient
{
    protected function terminate($exitStatus)
    {
        throw new RuntimeException('Kubernetes API request failed');
    }
}

/** Whether the manticore container of the pod passes its readiness probe (synced in a primary cluster) */
function isManticoreReady(array $pod): bool
{
    foreach ($pod['status']['containerStatuses'] ?? [] as $container) {
        $name = $container['name'] ?? '';
        if ($name === 'manticore' || substr($name, -strlen('-manticore')) === '-manticore') {
            return ($container['ready'] ?? false) === true;
        }
    }

    return false;
}

/** Galera marks the node that left the cluster last (so has the newest data) with safe_to_bootstrap: 1 */
function isSafeToBootstrap(): bool
{
    return is_readable(GRASTATE)
        && preg_match('/^safe_to_bootstrap:\s*1\s*$/m', (string)file_get_contents(GRASTATE)) === 1;
}

/**
 * Like manticoresearch-helm, the cluster nodes are checked with a real connection before searchd
 * starts, so a running peer is found even if its pod is NotReady (manticoresoftware/streams#20).
 * A live peer can only be another pod of this statefulset, so the candidates are those pods by DNS
 * name (the replication service publishes not-ready addresses); the IPs stored in manticore.json are
 * not probed: they change on every pod restart and probing dead IPs outlasts the startup probe.
 * Live peers become the node list and searchd joins them. A peer created by the statefulset before its
 * governing service changed (a rolling update after the replication service was split from the
 * client one) is only resolvable through its own subdomain, so it is reached by that name.
 *
 * With no live peer the cluster is started from local data (an empty node list) only by a node that
 * may do it without losing data:
 * - Galera marked it safe_to_bootstrap: 1, i.e. it left the cluster last. Any pod can be that node,
 *   which is why the statefulset starts its pods in parallel. The others wait and then join it;
 * - it is the only pod of the statefulset: no other node can have newer data, so safe_to_bootstrap: 1
 *   is set here (after a crash Galera leaves 0 even on a single node).
 * Otherwise another node may have newer data, or may be running but not reachable (e.g. a DNS
 * failure; a NotReady pod may still run the cluster), and a second cluster started from this node's
 * data would mean a split brain and lost writes. So the node waits and checks again, without starting
 * searchd (with no cluster to join, the start would create a new one). The same if the Kubernetes API
 * can't be read or shows a ready peer. If all nodes stopped at once none is marked safe: an operator
 * sets safe_to_bootstrap: 1 in grastate.dat on the node with the newest data and it starts the cluster.
 */
function refreshClusterNodes(
    StreamsClusterJson $manticoreJson,
    ApiClient $api,
    array $labels,
    string $hostname,
    $hostAppend,
    $port,
    $pipeline,
    $notification
): void {
    $notified = false;
    while (true) {
        $pods         = [];
        $ownSubdomain = null;
        if ( ! (defined('DEV') && DEV === true)) {
            try {
                $list = $api->getManticorePods($labels);
                if ( ! isset($list['items'])) {
                    throw new RuntimeException('no pod list in the response');
                }
                foreach ($list['items'] as $pod) {
                    $name = $pod['metadata']['name'] ?? '';
                    if ($name === $hostname) {
                        $ownSubdomain = $pod['spec']['subdomain'] ?? null;
                    } elseif ($name !== '') {
                        $pods[$name] = $pod;
                    }
                }
            } catch (Throwable $exception) {
                Analog::log("Can't list pods: ".$exception->getMessage());
                waitBeforeBootstrap("can't list the pods of the cluster", $hostname, $pipeline, $notification, $notified);
                continue;
            }
        }

        $hosts = [];
        foreach ($pods as $name => $pod) {
            $subdomain = $pod['spec']['subdomain'] ?? null;
            $hosts[]   = $ownSubdomain !== null && $subdomain !== null && $subdomain !== $ownSubdomain
                ? $name.preg_replace('/^\.[^.]+/', '.'.$subdomain, $hostAppend)
                : $name.$hostAppend;
        }
        $alive = findLiveNodes($hosts, $port, $pipeline);
        Analog::log("Live cluster nodes: ".json_encode($alive));
        if ($alive !== []) {
            $manticoreJson->setNodes($alive);

            return;
        }

        $readyPeers = array_keys(array_filter($pods, 'isManticoreReady'));
        if ($readyPeers !== []) {
            waitBeforeBootstrap('pods '.implode(', ', $readyPeers).' are ready (in a primary cluster) but not reachable',
                $hostname, $pipeline, $notification, $notified);
            continue;
        }

        if (isSafeToBootstrap()) {
            Analog::log("No live cluster node; this node left the cluster last (safe_to_bootstrap: 1): start the cluster");
            $notification->sendMessage('Node '.$hostname.' starts cluster '.$pipeline
                .': no other node is alive and this node left the cluster last');
            break;
        }

        if ($pods === []) {
            if (is_writable(GRASTATE)) {
                $grastate = (string)file_get_contents(GRASTATE);
                file_put_contents(GRASTATE,
                    preg_replace('/^safe_to_bootstrap:\s*0\s*$/m', 'safe_to_bootstrap: 1', $grastate));
                Analog::log("The only pod of the cluster: start the cluster from local data (safe_to_bootstrap: 1)");
            }
            break;
        }

        waitBeforeBootstrap('this node may have stale data (safe_to_bootstrap: 0) and pods '.implode(', ', array_keys($pods))
            .' exist; the node that left the cluster last starts it. If all nodes stopped at once, set'
            .' safe_to_bootstrap: 1 in '.GRASTATE.' on the node with the newest data',
            $hostname, $pipeline, $notification, $notified);
    }

    $manticoreJson->setNodes([]);
}

/** The pods that run searchd with this cluster, as host:port of the cluster node list */
function findLiveNodes(array $hosts, $port, $pipeline): array
{
    // A peer that runs searchd answers at once; keep a dead one from costing 60 s per attempt
    $socketTimeout = ini_set('default_socket_timeout', '2');
    try {
        $alive = [];
        foreach ($hosts as $host) {
            try {
                $connection = new ManticoreStreamsConnector($host, $port, $pipeline, 1);
                if ($connection->checkClusterName()) {
                    $alive[] = $host.':9312';
                }
            } catch (RuntimeException $exception) {
                Analog::log("Node $host is not available");
            }
        }
    } finally {
        ini_set('default_socket_timeout', $socketTimeout);
    }

    return $alive;
}

function waitBeforeBootstrap(string $reason, string $hostname, $pipeline, $notification, bool &$notified): void
{
    Analog::log("No live cluster node found, but $reason: don't start the cluster from local data, check again");
    if ( ! $notified) {
        $notification->sendMessage('Node '.$hostname.' of '.$pipeline.' waits: no live cluster node found, but '
            .$reason);
        $notified = true;
    }
    sleep(5);
}

if ( ! empty($telegramChatId) && ! empty($telegramToken)) {
    $notification = new Telegram($telegramChatId, $telegramToken);
} else {
    $notification = new NotificationStub();
}

$api           = new StreamsApiClient();
$resources     = new Resources($api, $labels, $notification);
$manticoreJson = new StreamsClusterJson($clusterName, $notification);


$replica  = $resources->getCurrentReplica();
$hostname = gethostname();

Analog::log("Replica: $replica");
if ($replica === 0) {
    if ($manticoreJson->hasCluster()) {
        Analog::log("Has cluster");
        refreshClusterNodes($manticoreJson, $api, $labels, $hostname, $hostAppend, $port, $pipeline, $notification);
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
        refreshClusterNodes($manticoreJson, $api, $labels, $hostname, $hostAppend, $port, $pipeline, $notification);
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
