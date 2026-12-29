#!/bin/bash
# Read-only SSH inspect of the HIS migrator grants. Uses the same deploy SSH secrets
# as Deploy PHP App. Never prints secret values. Does not migrate.
set -euo pipefail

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

{
  printf 'set -euo pipefail\n'
  printf 'export RATEB_HIS_MIGRATOR_USER=%q\n' "$RATEB_HIS_MIGRATOR_USER"
  printf 'export RATEB_HIS_MIGRATOR_PASS=%q\n' "$RATEB_HIS_MIGRATOR_PASS"
  printf 'export HIS_MIGRATE_REMOTE_BASE=%q\n' "$DEPLOY_REMOTE_BASE"
  sed '1{/^#!/d;}' scripts/his-migrator-grant-inspect-remote.sh
} | ssh -i "$KEY_FILE" -p "$DEPLOY_SSH_PORT" \
  -o BatchMode=yes \
  -o IdentitiesOnly=yes \
  -o StrictHostKeyChecking=accept-new \
  "${DEPLOY_SSH_USER}@${DEPLOY_SSH_HOST}" \
  'bash -s'
