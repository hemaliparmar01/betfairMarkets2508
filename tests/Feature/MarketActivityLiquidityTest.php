<?php

namespace Tests\Feature;

use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\WebsocketCloseCode;
use Amp\Websocket\WebsocketTimestamp;
use App\Console\Commands\ListenBetfairOdds;
use App\Services\BetfairFeedSession;
use App\Services\MarketActivityLiquidity;
use App\Services\MarketActivityStream;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MarketActivityLiquidityTest extends TestCase
{
    public function test_a_cache_failure_in_the_transport_timer_does_not_terminate_the_receiver(): void
    {
        $socket = \Mockery::mock(WebsocketConnection::class);
        $socket->shouldReceive('isClosed')->once()->andReturnFalse();
        $socket->shouldReceive('getTimestamp')->once()->with(WebsocketTimestamp::LastRead)->andReturn(microtime(true));
        $store = \Mockery::mock(Repository::class);
        $store->shouldReceive('put')->once()->andThrow(new \RuntimeException('Temporary cache outage'));
        Cache::shouldReceive('store')->with('redis')->once()->andReturn($store);
        Log::shouldReceive('warning')->once()->with('Betfair transport health check failed; receiver remains active.', ['exception' => \RuntimeException::class]);

        (new \ReflectionMethod(ListenBetfairOdds::class, 'recordSocketHealth'))->invoke(app(ListenBetfairOdds::class), $socket);
    }

    #[TestWith([20, true, 'live', 'stale'])]
    #[TestWith([20, false, 'stale', 'live'])]
    #[TestWith([19, true, 'live', 'live'])]
    #[TestWith([19, false, 'stale', 'stale'])]
    public function test_only_current_quote_staleness_changes_feed_status_when_quote_is_rejected(int $sequence, bool $providerStale, string $initialState, string $expectedState): void
    {
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        Cache::store('redis')->put('Betfair:racing:feed:prematch', ['state' => $initialState, 'at' => time()]);
        $listener = app(ListenBetfairOdds::class);
        (new \ReflectionProperty($listener, 'connectionStartedAt'))->setValue($listener, 10);
        (new \ReflectionProperty($listener, 'feedSequences'))->setValue($listener, ['prematch' => [20, 2]]);

        $accepted = (new \ReflectionMethod($listener, 'recordRacingFeedHealth'))->invoke($listener, ['type' => 'delta', 'feed' => 'prematch', 'meta' => ['seq' => $sequence, 'delta_seq' => 2, 'stale' => $providerStale]]);

        $this->assertFalse($accepted);
        $this->assertSame($expectedState, racingFeedHealth('prematch')['state']);
    }

    #[TestWith([10, false, true])]
    #[TestWith([100, false, false])]
    #[TestWith([10, true, false])]
    #[TestWith([null, false, false])]
    public function test_socket_control_traffic_renews_recent_reads_and_reconnects_a_silent_transport(?int $age, bool $closed, bool $renewed): void
    {
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        $now = time();
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now - 200, 'session' => 10]);
        Cache::store('redis')->put('Betfair:racing:feed:prematch', ['state' => 'live', 'at' => $now - 500]);
        $socket = \Mockery::mock(WebsocketConnection::class);
        $socket->shouldReceive('isClosed')->once()->andReturn($closed);
        if (! $closed) {
            $socket->shouldReceive('getTimestamp')->once()->with(WebsocketTimestamp::LastRead)->andReturn($age === null ? NAN : (float) ($now - $age));
        }
        if (! $closed && ! $renewed) {
            $socket->shouldReceive('close')->once()->with(WebsocketCloseCode::GOING_AWAY, 'No incoming frames for 75 seconds');
        } else {
            $socket->shouldReceive('close')->never();
        }
        $listener = app(ListenBetfairOdds::class);
        (new \ReflectionProperty($listener, 'connectionStartedAt'))->setValue($listener, 10);

        (new \ReflectionMethod($listener, 'recordSocketHealth'))->invoke($listener, $socket);

        $connection = Cache::store('redis')->get('Betfair:racing:connection');
        $this->assertSame($renewed ? $now - $age : $now - 200, $connection['at']);
        $this->assertSame($renewed ? 'live' : 'disconnected', racingFeedHealth('prematch')['state']);
        $this->assertSame($now - 500, Cache::store('redis')->get('Betfair:racing:feed:prematch')['at']);
    }

    public function test_recovery_fixtures_are_bounded_filtered_and_contain_no_stale_quotes(): void
    {
        $now = time();
        $matches = [];
        foreach (range(30, 1) as $id) {
            $matches['match-'.$id] = ['unique_key' => 'match-'.$id, 'team1' => 'Home '.$id, 'team2' => 'Away '.$id,
                'result_status' => 'Prematch', 'timestamp' => $now + 900 + $id, 'tournament' => 'Cup', 'markets' => [['backOdds' => 2.4]]];
        }
        $matches['started'] = array_replace($matches['match-1'], ['unique_key' => 'started', 'timestamp' => $now]);
        $matches['backup'] = array_replace($matches['match-1'], ['unique_key' => 'backup', 'internal_backup' => ['reason' => 'cutoff']]);
        $matches['finished'] = array_replace($matches['match-1'], ['unique_key' => 'finished', 'result_status' => 'Finished']);
        $matches['far'] = array_replace($matches['match-1'], ['unique_key' => 'far', 'timestamp' => $now + 172801]);
        request()->merge(['start_seconds' => 1200]);

        MarketActivityLiquidity::rememberWaitingFixtures($matches);

        $fixtures = request()->attributes->get('market_activity_waiting_fixtures');
        $this->assertCount(20, $fixtures);
        $this->assertSame(['id' => 'match-1', 'name' => 'Home 1 — Away 1', 'competition' => 'Cup', 'timestamp' => $now + 901], $fixtures[0]);
        $this->assertSame('match-20', $fixtures[19]['id']);
        $this->assertStringNotContainsString('backOdds', json_encode($fixtures));
    }

    #[TestWith(['live'])]
    #[TestWith(['stale'])]
    #[TestWith(['unavailable'])]
    public function test_duplicate_book_frames_refresh_transport_health_without_replaying_quotes_or_changing_feed_status(string $state): void
    {
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        $now = time();
        $cache = Cache::store('redis');
        $cache->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now - 100, 'session' => 10]);
        $cache->put('Betfair:racing:feed:prematch', ['state' => $state, 'at' => $now - 100]);
        $listener = app(ListenBetfairOdds::class);
        (new \ReflectionProperty($listener, 'connectionStartedAt'))->setValue($listener, 10);
        (new \ReflectionProperty($listener, 'feedSequences'))->setValue($listener, ['prematch' => [20, 2]]);

        $accepted = (new \ReflectionMethod($listener, 'recordRacingFeedHealth'))->invoke($listener, ['type' => 'delta', 'feed' => 'prematch', 'meta' => ['seq' => 20, 'delta_seq' => 2]]);

        $this->assertFalse($accepted);
        $connection = $cache->get('Betfair:racing:connection');
        $this->assertGreaterThanOrEqual($now, $connection['at']);
        $this->assertSame(10.0, $connection['session']);
        $this->assertSame($state, racingFeedHealth('prematch')['state']);
        $this->assertSame($now - 100, $cache->get('Betfair:racing:feed:prematch')['at']);
    }

    #[TestWith([1.8, 1.82, 100, 100, false])]
    #[TestWith([1.8, 1.82, 25, 250, true])]
    #[TestWith([380, 0, 4.03, 0, false])]
    #[TestWith([0, 1.01, 0, 494.5, false])]
    #[TestWith([1.8, 1.82, 24.99, 100, false])]
    #[TestWith([1.8, 1.82, 25, 125, false])]
    #[TestWith([1.8, 1.82, 125, 25, false])]
    #[TestWith([1.8, 1.7, 100, 600, false])]
    #[TestWith([1.8, 1.82, 25, 125.01, true])]
    #[TestWith([1.8, 1.82, 125.01, 25, true])]
    public function test_only_fresh_two_sided_liquid_books_are_visible(float $back, float $lay, float $backSize, float $laySize, bool $expected): void
    {
        $event = $this->event();
        $event['runners'][0] = compact('back', 'lay', 'backSize', 'laySize');

        $this->assertSame($expected, MarketActivityLiquidity::visible($event, 1000));
    }

    public function test_missing_stale_suspended_and_non_finite_books_are_hidden(): void
    {
        foreach ([['stale' => true], ['freshUntil' => 1000], ['active' => false], ['liquidityValid' => false], ['runners' => []], ['removed' => true]] as $override) {
            $this->assertFalse(MarketActivityLiquidity::visible(array_replace($this->event(), $override), 1000));
        }
        foreach ([null, INF, NAN] as $value) {
            $event = $this->event();
            $event['runners'][0]['backSize'] = $value;
            $this->assertFalse(MarketActivityLiquidity::visible($event, 1000));
        }
    }

    public function test_another_runners_missing_side_cannot_make_the_market_look_liquid(): void
    {
        $event = $this->event();
        $event['runners'][] = ['back' => 3, 'lay' => 0, 'backSize' => 1000, 'laySize' => 0];
        $this->assertFalse(MarketActivityLiquidity::visible($event, 1000));
    }

    public function test_limits_are_configurable_and_apply_to_the_favorite_not_combined_totals(): void
    {
        config(['services.market_activity_liquidity.minimum_size' => 200]);
        $event = $this->event();
        $event['runners'][] = ['back' => 3, 'lay' => 3.1, 'backSize' => 10000, 'laySize' => 10000];
        $this->assertFalse(MarketActivityLiquidity::visible($event, 1000));
        config(['services.market_activity_liquidity.minimum_size' => 100]);
        $this->assertTrue(MarketActivityLiquidity::visible($event, 1000));
    }

    public function test_live_quotes_remove_invalid_markets_and_allow_recovery_across_sports(): void
    {
        foreach (array_keys(MarketActivityStream::SPORTS) as $prefix) {
            $runner = ['runnerId' => 1, 'runner' => 'Favorite', 'marketType' => 'WIN', 'backOdds' => 1.8, 'layOdds' => 1.82,
                'backSize' => 100, 'laySize' => 600, 'liquidity_updated_at' => microtime(true)];
            $match = ['result_status' => 'Prematch', 'timestamp' => time() + 120, 'markets' => ['WIN' => [$runner]]];
            $stream = app(MarketActivityStream::class);
            $this->assertFalse($stream->markets($prefix, 'match', $match)[0]['removed']);
            $match['markets']['WIN'][0]['laySize'] = 0;
            $quote = $stream->markets($prefix, 'match', $match)[0];
            $this->assertTrue($quote['removed']);
            $this->assertSame([], $quote['runners']);
            $match['markets']['WIN'][0]['laySize'] = 600;
            $this->assertFalse($stream->markets($prefix, 'match', $match)[0]['removed']);
        }
    }

    public function test_index_summary_preserves_live_freshness_without_retaining_runner_histories(): void
    {
        $now = microtime(true);
        $runner = ['backOdds' => 1.8, 'layOdds' => 1.82, 'backSize' => 100, 'laySize' => 600,
            'liquidity_updated_at' => $now - 600, 'liquidity_session' => 10, 'liquidity_feed' => 'prematch',
            'backOddsHistory' => array_fill(0, 1000, ['timestamp' => $now, 'odds' => 1.8])];
        $match = ['result_status' => 'Prematch', 'markets' => ['win' => [$runner, $runner]]];
        $summary = MarketActivityLiquidity::summaries($match)['win'];
        $health = ['prematch' => ['state' => 'live', 'session' => 10, 'checked_at' => $now]];

        $this->assertTrue(MarketActivityLiquidity::visibleSummary($summary, $health, $now));
        $this->assertCount(1, $summary['sources']);
        $this->assertLessThan(500, strlen(json_encode($summary)));
        $this->assertStringNotContainsString('backOddsHistory', json_encode($summary));
        $health['prematch']['session'] = 11;
        $this->assertFalse(MarketActivityLiquidity::visibleSummary($summary, $health, $now));
        $health['prematch']['session'] = 10;
        $health['prematch']['state'] = 'stale';
        $this->assertFalse(MarketActivityLiquidity::visibleSummary($summary, $health, $now));
    }

    #[TestWith([0, true])]
    #[TestWith([74, true])]
    #[TestWith([76, false])]
    public function test_index_summary_uses_the_same_75_second_rest_freshness_rule(int $age, bool $expected): void
    {
        $now = microtime(true);
        $runner = ['backOdds' => 1.8, 'layOdds' => 1.82, 'backSize' => 100, 'laySize' => 600,
            'liquidity_updated_at' => $now - $age];
        $summary = MarketActivityLiquidity::summaries(['markets' => ['win' => [$runner]]])['win'];
        $health = [];
        $this->assertSame($expected, MarketActivityLiquidity::visibleSummary($summary, $health, $now));
    }

    #[TestWith([1796471899.712878, 1796471899.7129, true])]
    #[TestWith([1796471899.712878, 1796471900.7129, false])]
    #[TestWith([1796471899.712878, 1796471899.7139, false])]
    #[TestWith([null, null, false])]
    #[TestWith([0, 0, false])]
    #[TestWith(['invalid', 10, false])]
    public function test_session_comparison_accepts_json_rounding_but_rejects_other_or_missing_sessions(mixed $first, mixed $second, bool $expected): void
    {
        $this->assertSame($expected, BetfairFeedSession::matches($first, $second));
    }

    public function test_current_websocket_book_stays_fresh_after_lower_precision_json_round_trip(): void
    {
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        $now = microtime(true);
        $session = 1796471899.712878;
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now, 'session' => $session]);
        Cache::store('redis')->put('Betfair:racing:feed:prematch', ['state' => 'live', 'at' => $now]);
        $quote = ['marketId' => 'win', 'runnerId' => '1', 'backOdds' => 1.8, 'layOdds' => 1.82, 'backSize' => 100, 'laySize' => 600];
        $previous = updateOddsMonitoring($quote + ['liquidity_session' => $session, 'liquidity_feed' => 'prematch'], [], $now - 600);
        $precision = ini_get('serialize_precision');
        try {
            ini_set('serialize_precision', '14');
            $previous = json_decode(json_encode($previous, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', $precision);
        }
        $this->assertNotSame($session, $previous['liquidity_session']);
        $summary = MarketActivityLiquidity::summaries(['result_status' => 'Prematch', 'markets' => ['win' => [$previous]]])['win'];
        $health = [];
        $this->assertTrue(MarketActivityLiquidity::visibleSummary($summary, $health));
        $rest = updateOddsMonitoring($quote, $previous, $now, continuity: ['state' => 'live', 'session' => $session, 'feed' => 'prematch', 'same_members' => true]);
        $this->assertArrayHasKey('liquidity_session', $rest);
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now, 'session' => $session + 1]);
        $health = [];
        $this->assertFalse(MarketActivityLiquidity::visibleSummary($summary, $health));
    }

    public function test_unchanged_rest_quote_keeps_confirmed_current_websocket_continuity_after_75_seconds(): void
    {
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        $now = microtime(true);
        $cache = Cache::store('redis');
        $cache->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now, 'session' => 10]);
        $cache->put('Betfair:racing:feed:prematch', ['state' => 'live', 'at' => $now]);
        $quote = ['marketId' => 'win', 'runnerId' => '1', 'backOdds' => 1.8, 'layOdds' => 1.82, 'backSize' => 100, 'laySize' => 600];
        $previous = updateOddsMonitoring($quote + ['liquidity_session' => 10, 'liquidity_feed' => 'prematch'], [], $now - 600);
        $rest = updateOddsMonitoring($quote, $previous, $now - 90, continuity: [
            'state' => 'live', 'session' => 10, 'feed' => 'prematch', 'same_members' => true,
        ]);
        $indicator = prepareMatchOddsMonitoring(['result_status' => 'Prematch', 'markets' => ['win' => [$rest]]], true)['market_indicators']['win'];
        $this->assertSame(10, $rest['liquidity_session']);
        $this->assertFalse($indicator['stale']);
        $this->assertTrue($indicator['active']);
        $this->assertGreaterThan($now, $indicator['fresh_until']);
        $cache->put('Betfair:racing:connection', ['state' => 'disconnected', 'at' => $now, 'session' => 10]);
        $stale = prepareMatchOddsMonitoring(['result_status' => 'Prematch', 'markets' => ['win' => [$rest]]], true)['market_indicators']['win'];
        $this->assertTrue($stale['stale']);
    }

    #[TestWith(['state', 'disconnected'])]
    #[TestWith(['session', 11])]
    #[TestWith(['feed', 'live'])]
    #[TestWith(['same_members', false])]
    public function test_rest_cannot_reuse_unconfirmed_websocket_continuity(string $field, mixed $value): void
    {
        $now = microtime(true);
        $quote = ['marketId' => 'win', 'runnerId' => '1', 'backOdds' => 1.8, 'layOdds' => 1.82, 'backSize' => 100, 'laySize' => 600];
        $previous = updateOddsMonitoring($quote + ['liquidity_session' => 10, 'liquidity_feed' => 'prematch'], [], $now - 10);
        $rest = updateOddsMonitoring($quote, $previous, $now, continuity: array_replace([
            'state' => 'live', 'session' => 10, 'feed' => 'prematch', 'same_members' => true,
        ], [$field => $value]));
        $this->assertArrayNotHasKey('liquidity_session', $rest);
    }

    public function test_changed_rest_prices_or_sizes_do_not_borrow_the_previous_websocket_proof(): void
    {
        $now = microtime(true);
        $quote = ['marketId' => 'win', 'runnerId' => '1', 'backOdds' => 1.8, 'layOdds' => 1.82, 'backSize' => 100, 'laySize' => 600];
        $previous = updateOddsMonitoring($quote + ['liquidity_session' => 10, 'liquidity_feed' => 'prematch'], [], $now - 10);
        foreach (['backOdds' => 1.79, 'layOdds' => 1.83, 'backSize' => 101, 'laySize' => 601] as $field => $value) {
            $rest = updateOddsMonitoring(array_replace($quote, [$field => $value]), $previous, $now, continuity: [
                'state' => 'live', 'session' => 10, 'feed' => 'prematch', 'same_members' => true,
            ]);
            $this->assertArrayNotHasKey('liquidity_session', $rest);
        }
    }

    /** @return array<string, mixed> */
    private function event(): array
    {
        return ['stale' => false, 'freshUntil' => 1075, 'runners' => [
            ['back' => 1.8, 'lay' => 1.82, 'backSize' => 100, 'laySize' => 600],
        ]];
    }
}
