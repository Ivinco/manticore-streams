#!/bin/bash

# Ready only while the node is synced in a primary cluster (as in manticoresearch-helm), so a node
# with a broken cluster doesn't serve requests (manticoresoftware/streams#20).
# my.cnf in the image forces table output (borders) even without a tty: strip "|" before matching.
status() {
  /usr/bin/mysql -h0 -P$MANTICORE_PORT -N -e "show status like '$1'" \
    | awk -v k="$1" '{gsub(/[|\t]/, " ")} $1 == k {print $2}'
}

NODE_STATE=$(status "cluster_${PIPELINE}_cluster_node_state")
CLUSTER_STATUS=$(status "cluster_${PIPELINE}_cluster_status")
if [[ $NODE_STATE != "synced" || $CLUSTER_STATUS != "primary" ]]; then
  echo "Cluster status '$CLUSTER_STATUS', node state '$NODE_STATE'"
  exit 1
fi

if /usr/bin/mysql -h0 -P$MANTICORE_PORT -e "show tables\G" | grep Table | cut -d" " -f2 | grep -w pq; then
    exit 0
  else
    exit 1
fi
