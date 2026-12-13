#!/usr/bin/env bash
set -euo pipefail
MODE=${1:-}
case "$MODE" in ''|--check) ;; *) echo 'Usage: bash bf-scenarios-back-link-upload.sh [--check]' >&2; exit 2;; esac
STAGE=$(mktemp -d /private/tmp/bf-scenarios-back-link.XXXXXXXX)
trap 'rm -rf "$STAGE"' EXIT
python3 - "$STAGE" <<'EXTRACT'
import base64,io,pathlib,sys,zipfile
root=pathlib.Path(sys.argv[1])
with zipfile.ZipFile(io.BytesIO(base64.b64decode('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'))) as archive:archive.extractall(root)
EXTRACT
python3 -I "$STAGE/deploy.py" --check
if [ "$MODE" = --check ]; then exit 0; fi
TARGET=hemali@138.68.179.136
UPLOAD=$(ssh "$TARGET" 'umask 077; mktemp -d /home/hemali/bf-scenarios-back-link.XXXXXXXX')
[[ "$UPLOAD" =~ ^/home/hemali/bf-scenarios-back-link\.[A-Za-z0-9]+$ ]] || exit 1
rsync -av "$STAGE/" "$TARGET:$UPLOAD/"
ssh -t "$TARGET" "sudo flock -n /run/lock/bf-auto-retention.lock python3 -I '$UPLOAD/deploy.py'" 2>&1 | tee /private/tmp/bf-scenarios-back-link-upload-result.log
