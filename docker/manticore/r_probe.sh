#!/bin/bash

# Ready only after replica.php has verified the node (primary, synced, pq and tests in the
# cluster, a replicated write went through) and only while the cluster stays primary, so a node
# with a broken cluster doesn't serve requests (manticoresoftware/streams#20).
if [ ! -f /tmp/replica.ready ]; then
  echo "Node is not verified by replica.php yet"
  exit 1
fi

# my.cnf in the image forces table output (borders) even without a tty: strip "|" before matching
KEY="cluster_${PIPELINE}_cluster_status"
CLUSTER_STATUS=$(/usr/bin/mysql -h0 -P$MANTICORE_PORT -N -e "show status like '${KEY}'" \
  | awk -v k="$KEY" '{gsub(/[|\t]/, " ")} $1 == k {print $2}')
if [[ $CLUSTER_STATUS != "primary" ]]; then
  echo "Cluster status is '$CLUSTER_STATUS', not primary"
  exit 1
fi

if /usr/bin/mysql -h0 -P$MANTICORE_PORT -e "show tables\G" | grep Table | cut -d" " -f2 | grep -w pq; then
    exit 0
  else
    exit 1
fi
