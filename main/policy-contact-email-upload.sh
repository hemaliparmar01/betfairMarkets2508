#!/usr/bin/env bash
set -euo pipefail
MODE=${1:-}
case "$MODE" in ''|--check) ;; *) echo 'Usage: bash bf-policy-contact-email-upload.sh [--check]' >&2; exit 2;; esac
STAGE=$(mktemp -d /private/tmp/bf-policy-contact-email.XXXXXXXX)
trap 'rm -rf "$STAGE"' EXIT
python3 - "$STAGE" <<'EXTRACT'
import base64,io,pathlib,sys,zipfile
root=pathlib.Path(sys.argv[1])
with zipfile.ZipFile(io.BytesIO(base64.b64decode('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'))) as archive:archive.extractall(root)
EXTRACT
python3 -I "$STAGE/deploy.py" --check
if [ "$MODE" = --check ]; then exit 0; fi
TARGET=hemali@138.68.179.136
UPLOAD=$(ssh "$TARGET" 'umask 077; mktemp -d /home/hemali/bf-policy-contact-email.XXXXXXXX')
[[ "$UPLOAD" =~ ^/home/hemali/bf-policy-contact-email\.[A-Za-z0-9]+$ ]] || exit 1
rsync -av "$STAGE/" "$TARGET:$UPLOAD/"
ssh -t "$TARGET" "sudo flock -n /run/lock/bf-auto-retention.lock python3 -I '$UPLOAD/deploy.py'" 2>&1 | tee /private/tmp/bf-policy-contact-email-upload-result.log
