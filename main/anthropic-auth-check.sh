#!/usr/bin/env bash
set -euo pipefail
MODE=${1:-}
case "$MODE" in ''|--check) ;; *) echo 'Usage: bash bf-anthropic-auth-check.sh [--check]' >&2; exit 2;; esac
STAGE=$(mktemp -d /private/tmp/bf-anthropic-auth.XXXXXXXX)
trap 'rm -rf "$STAGE"' EXIT
python3 - "$STAGE" <<'EXTRACT'
import base64,io,pathlib,sys,zipfile
root=pathlib.Path(sys.argv[1])
with zipfile.ZipFile(io.BytesIO(base64.b64decode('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'))) as archive:
 for name in archive.namelist():
  if not (root/name).resolve().is_relative_to(root.resolve()):raise RuntimeError('Unsafe archive path')
 archive.extractall(root)
EXTRACT
python3 -I "$STAGE/deploy.py" "$STAGE" --check
php -l "$STAGE/probe.php"
if [ "$MODE" = --check ]; then exit 0; fi
TARGET=hemali@138.68.179.136
UPLOAD=$(ssh "$TARGET" 'umask 077; mktemp -d /home/hemali/bf-anthropic-auth.XXXXXXXX')
[[ "$UPLOAD" =~ ^/home/hemali/bf-anthropic-auth\.[A-Za-z0-9]+$ ]] || { echo 'Unexpected upload directory' >&2; exit 1; }
rsync -av "$STAGE/" "$TARGET:$UPLOAD/"
ssh -t "$TARGET" "sudo python3 -I '$UPLOAD/deploy.py' '$UPLOAD'" 2>&1 | tee /private/tmp/bf-anthropic-auth-check-result.log
