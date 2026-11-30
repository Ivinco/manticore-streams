package manticore.Kafka;

/**
 * Snapshot of the whole consumer group of a pipeline, as seen by the Kafka broker.
 * The scaler bases its scaling decisions on it instead of the lag of a single worker
 * (see manticoresoftware/streams#19).
 */
public class GroupState {
    /** Sum over all partitions of the input topics: log end offset - committed offset */
    public final long lag;
    /** Number of consumers currently in the group */
    public final int members;
    /** The group is in the Stable state (no rebalance in progress) */
    public final boolean stable;

    public GroupState(long lag, int members, boolean stable) {
        this.lag = lag;
        this.members = members;
        this.stable = stable;
    }
}
