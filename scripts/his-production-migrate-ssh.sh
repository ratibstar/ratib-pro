#!/bin/bash
# GitHub Actions helper. Opens one SSH session with the same deploy secrets and
# connection options used by Deploy PHP App (DirectAdmin rsync / cPanel).
# Never prints secret values.
set -euo pipefail

MODE="${1:-}"
SELECTED="${2:-}"

DEPLOY_SSH_HOST="${DEPLOY_SSH_HOST:-${SSH_HOST:-}}"
DEPLOY_SSH_USER="${DEPLOY_SSH_USER:-${SSH_USER:-}}"
DEPLOY_SSH_PRIVATE_KEY="${DEPLOY_SSH_PRIVATE_KEY:-${SSH_PRIVATE_KEY:-}}"
DEPLOY_SSH_PORT="${DEPLOY_SSH_PORT:-${SSH_PORT:-22}}"
DEPLOY_REMOTE_BASE="${DEPLOY_REMOTE_BASE:-${CPANEL_SFTP_REMOTE_DIR:-/home/admin/domains/rateb.sa/public_html}}"

require_secret() {
  local name="$1"
  if [ -z "${!name:-}" ]; then
    echo "::error::Missing required secret ${name}."
    exit 2
  fi
}

trim_identity() {
  local name="$1"
  local value="${!name-}"
  value="${value//$'\r'/}"
  value="${value#$'\xEF\xBB\xBF'}"
  value="${value#"${value%%[![:space:]]*}"}"
  value="${value%"${value##*[![:space:]]}"}"
  printf -v "$name" '%s' "$value"
}

require_secret DEPLOY_SSH_HOST
require_secret DEPLOY_SSH_USER
require_secret DEPLOY_SSH_PRIVATE_KEY
require_secret RATEB_HIS_MIGRATOR_USER
require_secret RATEB_HIS_MIGRATOR_PASS

trim_identity DEPLOY_SSH_HOST
trim_identity DEPLOY_SSH_USER
trim_identity RATEB_HIS_MIGRATOR_USER
trim_identity DEPLOY_REMOTE_BASE

if [ -z "${RATEB_HIS_MIGRATOR_USER}" ]; then
  echo "::error::Missing required secret RATEB_HIS_MIGRATOR_USER."
  exit 2
fi

if [ "$MODE" != "dry-run" ] && [ "$MODE" != "apply" ]; then
  echo "::error::Mode must be dry-run or apply."
  exit 2
fi
if [ "$SELECTED" != "0006_his_service_catalog_price_list.php" ] && [ "$SELECTED" != "0006" ]; then
  echo "::error::This helper runs HIS migration 0006 only."
  exit 2
fi
if [ "${RATEB_HIS_MIGRATOR_USER}" != "admin_rateb_his_mig" ]; then
  echo "::error::RATEB_HIS_MIGRATOR_USER must be admin_rateb_his_mig."
  exit 2
fi

KEY_FILE="$(mktemp)"
cleanup() {
  rm -f "$KEY_FILE"
}
trap cleanup EXIT
umask 077
KEY_TEXT="${DEPLOY_SSH_PRIVATE_KEY}"
KEY_TEXT="${KEY_TEXT#"${KEY_TEXT%%[![:space:]]*}"}"
KEY_TEXT="${KEY_TEXT%"${KEY_TEXT##*[![:space:]]}"}"
if [[ "$KEY_TEXT" == *'\\n'* && "$KEY_TEXT" != *$'\n'* ]]; then
  KEY_TEXT="${KEY_TEXT//\\n/$'\n'}"
fi
printf '%s\n' "$KEY_TEXT" > "$KEY_FILE"
chmod 600 "$KEY_FILE"

APPLY_FLAG=0
if [ "$MODE" = "apply" ]; then
  APPLY_FLAG=1
fi

# Credentials and the remote helper travel on SSH stdin, not in the remote command line.
# SSH options match scripts/github-rsync-deploy.py.
{
  printf 'set -euo pipefail\n'
  printf 'export RATEB_HIS_MIGRATOR_USER=%q\n' "$RATEB_HIS_MIGRATOR_USER"
  printf 'export RATEB_HIS_MIGRATOR_PASS=%q\n' "$RATEB_HIS_MIGRATOR_PASS"
  printf 'export HIS_MIGRATE_REMOTE_BASE=%q\n' "$DEPLOY_REMOTE_BASE"
  printf 'export HIS_MIGRATE_APPLY_APPROVED=%q\n' "$APPLY_FLAG"
  printf 'set -- %q %q\n' "$MODE" "0006_his_service_catalog_price_list.php"
  sed '1{/^#!/d;}' scripts/his-production-migrate-remote.sh
} | ssh -i "$KEY_FILE" -p "$DEPLOY_SSH_PORT" \
  -o BatchMode=yes \
  -o IdentitiesOnly=yes \
  -o StrictHostKeyChecking=accept-new \
  "${DEPLOY_SSH_USER}@${DEPLOY_SSH_HOST}" \
  'bash -s'
