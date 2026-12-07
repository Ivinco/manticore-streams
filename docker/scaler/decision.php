<?php

/**
 * Pure scaling logic of the scaler, kept free of I/O so it can be unit tested.
 *
 * The replica count is decided from the state of the whole consumer group (lag over all
 * partitions, membership), never from the lag of the single worker that sent the report:
 * each worker only sees its own partitions (manticoresoftware/streams#19).
 * The batch size stays per worker.
 */
final class ScalingDecision
{
    /* Scale up when the group needs more than this many seconds to drain its lag */
    const SCALE_UP_LAG_TIME = 10;
    /* Scale down only when the group drains its lag faster than this (hysteresis) */
    const SCALE_DOWN_LAG_TIME = 2;

    public static function lagTime($lag, $docsPerSecond): float
    {
        if ((int)$lag === 0) {
            return 0.0;
        }
        if ((float)$docsPerSecond <= 0) {
            return self::SCALE_UP_LAG_TIME + 1;
        }

        return $lag / $docsPerSecond;
    }

    /**
     * @param array $in
     *   ownLag                  lag of the reporting worker's partitions
     *   groupLag                lag of the whole consumer group, null if the worker didn't send it
     *   groupMembers            consumers in the group, null if unknown
     *   groupStable             the group is not rebalancing
     *   docsPerSecond           processing speed of the whole pipeline
     *   threads                 desired replica count (statefulset spec.replicas)
     *   readyReplicas           ready replicas of the statefulset
     *   rolloutInProgress       statefulset is being updated
     *   batchSize, maxBatchSize
     *   lastQueryProcessingTime, maxQueryProcessingTime
     *
     * @return array ['scale' => 'up'|'down'|null, 'batch' => 'inc'|'dec'|null, 'reason' => string,
     *                'lagProcessingTime' => float, 'groupLagProcessingTime' => float|null]
     */
    /**
     * The data PVC to delete after the scaler took a pipeline from $from to $to replicas: the claim of
     * the removed replica, whose data goes stale as soon as the remaining ones take new writes. A kept
     * claim stops a lone pod-0 from proving it is the only data replica, so it can't restart the cluster
     * after a crash; a replica added later gets the data via SST. Only one step down, never pod-0.
     */
    public static function removedReplicaClaim(string $statefulSet, int $from, int $to): ?string
    {
        if ($to < 1 || $to !== $from - 1) {
            return null;
        }

        return 'data-'.$statefulSet.'-'.$to;
    }

    public static function decide(array $in): array
    {
        $ownTime = self::lagTime($in['ownLag'], $in['docsPerSecond']);

        $batch = null;
        if ($ownTime > self::SCALE_UP_LAG_TIME) {
            $batch = 'inc';
        } elseif ($ownTime < self::SCALE_UP_LAG_TIME) {
            $batch = 'dec';
        }

        $result = [
            'scale'                  => null,
            'batch'                  => $batch,
            'reason'                 => '',
            'lagProcessingTime'      => $ownTime,
            'groupLagProcessingTime' => null,
        ];

        $hold = self::holdReason($in);
        if ($hold !== null) {
            // During a rebalance, rollout or membership change the own lag describes partitions the
            // worker is about to lose or hasn't got yet, so it says nothing about the right batch
            // size either. A report without group state (old worker) still tunes its batch.
            if (isset($in['groupLag'])) {
                $result['batch'] = null;
            }
            $result['reason'] = 'Hold scaling: '.$hold;

            return $result;
        }

        $threads   = (int)$in['threads'];
        $groupTime = self::lagTime($in['groupLag'], $in['docsPerSecond']);
        $result['groupLagProcessingTime'] = $groupTime;

        $maxBatchReached = ! empty($in['batchSize']) && ! empty($in['maxBatchSize'])
            && $in['batchSize'] >= $in['maxBatchSize'];

        if ( ! empty($in['lastQueryProcessingTime']) && ! empty($in['maxQueryProcessingTime'])
            && $in['lastQueryProcessingTime'] > $in['maxQueryProcessingTime']
        ) {
            $result['scale']  = 'up';
            $result['reason'] = 'Scale up by latency';
        } elseif ($groupTime > self::SCALE_UP_LAG_TIME && ($threads > 1 || $maxBatchReached)) {
            $result['scale']  = 'up';
            $result['reason'] = 'Scale up: group lag processing '.round($groupTime, 1).'s > '.self::SCALE_UP_LAG_TIME;
        } elseif ($groupTime < self::SCALE_DOWN_LAG_TIME && $threads > 1) {
            $result['scale']  = 'down';
            $result['reason'] = 'Scale down: group lag processing '.round($groupTime, 1).'s < '.self::SCALE_DOWN_LAG_TIME;
        } else {
            $result['reason'] = 'Keep replicas: group lag processing '.round($groupTime, 1).'s';
        }

        return $result;
    }

    /**
     * Scaling needs a consistent view of the group: a report from a worker that knows the group
     * lag, no rollout, no rebalance and as many group members as desired and ready replicas.
     * Otherwise (old worker image, pods starting or leaving, reports taken before a rebalance)
     * only the batch size is adjusted.
     */
    private static function holdReason(array $in): ?string
    {
        if ( ! isset($in['groupLag']) || $in['groupLag'] === null) {
            return 'no group lag in the report';
        }
        if ( ! empty($in['rolloutInProgress'])) {
            return 'statefulset rollout in progress';
        }
        if (empty($in['groupStable'])) {
            return 'consumer group is rebalancing';
        }
        $threads = (int)$in['threads'];
        if ((int)$in['groupMembers'] !== $threads || (int)$in['readyReplicas'] !== $threads) {
            return 'group members '.(int)$in['groupMembers'].', ready '.(int)$in['readyReplicas']
                .', desired '.$threads;
        }

        return null;
    }
}
