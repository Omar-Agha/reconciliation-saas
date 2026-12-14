#!/bin/bash
# Run the same committed application on two clones of each admitted synthetic template.
set -euo pipefail

: "${LARAVEL_STORAGE_PATH:?Load the disposable benchmark environment}"
: "${AUDIT471_OUTPUT:?Use a separate evidence directory}"
audit_root="$(dirname "$LARAVEL_STORAGE_PATH")"
case "$audit_root" in
  /private/tmp/reconciliation-audit471.??????) ;;
  *) exit 2 ;;
esac
pg=reconciliation-audit471-pg
broker=reconciliation-audit471-redis
for container in "$pg" "$broker"; do
  test "$(docker inspect --format '{{index .Config.Labels "reconciliation.checkpoint"}}' "$container")" = 472a
done

evidence="$AUDIT471_OUTPUT"
sql() {
  docker exec "$pg" psql -XqAt -U audit471 -d "$1" -v ON_ERROR_STOP=1 -c "$2"
}
trial() (
  local label="$1" seed="$2" arm="$3" template="$4"
  if [[ "$arm" == A ]]; then
    export DB_DATABASE=reconciliation_audit471
  else
    export DB_DATABASE=reconciliation_audit471_small
  fi
  docker exec "$pg" dropdb -U audit471 --if-exists "$DB_DATABASE"
  docker exec "$pg" createdb -U audit471 --template "$template" "$DB_DATABASE"
  export LARAVEL_STORAGE_PATH
  LARAVEL_STORAGE_PATH="$(mktemp -d "$audit_root/${label//-/_}_${arm}.XXXXXX")"
  export TMPDIR="$LARAVEL_STORAGE_PATH/tmp"
  export AUDIT471_OUTPUT="$evidence/$label/$arm"
  export REDIS_PREFIX="audit471_472a_${label//-/_}_${arm}_"
  export HORIZON_PREFIX="${REDIS_PREFIX}horizon:"
  mkdir -p "$LARAVEL_STORAGE_PATH/framework/views" "$TMPDIR" "$AUDIT471_OUTPUT"
  local seed_storage
  case "$label" in
    max) seed_storage="$audit_root/seed" ;;
    mixed*) seed_storage="$audit_root/seed-mixed" ;;
    *) seed_storage="$audit_root/seed-${label%-*}" ;;
  esac
  mkdir -p "$LARAVEL_STORAGE_PATH/app/private"
  cp -R "$seed_storage/app/private/ingestion" "$LARAVEL_STORAGE_PATH/app/private/"
  if [[ "$arm" == B ]]; then
    docker exec -i "$pg" psql -Xq -U audit471 -d "$DB_DATABASE" -v ON_ERROR_STOP=1 < tests/Profiling/Reconciliation/finding-prototype.sql
  fi
  sql "$DB_DATABASE" "SELECT strpos(pg_get_functiondef('guard_reconciliation_finding()'::regprocedure), '-- Keep BEFORE ROW enforcement') > 0" > "$AUDIT471_OUTPUT/activation.txt"
  if [[ "$arm" == B ]]; then
    test "$(cat "$AUDIT471_OUTPUT/activation.txt")" = t
  else
    test "$(cat "$AUDIT471_OUTPUT/activation.txt")" = f
  fi
  sql "$DB_DATABASE" "SELECT pg_stat_statements_reset(0,(SELECT oid FROM pg_database WHERE datname=current_database()),0)" >/dev/null
  cp "$seed" "$AUDIT471_OUTPUT/run.json"
  python3 -B tests/Profiling/Reconciliation/measure.py --dispatch-now "$AUDIT471_OUTPUT/run.json" > "$AUDIT471_OUTPUT/driver.log" 2>&1
  sql "$DB_DATABASE" "SELECT row_to_json(s) FROM (SELECT queryid,toplevel,calls,total_exec_time,rows,shared_blks_hit,shared_blks_read,temp_blks_read,temp_blks_written,wal_bytes,query FROM pg_stat_statements WHERE dbid=(SELECT oid FROM pg_database WHERE datname=current_database()) ORDER BY total_exec_time DESC) s" > "$AUDIT471_OUTPUT/pgstats.jsonl"
  cp "$LARAVEL_STORAGE_PATH/logs/laravel.log" "$AUDIT471_OUTPUT/application.log"
  python3 -B tests/Profiling/Reconciliation/summarize.py "$AUDIT471_OUTPUT/run-result.json" > "$AUDIT471_OUTPUT/summary.json"
  php -d memory_limit=128M tests/Profiling/Reconciliation/plans.php > "$AUDIT471_OUTPUT/plans.jsonl" 2>"$AUDIT471_OUTPUT/plans.err"
  python3 -B tests/Profiling/Reconciliation/durable-digests.py "$DB_DATABASE" --storage "$LARAVEL_STORAGE_PATH" > "$AUDIT471_OUTPUT/digests.json"
  printf '%s %s complete\n' "$label" "$arm"
)

for label in "$@"; do
  case "$label" in
    1000-1|1000-2|10000-1|10000-2) shape="${label%-*}" ;;
    max|mixed|mixed-repeat) shape="$label" ;;
    *) exit 2 ;;
  esac
  if [[ "$label" == *-2 || "$label" == max ]]; then
    order=(B A)
  else
    order=(A B)
  fi
  template="audit472_${shape//-/_}_seed"
  for arm in "${order[@]}"; do
    trial "$label" "$evidence/$shape-seed.json" "$arm" "$template"
  done
  diff -u "$evidence/$label/A/digests.json" "$evidence/$label/B/digests.json" > "$evidence/$label/equivalence.diff"
done
