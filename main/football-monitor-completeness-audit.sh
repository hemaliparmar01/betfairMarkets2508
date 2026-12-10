#!/bin/bash
set -euo pipefail
MATCH_DATE=${1:-2026-12-10}
[[ "$MATCH_DATE" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] || { echo 'Usage: bash script.sh YYYY-MM-DD (Georgia match date)' >&2; exit 2; }
STAGE=$(mktemp -d /private/tmp/bf-football-audit.XXXXXXXX)
trap 'rm -rf "$STAGE"' EXIT
cat > "$STAGE/probe.php" <<'PHP'
<?php
chdir('/www/wwwroot/bfmarketsanalytics.com');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$date = $argv[1];
$from = Carbon\CarbonImmutable::parse($date, 'Asia/Tbilisi')->startOfDay();
$end = $from->addDay();
if ($from->format('Y-m-d') !== $date) { throw new RuntimeException('Invalid match date'); }
$catalog = getInRedis('Football:matches', fixtureIndex: true);
$cache = $catalog['matches'] ?? getInRedis('Football:matches', readOnly: true) ?? [];
$database = Illuminate\Support\Facades\DB::table('football_matches')->where(function ($query): void {
    foreach (['arsenal', 'dortmund', 'lask', 'lens', 'liverpool', 'psv', 'stuttgart'] as $name) {
        $query->orWhereRaw('LOWER(team1) LIKE ?', ['%'.$name.'%']);
    }
})->orderByDesc('start_timestamp')->limit(100)->get();
$key = GetBetfairKey();
if (! $key) { throw new RuntimeException('Provider key is unavailable. No request made.'); }
$response = ApiCall('https://betfair-odds.com/betfair/v1/livemap', ['x-portal-apikey' => $key], ['query' => ['feed' => 'prematch', 'sports' => 'soccer'], 'connect_timeout' => 5, 'timeout' => 30, 'raw_response' => true], $diagnostics);
$body = json_decode($response['body'] ?? '', true);
$source = is_array($body['liveMap'] ?? null) ? $body['liveMap'] : [];
config(['services.sportsmeld.key' => '']);
$windows = [];
$visible = [];
foreach (['Asia/Tbilisi', 'Asia/Kolkata'] as $zone) {
    $today = Carbon\CarbonImmutable::now($zone)->startOfDay();
    foreach (['today', 'tomorrow'] as $day) {
        $start = $today->addDays($day === 'tomorrow' ? 1 : 0);
        Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $rows = app(App\Services\OddsMonitorSnapshot::class)->snapshot($day, 'match', 'league', $zone, 'football');
        } finally {
            Illuminate\Support\Facades\DB::rollBack();
        }
        $windows[$zone][$day] = ['date' => $start->toDateString(), 'from_utc' => $start->utc()->toIso8601String(), 'until_utc' => $start->addDay()->utc()->toIso8601String(), 'visible_count' => count($rows['matches'])];
        foreach ($rows['matches'] as $match) { $visible[$zone][$day][(string) $match['id']] = true; }
    }
}
$targets = [
    'Arsenal - Real Madrid' => ['arsenal', 'real madrid'],
    'Dortmund - Inter' => ['dortmund', 'inter'],
    'LASK - Fenerbahce' => ['lask', 'fenerbahce'],
    'Lens - Bodo/Glimt' => ['lens', 'bodo'],
    'Liverpool - FC Porto' => ['liverpool', 'porto'],
    'PSV - Atletico Madrid' => ['psv', 'madrid'],
    'Stuttgart - Lille' => ['stuttgart', 'lille'],
];
$matches = static function (array $row, array $names): bool {
    $home = strtolower(Illuminate\Support\Str::ascii((string) ($row['team1'] ?? '')));
    $away = strtolower(Illuminate\Support\Str::ascii((string) ($row['team2'] ?? '')));
    return str_contains($home, $names[0]) && str_contains($away, $names[1]);
};
$describe = static function (array $row, ?string $id = null) use ($visible): array {
    $at = $row['timestamp'] ?? $row['start_timestamp'] ?? null;
    if (! $at && ! empty($row['openTimestamp'])) { $at = strtotime($row['openTimestamp']); }
    $at = is_numeric($at) ? (int) $at : 0;
    if ($at > 100000000000) { $at = intdiv($at, 1000); }
    $id = (string) ($row['betfair_match_id'] ?? $id ?? '');
    $country = $row['tournament_country'] ?? $row['country'] ?? null;
    $country = is_array($country) ? ($country['name'] ?? null) : $country;
    $league = $row['tournament'] ?? null;
    $league = is_array($league) ? ($league['name'] ?? null) : $league;
    $hidden = $at > 0 ? App\Services\MatchBackup::isHidden($row + ['timestamp' => $at], 'football') : null;
    $rank = app(App\Http\Controllers\Users\Football\FootballController::class)->footballLeaguePriority((string) $league, $country);
    return ['id' => $id, 'home' => $row['team1'] ?? null, 'away' => $row['team2'] ?? null,
        'start_utc' => $at > 0 ? gmdate('c', $at) : null,
        'start_georgia' => $at > 0 ? Carbon\CarbonImmutable::createFromTimestamp($at, 'Asia/Tbilisi')->toDateTimeString() : null,
        'start_kolkata' => $at > 0 ? Carbon\CarbonImmutable::createFromTimestamp($at, 'Asia/Kolkata')->toDateTimeString() : null,
        'status' => $row['result_status'] ?? $row['status'] ?? null, 'league' => $league, 'country' => $country,
        'league_allowed' => $rank !== PHP_INT_MAX, 'lifecycle_hidden' => $hidden,
        'has_betfair_id' => ! empty($row['betfair_match_id']) || $id !== '',
        'page_visibility' => array_map(static fn (array $days): array => array_map(static fn (array $ids): bool => isset($ids[$id]), $days), $visible)];
};
$result = [];
foreach ($targets as $label => $names) {
    $rows = ['provider' => [], 'database' => [], 'cache' => []];
    foreach ($source as $id => $event) {
        if (is_array($event) && $matches($event, $names)) { $rows['provider'][] = $describe($event, (string) $id); }
    }
    foreach ($database as $record) {
        $row = array_replace(json_decode($record->payload ?? '{}', true) ?? [], (array) $record);
        if ($matches($row, $names)) { $rows['database'][] = $describe($row); }
    }
    foreach ($cache as $row) {
        if (is_array($row) && $matches($row, $names)) { $rows['cache'][] = $describe($row); }
    }
    $rows['finding'] = match (true) {
        ! ($response['successful'] ?? false) || ! is_array($body['liveMap'] ?? null) => 'provider_snapshot_unavailable',
        $rows['provider'] === [] && $rows['cache'] === [] && $rows['database'] === [] => 'not_in_received_provider_snapshot_or_local_storage',
        $rows['provider'] !== [] && $rows['cache'] === [] && $rows['database'] === [] => 'provider_has_event_but_not_ingested_locally',
        default => 'inspect_status_id_timezone_and_visibility_above',
    };
    $result[$label] = $rows;
}
echo json_encode(['utc' => now()->utc()->toIso8601String(), 'requested_georgia_date' => $date,
    'provider_http_status' => $response['status'] ?? null, 'provider_meta' => $body['meta'] ?? null,
    'provider_total_events' => count($source), 'cached_total_matches' => count($cache), 'feed' => racingFeedHealth('prematch'),
    'processing' => Illuminate\Support\Facades\Cache::store('redis')->get('Betfair:processing:football'),
    'page_windows' => $windows, 'games' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
PHP
php -l "$STAGE/probe.php"
cat > "$STAGE/run.py" <<'PY'
import os,pathlib,re,shutil,subprocess,sys,tempfile
if os.geteuid()!=0:raise RuntimeError('sudo required to run audit as www')
stage=pathlib.Path(sys.argv[1]).resolve();match_date=sys.argv[2]
if stage.parent!=pathlib.Path('/home/hemali') or not re.fullmatch(r'bf-football-audit\.[A-Za-z0-9]+',stage.name):raise RuntimeError('Unexpected staging path')
if not re.fullmatch(r'\d{4}-\d{2}-\d{2}',match_date):raise RuntimeError('Invalid date')
with tempfile.TemporaryDirectory(prefix='bf-football-audit-',dir='/run') as tmp:
 os.chmod(tmp,0o755);target=pathlib.Path(tmp)/'probe.php';shutil.copyfile(stage/'probe.php',target);os.chmod(target,0o644)
 result=subprocess.run(['runuser','-u','www','--','/www/server/php/83/bin/php','-c','/etc/php/8.3/cli-custom/php.ini',str(target),match_date])
 raise SystemExit(result.returncode)
PY
python3 - "$STAGE/run.py" <<'PY'
import ast,pathlib,sys
ast.parse(pathlib.Path(sys.argv[1]).read_text())
PY
if [ "${BF_AUDIT_CHECK_ONLY:-0}" = 1 ]; then echo 'Audit syntax checked. No production/provider connection made.'; exit 0; fi
TARGET=hemali@138.68.179.136
UPLOAD=$(ssh "$TARGET" 'umask 077; mktemp -d /home/hemali/bf-football-audit.XXXXXXXX')
[[ "$UPLOAD" =~ ^/home/hemali/bf-football-audit\.[A-Za-z0-9]+$ ]] || exit 1
rsync -av "$STAGE/" "$TARGET:$UPLOAD/"
ssh -t "$TARGET" "sudo python3 -I '$UPLOAD/run.py' '$UPLOAD' '$MATCH_DATE'" 2>&1 | tee /private/tmp/bf-football-completeness-audit.log
