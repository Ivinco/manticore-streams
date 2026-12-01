#!/usr/bin/env bash
set -euo pipefail

# A separate Manticore-only fixture: no Kafka/scaler, no production pipeline changes.
fixture=replica-recovery-test
cluster=recoverytest_cluster
rule_id=987654321
k() { kubectl -n "$APP_NAMESPACE" "$@"; }
node() { local ordinal=$1; shift; k exec "$fixture-$ordinal" -c manticore -- "$@"; }
sql() { local ordinal=$1; shift; node "$ordinal" sh -ec 'mysql -h0 -P"$MANTICORE_PORT" --connect-timeout=3 -B -N -e "$1"' sh "$1"; }
status() { sql "$1" "SHOW STATUS LIKE 'cluster_${cluster}_$2'" | awk -v key="cluster_${cluster}_$2" '{gsub(/[|\t]/, " ")} $1 == key {print $2}'; }
wait_cluster() {
  local ordinal=$1 size=$2 end=$((SECONDS + 120))
  until [[ $(status "$ordinal" status 2>/dev/null || true) == primary && $(status "$ordinal" node_state 2>/dev/null || true) == synced && $(status "$ordinal" size 2>/dev/null || true) == "$size" ]]; do
    if (( SECONDS >= end )); then
      echo "Node $ordinal did not become primary/synced with $size members" >&2
      return 1
    fi
    sleep 2
  done
}
cleanup() {
  local result=$?
  if (( result != 0 )); then
    k get pods -l "name=$fixture" -o wide || true
    for ordinal in 0 1 2; do k logs "$fixture-$ordinal" -c manticore --tail=80 || true; done
  fi
  k delete statefulset "$fixture" --ignore-not-found --wait=true --timeout=90s || true
  k delete service "$fixture" --ignore-not-found || true
  k delete pvc -l "recovery-fixture=$fixture" --ignore-not-found --wait=false || true
}
if [[ -n $(k get statefulset "$fixture" --ignore-not-found -o name) || -n $(k get service "$fixture" --ignore-not-found -o name) || -n $(k get pvc -l "recovery-fixture=$fixture" -o name) ]]; then
  echo "Fixture $fixture already exists; refusing to modify it" >&2
  exit 1
fi
trap cleanup EXIT

# Reuse the image, config and volumes of the pipeline created by the existing E2E.
# Give the fixture a proper headless discovery service, independent of the client Service test.
k apply -f - <<YAML
apiVersion: v1
kind: Service
metadata:
  name: $fixture
spec:
  clusterIP: None
  publishNotReadyAddresses: true
  selector:
    name: $fixture
  ports:
    - name: sql
      port: 9306
    - name: binary
      port: 9312
YAML
k get statefulset "$PIPELINE" -o json | jq --arg name "$fixture" --arg namespace "$APP_NAMESPACE" '
  .spec as $spec | {
    apiVersion: "apps/v1", kind: "StatefulSet", metadata: {name: $name},
    spec: ($spec | .replicas = 3 | .serviceName = $name |
      .selector = {matchLabels: {name: $name}} |
      .template.metadata = {labels: (.template.metadata.labels | .name = $name | .["app.kubernetes.io/pipeline"] = "recoverytest")} |
      .template.spec.containers = [.template.spec.containers[] | select(.name | endswith("-manticore")) |
        .name = "manticore" | del(.livenessProbe, .startupProbe) |
        .env |= map(if .name == "PIPELINE" then .value = "recoverytest"
                    elif .name == "MANTICORE_SERVICE_PATH" then .value = ("." + $name + "." + $namespace + ".svc.cluster.local")
                    elif .name == "TELEGRAM_TOKEN" or .name == "TELEGRAM_CHAT_ID" then .value = ""
                    else . end)] |
      .volumeClaimTemplates |= map(.metadata = {name: .metadata.name, labels: {"recovery-fixture": $name}} | del(.status)))
  }' | k apply -f -
k rollout status "statefulset/$fixture" --timeout=360s
for ordinal in 0 1 2; do wait_cluster "$ordinal" 3; done

# Stop only pod-0's searchd; keep its local data and leave two healthy peers.
node 0 supervisorctl stop quorum_recover
node 0 supervisorctl stop searchd
node 0 grep -Eq '^safe_to_bootstrap:[[:space:]]*0[[:space:]]*$' /var/lib/manticore/grastate.dat
wait_cluster 1 2
wait_cluster 2 2
sql 1 "INSERT INTO $cluster:pq (id, query, filters, tags) VALUES ($rule_id, 'recoverytest', '', '')"
sql 2 "SELECT id FROM pq WHERE id = $rule_id" | grep -qw "$rule_id"
echo "Peers are primary and contain new rule $rule_id; pod-0 is stopped and stale"

# Emulate DNS discovery failure during restart, without killing the live peers.
# Run the real startup script with unresolvable peer names, keeping Kubernetes API access.
# Do not require startup to succeed while the peers cannot be discovered.
rc=0
output=$(node 0 env MANTICORE_SERVICE_PATH=.unreachable.invalid. timeout -k 5s 60s /usr/bin/php /etc/manticoresearch/replica.php 2>&1) || rc=$?
printf 'replica.php exit status: %s\n%s\n' "$rc" "$output"
if grep -Fq 'start the cluster from local data (safe_to_bootstrap: 1)' <<< "$output" || [[ $(status 0 status 2>/dev/null || true) == primary ]] || node 0 grep -Eq '^safe_to_bootstrap:[[:space:]]*1[[:space:]]*$' /var/lib/manticore/grastate.dat; then
  echo 'FAIL: pod-0 attempted to bootstrap while two peers were primary and had newer data' >&2
  exit 1
fi
wait_cluster 1 2
wait_cluster 2 2
sql 2 "SELECT id FROM pq WHERE id = $rule_id" | grep -qw "$rule_id"

# Restore normal discovery and verify that the same node can join and receive the new rule.
# The fixture has no liveness/startup probes so the deliberate stop is not interrupted.
if node 0 supervisorctl status searchd | grep -q RUNNING; then node 0 supervisorctl stop searchd; fi
node 0 timeout -k 5s 120s /usr/bin/php /etc/manticoresearch/replica.php
for ordinal in 0 1 2; do wait_cluster "$ordinal" 3; done
sql 0 "SELECT id FROM pq WHERE id = $rule_id" | grep -qw "$rule_id"
echo 'PASS: pod-0 did not bootstrap a separate cluster and received the missing rule'
