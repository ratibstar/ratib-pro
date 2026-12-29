#!/bin/bash
# GitHub Actions helper. Runs HIS migration 0006 on the production self-hosted runner.
# Connects to admin_his on 127.0.0.1 with the dedicated migrator account only.
# Never prints secret values or connection data. Does not open MariaDB externally.
set -euo pipefail

MODE="${1:-}"
SELECTED="0006_his_service_catalog_price_list.php"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
ERP_ROOT="${ROOT}/rateb-erp"

require_secret() {
  local name="$1"
  if [ -z "${!name:-}" ]; then
    echo "::error::Missing required secret ${name}."
    exit 2
  fi
}

mask() {
  local value="$1"
  if [ -n "$value" ] && [ "${GITHUB_ACTIONS:-}" = "true" ]; then
    echo "::add-mask::${value}"
  fi
}

if [ "$MODE" != "dry-run" ] && [ "$MODE" != "apply" ]; then
  echo "::error::Mode must be dry-run or apply."
  exit 2
fi

require_secret RATEB_HIS_MIGRATOR_USER
require_secret RATEB_HIS_MIGRATOR_PASS
mask "$RATEB_HIS_MIGRATOR_PASS"

if [ "${RATEB_HIS_MIGRATOR_USER}" != "admin_rateb_his_mig" ]; then
  echo "::error::RATEB_HIS_MIGRATOR_USER must be admin_rateb_his_mig."
  exit 2
fi

if [ "${GITHUB_ACTIONS:-}" = "true" ] && [ "${RUNNER_ENVIRONMENT:-}" != "self-hosted" ]; then
  echo "::error::HIS production migration 0006 must run on the self-hosted hosting runner."
  exit 2
fi

# The hosting runner reaches MariaDB locally. Refuse any remote host override.
if [ -n "${RATEB_HIS_DB_HOST:-}" ] && [ "${RATEB_HIS_DB_HOST}" != "127.0.0.1" ]; then
  echo "::error::HIS production migration 0006 accepts only the local database host."
  exit 2
fi
case "${RATEB_HIS_DB_HOST:-}" in
  *admin_rateb*|*admin_control_panel*)
    echo "::error::ERP database hosts and names are refused."
    exit 2
    ;;
esac

if [ ! -f "${ERP_ROOT}/bin/his-migrate.php" ]; then
  echo "::error::HIS migration runner is missing from the checked-out repository."
  exit 2
fi

# Never inherit application or ERP database credentials into this process.
unset RATEB_HIS_DB_USER RATEB_HIS_DB_PASS DB_USER DB_PASS DB_DATABASE DB_NAME || true
unset RATEB_HIS_MIGRATE_ALLOW_PRODUCTION || true

export RATEB_ENV=production
export RATEB_HIS_DB_NAME=admin_his
export RATEB_HIS_DB_HOST=127.0.0.1
export RATEB_HIS_DB_PORT=3306
export RATEB_HIS_MIGRATE_REQUIRE_DEDICATED_ACCOUNT=1
export RATEB_HIS_MIGRATOR_USER
export RATEB_HIS_MIGRATOR_PASS

run_migrate() {
  local output
  local status
  set +e
  output="$(php "${ERP_ROOT}/bin/his-migrate.php" "$@" 2>&1)"
  status=$?
  set -e
  # Drop any driver text that could echo host, user, or DSN fragments.
  printf '%s\n' "$output" | sed -E 's/mysql:host=[^ ;]+/mysql:host=redacted/g; s/SQLSTATE\[[^]]+\] \[[0-9]+\]/database error/g'
  return "$status"
}

cd "$ERP_ROOT"
run_migrate --target=admin_his --identity

STATE_OUTPUT="$(run_migrate --target=admin_his --status --only="$SELECTED")"
printf '%s\n' "$STATE_OUTPUT"
if printf '%s\n' "$STATE_OUTPUT" | grep -qx 'HIS migration status: applied'; then
  run_migrate --target=admin_his --verify --only="$SELECTED"
  echo "HIS migration 0006 already applied; verification completed."
  exit 0
fi
if ! printf '%s\n' "$STATE_OUTPUT" | grep -qx 'HIS migration status: pending'; then
  echo "::error::HIS migration 0006 is neither pending nor already applied."
  exit 1
fi

run_migrate --target=admin_his --dry-run --only="$SELECTED"

if [ "$MODE" = "apply" ]; then
  if [ "${HIS_MIGRATE_APPLY_APPROVED:-}" != "1" ]; then
    echo "::error::Apply requires the approved apply step."
    exit 2
  fi
  export RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1
  run_migrate --target=admin_his --only="$SELECTED"
  unset RATEB_HIS_MIGRATE_ALLOW_PRODUCTION
  run_migrate --target=admin_his --verify --only="$SELECTED"
fi
