#!/bin/bash
# Runs on the production host. Uses the existing HIS migration runner only.
# Reads migrator credentials from the environment. Never prints secret values.
set -euo pipefail

MODE="${1:-}"
SELECTED="${2:-}"
REMOTE_BASE="${HIS_MIGRATE_REMOTE_BASE:-${DEPLOY_REMOTE_BASE:-/home/admin/domains/rateb.sa/public_html}}"
ERP_ROOT="${REMOTE_BASE}/rateb-erp"

if [ "$MODE" != "identity" ] && [ "$MODE" != "dry-run" ] && [ "$MODE" != "apply" ] && [ "$MODE" != "verify" ]; then
  echo "Refusing: mode must be identity, dry-run, apply, or verify." >&2
  exit 2
fi
if [ -z "$SELECTED" ]; then
  echo "Refusing: selected HIS migration is required." >&2
  exit 2
fi
if [[ "$SELECTED" == *"/"* || "$SELECTED" == *"\\"* || "$SELECTED" == *".."* ]]; then
  echo "Refusing: migration path traversal and arbitrary paths are refused." >&2
  exit 2
fi
if [[ ! "$SELECTED" =~ ^[0-9]{4}_[a-z0-9_]+\.php$ ]]; then
  echo "Refusing: migration must be a HIS migration filename." >&2
  exit 2
fi
RATEB_HIS_MIGRATOR_USER="${RATEB_HIS_MIGRATOR_USER-}"
RATEB_HIS_MIGRATOR_USER="${RATEB_HIS_MIGRATOR_USER//$'\r'/}"
RATEB_HIS_MIGRATOR_USER="${RATEB_HIS_MIGRATOR_USER#"${RATEB_HIS_MIGRATOR_USER%%[![:space:]]*}"}"
RATEB_HIS_MIGRATOR_USER="${RATEB_HIS_MIGRATOR_USER%"${RATEB_HIS_MIGRATOR_USER##*[![:space:]]}"}"
export RATEB_HIS_MIGRATOR_USER
if [ -z "${RATEB_HIS_MIGRATOR_USER:-}" ] || [ -z "${RATEB_HIS_MIGRATOR_PASS:-}" ]; then
  echo "Refusing: migrator credentials are missing." >&2
  exit 2
fi
if [ "${RATEB_HIS_MIGRATOR_USER}" = "root" ] || [ "${RATEB_HIS_MIGRATOR_USER}" = "admin_rateb_his_app" ]; then
  echo "Refusing: root and the HIS application account cannot run migrations." >&2
  exit 2
fi
if [ "${RATEB_HIS_MIGRATOR_USER}" != "admin_rateb_his_mig" ]; then
  echo "Refusing: migrator account must be admin_rateb_his_mig." >&2
  exit 2
fi
if [ ! -f "${ERP_ROOT}/bin/his-migrate.php" ]; then
  echo "Refusing: existing HIS migration runner is not deployed." >&2
  exit 2
fi
MIG_DIR="${ERP_ROOT}/migrations-his"
MIG_FILE="${MIG_DIR}/${SELECTED}"
if [ ! -d "$MIG_DIR" ] || [ ! -f "$MIG_FILE" ] || [ -L "$MIG_FILE" ]; then
  echo "Refusing: selected migration is not deployed in the HIS migrations directory." >&2
  exit 2
fi
REAL_DIR="$(realpath "$MIG_DIR")"
REAL_FILE="$(realpath "$MIG_FILE")"
case "$REAL_FILE" in
  "$REAL_DIR"/*) ;;
  *)
    echo "Refusing: selected migration resolves outside the HIS migrations directory." >&2
    exit 2
    ;;
esac

export RATEB_ENV=production
export RATEB_HIS_DB_NAME=admin_his
export RATEB_HIS_MIGRATE_REQUIRE_DEDICATED_ACCOUNT=1
unset RATEB_HIS_MIGRATE_ALLOW_PRODUCTION || true

cd "$ERP_ROOT"

php bin/his-migrate.php --target=admin_his --identity

case "$MODE" in
  identity)
    ;;
  dry-run)
    php bin/his-migrate.php --target=admin_his --dry-run --only="$SELECTED"
    ;;
  apply)
    if [ "${HIS_MIGRATE_APPLY_APPROVED:-}" != "1" ]; then
      echo "Refusing: apply requires the approved apply step." >&2
      exit 2
    fi
    export RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1
    php bin/his-migrate.php --target=admin_his --only="$SELECTED"
    unset RATEB_HIS_MIGRATE_ALLOW_PRODUCTION
    php bin/his-migrate.php --target=admin_his --verify --only="$SELECTED"
    ;;
  verify)
    php bin/his-migrate.php --target=admin_his --verify --only="$SELECTED"
    ;;
esac
