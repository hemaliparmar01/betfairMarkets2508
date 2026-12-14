<?php

namespace Tests\Feature;

use App\Console\Commands\ListenPinnodds;
use App\Models\FootballMarket;
use App\Models\FootballMatch;
use App\Services\OddsMonitorDrops;
use App\Services\OddsMonitorMarkets;
use App\Services\OddsMonitorSnapshot;
use Carbon\CarbonImmutable;
use Database\Factories\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class OddsMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = getenv('BFMARKETS_TEST_REDIS_SOCKET');
        if (! $socket) {
            $this->markTestSkipped('Requires a disposable Redis Unix socket.');
        }
        $this->assertStringStartsWith('/private/tmp/bfmarkets-sports-tests-', $socket);
        $prefix = 'odds-monitor-test-'.bin2hex(random_bytes(8)).':';
        foreach (['default', 'cache'] as $connection) {
            config(['database.redis.'.$connection => ['url' => null, 'host' => $socket, 'port' => 0, 'database' => 0, 'password' => null, 'persistent' => false]]);
        }
        config(['database.redis.options.prefix' => $prefix, 'cache.prefix' => $prefix, 'services.football_match_cache' => false,
            'services.football_fixture_index' => false, 'services.sportsmeld.key' => '']);
        Redis::purge();
        Redis::purge('cache');
        Cache::purge('redis');
        Bus::fake();
        Http::preventStrayRequests();
        $this->withoutVite();
    }

    private function drop(array $changes = []): array
    {
        return array_replace(['id' => 'pin-1', 'sport' => 'soccer', 'sect' => 'Moneyline', 'outcome' => 'Home',
            'home' => 'Arsenal', 'away' => 'Chelsea', 'period' => 0, 'feed' => 'prematch', 'is_live' => false,
            'from_price' => 3.6, 'to_price' => 3.3, 'starts' => now()->addHour()->timestamp,
            'alerted' => now()->timestamp - 10, 'monitor_received_at' => now()->timestamp - 10, 'alert_key' => 'first'], $changes);
    }

    private function fixture(string $id, int $start, string $league = 'Premier League'): void
    {
        FootballMatch::create(['unique_key' => 'fixture-'.$id, 'betfair_match_id' => $id, 'team1' => 'Arsenal', 'team2' => 'Chelsea',
            'tournament' => $league, 'start_timestamp' => $start, 'result_status' => 'Prematch', 'payload' => ['tournament_country' => 'England']]);
    }

    public function test_major_competitions_and_busy_fixtures_rank_first_without_losing_unpriced_matches(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'UTC'));
        foreach ([['lower', 'Croatian HNL', 'Croatia', 11], ['serie-low', 'Italian Serie A', '', 12],
            ['serie-big', 'Serie A', 'ITA', 14], ['premier', 'English Premier League', '', 13],
            ['unknown', 'Unlisted Local League', 'Elsewhere', 15], ['second', 'Serie B', 'Italy', 16]] as [$id, $league, $country, $hour]) {
            $this->fixture($id, now()->setTime($hour, 0)->timestamp, $league);
            FootballMatch::where('betfair_match_id', $id)->update(['payload' => json_encode(['tournament_country' => $country])]);
        }
        foreach (['serie-low' => 100, 'serie-big' => 10000] as $id => $total) {
            foreach (['Arsenal', 'The Draw', 'Chelsea'] as $index => $runnerName) {
                $runner = ['marketId' => $id, 'marketType' => 'MATCH_ODDS', 'runnerId' => (string) $index,
                    'runner' => $runnerName, 'matched' => $index === 0 ? $total : 0, 'backOdds' => 2.0];
                FootballMarket::create(['selection_key' => $id.'-'.$index, 'football_match_unique_key' => 'fixture-'.$id,
                    'market_id' => $id, 'market_type' => 'MATCH_ODDS', 'payload' => $runner]);
            }
        }
        Redis::set('Football:matches', json_encode(['fixture-serie-big' => ['betfair_match_id' => 'serie-big',
            'team1' => 'Arsenal', 'team2' => 'Chelsea', 'timestamp' => now()->setTime(14, 0)->timestamp,
            'result_status' => 'Prematch', 'tournament' => 'Serie A', 'country' => 'Italy',
            'markets' => ['totals' => [['marketId' => 'totals', 'marketType' => 'OVER_UNDER_25', 'runner' => 'Over 2.5']]]]]));
        $monitor = app(OddsMonitorSnapshot::class);
        $matches = $monitor->snapshot('today', 'match', 'league', 'UTC')['matches'];
        $this->assertSame(['premier', 'serie-big', 'serie-low', 'lower', 'second', 'unknown'], array_column($matches, 'id'));
        $this->assertSame('Italy|Serie A', $matches[1]['league_key']);
        $this->assertSame(10000.0, $matches[1]['matched_total']);
        $this->assertSame('Italy|Serie A', $matches[2]['league_key']);
        $this->assertSame(['lower', 'serie-low', 'premier', 'serie-big', 'unknown', 'second'],
            array_column($monitor->snapshot('today', 'match', 'time', 'UTC')['matches'], 'id'));
        $this->assertNull($matches[0]['cells']['home']['betfair']);
    }

    public function test_stale_cache_metadata_cannot_hide_a_current_database_fixture(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'UTC'));
        $this->fixture('current', now()->addHour()->timestamp, 'Italian Serie A');
        FootballMatch::where('betfair_match_id', 'current')->update(['payload' => json_encode(['country' => 'Italy'])]);
        Redis::set('Football:matches', json_encode(['fixture-current' => ['betfair_match_id' => 'current',
            'team1' => 'Arsenal', 'team2' => 'Chelsea', 'timestamp' => now()->subHour()->timestamp,
            'result_status' => 'Finished', 'tournament' => '', 'internal_backup' => ['reason' => 'cutoff'], 'markets' => []]]));
        $matches = app(OddsMonitorSnapshot::class)->snapshot('today', 'match', 'league', 'UTC')['matches'];
        $this->assertCount(1, $matches);
        $this->assertSame('current', $matches[0]['id']);
        $this->assertSame('Italy|Serie A', $matches[0]['league_key']);
    }

    public function test_bundesliga_matches_with_missing_country_share_the_same_league_group(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 11:36:14', 'UTC'));
        foreach (['36403081' => ['Arminia Bielefeld', 'Kaiserslautern', 'Germany'], '36408141' => ['FC Magdeburg', 'Nurnberg', '']] as $id => [$home, $away, $country]) {
            $this->fixture((string) $id, 1797010200, 'German Bundesliga 2');
            FootballMatch::where('betfair_match_id', $id)->update(['team1' => $home, 'team2' => $away, 'payload' => json_encode(['tournament_country' => $country])]);
        }

        $matches = app(OddsMonitorSnapshot::class)->snapshot('today', 'match', 'league', 'Asia/Tbilisi')['matches'];

        $this->assertCount(2, $matches);
        $this->assertSame(['Germany|2. Bundesliga', 'Germany|2. Bundesliga'], array_column($matches, 'league_key'));
        $this->assertSame(['21:30', '21:30'], array_column($matches, 'time'));
        $this->assertSame(['36403081', '36408141'], array_column($matches, 'id'));
    }

    public function test_ambiguous_domestic_league_names_do_not_invent_a_country(): void
    {
        config(['services.pinnodds.football_priority' => [['England', 'Premier League', []], ['Another Country', 'Premier League', []]]]);
        $this->fixture('ambiguous', now()->addHour()->timestamp);
        FootballMatch::where('betfair_match_id', 'ambiguous')->update(['payload' => json_encode(['tournament_country' => ''])]);

        $matches = app(OddsMonitorSnapshot::class)->snapshot('today', 'match', 'league', 'UTC')['matches'];

        $this->assertSame('', $matches[0]['country']);
        $this->assertSame('|Premier League', $matches[0]['league_key']);
    }

    public function test_repeated_drops_keep_first_price_across_instances_duplicates_and_out_of_order_delivery(): void
    {
        $first = $this->drop();
        $second = $this->drop(['from_price' => 3.3, 'to_price' => 3.1, 'alerted' => now()->timestamp - 5,
            'monitor_received_at' => now()->timestamp - 5, 'alert_key' => 'second']);
        $pure = (new OddsMonitorDrops)->merge([], [$second]);
        $pure = (new OddsMonitorDrops)->merge($pure, [$first]);
        $this->assertEquals(3.3, reset($pure)['initial_odds']);
        app(OddsMonitorDrops::class)->capture([$second]);
        (new OddsMonitorDrops)->capture([$first]);
        (new OddsMonitorDrops)->capture([$second, $first]);
        $states = (new OddsMonitorDrops)->positions(now()->startOfDay()->timestamp, now()->addDay()->endOfDay()->timestamp);
        $this->assertCount(1, $states);
        $state = reset($states);
        $this->assertEquals(3.3, $state['initial_odds']);
        $this->assertEquals(3.1, $state['latest_odds']);
        $this->assertSame('second', $state['drop_id']);
        $this->assertEquals(3.6, (new OddsMonitorDrops)->startingOdds($state));
        $ttl = Redis::ttl('OddsMonitor:event:pin-1');
        $this->assertGreaterThan(3500, $ttl);
        $this->assertLessThanOrEqual(3780, $ttl);
    }

    public function test_a_rebound_starts_a_new_drop_run_for_each_total_line_without_losing_continuous_history(): void
    {
        foreach ([2.5, 3.5] as $line) {
            $base = ['sect' => 'Totals', 'point' => $line, 'outcome' => 'Over'];
            $drops = [
                $this->drop($base + ['from_price' => 2.26, 'to_price' => 2.20, 'alert_key' => 'old-'.$line]),
                $this->drop($base + ['from_price' => 2.50, 'to_price' => 2.44, 'alerted' => now()->timestamp - 5, 'alert_key' => 'rebound-'.$line]),
                $this->drop($base + ['from_price' => 2.44, 'to_price' => 2.43, 'alerted' => now()->timestamp - 1, 'alert_key' => 'latest-'.$line]),
            ];
            $history = new OddsMonitorDrops;
            $merged = $history->merge([], $drops);
            $pure = reset($merged);
            foreach ($drops as $drop) {
                $history->capture([$drop]);
            }
            $history->capture([$drops[0], $drops[1]]);
            $states = $history->positions(now()->startOfDay()->timestamp, now()->addDay()->endOfDay()->timestamp);
            $state = $states[OddsMonitorDrops::identity($drops[0])['position_key']];
            $this->assertEquals(2.26, $state['initial_odds']);
            $this->assertEquals(2.43, $state['latest_odds']);
            $this->assertEquals(2.50, $history->startingOdds($state));
            $this->assertEquals($history->startingOdds($pure), $history->startingOdds($state));
        }
    }

    public function test_existing_cached_history_uses_the_actual_latest_drop_when_the_old_baseline_is_lower(): void
    {
        $history = new OddsMonitorDrops;
        $legacy = ['initial_odds' => 2.26, 'latest_odds' => 2.44, 'payload' => json_encode(['from_price' => 2.50, 'to_price' => 2.44])];
        $this->assertSame(2.50, $history->startingOdds($legacy));
        $this->assertNull($history->startingOdds(array_replace($legacy, ['payload' => json_encode(['from_price' => 2.26, 'to_price' => 2.44])])));
        $next = $history->merge(['position' => $legacy], []);
        $this->assertSame($legacy, $next['position']);
    }

    public function test_total_tooltips_repair_existing_cached_baselines_without_waiting_for_a_new_drop(): void
    {
        $this->fixture('mapped', now()->addHour()->timestamp);
        DB::table('pinnacle_betfair_events')->insert(['sport' => 'soccer', 'pinnacle_event_id' => 'pin-1', 'betfair_event_id' => 'mapped']);
        $history = new OddsMonitorDrops;
        foreach ([2.5, 3.5] as $line) {
            $drop = $this->drop(['sect' => 'Totals', 'point' => $line, 'outcome' => 'Over', 'from_price' => 2.50, 'to_price' => 2.44]);
            $history->capture([$drop]);
            $key = OddsMonitorDrops::identity($drop)['position_key'];
            $state = json_decode(Redis::hget('OddsMonitor:event:pin-1', $key), true);
            unset($state['drop_start_odds'], $state['drop_start_at'], $state['drop_start_observed_at'], $state['last_drop_from']);
            $state['initial_odds'] = 2.26;
            Redis::hset('OddsMonitor:event:pin-1', $key, json_encode($state));
        }
        foreach (['2.5', '3.5'] as $market) {
            $quote = app(OddsMonitorSnapshot::class)->snapshot('today', $market, 'league', 'UTC')['matches'][0]['cells']['over']['pinnacle'];
            $this->assertNotNull($quote);
            $this->assertSame(2.26, $quote['from']);
            $this->assertSame(2.44, $quote['current']);
            $this->assertLessThan($quote['current'], $quote['from']);
        }
        Http::assertNothingSent();
    }

    public function test_canonical_kickoff_controls_expiry_and_expired_event_data_is_deleted(): void
    {
        $this->fixture('bf-1', now()->timestamp - 170);
        DB::table('pinnacle_betfair_events')->insert(['sport' => 'soccer', 'pinnacle_event_id' => 'pin-1', 'betfair_event_id' => 'bf-1']);
        $history = new OddsMonitorDrops;
        $history->capture([$this->drop()]);
        $this->assertGreaterThan(0, Redis::ttl('OddsMonitor:event:pin-1'));
        $this->assertLessThanOrEqual(10, Redis::ttl('OddsMonitor:event:pin-1'));
        $this->travel(10)->seconds();
        $history->capture([$this->drop()]);
        $this->assertSame(0, Redis::exists('OddsMonitor:event:pin-1'));
        $this->assertSame([], $history->positions(now()->startOfDay()->timestamp, now()->endOfDay()->timestamp));
    }

    public function test_snapshot_removes_at_exact_three_minutes_and_never_deletes_shared_fixtures(): void
    {
        $this->freezeTime();
        $this->fixture('just-started', now()->timestamp - 179);
        $this->fixture('expired', now()->timestamp - 180);
        $this->fixture('future', now()->addHour()->timestamp);
        $monitor = app(OddsMonitorSnapshot::class);
        $data = $monitor->snapshot('today', 'match', 'time', 'UTC');
        $this->assertSame(['just-started', 'future'], array_column($data['matches'], 'id'));
        $this->travel(1)->seconds();
        $data = $monitor->snapshot('today', 'match', 'time', 'UTC');
        $this->assertSame(['future'], array_column($data['matches'], 'id'));
        $this->assertDatabaseCount('football_matches', 3);
    }

    public function test_calendar_day_filters_and_league_priority_do_not_require_pinnacle_drops(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $this->fixture('early', now()->addHour()->timestamp, 'Unknown competition');
        $this->fixture('top', now()->addHours(2)->timestamp);
        $this->fixture('tomorrow', now()->addDay()->setTime(12, 0)->timestamp);
        $monitor = app(OddsMonitorSnapshot::class);
        $league = $monitor->snapshot('today', 'match', 'league', 'UTC');
        $this->assertSame(['top', 'early'], array_column($league['matches'], 'id'));
        $this->assertSame(['early', 'top'], array_column($monitor->snapshot('today', 'match', 'time', 'UTC')['matches'], 'id'));
        $this->assertSame(['tomorrow'], array_column($monitor->snapshot('tomorrow', 'btts', 'time', 'UTC')['matches'], 'id'));
        $this->assertSame(['yes', 'no'], array_keys($monitor->snapshot('tomorrow', 'btts', 'time', 'UTC')['matches'][0]['cells']));
    }

    public function test_invalid_live_and_other_period_drops_cannot_pollute_monitor(): void
    {
        $service = new OddsMonitorDrops;
        $this->assertSame([], $service->merge([], [$this->drop(['is_live' => true]), $this->drop(['period' => 2]), $this->drop(['to_price' => 3.8])]));
        $this->assertNull(OddsMonitorDrops::identity($this->drop(['sect' => 'Totals', 'point' => 2.75, 'outcome' => 'Over'])));
        $identity = OddsMonitorDrops::identity($this->drop(['sect' => 'Totals', 'point' => 2.5, 'outcome' => 'Over']));
        $this->assertSame('2.5', $identity['market']);
    }

    public function test_market_switches_use_real_exact_line_quotes_and_never_invent_missing_prices(): void
    {
        $this->fixture('priced', now()->addHour()->timestamp);
        $runners = [
            ['marketType' => 'MATCH_ODDS', 'runner' => 'Arsenal', 'backOdds' => 2.4, 'layOdds' => 2.5, 'previousBackOdds' => 2.6, 'monitor_matched_baseline' => ['version' => 1, 'odds' => 2.6, 'matched' => 20, 'observed_at' => now()->timestamp - 60]],
            ['marketType' => 'MATCH_ODDS', 'runner' => 'The Draw', 'backOdds' => 3.1],
            ['marketType' => 'MATCH_ODDS', 'runner' => 'Chelsea', 'backOdds' => 3.6],
            ['marketType' => 'ALT_TOTAL_GOALS', 'runner' => 'Over +1.5', 'backOdds' => 1.4],
            ['marketType' => 'ALT_TOTAL_GOALS', 'runner' => 'Over +2.5', 'backOdds' => 1.8],
            ['marketType' => 'OVER_UNDER_25', 'runner' => 'Over 2.5 Goals', 'backOdds' => 1.9],
            ['marketType' => 'OVER_UNDER_25', 'runner' => 'Under 2.5 Goals', 'backOdds' => 2.1],
            ['marketType' => 'BOTH_TEAMS_TO_SCORE', 'runner' => 'Yes', 'backOdds' => 1.7],
        ];
        foreach ($runners as $key => $runner) {
            FootballMarket::create(['selection_key' => 'runner-'.$key, 'football_match_unique_key' => 'fixture-priced',
                'market_id' => 'book-'.$key, 'market_type' => $runner['marketType'], 'payload' => $runner]);
        }
        $monitor = app(OddsMonitorSnapshot::class);
        $match = $monitor->snapshot('today', 'match', 'league', 'UTC')['matches'][0];
        $this->assertSame(2.4, $match['cells']['home']['betfair']['current']);
        $this->assertSame(2.6, $match['cells']['home']['betfair']['from']);
        $this->assertNull($match['cells']['draw']['betfair']['from']);
        $this->assertNull($match['cells']['home']['pinnacle']);
        $total = $monitor->snapshot('today', '2.5', 'league', 'UTC')['matches'][0];
        $this->assertSame(1.9, $total['cells']['over']['betfair']['current']);
        $btts = $monitor->snapshot('today', 'btts', 'league', 'UTC')['matches'][0];
        $this->assertSame(1.7, $btts['cells']['yes']['betfair']['current']);
        $this->assertNull($btts['cells']['no']['betfair']);
    }

    public function test_pinnacle_drop_history_is_attached_to_the_correct_betfair_event(): void
    {
        $this->fixture('mapped', now()->addHour()->timestamp);
        DB::table('pinnacle_betfair_events')->insert(['sport' => 'soccer', 'pinnacle_event_id' => 'pin-1', 'betfair_event_id' => 'mapped']);
        $first = $this->drop();
        $second = $this->drop(['from_price' => 3.3, 'to_price' => 3.1, 'alerted' => now()->timestamp - 1, 'alert_key' => 'second']);
        app(OddsMonitorDrops::class)->capture([$first, $second]);
        Redis::set('Pinnacle:drops', json_encode(['signals' => [$second], 'alerts' => [$second]]));
        $data = app(OddsMonitorSnapshot::class)->snapshot('today', 'match', 'league', 'UTC');
        $quote = $data['matches'][0]['cells']['home']['pinnacle'];
        $this->assertNotNull($quote);
        $this->assertEquals(3.6, $quote['from']);
        $this->assertEquals(3.1, $quote['current']);
        $this->assertNull($data['matches'][0]['cells']['away']['pinnacle']);
        Http::assertNothingSent();
    }

    public function test_pinnacle_snapshot_keeps_first_received_baseline_after_repeat_drops_and_rebound(): void
    {
        $this->fixture('locked', now()->addHour()->timestamp);
        DB::table('pinnacle_betfair_events')->insert(['sport' => 'soccer', 'pinnacle_event_id' => 'pin-1', 'betfair_event_id' => 'locked']);
        $history = new OddsMonitorDrops;
        $history->capture([$this->drop()]);
        $later = $this->drop(['from_price' => 3.3, 'to_price' => 3.1, 'alerted' => now()->timestamp - 5, 'alert_key' => 'later']);
        $history->capture([$later]);
        $rebound = $this->drop(['from_price' => 4.0, 'to_price' => 3.9, 'alerted' => now()->timestamp - 1, 'alert_key' => 'rebound']);
        $history->capture([$rebound]);
        $data = app(OddsMonitorSnapshot::class)->snapshot('today', 'match', 'league', 'UTC');
        $quote = $data['matches'][0]['cells']['home']['pinnacle'];
        $this->assertSame(3.6, $quote['initial']);
        $this->assertSame(3.6, $quote['from']);
        $this->assertSame(3.9, $quote['current']);
        $this->assertSame(4.0, $quote['last_from']);
        Http::assertNothingSent();
    }

    public function test_data_endpoint_rejects_guests_before_reading_monitor_data(): void
    {
        $this->getJson('/football/betfair-odds/data')->assertForbidden()->assertJsonPath('access_required', true);
    }

    public function test_first_half_markets_keep_full_time_prices_and_history_separate(): void
    {
        $this->fixture('mapped', now()->addHour()->timestamp);
        DB::table('pinnacle_betfair_events')->insert(['sport' => 'soccer', 'pinnacle_event_id' => 'pin-1', 'betfair_event_id' => 'mapped']);
        foreach (['MATCH_ODDS' => ['Arsenal', 4.0], 'HALF_TIME' => ['Arsenal', 3.2], 'FIRST_HALF_GOALS_05' => ['Over 0.5 Goals', 1.4], 'FIRST_HALF_GOALS_15' => ['Over 1.5 Goals', 2.8]] as $type => [$runner, $odds]) {
            FootballMarket::create(['selection_key' => $type, 'football_match_unique_key' => 'fixture-mapped', 'market_type' => $type,
                'payload' => ['marketType' => $type, 'runner' => $runner, 'backOdds' => $odds]]);
        }
        $drops = [$this->drop(), $this->drop(['period' => 1, 'from_price' => 3.9, 'to_price' => 3.2, 'alert_key' => 'half']),
            $this->drop(['period' => 1, 'sect' => 'Totals', 'outcome' => 'Over', 'point' => 0.5, 'from_price' => 1.5, 'to_price' => 1.4, 'alert_key' => 'half-total'])];
        app(OddsMonitorDrops::class)->capture($drops);
        foreach (['first-match' => ['home', 3.2], 'first-0.5' => ['over', 1.4], 'first-1.5' => ['over', 2.8]] as $market => [$side, $price]) {
            $data = app(OddsMonitorSnapshot::class)->snapshot('today', $market, 'league', 'UTC');
            $this->assertEquals($price, $data['matches'][0]['cells'][$side]['betfair']['current']);
            $this->assertContains($market, $data['markets']);
        }
        $half = app(OddsMonitorSnapshot::class)->snapshot('today', 'first-match', 'league', 'UTC')['matches'][0]['cells']['home']['pinnacle'];
        $this->assertEquals(3.9, $half['initial']);
        $this->assertEquals(3.2, $half['current']);
    }

    public function test_all_platform_sports_are_isolated_and_expose_real_markets_and_original_provider_prices(): void
    {
        $history = app(OddsMonitorDrops::class);
        foreach (OddsMonitorMarkets::SPORTS as $sport => [$prefix, $table, $provider]) {
            DB::table($table.'_matches')->insert(['unique_key' => 'multi-'.$sport, 'betfair_match_id' => 'shared-id', 'team1' => 'Home United', 'team2' => 'Away City',
                'tournament' => 'Test League', 'result_status' => 'Prematch', 'start_timestamp' => now()->addHour()->timestamp, 'payload' => '{}']);
            foreach ([['MATCH_ODDS', 'Home United', 2.20, null], ['COMBINED_TOTAL', 'Over 210.5', 1.90, 210.5]] as $index => [$type, $runner, $odds, $line]) {
                DB::table($table.'_markets')->insert(['selection_key' => $sport.'-'.$index, $table.'_match_unique_key' => 'multi-'.$sport, 'market_type' => $type,
                    'payload' => json_encode(['marketType' => $type, 'runner' => $runner, 'backOdds' => $odds, 'handicap' => $line])]);
            }
            DB::table('pinnacle_betfair_events')->insert(['sport' => $provider, 'pinnacle_event_id' => 'pin-1', 'betfair_event_id' => 'shared-id']);
            $first = $this->drop(['sport' => $provider, 'home' => 'Home United', 'away' => 'Away City', 'from_price' => 2.26, 'to_price' => 2.20, 'alert_key' => 'first-'.$sport]);
            $second = array_replace($first, ['from_price' => 2.50, 'to_price' => 2.44, 'alerted' => now()->timestamp - 1, 'alert_key' => 'second-'.$sport]);
            $history->capture([$first, $second]);
            $data = app(OddsMonitorSnapshot::class)->snapshot('today', 'match', 'league', 'UTC', $sport);
            $this->assertCount(1, $data['matches']);
            $this->assertEquals(2.20, $data['matches'][0]['cells']['home']['betfair']['current']);
            $pin = $data['matches'][0]['cells']['home']['pinnacle'];
            $this->assertEquals(2.26, $pin['initial']);
            $this->assertEquals(2.50, $pin['last_from']);
            $this->assertEquals(2.44, $pin['current']);
            if ($sport !== 'football') {
                $this->assertContains('210.5', $data['markets']);
                $total = app(OddsMonitorSnapshot::class)->snapshot('today', '210.5', 'time', 'UTC', $sport);
                $this->assertEquals(1.90, $total['matches'][0]['cells']['over']['betfair']['current']);
            }
        }
        $this->assertNull(OddsMonitorDrops::identity($this->drop(['sport' => 'horseracing'])));
        $this->assertNull(OddsMonitorDrops::identity($this->drop(['sport' => 'greyhounds'])));
        Http::assertNothingSent();
    }

    public function test_monitor_ingests_other_sports_without_changing_telegram_sport_filters(): void
    {
        $method = new \ReflectionMethod(ListenPinnodds::class, 'normalizeDrops');
        $listener = app(ListenPinnodds::class);
        $drop = $this->drop(['sport' => 'american-football']);
        $this->assertSame([], $method->invoke($listener, [$drop], 'prematch'));
        $normalized = $method->invoke($listener, [$drop], 'prematch', true);
        $this->assertCount(1, $normalized);
        $this->assertEquals(3.6, reset($normalized)['from_price']);
        $this->assertSame([], $method->invoke($listener, [$this->drop(['sport' => 'horseracing'])], 'prematch', true));
        $this->assertSame([], $method->invoke($listener, [$this->drop(['is_live' => true])], 'prematch', true));
    }

    public function test_sport_request_validation_rejects_racing_and_unsafe_table_names(): void
    {
        $customer = CustomerFactory::new()->create(['active_session_id' => session()->getId(), 'trial_ends_at' => now()->addDay()]);
        $this->actingAs($customer, 'customers')->withCookie(config('session.cookie'), session()->getId())->withCredentials();
        $this->getJson('/football/betfair-odds/data?sport=horseracing')->assertUnprocessable()->assertJsonValidationErrors('sport');
        $this->getJson('/football/betfair-odds/data?sport=customers')->assertUnprocessable()->assertJsonValidationErrors('sport');
        $this->getJson('/football/betfair-odds/data?sport=tennis&market=210.5')->assertOk()->assertJsonPath('sport', 'tennis');
    }

    public function test_midnight_champions_league_games_share_one_heading_despite_missing_country_metadata(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09 18:22:45', 'UTC'));
        $kickoff = CarbonImmutable::parse('2026-12-09 20:00:00', 'UTC')->timestamp;
        $teams = [['Arsenal', 'Real Madrid'], ['Dortmund', 'Inter'], ['Lask Linz', 'Fenerbahce'], ['Lens', 'Bodo Glimt'], ['Liverpool', 'Porto'], ['PSV', 'Atletico Madrid'], ['Stuttgart', 'Lille']];
        foreach ($teams as $index => [$home, $away]) {
            FootballMatch::create(['unique_key' => 'midnight-'.$index, 'betfair_match_id' => 'game-'.$index, 'team1' => $home, 'team2' => $away,
                'tournament' => 'UEFA Champions League', 'start_timestamp' => $kickoff, 'result_status' => 'Prematch',
                'payload' => $index === 2 ? [] : ['tournament_country' => 'Europe']]);
        }
        FootballMatch::create(['unique_key' => 'other', 'betfair_match_id' => 'other', 'team1' => 'Peru', 'team2' => 'Panama',
            'tournament' => 'Unranked Friendlies International', 'start_timestamp' => $kickoff + 3600, 'result_status' => 'Prematch', 'payload' => ['tournament_country' => 'World']]);
        $monitor = app(OddsMonitorSnapshot::class);
        foreach (['Asia/Tbilisi' => '00:00', 'Asia/Kolkata' => '01:30'] as $zone => $time) {
            $data = $monitor->snapshot('tomorrow', 'match', 'league', $zone);
            $games = array_slice($data['matches'], 0, 7);
            $this->assertCount(7, $games);
            $this->assertSame(['UEFA|UEFA Champions League'], array_values(array_unique(array_column($games, 'league_key'))));
            $this->assertSame([$time], array_values(array_unique(array_column($games, 'time'))));
            $this->assertSame(['game-0', 'game-1', 'game-2', 'game-3', 'game-4', 'game-5', 'game-6'], array_column($games, 'id'));
            $this->assertSame('other', $data['matches'][7]['id']);
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-09 20:01:00', 'UTC'));
        $this->assertCount(8, $monitor->snapshot('today', 'match', 'league', 'Asia/Tbilisi')['matches']);
        $this->travelTo(CarbonImmutable::parse('2026-12-09 20:03:00', 'UTC'));
        $this->assertSame(['other'], array_column($monitor->snapshot('today', 'match', 'league', 'Asia/Tbilisi')['matches'], 'id'));
    }

    public function test_focused_page_supports_both_languages_without_main_navigation(): void
    {
        foreach (['en' => 'Betfair Odds &amp; Pinnacle Drops Monitor', 'ka' => 'ბეთფეირის კუშები'] as $locale => $title) {
            app()->setLocale($locale);
            $html = view('users.sports.football.odds-monitor')->render();
            $this->assertStringContainsString($title, $html);
            $this->assertStringContainsString('data-theme-toggle', $html);
            $this->assertStringContainsString('data-back', $html);
            $this->assertStringNotContainsString('<nav', $html);
        }
    }

    private function basketballFixture(string $id, int $start): void
    {
        DB::table('basketball_matches')->insert(['unique_key' => 'basket-'.$id, 'betfair_match_id' => $id,
            'team1' => 'Home United', 'team2' => 'Away City', 'tournament' => 'Basketball League',
            'result_status' => 'Prematch', 'start_timestamp' => $start, 'payload' => '{}']);
    }

    private function basketballRunner(string $id, string $key, array $runner): void
    {
        DB::table('basketball_markets')->insert(['selection_key' => $key, 'basketball_match_unique_key' => 'basket-'.$id,
            'market_type' => $runner['marketType'], 'payload' => json_encode($runner)]);
    }

    public function test_basketball_totals_only_include_renderable_open_quotes_for_the_selected_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10T12:00:00Z'));
        $this->basketballFixture('active', now()->addHour()->timestamp);
        $this->basketballFixture('without-totals', now()->addHour()->timestamp);
        $this->basketballFixture('expired', now()->subMinutes(4)->timestamp);
        $this->basketballFixture('tomorrow', now()->addDay()->addHour()->timestamp);
        foreach ([[201.5, 0, 'OPEN'], [202.5, null, 'OPEN'], [203.5, 'invalid', 'OPEN'],
            [204.5, 1.9, 'CLOSED'], [205.5, 1.9, 'SUSPENDED'], [206.5, 1.95, 'OPEN'], [207.5, 2.05, 'OPEN'], [209.5, 1.01, 'OPEN']] as [$line, $odds, $status]) {
            $this->basketballRunner('active', 'line-'.$line, ['marketType' => 'COMBINED_TOTAL', 'runner' => ($line === 206.5 ? 'Under ' : 'Over ').$line,
                'backOdds' => $odds, 'market_status' => $status]);
        }
        foreach (['a', 'b'] as $key) {
            $this->basketballRunner('active', 'ambiguous-'.$key, ['marketType' => 'OVER_UNDER_2085', 'runner' => 'Over 208.5', 'backOdds' => 2.0]);
        }
        foreach (['expired' => 210.5, 'tomorrow' => 211.5] as $id => $line) {
            $this->basketballRunner($id, $id, ['marketType' => 'COMBINED_TOTAL', 'runner' => 'Over '.$line, 'backOdds' => 2.0]);
        }
        $monitor = app(OddsMonitorSnapshot::class);
        $data = $monitor->snapshot('today', 'match', 'league', 'UTC', 'basketball');
        $this->assertSame(['match', '206.5', '207.5', '209.5'], $data['markets']);
        $selected = $monitor->snapshot('today', '206.5', 'league', 'UTC', 'basketball');
        $this->assertCount(1, $selected['matches']);
        $this->assertSame(1.95, $selected['matches'][0]['cells']['under']['betfair']['current']);
        $this->assertNull($selected['matches'][0]['cells']['over']['betfair']);
        $tomorrow = $monitor->snapshot('tomorrow', 'match', 'league', 'UTC', 'basketball');
        $this->assertSame(['match', '211.5'], $tomorrow['markets']);
    }

    public function test_basketball_totals_appear_and_disappear_as_real_quotes_change(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10T12:00:00Z'));
        $this->basketballFixture('live-lines', now()->addHour()->timestamp);
        $runner = ['marketType' => 'COMBINED_TOTAL', 'runner' => 'Over 203.5', 'backOdds' => 0];
        $this->basketballRunner('live-lines', 'changing-line', $runner);
        $monitor = app(OddsMonitorSnapshot::class);
        $this->assertSame(['match'], $monitor->snapshot('today', 'match', 'league', 'UTC', 'basketball')['markets']);
        foreach ([1 => 1.95, 2 => null] as $sequence => $odds) {
            DB::table('basketball_markets')->where('selection_key', 'changing-line')->update(['payload' => json_encode(array_replace($runner, ['backOdds' => $odds]))]);
            Cache::store('redis')->put('Betfair:processing:basketball', ['sequence' => $sequence], 60);
            $data = $monitor->snapshot('today', 'match', 'league', 'UTC', 'basketball');
            $this->assertSame($odds === null ? ['match'] : ['match', '203.5'], $data['markets']);
        }
    }

    public function test_basketball_totals_with_only_a_real_pinnacle_quote_remain_available(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10T12:00:00Z'));
        $this->basketballFixture('pin-only', now()->addHour()->timestamp);
        DB::table('pinnacle_betfair_events')->insert(['sport' => 'basketball', 'pinnacle_event_id' => 'pin-totals', 'betfair_event_id' => 'pin-only']);
        $drop = $this->drop(['id' => 'pin-totals', 'sport' => 'basketball', 'home' => 'Home United', 'away' => 'Away City',
            'sect' => 'Totals', 'point' => 220.5, 'outcome' => 'Over']);
        app(OddsMonitorDrops::class)->capture([$drop]);
        $monitor = app(OddsMonitorSnapshot::class);
        $this->assertSame(['match', '220.5'], $monitor->snapshot('today', 'match', 'league', 'UTC', 'basketball')['markets']);
        $data = $monitor->snapshot('today', '220.5', 'league', 'UTC', 'basketball');
        $this->assertCount(1, $data['matches']);
        $this->assertNull($data['matches'][0]['cells']['over']['betfair']);
        $this->assertSame(3.3, $data['matches'][0]['cells']['over']['pinnacle']['current']);
    }

    public function test_matched_volume_is_scoped_to_the_selected_market_and_includes_unpriced_outcomes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10T12:00:00Z'));
        $this->fixture('volume', now()->addHour()->timestamp);
        $runners = [
            ['marketId' => 'match-book', 'runnerId' => 1, 'marketType' => 'MATCH_ODDS', 'runner' => 'Arsenal', 'backOdds' => 2, 'matched' => 12500],
            ['marketId' => 'match-book', 'runnerId' => 2, 'marketType' => 'MATCH_ODDS', 'runner' => 'The Draw', 'backOdds' => 3, 'matched' => 10800],
            ['marketId' => 'match-book', 'runnerId' => 3, 'marketType' => 'MATCH_ODDS', 'runner' => 'Chelsea', 'backOdds' => 0, 'matched' => 24900],
            ['marketId' => 'total-book', 'runnerId' => 4, 'marketType' => 'OVER_UNDER_25', 'runner' => 'Over 2.5 Goals', 'backOdds' => 1.9, 'matched' => 100],
            ['marketId' => 'total-book', 'runnerId' => 5, 'marketType' => 'OVER_UNDER_25', 'runner' => 'Under 2.5 Goals', 'backOdds' => 2.1, 'matched' => 300],
        ];
        foreach ($runners as $key => $runner) {
            FootballMarket::create(['selection_key' => 'volume-'.$key, 'football_match_unique_key' => 'fixture-volume', 'market_id' => $runner['marketId'], 'market_type' => $runner['marketType'], 'payload' => $runner]);
        }
        $monitor = app(OddsMonitorSnapshot::class);
        $match = $monitor->snapshot('today', 'match', 'league', 'UTC')['matches'][0];
        $this->assertEquals(48200, $match['matched_total']);
        $this->assertEquals(24900, $match['cells']['away']['matched']);
        $this->assertNull($match['cells']['away']['betfair']);
        $this->assertEqualsWithDelta(51.65975, $match['cells']['away']['matched_share'], 0.001);
        $total = $monitor->snapshot('today', '2.5', 'league', 'UTC')['matches'][0];
        $this->assertEquals(400, $total['matched_total']);
        $this->assertEquals(25, $total['cells']['over']['matched_share']);
        $this->assertSame('GBP', $total['matched_currency']);
    }
}
