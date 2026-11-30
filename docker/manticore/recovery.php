<?php

/**
 * What a node whose cluster is not primary after start should do (manticoresoftware/streams#20).
 * Pure logic, no I/O, so it can be unit tested; replica.php collects the inputs.
 */
final class ClusterRecovery
{
    const REJOIN    = 'rejoin';
    const BOOTSTRAP = 'bootstrap';
    const WAIT      = 'wait';

    /**
     * safe_to_bootstrap from Galera's grastate.dat: true/false, or null if the file or the
     * field is missing. Galera sets it to 1 only on the last node of the primary component,
     * e.g. the last pod to stop on a graceful shutdown of the whole cluster.
     */
    public static function safeToBootstrap(?string $grastate): ?bool
    {
        if ($grastate === null || ! preg_match('/^safe_to_bootstrap:\s*(\d+)\s*$/m', $grastate, $m)) {
            return null;
        }

        return $m[1] === '1';
    }

    /**
     * Names of the other pods of the statefulset from a raw pod list of the Kubernetes API.
     * Readiness and phase are deliberately ignored: a NotReady or still starting pod may run
     * searchd with newer data than ours, so it counts as alive.
     */
    public static function otherPods(array $podList, string $self): array
    {
        $names = [];
        foreach ($podList['items'] ?? [] as $pod) {
            $name = $pod['metadata']['name'] ?? '';
            if ($name !== '' && $name !== $self) {
                $names[] = $name;
            }
        }
        sort($names);

        return $names;
    }

    /**
     * @param bool      $isZeroReplica   only replica 0 may ever re-create the cluster
     * @param array     $otherPods       all other pods of the statefulset, whatever their state
     * @param array     $primaryPeers    other pods whose searchd is primary in our cluster
     * @param bool|null $safeToBootstrap read from grastate.dat before searchd was started
     *
     * @return array [action, reason]
     */
    public static function decide(bool $isZeroReplica, array $otherPods, array $primaryPeers, ?bool $safeToBootstrap): array
    {
        if ($primaryPeers !== []) {
            return [self::REJOIN, 'cluster is primary at '.$primaryPeers[0]];
        }

        if ($otherPods !== []) {
            return [
                self::WAIT,
                'no primary peer, but pods '.implode(', ', $otherPods).' exist: they may have newer data'
                .' (waiting for them or for quorum_recover)',
            ];
        }

        if ( ! $isZeroReplica) {
            return [self::WAIT, 'no other pod is up; only replica 0 may re-create the cluster'];
        }

        if ($safeToBootstrap !== true) {
            return [
                self::WAIT,
                'no other pod exists, but grastate.dat has '
                .($safeToBootstrap === null ? 'no safe_to_bootstrap' : 'safe_to_bootstrap: 0')
                .': this node may not have the latest data, recover by hand',
            ];
        }

        return [self::BOOTSTRAP, 'no other pod exists and grastate.dat has safe_to_bootstrap: 1'];
    }

    /**
     * Checks the local node from its SHOW STATUS LIKE 'cluster_%' values.
     *
     * @return string|null null if the node is fully operational, else what is wrong
     */
    public static function nodeProblem(array $status, string $clusterName): ?string
    {
        $prefix = 'cluster_'.$clusterName.'_';
        if (($status['cluster_name'] ?? '') !== $clusterName) {
            return 'node is not in cluster '.$clusterName;
        }
        if (($status[$prefix.'status'] ?? '') !== 'primary') {
            return 'cluster status is '.($status[$prefix.'status'] ?? 'unknown');
        }
        if (($status[$prefix.'node_state'] ?? '') !== 'synced') {
            return 'node state is '.($status[$prefix.'node_state'] ?? 'unknown');
        }
        $tables = array_map('trim', explode(',', $status[$prefix.'indexes'] ?? ''));
        foreach (['pq', 'tests'] as $table) {
            if ( ! in_array($table, $tables, true)) {
                return "table $table is not in the cluster";
            }
        }

        return null;
    }
}
