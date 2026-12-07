#!/bin/bash
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT"
MODE=${1:-deploy}
case "$MODE" in deploy|--check) ;; *) echo 'Usage: script [--check]' >&2; exit 2;; esac
STAGE=$(mktemp -d /private/tmp/bf-horse-status.XXXXXXXX)
trap 'if [ -f "$STAGE/redis.pid" ]; then kill "$(cat "$STAGE/redis.pid")" 2>/dev/null || true; fi; rm -rf "$STAGE"; if [ -n "${TEST_SOCKET_DIR:-}" ]; then rm -rf "$TEST_SOCKET_DIR"; fi' EXIT
REDIS_BIN=$(command -v redis-server || true)
if [ -z "$REDIS_BIN" ] && [ -x /opt/homebrew/bin/redis-server ]; then REDIS_BIN=/opt/homebrew/bin/redis-server; fi
[ -n "$REDIS_BIN" ] || { echo 'Local Redis is required for isolated tests.' >&2; exit 1; }
"$REDIS_BIN" --port 0 --unixsocket "$STAGE/redis.sock" --unixsocketperm 700 --save '' --appendonly no --dir "$STAGE" --pidfile "$STAGE/redis.pid" --logfile "$STAGE/redis.log" --daemonize yes
# Tests reject sockets outside this dedicated test namespace.
TEST_SOCKET_DIR=$(mktemp -d /private/tmp/bfmarkets-sports-tests-horse-upload.XXXXXXXX)
ln -s "$STAGE/redis.sock" "$TEST_SOCKET_DIR/redis.sock"
BFMARKETS_TEST_REDIS_SOCKET="$TEST_SOCKET_DIR/redis.sock" php artisan test --compact tests/Feature/HorseRacingRealtimeTest.php tests/Feature/FootballMatchCacheTest.php tests/Feature/HorseRacingMarketPressureTest.php
rm -rf "$TEST_SOCKET_DIR"
python3 - "$STAGE" <<'PY'
import pathlib,shutil,subprocess,sys,json,hashlib
root=pathlib.Path(sys.argv[1]); inventory={}
for name in ['app/Console/Commands/ListenBetfairOdds.php','app/Http/Controllers/Users/HorseRacing/HorseRacingSyncController.php','app/Services/MatchBackup.php','app/Services/MatchRecordCache.php','app/Helpers/helpers.php']:
 target=root/'payload'/name;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(name,target)
 subprocess.run(['php','-l',str(target)],check=True);inventory[name]=hashlib.sha256(target.read_bytes()).hexdigest()
