#!/bin/bash
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT"
MODE=${1:-deploy}
case "$MODE" in deploy|--check) ;; *) echo 'Usage: script [--check]' >&2; exit 2;; esac
STAGE=$(mktemp -d /private/tmp/bf-pinnacle-totals.XXXXXXXX)
trap 'if [ -f "$STAGE/redis.pid" ]; then kill "$(cat "$STAGE/redis.pid")" 2>/dev/null || true; fi; rm -rf "$STAGE"; if [ -n "${TEST_SOCKET_DIR:-}" ]; then rm -rf "$TEST_SOCKET_DIR"; fi' EXIT
REDIS_BIN=$(command -v redis-server || true)
if [ -z "$REDIS_BIN" ] && [ -x /opt/homebrew/bin/redis-server ]; then REDIS_BIN=/opt/homebrew/bin/redis-server; fi
[ -n "$REDIS_BIN" ] || { echo 'Local Redis is required for isolated tests.' >&2; exit 1; }
"$REDIS_BIN" --port 0 --unixsocket "$STAGE/redis.sock" --unixsocketperm 700 --save '' --appendonly no --dir "$STAGE" --pidfile "$STAGE/redis.pid" --logfile "$STAGE/redis.log" --daemonize yes
# Tests reject sockets outside this dedicated test namespace.
TEST_SOCKET_DIR=$(mktemp -d /private/tmp/bfmarkets-sports-tests-horse-upload.XXXXXXXX)
ln -s "$STAGE/redis.sock" "$TEST_SOCKET_DIR/redis.sock"
BFMARKETS_TEST_REDIS_SOCKET="$TEST_SOCKET_DIR/redis.sock" php artisan test --compact tests/Feature/HorseRacingRealtimeTest.php tests/Feature/FootballMatchCacheTest.php tests/Feature/HorseRacingMarketPressureTest.php tests/Unit/BetfairFootballTotalsTest.php
php artisan test --compact tests/Feature/FixturesAuditTest.php --filter=test_pinnacle_compares_each_alternative_total_line
rm -rf "$TEST_SOCKET_DIR"
python3 - "$STAGE" <<'PY'
import pathlib,shutil,subprocess,sys,json,hashlib
root=pathlib.Path(sys.argv[1]); inventory={}
for name in ['app/Console/Commands/ListenBetfairOdds.php','app/Http/Controllers/Users/Football/FootballController.php','app/Services/BetfairFootballTotals.php']:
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
$id = '36373569';
if (($argv[1] ?? '') === 'backup') {
    echo json_encode(['cache' => sportsMatchesByBetfairId('Football:matches', $id), 'database' => App\Models\FootballMatch::with('markets')->where('betfair_match_id', $id)->get()->toArray()], JSON_THROW_ON_ERROR);
    exit;
}
if (! GetBetfairKey()) { throw new RuntimeException('Provider key unavailable; no source request made.'); }
$response = ApiCall('https://betfair-odds.com/betfair/v1/events/'.$id, ['x-portal-apikey' => GetBetfairKey()], ['query' => ['feed' => 'prematch'], 'connect_timeout' => 5, 'timeout' => 15, 'raw_response' => true], $diagnostics);
$data = json_decode($response['body'] ?? '', true);
if (! ($response['successful'] ?? false) || ! is_array($data['event']['markets'] ?? null) || ($data['meta']['stale'] ?? true)) {
    throw new RuntimeException('Scoped provider event unavailable or stale; cache retained.');
}
if (! App\Models\FootballMatch::where('betfair_match_id', $id)->where('result_status', 'Prematch')->exists() || ($data['event']['sport'] ?? '') !== 'soccer') {
    throw new RuntimeException('Expected prematch football fixture not found; no cache update made.');
}
$event = $data['event'];
$event['_received_at'] = microtime(true);
$remaining = app(App\Console\Commands\ListenBetfairOdds::class)->processQueuedChanges('prematch', [$id => $event]);
if ($remaining !== []) { throw new RuntimeException('Football writer busy; scoped update retained in provider feed. Retry without clearing queues.'); }
$matches = sportsMatchesByBetfairId('Football:matches', $id);
$rows = [];
foreach ($matches as $match) {
    foreach ($match['markets'] ?? [] as $runners) { array_push($rows, ...array_values($runners)); }
}
$quotes = static function (array $runners): array {
    $result = [];
    foreach ([15,25,35,45] as $line) {
        $type = 'OVER_UNDER_'.$line;
        $candidates = array_values(array_filter($runners, static fn ($r) => App\Services\BetfairFootballTotals::matches($r, $type) && preg_match('/^over\b/i', trim($r['runner'] ?? '')) && ! in_array($r['market_status'] ?? 'OPEN', ['CLOSED','SUSPENDED'], true)));
        $candidates = App\Services\BetfairFootballTotals::preferDedicated($candidates, $type);
        $price = count($candidates) === 1 ? (float) ($candidates[0]['currentBackOdds'] ?? $candidates[0]['backOdds'] ?? 0) : 0;
        $result[(string) ($line / 10)] = $price > 1 ? $price : null;
    }
    return $result;
};
$sourceQuotes = $quotes($event['markets']);
$cacheQuotes = $quotes($rows);
$alt = array_values(array_filter($event['markets'], static fn ($r) => ($r['marketType'] ?? '') === 'ALT_TOTAL_GOALS'));
echo json_encode(['utc' => gmdate('c'), 'betfair_id' => $id, 'provider_market_types' => array_count_values(array_column($event['markets'], 'marketType')), 'cached_market_types' => array_count_values(array_column($rows, 'marketType')), 'source_over_quotes' => $sourceQuotes, 'cached_over_quotes' => $cacheQuotes, 'alt_samples' => array_map(static fn ($r) => array_intersect_key($r, array_flip(['runner','handicap','backOdds','layOdds'])), array_slice($alt,0,6))], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
if (array_filter(array_intersect_key($sourceQuotes, array_flip(['1.5','3.5','4.5']))) === []) {
    fwrite(STDERR, "No priced alternative lines recognized; review source samples above.\n"); exit(3);
}
foreach ($sourceQuotes as $line => $price) {
    if ($price !== null && ($cacheQuotes[$line] ?? null) === null) { fwrite(STDERR, "Cached line missing after scoped update: ".$line."\n"); exit(3); }
}

PHP
cat > "$STAGE/deploy.py" <<'PY'
import hashlib,json,os,pathlib,pwd,re,shutil,subprocess,sys,tempfile,time
APP=pathlib.Path('/www/wwwroot/bfmarketsanalytics.com');PHP='/www/server/php/83/bin/php';INI='/etc/php/8.3/cli-custom/php.ini'
def run(args): return subprocess.run(args,check=True,text=True,stdout=subprocess.PIPE).stdout
def atomic(path,data,old):
 fd,name=tempfile.mkstemp(prefix='.pinnacle-totals-',dir=path.parent)
 try:
  with os.fdopen(fd,'wb') as f:f.write(data);f.flush();os.fsync(f.fileno())
  owner=pwd.getpwnam('www')
  os.chown(name,old.st_uid if old else owner.pw_uid,old.st_gid if old else owner.pw_gid);os.chmod(name,old.st_mode&0o777 if old else 0o644);os.replace(name,path)
 finally:
  if os.path.exists(name):os.unlink(name)
if os.geteuid()!=0:raise RuntimeError('sudo required')
stage=pathlib.Path(sys.argv[1]).resolve()
if stage.parent!=pathlib.Path('/home/hemali') or not re.fullmatch(r'bf-pinnacle-totals\.[A-Za-z0-9]+',stage.name):raise RuntimeError('Unexpected staging directory')
expected={'app/Console/Commands/ListenBetfairOdds.php','app/Http/Controllers/Users/Football/FootballController.php','app/Services/BetfairFootballTotals.php'}
inventory=json.loads((stage/'inventory.json').read_text())
if set(inventory)!=expected:raise RuntimeError('Unexpected payload inventory')
old={};data={};stats={}
for name,digest in inventory.items():
 target=APP/name;source=stage/'payload'/name
 if target.is_symlink() or not target.parent.is_dir() or (target.exists() and not target.is_file()) or (not target.exists() and name!='app/Services/BetfairFootballTotals.php'):raise RuntimeError('Unexpected application path')
 data[name]=source.read_bytes();old[name]=target.read_bytes() if target.exists() else None;stats[name]=target.stat() if target.exists() else None
 if hashlib.sha256(data[name]).hexdigest()!=digest:raise RuntimeError('Payload checksum mismatch')
 print(run([PHP,'-c',INI,'-l',str(source)]),end='',flush=True)
backup_root=APP/'storage/app/deployment-backups';backup_root.mkdir(parents=True,exist_ok=True)
backup=pathlib.Path(tempfile.mkdtemp(prefix='pinnacle-totals-'+time.strftime('%Y%m%dT%H%M%SZ',time.gmtime())+'.',dir=backup_root));os.chmod(backup,0o700)
for name,content in old.items():
 if content is not None:
  target=backup/name;target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(content)
print('Backup: '+str(backup),flush=True)
units=run(['systemctl','list-units','--type=service','--state=running','--plain','--no-legend']).splitlines()
workers=[line.split()[0] for line in units if re.fullmatch(r'bfmarkets-production-(?:betfair|realtime@[^ ]+|queue-[^ ]+|sports-[^ ]+)\.service',line.split()[0])]
changed=[name for name in expected if data[name]!=old[name]]
if 'app/Console/Commands/ListenBetfairOdds.php' not in changed:
 workers=[unit for unit in workers if unit!='bfmarkets-production-betfair.service']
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
  for name in changed:
   if old[name] is None:(APP/name).unlink(missing_ok=True)
   else:atomic(APP/name,old[name],stats[name])
  subprocess.run(['/etc/init.d/php-fpm-83','reload'])
  raise
 finally:run(['systemctl','start',*workers])
with tempfile.TemporaryDirectory(prefix='bf-pinnacle-totals-',dir='/run') as probe_dir:
 os.chmod(probe_dir,0o755);probe=pathlib.Path(probe_dir)/'probe.php';shutil.copyfile(stage/'probe.php',probe);os.chmod(probe,0o644)
 command=['runuser','-u','www','--',PHP,'-c',INI,str(probe)]
 (backup/'football-event-before-update.json').write_text(run(command+['backup']))
 result=subprocess.run(command+['reconcile'],text=True,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
 print(result.stdout,end='',flush=True)
 if result.returncode:raise SystemExit(result.returncode)
print('Alternative totals update installed and scoped event quotes verified. Refresh Pinnacle Drops. No queue or cache flush performed.',flush=True)
PY
php -l "$STAGE/probe.php"
python3 - "$STAGE/deploy.py" <<'PY'
import ast,pathlib,sys
ast.parse(pathlib.Path(sys.argv[1]).read_text())
PY
if [ "$MODE" = --check ]; then echo 'Local checks passed. No production or provider connection made.'; exit 0; fi
TARGET=hemali@138.68.179.136
UPLOAD=$(ssh "$TARGET" 'umask 077; mktemp -d /home/hemali/bf-pinnacle-totals.XXXXXXXX')
[[ "$UPLOAD" =~ ^/home/hemali/bf-pinnacle-totals\.[A-Za-z0-9]+$ ]] || exit 1
rsync -av --exclude redis.sock --exclude redis.pid --exclude redis.log "$STAGE/" "$TARGET:$UPLOAD/"
ssh -t "$TARGET" "sudo flock -n /run/lock/bf-auto-retention.lock python3 -I '$UPLOAD/deploy.py' '$UPLOAD'" 2>&1 | tee /private/tmp/bf-pinnacle-totals-result.log
