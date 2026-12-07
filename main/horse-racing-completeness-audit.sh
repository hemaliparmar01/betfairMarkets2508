#!/bin/bash
set -euo pipefail
ZONE=${1:-Asia/Tbilisi}
[[ "$ZONE" =~ ^[A-Za-z_+-]+(/[A-Za-z_+-]+)*$ ]] || { echo 'Use an IANA timezone, e.g. Asia/Tbilisi or Asia/Kolkata.' >&2; exit 2; }
STAGE=$(mktemp -d /private/tmp/bf-horse-audit.XXXXXXXX)
trap 'rm -rf "$STAGE"' EXIT
cat > "$STAGE/probe.php" <<'PHP'
<?php
chdir('/www/wwwroot/bfmarketsanalytics.com');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$zone = $argv[1] ?? 'Asia/Tbilisi';
new DateTimeZone($zone);
if (! GetBetfairKey()) { throw new RuntimeException('Provider key unavailable; audit stopped.'); }
$response = ApiCall('https://betfair-odds.com/betfair/v1/livemap', ['x-portal-apikey' => GetBetfairKey()], ['query' => ['feed' => 'horse_prematch'], 'connect_timeout' => 5, 'timeout' => 30, 'raw_response' => true], $diagnostics);
$data = json_decode($response['body'] ?? '', true);
if (! ($response['successful'] ?? false) || ! is_array($data['liveMap'] ?? null) || ($data['meta']['stale'] ?? true)) {
    echo json_encode(['audit' => 'source_not_fresh', 'http_status' => $response['status'] ?? null, 'meta' => $data['meta'] ?? null], JSON_PRETTY_PRINT).PHP_EOL;
    exit(3);
}
$source = $data['liveMap'];
$index = getInRedis('HorseRacing:matches', fixtureIndex: true);
$cached = $index['matches'] ?? getInRedis('HorseRacing:matches', readOnly: true) ?? [];
$byId = [];
foreach ($cached as $race) { $byId[(string) ($race['betfair_match_id'] ?? '')] = $race; }
config(['session.driver' => 'array']);
$session = app('session')->driver('array');
$session->put('local_timezone', $zone);
$load = static function (int $perPage, int $page = 1) use ($app, $session): array {
    $request = Illuminate\Http\Request::create('/horse-racing', 'GET', ['type' => 'all', 'page' => $page, 'per_page' => $perPage]);
    $request->setLaravelSession($session);
    $app->instance('request', $request);
    $controller = new App\Http\Controllers\Users\HorseRacing\HorseRacingController;
    $races = $controller->getHorseRacingMatches(false);
    return ['ids' => array_map('strval', array_column($races, 'id')),
        'has_more' => (new ReflectionProperty($controller, 'horseracingHasMore'))->getValue($controller),
        'next_page' => (new ReflectionProperty($controller, 'horseracingNextPage'))->getValue($controller)];
};
$all = $load(1000);
$first = $load(20);
$displayed = array_fill_keys($all['ids'], true);
$today = Carbon\Carbon::now($zone)->toDateString();
$now = time();
$future = 0;
$futureVisible = 0;
$byDate = [];
$missing = [];
foreach ($source as $id => $event) {
    $start = ! empty($event['openTimestamp']) ? strtotime($event['openTimestamp']) : false;
    if ($start === false || $start <= $now) { continue; }
    $future++;
    $date = Carbon\Carbon::createFromTimestamp($start, $zone)->toDateString();
    $byDate[$date] = ($byDate[$date] ?? 0) + 1;
    if (isset($displayed[(string) $id])) { $futureVisible++; continue; }
    $race = $byId[(string) $id] ?? null;
    $reason = match (true) {
        $race === null => 'absent_from_cache',
        ($race['result_status'] ?? '') === 'Finished' => 'cached_as_finished',
        ($race['data_sync_complete'] ?? false) !== true => 'incomplete_race_data',
        App\Services\MatchBackup::isHidden($race, 'horseracing') => 'lifecycle_hidden',
        Carbon\Carbon::createFromTimestamp((int) ($race['timestamp'] ?? 0), $zone)->toDateString() !== $today => 'outside_today_filter',
        default => 'eligible_but_missing_from_page',
    };
    $missing[$reason][] = ['id' => (string) $id, 'course' => $event['team1'] ?? null, 'race' => $event['team2'] ?? null, 'start_utc' => gmdate('c', $start), 'cached_status' => $race['result_status'] ?? null];
}
ksort($byDate);
$breakdown = [];
foreach ($missing as $reason => $races) {
    $breakdown[$reason] = ['count' => count($races), 'ids' => array_column($races, 'id'), 'examples' => array_slice($races, 0, 5)];
}
echo json_encode(['utc' => gmdate('c'), 'timezone' => $zone, 'source_meta' => $data['meta'],
    'api_total_races' => count($source), 'api_future_races' => $future, 'api_future_by_local_date' => $byDate,
    'cached_total_races' => count($cached), 'backend_all_list_count' => count($all['ids']), 'backend_full_list_truncated' => $all['has_more'],
    'first_page' => ['races' => count($first['ids']), 'has_more' => $first['has_more'], 'next_page' => $first['next_page']],
    'future_api_races_in_full_list' => $futureVisible, 'future_api_races_missing_from_full_list' => $future - $futureVisible,
    'missing_by_reason' => $breakdown,
    'note' => 'Audits All-filter backend eligibility and initial pagination; browser scroll loading needs separate verification. Past provider races are counted in API total but excluded from future-race coverage.'
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
PHP
php -l "$STAGE/probe.php"
cat > "$STAGE/run.py" <<'PY'
import os,pathlib,re,shutil,subprocess,sys,tempfile
if os.geteuid()!=0:raise RuntimeError('sudo required to run audit as www')
stage=pathlib.Path(sys.argv[1]).resolve();zone=sys.argv[2]
if stage.parent!=pathlib.Path('/home/hemali') or not re.fullmatch(r'bf-horse-audit\.[A-Za-z0-9]+',stage.name):raise RuntimeError('Unexpected staging path')
with tempfile.TemporaryDirectory(prefix='bf-horse-audit-',dir='/run') as tmp:
 os.chmod(tmp,0o755);target=pathlib.Path(tmp)/'probe.php';shutil.copyfile(stage/'probe.php',target);os.chmod(target,0o644)
 result=subprocess.run(['runuser','-u','www','--','/www/server/php/83/bin/php','-c','/etc/php/8.3/cli-custom/php.ini',str(target),zone])
 raise SystemExit(result.returncode)
PY
python3 - "$STAGE/run.py" <<'PY'
import ast,pathlib,sys
ast.parse(pathlib.Path(sys.argv[1]).read_text())
PY
if [ "${BF_AUDIT_CHECK_ONLY:-0}" = 1 ]; then echo 'Audit syntax checked; no production connection made.'; exit 0; fi
TARGET=hemali@138.68.179.136
UPLOAD=$(ssh "$TARGET" 'umask 077; mktemp -d /home/hemali/bf-horse-audit.XXXXXXXX')
[[ "$UPLOAD" =~ ^/home/hemali/bf-horse-audit\.[A-Za-z0-9]+$ ]] || exit 1
rsync -av "$STAGE/" "$TARGET:$UPLOAD/"
ssh -t "$TARGET" "sudo python3 -I '$UPLOAD/run.py' '$UPLOAD' '$ZONE'" 2>&1 | tee /private/tmp/bf-horse-completeness-audit.log