(root/'inventory.json').write_text(json.dumps(inventory))
PY
cat > "$STAGE/probe.php" <<'PHP'
<?php
chdir('/www/wwwroot/bfmarketsanalytics.com');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (($argv[1] ?? '') === 'backup') {
    echo json_encode(['cache' => getInRedis('HorseRacing:matches', readOnly: true), 'database' => App\Models\HorseRacingMatch::with('markets')->get()->toArray()], JSON_THROW_ON_ERROR);
    exit;
}
if (! GetBetfairKey()) { throw new RuntimeException('Provider key unavailable; no statuses reset.'); }
$response = ApiCall('https://betfair-odds.com/betfair/v1/livemap', ['x-portal-apikey' => GetBetfairKey()], ['query' => ['feed' => 'horse_prematch'], 'connect_timeout' => 5, 'timeout' => 30, 'raw_response' => true, 'follow_redirects' => true], $diagnostics);
$data = json_decode($response['body'] ?? '', true);
if (! ($response['successful'] ?? false) || ! is_array($data['liveMap'] ?? null) || ($data['meta']['stale'] ?? true)) {
    throw new RuntimeException('Provider snapshot unavailable or stale; statuses retained.');
}
$beforeIndex = getInRedis('HorseRacing:matches', fixtureIndex: true);
$beforeRows = $beforeIndex['matches'] ?? getInRedis('HorseRacing:matches', readOnly: true) ?? [];
$previouslyFinished = array_fill_keys(array_column(array_filter($beforeRows, static fn ($r) => ($r['result_status'] ?? '') === 'Finished'), 'unique_key'), true);
$sourceCount = count($data['liveMap']);
$sourceSamples = [];
foreach ($data['liveMap'] as $id => $event) {
    if (empty($event['openTimestamp']) || strtotime($event['openTimestamp']) <= time()) { continue; }
    $win = array_values(array_filter($event['markets'] ?? [], static fn ($r) => ($r['marketType'] ?? '') === 'WIN'));
    $sourceSamples[] = ['id' => $id, 'start' => $event['openTimestamp'], 'keys' => array_keys($event),
        'win_market_status' => $event['win_market_status'] ?? null, 'status' => $event['status'] ?? null,
        'market_status' => $event['market_status'] ?? null, 'win_runner_keys' => array_keys($win[0] ?? []),
        'win_runner_status' => $win[0]['market_status'] ?? $win[0]['status'] ?? null];
    if (count($sourceSamples) >= 6) { break; }
}
echo json_encode(['source_status_samples' => $sourceSamples], JSON_THROW_ON_ERROR).PHP_EOL;
$changed = app(App\Http\Controllers\Users\HorseRacing\HorseRacingSyncController::class)->mergeFreshSnapshot($data);
if ($changed === null) { throw new RuntimeException('Race writer busy; retry reconciliation without resetting data.'); }
$index = getInRedis('HorseRacing:matches', fixtureIndex: true);
$rows = $index['matches'] ?? getInRedis('HorseRacing:matches', readOnly: true) ?? [];
$groups = [];
foreach ($rows as $race) {
    $key = gmdate('Y-m-d', (int) $race['timestamp']).' | '.$race['result_status'];
    $groups[$key] = ($groups[$key] ?? 0) + 1;
}
ksort($groups);
$reopened = count(array_filter($rows, static fn ($r) => isset($previouslyFinished[$r['unique_key']]) && ($r['result_status'] ?? '') === 'Prematch'));
$todayUpcoming = count(array_filter($rows, static fn ($r) => ($r['result_status'] ?? '') === 'Prematch' && (int) $r['timestamp'] > time() && gmdate('Y-m-d', (int) $r['timestamp']) === gmdate('Y-m-d')));
echo json_encode(['reopened_races' => $reopened, 'upcoming_today_utc' => $todayUpcoming, 'utc' => gmdate('c'), 'fresh_provider_races' => $sourceCount, 'statuses_changed' => $changed, 'race_statuses' => $groups], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
if ($todayUpcoming === 0) { fwrite(STDERR, "No upcoming races recovered for today UTC. Source samples above explain the available status fields; do not reset all Finished races.\n"); exit(3); }
PHP
cat > "$STAGE/deploy.py" <<'PY'
import hashlib,json,os,pathlib,pwd,re,shutil,subprocess,sys,tempfile,time
APP=pathlib.Path('/www/wwwroot/bfmarketsanalytics.com');PHP='/www/server/php/83/bin/php';INI='/etc/php/8.3/cli-custom/php.ini'
def run(args): return subprocess.run(args,check=True,text=True,stdout=subprocess.PIPE).stdout
def atomic(path,data,old):
 fd,name=tempfile.mkstemp(prefix='.horse-status-',dir=path.parent)
 try:
  with os.fdopen(fd,'wb') as f:f.write(data);f.flush();os.fsync(f.fileno())
  os.chown(name,old.st_uid,old.st_gid);os.chmod(name,old.st_mode&0o777);os.replace(name,path)
 finally:
  if os.path.exists(name):os.unlink(name)
if os.geteuid()!=0:raise RuntimeError('sudo required')
stage=pathlib.Path(sys.argv[1]).resolve()
if stage.parent!=pathlib.Path('/home/hemali') or not re.fullmatch(r'bf-horse-status\.[A-Za-z0-9]+',stage.name):raise RuntimeError('Unexpected staging directory')
expected={'app/Console/Commands/ListenBetfairOdds.php','app/Http/Controllers/Users/HorseRacing/HorseRacingSyncController.php','app/Services/MatchBackup.php','app/Services/MatchRecordCache.php','app/Helpers/helpers.php'}
inventory=json.loads((stage/'inventory.json').read_text())
if set(inventory)!=expected:raise RuntimeError('Unexpected payload inventory')
old={};data={};stats={}
for name,digest in inventory.items():
 target=APP/name;source=stage/'payload'/name
 if target.is_symlink() or not target.is_file():raise RuntimeError('Unexpected application path')
 data[name]=source.read_bytes();old[name]=target.read_bytes();stats[name]=target.stat()
 if hashlib.sha256(data[name]).hexdigest()!=digest:raise RuntimeError('Payload checksum mismatch')
 print(run([PHP,'-c',INI,'-l',str(source)]),end='',flush=True)
backup_root=APP/'storage/app/deployment-backups';backup_root.mkdir(parents=True,exist_ok=True)
backup=pathlib.Path(tempfile.mkdtemp(prefix='horse-status-'+time.strftime('%Y%m%dT%H%M%SZ',time.gmtime())+'.',dir=backup_root));os.chmod(backup,0o700)
for name,content in old.items():
 target=backup/name;target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(content)
print('Backup: '+str(backup),flush=True)
units=run(['systemctl','list-units','--type=service','--state=running','--plain','--no-legend']).splitlines()
workers=[line.split()[0] for line in units if re.fullmatch(r'bfmarkets-production-(?:betfair|realtime@[^ ]+|queue-[^ ]+|sports-[^ ]+)\.service',line.split()[0])]
changed=[name for name in expected if data[name]!=old[name]]
if changed and not workers:raise RuntimeError('No active application workers found; deployment stopped')
if changed:
 run(['systemctl','stop',*workers])
 try:
  for unit in workers:
   status=subprocess.run(['systemctl','is-active',unit],text=True,stdout=subprocess.PIPE).stdout.strip()
   if status not in ('inactive','failed'):raise RuntimeError('Worker has not stopped: '+unit)
  for name in changed:atomic(APP/name,data[name],stats[name])
  run(['/etc/init.d/php-fpm-83','reload'])
 except BaseException:
  for name in changed:atomic(APP/name,old[name],stats[name])
  subprocess.run(['/etc/init.d/php-fpm-83','reload'])
  raise
 finally:run(['systemctl','start',*workers])
with tempfile.TemporaryDirectory(prefix='bf-horse-status-',dir='/run') as probe_dir:
 os.chmod(probe_dir,0o755);probe=pathlib.Path(probe_dir)/'probe.php';shutil.copyfile(stage/'probe.php',probe);os.chmod(probe,0o644)
 command=['runuser','-u','www','--',PHP,'-c',INI,str(probe)]
 (backup/'race-state-before-reconciliation.json').write_text(run(command+['backup']))
 result=subprocess.run(command+['reconcile'],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
 print(result.stdout,end='',flush=True)
 if result.returncode:raise SystemExit(result.returncode)
print('Code installed and fresh snapshot reconciled. Refresh Horse Racing once. No queue or cache flush performed.',flush=True)
PY
php -l "$STAGE/probe.php"
python3 - "$STAGE/deploy.py" <<'PY'
import ast,pathlib,sys
ast.parse(pathlib.Path(sys.argv[1]).read_text())
PY
if [ "$MODE" = --check ]; then echo 'Local checks passed. No production or provider connection made.'; exit 0; fi
TARGET=hemali@138.68.179.136
UPLOAD=$(ssh "$TARGET" 'umask 077; mktemp -d /home/hemali/bf-horse-status.XXXXXXXX')
[[ "$UPLOAD" =~ ^/home/hemali/bf-horse-status\.[A-Za-z0-9]+$ ]] || exit 1
rsync -av --exclude redis.sock --exclude redis.pid --exclude redis.log "$STAGE/" "$TARGET:$UPLOAD/"
ssh -t "$TARGET" "sudo flock -n /run/lock/bf-auto-retention.lock python3 -I '$UPLOAD/deploy.py' '$UPLOAD'" 2>&1 | tee /private/tmp/bf-horse-status-result.log
