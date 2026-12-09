<?php

namespace Tests\Feature;

use App\Models\FootballMarket;
use App\Models\FootballMatch;
use App\Services\OddsMonitorDrops;
use App\Services\OddsMonitorSnapshot;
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

    public function test_repeated_drops_keep_first_price_across_instances_duplicates_and_out_of_order_delivery(): void
    {
        $first = $this->drop();
        $second = $this->drop(['from_price' => 3.3, 'to_price' => 3.1, 'alerted' => now()->timestamp - 5,
            'monitor_received_at' => now()->timestamp - 5, 'alert_key' => 'second']);
        app(OddsMonitorDrops::class)->capture([$second]);
        (new OddsMonitorDrops)->capture([$first]);
        (new OddsMonitorDrops)->capture([$second, $first]);
        $states = (new OddsMonitorDrops)->positions(now()->startOfDay()->timestamp, now()->addDay()->endOfDay()->timestamp);
        $this->assertCount(1, $states);
        $state = reset($states);
        $this->assertEquals(3.6, $state['initial_odds']);
        $this->assertEquals(3.1, $state['latest_odds']);
        $this->assertSame('second', $state['drop_id']);
        $ttl = Redis::ttl('OddsMonitor:event:pin-1');
        $this->assertGreaterThan(3500, $ttl);
        $this->assertLessThanOrEqual(3780, $ttl);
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
        $this->assertSame([], $service->merge([], [$this->drop(['is_live' => true]), $this->drop(['period' => 1]), $this->drop(['to_price' => 3.8])]));
        $this->assertNull(OddsMonitorDrops::identity($this->drop(['sect' => 'Totals', 'point' => 2.75, 'outcome' => 'Over'])));
        $identity = OddsMonitorDrops::identity($this->drop(['sect' => 'Totals', 'point' => 2.5, 'outcome' => 'Over']));
        $this->assertSame('2.5', $identity['market']);
    }

    public function test_market_switches_use_real_exact_line_quotes_and_never_invent_missing_prices(): void
    {
        $this->fixture('priced', now()->addHour()->timestamp);
        $runners = [
            ['marketType' => 'MATCH_ODDS', 'runner' => 'Arsenal', 'backOdds' => 2.4, 'layOdds' => 2.5, 'previousBackOdds' => 2.6],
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

    public function test_data_endpoint_rejects_guests_before_reading_monitor_data(): void
    {
        $this->getJson('/football/betfair-odds/data')->assertForbidden()->assertJsonPath('access_required', true);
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
}
