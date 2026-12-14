#!/bin/bash
# Run the ordinary regression against the experimental guard in a disposable test runtime.
set -euo pipefail

: "${LARAVEL_STORAGE_PATH:?Load the disposable benchmark environment}"
audit_root="$(dirname "$LARAVEL_STORAGE_PATH")"
case "$audit_root" in
  /private/tmp/reconciliation-audit471.??????) ;;
  *) exit 2 ;;
esac
for container in reconciliation-audit471-pg reconciliation-audit471-redis; do
  test "$(docker inspect --format '{{index .Config.Labels "reconciliation.checkpoint"}}' "$container")" = 472a
done

export APP_BASE_PATH LARAVEL_STORAGE_PATH
APP_BASE_PATH="$(mktemp -d "$audit_root/prototype-runtime.XXXXXX")"
LARAVEL_STORAGE_PATH="$(mktemp -d "$audit_root/prototype-storage.XXXXXX")"
export TMPDIR="$LARAVEL_STORAGE_PATH/tmp"
export APP_ENV=testing DB_DATABASE=reconciliation_test CACHE_STORE=array QUEUE_CONNECTION=sync
export REDIS_PREFIX=audit471_proto_pest_ HORIZON_PREFIX=audit471_proto_pest_horizon:

mkdir -p "$APP_BASE_PATH/bootstrap/cache" "$LARAVEL_STORAGE_PATH/framework/views" "$TMPDIR"
printf 'APP_ENV=testing\n' > "$APP_BASE_PATH/.env"
for entry in app artisan composer.json config database resources routes vendor tests lang public; do
  ln -s "$PWD/$entry" "$APP_BASE_PATH/$entry"
done
cp bootstrap/app.php bootstrap/providers.php "$APP_BASE_PATH/bootstrap/"
python3 -B - "$APP_BASE_PATH/bootstrap/providers.php" "$PWD/tests/Profiling/Reconciliation/FindingPrototypeProvider.php" <<'PY'
from pathlib import Path
import sys
provider_list, provider = map(Path, sys.argv[1:])
provider_list.write_text(provider_list.read_text().replace(
    "return [", f"require_once {str(provider)!r};\n\nreturn [\n    FindingPrototypeProvider::class,"
))
PY

if [[ "$#" -eq 0 ]]; then
  set -- tests/Feature/Reconciliation/{DeterministicMatchingTest,FinancialConcurrencyTest,AuthoritativeApplyTest,BackgroundExecutionTest,CustomerReconciliationTest,SearchRecoveryTest}.php
fi
php -d memory_limit=512M vendor/bin/pest "$@" --colors=never --display-all-issues --fail-on-warning
