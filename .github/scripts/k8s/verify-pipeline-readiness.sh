#!/usr/bin/env bash
set -euo pipefail

pod="$PIPELINE-0"
service=${PIPELINE#"${RELEASE_NAME}"-}
container=$(kubectl -n "$APP_NAMESPACE" get pod "$pod" -o json | jq -er '.spec.containers[] | select(.name | endswith("-manticore")) | .name')
exec_manticore() { kubectl -n "$APP_NAMESPACE" exec "$pod" -c "$container" -- "$@"; }

kubectl -n "$APP_NAMESPACE" wait --for=condition=Ready "pod/$pod" --timeout=90s

# Simulate a live searchd that is not ready to serve requests.
exec_manticore cp /etc/manticoresearch/r_probe.sh /tmp/r_probe.original
restore_probe() { exec_manticore sh -ec 'cat /tmp/r_probe.original > /etc/manticoresearch/r_probe.sh; rm /tmp/r_probe.original'; }
trap restore_probe EXIT
exec_manticore sh -ec 'printf "#!/bin/bash\nexit 1\n" > /etc/manticoresearch/r_probe.sh'
kubectl -n "$APP_NAMESPACE" wait --for=condition=Ready=false "pod/$pod" --timeout=90s
exec_manticore sh -ec 'mysql -h0 -P"$MANTICORE_PORT" -e "SHOW TABLES"'

# Wait for the EndpointSlice controller to observe the new Pod condition.
end=$((SECONDS + 60))
while :; do
  endpoints=$(kubectl -n "$APP_NAMESPACE" get endpointslices -l "kubernetes.io/service-name=$service" -o json | jq --arg pod "$pod" '[.items[].endpoints[] | select(.targetRef.name == $pod)]')
  if jq -e 'length > 0 and all(.[]; .conditions.serving == false)' <<< "$endpoints" >/dev/null; then
    break
  fi
  if (( SECONDS >= end )); then
    echo "EndpointSlice did not observe the NotReady pod: $endpoints" >&2
    exit 1
  fi
  sleep 2
done
printf '%s\n' "$endpoints"
if ! jq -e 'all(.[]; .conditions.ready == false)' <<< "$endpoints" >/dev/null; then
  echo "FAIL: NotReady pod $pod is still a ready endpoint of client Service $service" >&2
  exit 1
fi
echo 'PASS: client Service excludes the NotReady pod'
