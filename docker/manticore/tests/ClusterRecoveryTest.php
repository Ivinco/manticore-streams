<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../recovery.php';

/**
 * Regression tests for manticoresoftware/streams#20: when may a node whose cluster is not primary
 * re-create it, rejoin, or must it wait.
 */
final class ClusterRecoveryTest extends TestCase
{
    private const GRASTATE = "# GALERA saved state\nversion: 2.1\nuuid:    492d00ae-ad20-11f1-bf56-3b7a4f8c58a6\n"
        ."seqno:   5702\nsafe_to_bootstrap: %d\n";

    public function testSafeToBootstrapParsing(): void
    {
        $this->assertTrue(ClusterRecovery::safeToBootstrap(sprintf(self::GRASTATE, 1)));
        $this->assertFalse(ClusterRecovery::safeToBootstrap(sprintf(self::GRASTATE, 0)));
        $this->assertNull(ClusterRecovery::safeToBootstrap(null), 'No grastate.dat');
        $this->assertNull(ClusterRecovery::safeToBootstrap("version: 2.1\nseqno: -1\n"), 'Old format');
    }

    public function testOtherPodsIgnoresReadinessAndPhase(): void
    {
        $list = ['items' => [
            ['metadata' => ['name' => 'ms-m1-pipeline-0'], 'status' => ['phase' => 'Running']],
            ['metadata' => ['name' => 'ms-m1-pipeline-2'], 'status' => ['phase' => 'Pending']],
            ['metadata' => ['name' => 'ms-m1-pipeline-1'], 'status' => [
                'phase' => 'Running', 'conditions' => [['type' => 'Ready', 'status' => 'False']],
            ]],
        ]];

        $this->assertSame(['ms-m1-pipeline-1', 'ms-m1-pipeline-2'], ClusterRecovery::otherPods($list, 'ms-m1-pipeline-0'));
        $this->assertSame([], ClusterRecovery::otherPods(['items' => []], 'ms-m1-pipeline-0'));
    }

    public function testFullRestartBootstrapsFromZeroReplica(): void
    {
        // All pods were stopped; replica 0 left last, so it holds the latest data
        [$action] = ClusterRecovery::decide(true, [], [], true);

        $this->assertSame(ClusterRecovery::BOOTSTRAP, $action);
    }

    public function testCrashedClusterIsNotBootstrappedAutomatically(): void
    {
        // Hard crash of a multi-node cluster: nobody has safe_to_bootstrap, maybe newer data elsewhere
        [$action, $reason] = ClusterRecovery::decide(true, [], [], false);
        $this->assertSame(ClusterRecovery::WAIT, $action);
        $this->assertStringContainsString('by hand', $reason);

        [$action] = ClusterRecovery::decide(true, [], [], null);
        $this->assertSame(ClusterRecovery::WAIT, $action, 'Unknown state must not bootstrap either');
    }

    public function testNotReadyPeerBlocksBootstrap(): void
    {
        // pod-1 exists but is NotReady/unreachable: it may run searchd with newer data
        [$action, $reason] = ClusterRecovery::decide(true, ['ms-m1-pipeline-1'], [], true);

        $this->assertSame(ClusterRecovery::WAIT, $action);
        $this->assertStringContainsString('ms-m1-pipeline-1', $reason);
    }

    public function testRollingAndSingleNodeRestartRejoin(): void
    {
        // Rolling restart / one pod restarted: the rest of the cluster is primary
        [$action] = ClusterRecovery::decide(true, ['ms-m1-pipeline-1'], ['ms-m1-pipeline-1'], false);
        $this->assertSame(ClusterRecovery::REJOIN, $action);

        [$action] = ClusterRecovery::decide(false, ['ms-m1-pipeline-0'], ['ms-m1-pipeline-0'], false);
        $this->assertSame(ClusterRecovery::REJOIN, $action);
    }

    public function testNonZeroReplicaNeverBootstraps(): void
    {
        [$action] = ClusterRecovery::decide(false, [], [], true);

        $this->assertSame(ClusterRecovery::WAIT, $action);
    }

    public function testPeersUpButNoneIsPrimaryWaitsForQuorumRecover(): void
    {
        [$action] = ClusterRecovery::decide(true, ['ms-m1-pipeline-1', 'ms-m1-pipeline-2'], [], true);

        $this->assertSame(ClusterRecovery::WAIT, $action);
    }

    private function clusterStatus(array $override = []): array
    {
        return array_merge([
            'cluster_name'                => 'm1_cluster',
            'cluster_m1_cluster_status'     => 'primary',
            'cluster_m1_cluster_node_state' => 'synced',
            'cluster_m1_cluster_indexes'    => 'tests,pq',
        ], $override);
    }

    public function testNodeProblem(): void
    {
        $this->assertNull(ClusterRecovery::nodeProblem($this->clusterStatus(), 'm1_cluster'));
        $this->assertNotNull(ClusterRecovery::nodeProblem(['cluster_name' => ''], 'm1_cluster'), 'Cluster not started');
        $this->assertNotNull(ClusterRecovery::nodeProblem($this->clusterStatus(['cluster_m1_cluster_status' => 'non-primary']), 'm1_cluster'));
        $this->assertNotNull(ClusterRecovery::nodeProblem($this->clusterStatus(['cluster_m1_cluster_node_state' => 'joining']), 'm1_cluster'));
        $this->assertStringContainsString(
            'tests',
            (string)ClusterRecovery::nodeProblem($this->clusterStatus(['cluster_m1_cluster_indexes' => 'pq']), 'm1_cluster')
        );
    }
}
