<?php

namespace Tests\Feature;

use Amp\CancelledException;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Amp\Websocket\Client\WebsocketConnection;
use App\Console\Commands\ListenBetfairOdds;
use App\Console\Commands\ListenSportsApiPro;
use App\Events\CricketSportsScoreUpdated;
use App\Events\FootballSportsScoreUpdated;
use App\Events\TennisSportsScoreUpdated;
use App\Http\Controllers\Users\Basketball\BasketballController;
use App\Http\Controllers\Users\Cricket\CricketSyncController;
use App\Http\Controllers\Users\Football\FootballController;
use App\Http\Controllers\Users\Football\FootballSyncController;
use App\Http\Controllers\Users\Tennis\TennisSyncController;
use App\Jobs\DrainBetfairOdds;
use App\Models\BasketballMatch;
use App\Models\Favorite;
use App\Models\FootballMatch;
use App\Services\BasketballMatchCache;
use App\Services\BetfairPendingOdds;
use App\Services\CustomerAuthService;
use App\Services\FootballMatchCache;
use App\Services\FootballV6Stats;
use App\Services\MatchBackup;
use Database\Factories\CustomerFactory;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionMethod;
use Revolt\EventLoop;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SportsPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $database = config('database.connections.'.config('database.default'));
        $this->assertTrue(app()->environment('testing'));
        $this->assertTrue((config('database.default') === 'sqlite' && $database['database'] === ':memory:')
            || (config('database.default') === 'mysql' && str_starts_with($database['unix_socket'] ?? '', '/private/tmp/bfmarkets-sports-tests-') && $database['database'] === 'bfmarkets_testing'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.football_fixture_index' => false]);
        $socket = getenv('BFMARKETS_TEST_REDIS_SOCKET');
        if (! $socket) {
            $this->markTestSkipped('Requires a disposable Redis Unix socket in BFMARKETS_TEST_REDIS_SOCKET.');
        }
        $this->assertStringStartsWith('/private/tmp/bfmarkets-sports-tests-', $socket);
        $this->assertFileExists($socket);
        config(['services.betfair_inbox_path' => '/private/tmp/bfmarkets-sports-tests-inbox/'.bin2hex(random_bytes(12))]);
        $prefix = 'sports-test-'.bin2hex(random_bytes(8)).':';
        foreach (['default', 'cache'] as $connection) {
            config(['database.redis.'.$connection => ['url' => null, 'host' => $socket, 'port' => 0, 'database' => 0, 'password' => null, 'persistent' => false]]);
        }
        config(['database.redis.options.prefix' => $prefix, 'cache.prefix' => $prefix, 'cache.stores.redis.driver' => 'redis']);
        Redis::purge();
        Redis::purge('cache');
        Cache::purge('redis');
        Http::preventStrayRequests();
        Bus::fake();
        Event::fake();
    }

    protected function tearDown(): void
    {
        $path = config('services.betfair_inbox_path');
        if (is_string($path) && str_starts_with($path, '/private/tmp/bfmarkets-sports-tests-inbox/')) {
            File::deleteDirectory($path);
        }
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function teamSports(): array
    {
        return array_combine(['Football', 'Cricket', 'IceHockey', 'AmericanFootball', 'Baseball', 'Basketball', 'Tennis'], array_map(static fn (string $sport): array => [$sport], ['Football', 'Cricket', 'IceHockey', 'AmericanFootball', 'Baseball', 'Basketball', 'Tennis']));
    }

    /** @return array<string, array{string}> */
    public static function racingSports(): array
    {
        return ['greyhounds' => ['Greyhounds'], 'horseracing' => ['HorseRacing']];
    }

    /** @return array<string, array{string}> */
    public static function allSports(): array
    {
        return self::teamSports() + self::racingSports();
    }

    #[TestWith(['Tennis'])]
    #[TestWith(['Basketball'])]
    #[TestWith(['Cricket'])]
    #[TestWith(['IceHockey'])]
    #[TestWith(['AmericanFootball'])]
    #[TestWith(['Baseball'])]
    public function test_betfair_prematch_ingestion_keeps_tomorrow_without_extending_beyond_48_hours(string $sport): void
    {
        $sync = $this->sync($sport);
        $events = [];
        foreach ([456 => 600, 457 => 36 * 3600, 458 => 49 * 3600] as $id => $offset) {
            $events[$id] = $this->betfair($sport, ['team1' => 'Home '.$id, 'openTimestamp' => gmdate('c', time() + $offset)]);
        }

        $matches = (new ReflectionMethod($sync, 'readBetFairData'))->invoke($sync, ['liveMap' => $events], $sport.':matches', false, 10);

        $ids = array_map('intval', array_column($matches, 'betfair_match_id'));
        sort($ids);
        $this->assertSame([456, 457], $ids);
        $cachedIds = array_map('intval', array_column(getInRedis($sport.':matches', readOnly: true), 'betfair_match_id'));
        sort($cachedIds);
        $this->assertSame([456, 457], $cachedIds);
    }

    /** @return array<string, mixed> */
    private function betfair(string $sport, array $changes = []): array
    {
        $name = ['Football' => 'soccer', 'IceHockey' => 'ice hockey', 'AmericanFootball' => 'american football', 'HorseRacing' => 'horse_racing'][$sport] ?? strtolower($sport);

        return array_replace(['sport' => $name, 'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Test League', 'openTimestamp' => gmdate('c', time() + 60), 'markets' => [['marketId' => '456', 'marketType' => in_array($sport, ['HorseRacing', 'Greyhounds'], true) ? 'WIN' : 'MATCH_ODDS', 'runnerId' => '11', 'runner' => 'Home Alpha', 'sortPriority' => 1, 'handicap' => 0, 'backOdds' => 2.0, 'backSize' => 100, 'layOdds' => 2.02, 'laySize' => 100]]], $changes);
    }

    /** @return array<string, mixed> */
    private function sportsEvent(array $changes = []): array
    {
        return array_replace(['id' => 123, 'homeTeam' => ['name' => 'Home Alpha'], 'awayTeam' => ['name' => 'Away Beta'], 'startTimestamp' => time() + 60, 'tournament' => ['name' => 'Test League'], 'status' => ['code' => 0, 'type' => 'notstarted', 'description' => 'Not started'], 'homeScore' => ['current' => 0], 'awayScore' => ['current' => 0]], $changes);
    }

    private function sync(string $sport): object
    {
        return app('App\\Http\\Controllers\\Users\\'.$sport.'\\'.$sport.'SyncController');
    }

    private function mergeBetfair(string $sport, array $events, bool $live = false): void
    {
        if ($sport === 'Football') {
            (new ReflectionMethod(ListenBetfairOdds::class, 'updateFootballCache'))->invoke(app(ListenBetfairOdds::class), $events, $live);
        } else {
            $this->sync($sport)->mergeBetfairWebSocketData($events, $live);
        }
    }

    public function test_provider_rate_limit_pauses_standard_rest_requests_and_preserves_raw_response_contract(): void
    {
        recordSportsApiProRestResponse(['x-ratelimit-reset' => (string) (time() + 120)], 1, 429);
        recordSportsApiProRestResponse(['retry-after' => '60'], 2, 429);

        $this->assertGreaterThanOrEqual(time() + 115, (int) Redis::get('SportsAPIPro:rest-backoff:'.gmdate('Y-m-d')));
        $this->assertSame(0, recordSportsApiProRestRequest('/v2/football/schedule/{$date}'));
        $response = ApiCall('https://api.sportsapipro.com/v2/football/schedule/{$date}', 'test', ['raw_response' => true], $diagnostics);
        $this->assertFalse($response['successful']);
        $this->assertSame('quota_reserve', $diagnostics['skipped']);
    }

    #[DataProvider('teamSports')]
    public function test_market_activity_is_prematch_only_while_live_fixtures_remain_available(string $sport): void
    {
        $customer = CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]);
        $this->actingAs($customer, 'customers');
        $request = Request::create('/', 'GET');
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        $matches = [];
        foreach (['Prematch' => time() + 120, 'Live' => time() - 600, 'Finished' => time() - 3600, 'Stale' => time() - 60] as $status => $start) {
            $id = count($matches) + 1;
            $matches[$status] = ['unique_key' => $status, 'sportsApiPro_match_id' => $id, 'betfair_match_id' => 100 + $id,
                'team1' => $status.' Home', 'team2' => $status.' Away', 'tournament' => $sport === 'Tennis' ? 'ATP Finals Turin 2026' : 'Premier League',
                'tournament_country' => $sport === 'Tennis' ? 'ATP' : 'England', 'timestamp' => $start,
                'result_status' => $status === 'Stale' ? 'Prematch' : $status, 'minutes_status' => $status === 'Live' ? 'Live' : 'Prematch',
                'data_sync_complete' => true, 'home_score' => 0, 'away_score' => 0,
                'home_score_data' => ['current' => 0], 'away_score_data' => ['current' => 0],
                'markets' => ['m_MATCH_ODDS' => [['marketId' => 'm', 'marketType' => 'MATCH_ODDS', 'runnerId' => '1',
                    'runner' => $status.' Home', 'backOdds' => 2.0, 'backSize' => 100, 'layOdds' => 2.02, 'laySize' => 600, 'liquidity_updated_at' => microtime(true)]]]];
        }
        Redis::setex($sport.':matches', 600, json_encode($matches));
        $controller = app('App\\Http\\Controllers\\Users\\'.$sport.'\\'.$sport.'Controller');
        $rows = $controller->getMarketActivites();
        $encoded = json_encode($rows);
        $this->assertStringContainsString('Prematch Home', $encoded);
        $this->assertStringNotContainsString('Live Home', $encoded);
        $this->assertStringNotContainsString('Finished Home', $encoded);
        $this->assertStringNotContainsString('Stale Home', $encoded);
        $request->merge(['type' => 'live']);
        $fixtures = $controller->{'get'.$sport.'Matches'}();
        $this->assertStringContainsString('Live Home', json_encode($fixtures));
        $this->assertSame([], $controller->getMarketActivites());
        Http::assertNothingSent();
    }

    public function test_individual_basketball_writes_bypass_the_global_lock_and_preserve_concurrent_record_changes(): void
    {
        config(['services.basketball_match_cache' => true]);
        Redis::setex('Basketball:matches', 600, json_encode(['known' => [
            'unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'result_status' => 'Live',
            'timestamp' => time(), 'home_score' => 1, 'away_score' => 0, 'markets' => [],
        ]]));
        $cache = app(BasketballMatchCache::class);
        $cache->migrate();
        $before = $cache->read(null, ['known']);
        $concurrent = $before;
        $concurrent['known']['home_score'] = 2;
        $cache->store($concurrent, 30, false, $before);
        $incoming = $before;
        $incoming['known']['away_score'] = 1;
        $lock = Cache::store('redis')->lock('Basketball:matches:write-lock', 30);
        $this->assertTrue($lock->get());
        try {
            $this->assertTrue(withRedisLock('Basketball:matches', function () use ($cache, $incoming, $before): bool {
                $cache->store($incoming, 30, false, $before);

                return true;
            }, 0));
        } finally {
            $lock->release();
        }
        $after = $cache->read(null, ['known'])['known'];
        $this->assertSame(2, $after['home_score']);
        $this->assertSame(1, $after['away_score']);
    }

    public function test_basketball_migration_command_requires_a_snapshot_and_reports_active_records(): void
    {
        $this->artisan('basketball:cache-migrate')->assertFailed();
        $this->assertFalse(app(BasketballMatchCache::class)->active());
        Redis::setex('Basketball:matches', 600, json_encode(['known' => [
            'unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'result_status' => 'Live', 'timestamp' => time(), 'markets' => [],
        ]]));
        $this->artisan('basketball:cache-migrate')->assertSuccessful();
        $this->artisan('basketball:cache-migrate', ['--status' => true])->expectsOutput('Individual basketball match records active')->assertSuccessful();
        $this->assertSame(['known'], array_keys(getInRedis('Basketball:matches', matchIds: ['123'])));
    }

    public function test_basketball_individual_listener_snapshots_apply_all_batches_without_losing_scores_or_odds(): void
    {
        $matches = [];
        $events = [];
        $scores = [];
        for ($id = 1; $id <= 27; $id++) {
            $runner = ['marketId' => "market-$id", 'marketType' => 'MATCH_ODDS', 'runnerId' => '1', 'runner' => "Home $id", 'handicap' => 0,
                'backOdds' => 2.1, 'backSize' => 100, 'layOdds' => 2.12, 'laySize' => 100];
            $matches["basket-$id"] = ['unique_key' => "basket-$id", 'sportsApiPro_match_id' => $id, 'betfair_match_id' => 500 + $id,
                'team1' => "Home $id", 'team2' => "Away $id", 'tournament' => 'NBA', 'result_status' => 'Live', 'minutes_status' => '1st Quarter',
                'timestamp' => time() - 600, 'data_sync_complete' => true, 'home_score' => 10, 'away_score' => 8,
                'markets' => ["market-{$id}_MATCH_ODDS" => ['1|0' => $runner]]];
            $events[500 + $id] = $this->betfair('Basketball', ['team1' => "Home $id", 'team2' => "Away $id", 'tournament' => 'NBA',
                'openTimestamp' => gmdate('c', time() - 600), 'markets' => [array_replace($runner, ['backOdds' => 1.9])]]);
            $scores[] = ['id' => $id, 'status' => ['type' => 'inprogress', 'code' => 13], 'homeScore' => ['current' => 15], 'awayScore' => ['current' => 8], 'changes' => ['changeTimestamp' => time()]];
        }
        Redis::setex('Basketball:matches', 600, json_encode($matches));
        app(BasketballMatchCache::class)->migrate();
        $this->assertTrue($this->sync('Basketball')->mergeBetfairWebSocketData($events, true));
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')['basketball'];
        $socket = Mockery::mock(WebsocketConnection::class);
        $socket->shouldReceive('sendText')->atLeast()->once();
        $subscriptions = [];
        (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['basketball', $config,
            ['type' => 'update', 'channel' => 'live-scores', 'data' => ['events' => $scores]], $socket, &$subscriptions]);
        $this->assertCount(27, $subscriptions);
        foreach (getInRedis('Basketball:matches') as $match) {
            $this->assertSame(15, $match['home_score']);
            $this->assertSame(1.9, $match['markets'][array_key_first($match['markets'])]['1|0']['backOdds']);
        }
        $this->assertDatabaseCount('basketball_matches', 27);
        $this->assertDatabaseCount('basketball_markets', 27);
        Http::assertNothingSent();
    }

    public function test_basketball_individual_cache_migrates_quotes_and_reads_only_requested_records(): void
    {
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'betfair_match_id' => '456',
            'team1' => 'Home', 'team2' => 'Away', 'tournament' => 'NBA', 'result_status' => 'Live', 'minutes_status' => '1st Quarter',
            'timestamp' => time(), 'data_sync_complete' => true, 'home_score' => 10, 'away_score' => 8,
            'markets' => ['m_MATCH_ODDS' => [['marketId' => 'm', 'marketType' => 'MATCH_ODDS', 'runnerId' => '1', 'runner' => 'Home',
                'backOdds' => 2.1, 'backSize' => 100, 'backOddsHistory' => [['timestamp' => time(), 'odds' => 2.1]]]]]];
        $other = array_replace($match, ['unique_key' => 'other', 'sportsApiPro_match_id' => '124']);
        $encoded = json_encode(['known' => $match, 'other' => $other]);
        Redis::setex('Basketball:matches', 600, $encoded);
        $cache = app(BasketballMatchCache::class);
        $this->assertFalse($cache->active());
        $this->assertSame(2, $cache->migrate()['matches']);
        $this->assertTrue($cache->active());
        $this->assertSame($encoded, Redis::get('Basketball:matches'));
        $manager = Redis::getFacadeRoot();
        Redis::shouldReceive('get')->with('Basketball:matches')->never();
        Redis::shouldReceive('get')->with('Basketball:matches:individual')->andReturn('1');
        Redis::shouldReceive('hmget')->andReturnUsing(static fn (...$arguments): mixed => $manager->hmget(...$arguments));
        Redis::shouldReceive('mget')->once()->with([$cache->recordKey('known')])->andReturnUsing(static fn (...$arguments): mixed => $manager->mget(...$arguments));
        try {
            $selected = getInRedis('Basketball:matches', matchIds: ['123']);
            $this->assertSame(['known' => $match], $selected);
        } finally {
            Redis::swap($manager);
        }
        $before = getInRedis('Basketball:matches', matchIds: ['123']);
        $score = $before;
        $score['known']['home_score'] = 12;
        storeInRedis('Basketball:matches', $score, 10, false, $before);
        $odds = $before;
        $odds['known']['markets']['m_MATCH_ODDS'][0]['backOdds'] = 1.9;
        storeInRedis('Basketball:matches', $odds, 10, false, $before);
        $after = getInRedis('Basketball:matches', matchIds: ['123']);
        $this->assertSame(12, $after['known']['home_score']);
        $this->assertSame(1.9, $after['known']['markets']['m_MATCH_ODDS'][0]['backOdds']);
        $this->assertSame(['other' => $other], getInRedis('Basketball:matches', matchIds: ['124']));
        $this->assertSame(0, $cache->migrate()['legacy_bytes']);
    }

    public function test_basketball_individual_page_loads_only_visible_page_and_backup_preserves_market_history(): void
    {
        $match = ['unique_key' => 'first', 'sportsApiPro_match_id' => '123', 'betfair_match_id' => '456',
            'team1' => 'Home', 'team2' => 'Away', 'tournament' => 'NBA', 'result_status' => 'Live', 'minutes_status' => '1st Quarter',
            'timestamp' => time() - 600, 'data_sync_complete' => true, 'home_score' => 10, 'away_score' => 8,
            'home_score_data' => ['current' => 10], 'away_score_data' => ['current' => 8],
            'markets' => ['m_MATCH_ODDS' => [['marketId' => 'm', 'marketType' => 'MATCH_ODDS', 'runnerId' => '1', 'runner' => 'Home',
                'backOdds' => 2.1, 'backSize' => 100, 'backOddsHistory' => [['timestamp' => time(), 'odds' => 2.1]]]]]];
        $old = array_replace($match, ['unique_key' => 'old', 'sportsApiPro_match_id' => '124', 'timestamp' => time() - 181 * 60]);
        $this->sync('Basketball')->persistMatches(['first' => $match, 'old' => $old]);
        Redis::setex('Basketball:matches', 600, json_encode(['first' => $match, 'old' => $old]));
        $cache = app(BasketballMatchCache::class);
        $cache->migrate();
        $request = Request::create('/', 'GET', ['type' => 'live', 'page' => 1, 'per_page' => 1]);
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        $manager = Redis::getFacadeRoot();
        Redis::shouldReceive('get')->with('Basketball:matches')->never();
        Redis::shouldReceive('get')->with('Basketball:matches:individual')->andReturn('1');
        Redis::shouldReceive('hgetall')->andReturnUsing(static fn (...$arguments): mixed => $manager->hgetall(...$arguments));
        Redis::shouldReceive('mget')->once()->with([$cache->recordKey('first')])->andReturnUsing(static fn (...$arguments): mixed => $manager->mget(...$arguments));
        try {
            $groups = app(BasketballController::class)->getBasketballMatches();
            $this->assertSame('first', $groups[0]['matches'][0]['unique_key']);
        } finally {
            Redis::swap($manager);
        }
        app(MatchBackup::class)->process('basketball');
        $after = getInRedis('Basketball:matches', matchIds: ['124']);
        $this->assertNotEmpty($after['old']['internal_backup']);
        $this->assertSame($old['markets'], $after['old']['markets']);
        $this->assertSame($old['home_score_data'], $after['old']['home_score_data']);
        $stored = BasketballMatch::query()->where('unique_key', 'old')->firstOrFail();
        $this->assertNotEmpty($stored->payload['internal_backup']);
        $this->assertSame($old['home_score_data'], $stored->payload['home_score_data']);
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function test_basketball_restores_market_history_in_batches_and_score_updates_do_not_rewrite_it(bool $live, bool $individual): void
    {
        $sync = $this->sync('Basketball');
        $start = time();
        $matches = [];
        $events = [];
        for ($id = 1; $id <= 12; $id++) {
            $runner = ['marketId' => "market-$id", 'marketType' => 'MATCH_ODDS', 'runnerId' => '1', 'runner' => "Home $id", 'handicap' => 0,
                'backOdds' => 2.1, 'currentBackOdds' => 2.1, 'backSize' => 100, 'layOdds' => 2.12, 'laySize' => 90,
                'monitoring_baseline_version' => 1, 'opening_odds_source' => 'first_observed',
                'initialBackOdds' => 2.1, 'initialBackOddsTimestamp' => $start - 60,
                'odds_history_version' => 1, 'backOddsHistory' => [['timestamp' => $start - 60, 'odds' => 2.1]]];
            $key = "basketball-$id";
            $matches[$key] = ['unique_key' => $key, 'sportsApiPro_match_id' => $id, 'betfair_match_id' => 500 + $id,
                'team1' => "Home $id", 'team2' => "Away $id", 'tournament' => 'NBA', 'timestamp' => $start,
                'result_status' => $live ? 'Live' : 'Prematch', 'minutes_status' => $live ? '1st quarter' : 'Prematch',
                'data_sync_complete' => true, 'home_score' => 20, 'away_score' => 18,
                'markets' => ["market-{$id}_MATCH_ODDS" => ['1|0' => $runner]]];
            $events[500 + $id] = $this->betfair('Basketball', ['team1' => "Home $id", 'team2' => "Away $id", 'tournament' => 'NBA',
                'openTimestamp' => gmdate('c', $start), 'markets' => [array_replace($runner, ['backOdds' => 2.0])]]);
        }
        $sync->persistMatches($matches);
        $this->assertDatabaseCount('basketball_matches', 12);
        $this->assertDatabaseCount('basketball_markets', 12);
        if ($individual) {
            app(BasketballMatchCache::class)->migrate();
        }
        $restored = (new ReflectionMethod($sync, 'readBetFairData'))->invoke($sync, ['liveMap' => $events], 'Basketball:matches', $live, 10);
        $this->assertCount(12, $restored);
        $cached = getInRedis('Basketball:matches');
        foreach ($matches as $key => $match) {
            $runner = $cached[$key]['markets'][array_key_first($cached[$key]['markets'])]['1|0'];
            $this->assertEquals([2.1, 2.0], array_column($runner['backOddsHistory'], 'odds'));
            $this->assertSame($match['sportsApiPro_match_id'], $cached[$key]['sportsApiPro_match_id']);
            $this->assertSame($match['home_score'], $cached[$key]['home_score']);
        }
        $beforeMarkets = DB::table('basketball_markets')->orderBy('selection_key')->get()->toJson();
        DB::enableQueryLog();
        try {
            $this->assertTrue($sync->mergeSportsWebSocketData('match:1', ['id' => 1, 'homeScore.current' => 42,
                'status.type' => 'inprogress', 'status.code' => 13]));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $after = getInRedis('Basketball:matches');
        $this->assertSame(42, $after['basketball-1']['home_score']);
        $this->assertSame($cached['basketball-12'], $after['basketball-12']);
        $this->assertSame($cached['basketball-1']['markets'], $after['basketball-1']['markets']);
        $this->assertSame([], array_values(array_filter($queries, static fn (array $query): bool => str_contains($query['query'], 'basketball_markets'))));
        $this->assertSame($beforeMarkets, DB::table('basketball_markets')->orderBy('selection_key')->get()->toJson());
    }

    public function test_individual_football_cache_drains_pending_odds_without_rewriting_the_global_snapshot(): void
    {
        config(['services.football_match_cache' => true, 'services.football_fixture_index' => true]);
        $now = time();
        $quote = $this->betfair('Football')['markets'][0];
        $quote['laySize'] = 600;
        $runner = updateOddsMonitoring($quote, [], $now - 120);
        $base = ['team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Test League',
            'timestamp' => $now + 3600, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch',
            'markets' => ['456_MATCH_ODDS' => ['11|0' => $runner]]];
        $matches = ['known' => $base + ['unique_key' => 'known', 'sportsApiPro_match_id' => 123, 'betfair_match_id' => '456'],
            'untouched' => array_replace($base, ['unique_key' => 'untouched', 'sportsApiPro_match_id' => 124, 'betfair_match_id' => '457'])];
        storeInRedis('Football:matches', $matches, 30, false, replace: true);
        $cache = app(FootballMatchCache::class);
        $cache->migrate();
        $legacy = Redis::get('Football:matches');
        $untouched = Redis::get($cache->recordKey('untouched'));
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now, 'session' => 10]);
        Cache::store('redis')->put('Betfair:racing:feed:prematch', ['state' => 'live', 'at' => $now]);
        $quote = array_replace($quote, ['backOdds' => 2.1, 'layOdds' => 2.12, 'liquidity_session' => 10, 'liquidity_feed' => 'prematch']);
        $event = $this->betfair('Football', ['openTimestamp' => gmdate('c', $now + 3600), 'markets' => [$quote]]);
        $pending = app(BetfairPendingOdds::class);
        $pending->put('football', 'prematch', '456', $event, 1, microtime(true));

        (new DrainBetfairOdds('football'))->handle($pending, app(ListenBetfairOdds::class));

        $this->assertSame(0, $pending->status('football')['pending_events']);
        $updated = $cache->read(null, ['known'])['known']['markets']['456_MATCH_ODDS']['11|0'];
        $this->assertSame(2.1, $updated['backOdds']);
        $this->assertSame(10, $updated['liquidity_session']);
        $this->assertSame($legacy, Redis::get('Football:matches'));
        $this->assertSame($untouched, Redis::get($cache->recordKey('untouched')));
        $this->assertNotNull(Cache::store('redis')->get('Betfair:processing:football'));
    }

    public function test_legacy_liquidity_index_filters_before_pagination_and_repairs_old_metadata_without_extending_ttl(): void
    {
        config(['services.football_fixture_index' => true, 'services.football_match_cache' => false]);
        $quote = $this->betfair('Football')['markets'][0];
        $valid = updateOddsMonitoring(array_replace($quote, ['laySize' => 600]), [], microtime(true));
        $thin = updateOddsMonitoring(array_replace($quote, ['laySize' => 1]), [], microtime(true));
        $base = ['team1' => 'Home Alpha', 'team2' => 'Away Beta', 'betfair_match_id' => '456',
            'timestamp' => time() + 3600, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch',
            'tournament' => 'Premier League', 'tournament_country' => 'England'];
        $matches = [];
        for ($id = 1; $id <= 60; $id++) {
            $matches['thin-'.$id] = $base + ['unique_key' => 'thin-'.$id, 'sportsApiPro_match_id' => $id,
                'markets' => ['456_MATCH_ODDS' => ['11|0' => $thin]]];
        }
        $matches['valid'] = $base + ['unique_key' => 'valid', 'sportsApiPro_match_id' => 999,
            'markets' => ['456_MATCH_ODDS' => ['11|0' => $valid]]];
        storeInRedis('Football:matches', $matches, 30, false, replace: true);
        $before = json_decode(Redis::get('Football:matches'), true);
        $expiry = Redis::eval("return redis.call('PEXPIRETIME', KEYS[1])", 1, 'Football:matches');
        $legacyIndex = getInRedis('Football:matches', fixtureIndex: true, marketActivityIndex: true);
        unset($legacyIndex['market_activity_liquidity'], $legacyIndex['marker']);
        foreach ($legacyIndex['matches'] as &$entry) {
            unset($entry['_market_activity_books']);
        }
        unset($entry);
        $encoded = json_encode($legacyIndex, JSON_THROW_ON_ERROR);
        $marker = "\n".strtr(str_pad(decbin(hexdec(substr(hash('sha256', $encoded), 0, 15))), 64, '0', STR_PAD_LEFT), '01', " \t")."\n";
        $oldPayload = substr(Redis::get('Football:matches'), 0, -66).$marker;
        $oldMetadata = substr_replace($encoded, ',"marker":'.json_encode($marker).'}', -1);
        Redis::eval('redis.call("SET", KEYS[1], ARGV[1], "KEEPTTL"); redis.call("SET", KEYS[2], ARGV[2], "KEEPTTL"); return 1', 2,
            'Football:matches', 'Football:matches:fixtures', $oldPayload, $oldMetadata);
        $this->assertNotNull(getInRedis('Football:matches', fixtureIndex: true, marketActivityIndex: true));

        $this->artisan('football:cache-migrate', ['--refresh-index' => true])->assertSuccessful();

        $this->assertSame($before, json_decode(Redis::get('Football:matches'), true));
        $this->assertSame($expiry, Redis::eval("return redis.call('PEXPIRETIME', KEYS[1])", 1, 'Football:matches'));
        $index = getInRedis('Football:matches', fixtureIndex: true, marketActivityIndex: true);
        $this->assertSame(1, $index['market_activity_liquidity']);
        $this->assertCount(61, $index['matches']);
        $this->assertArrayHasKey('_market_activity_books', $index['matches']['valid']);
        $this->app->instance('request', Request::create('/football/market-activity', 'GET', ['per_page' => 1]));
        $controller = app(FootballController::class);
        $rows = $controller->getMarketActivites();
        $this->assertSame(['valid'], array_column($rows, 'streamMatchKey'));
        $this->assertFalse((new \ReflectionProperty($controller, 'marketActivityHasMore'))->getValue($controller));
    }

    public function test_indexed_snapshot_repair_does_not_overwrite_a_concurrent_cache_update(): void
    {
        config(['services.football_fixture_index' => true]);
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'team1' => 'Home', 'team2' => 'Away',
            'tournament' => 'Premier League', 'tournament_country' => 'England', 'result_status' => 'Live', 'timestamp' => time(), 'home_score' => 0];
        storeInRedis('Football:matches', ['known' => $match], 2, false, replace: true);
        $stale = Redis::get('Football:matches');
        $newer = array_replace($match, ['home_score' => 2]);
        storeInRedis('Football:matches', ['known' => $newer], 2, false, replace: true);
        $before = Redis::get('Football:matches');
        storeInRedis('Football:matches', ['known' => $match], mergeLifecycle: false, replace: true, expectedSnapshot: $stale);
        $this->assertSame($before, Redis::get('Football:matches'));
        $index = getInRedis('Football:matches', fixtureIndex: true);
        $this->assertNotNull($index);
        $selected = getInRedis('Football:matches', readOnly: true, matchIds: ['123'], snapshot: $index);
        $this->assertSame(2, $selected['known']['home_score']);
    }

    public function test_full_timeline_repair_keeps_the_fixture_index_valid_and_preserves_cache_ttl(): void
    {
        config(['services.football_fixture_index' => true]);
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'betfair_match_id' => '456',
            'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Premier League', 'tournament_country' => 'England',
            'result_status' => 'Live', 'minutes_status' => '1st half', 'timestamp' => time() - 1200,
            'current_period_start_timestamp' => time() - 1200, 'home_score' => 1, 'away_score' => 0, 'markets' => []];
        storeInRedis('Football:matches', ['known' => $match], 2, false, replace: true);
        $this->assertNotNull(getInRedis('Football:matches', fixtureIndex: true));
        $sync = $this->sync('Football');
        $sync->storeTimeline($match, 'match:123:incidents', ['incidents' => [
            ['id' => 'goal-1', 'incidentType' => 'goal', 'time' => 10, 'isHome' => true, 'homeScore' => 1, 'awayScore' => 0],
        ]], 'snapshot');
        $repaired = getInRedis('Football:matches');
        $index = getInRedis('Football:matches', fixtureIndex: true);
        $this->assertNotNull($index);
        $selected = getInRedis('Football:matches', readOnly: true, matchIds: ['123'], snapshot: $index);
        $this->assertSame($repaired['known']['timeline'], $selected['known']['timeline']);
        $this->assertSame(['goal-1'], array_column($selected['known']['timeline']['home_goals'], 'id'));
        $this->assertGreaterThan(0, Redis::ttl('Football:matches'));
        $this->assertLessThanOrEqual(120, Redis::ttl('Football:matches'));
        $this->assertLessThanOrEqual(20, abs(Redis::pttl('Football:matches') - Redis::pttl('Football:matches:fixtures')));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_provider_recheck_preserves_other_matches_and_updates_only_target_health(bool $indexed): void
    {
        config(['services.football_fixture_index' => $indexed]);
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'betfair_match_id' => '456',
            'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Premier League', 'tournament_country' => 'England',
            'result_status' => 'Live', 'minutes_status' => '1st half', 'timestamp' => time() - 600, 'markets' => []];
        $other = array_replace($match, ['unique_key' => 'other', 'sportsApiPro_match_id' => '124']);
        storeInRedis('Football:matches', ['known' => $match, 'other' => $other], 30, false);
        $before = getInRedis('Football:matches', readOnly: true);
        $backup = app(MatchBackup::class);
        $this->assertTrue($backup->recordRecheck('football', '123', null));
        $pending = getInRedis('Football:matches', readOnly: true);
        $this->assertGreaterThan(time(), $pending['known']['provider_lifecycle']['recheck_until']);
        $this->assertTrue($backup->recordRecheck('football', '123', false));
        $failed = getInRedis('Football:matches', readOnly: true);
        $this->assertSame(1, $failed['known']['provider_lifecycle']['failed_checks']);
        $this->assertArrayNotHasKey('recheck_until', $failed['known']['provider_lifecycle']);
        $this->assertTrue($backup->recordRecheck('football', '123', true));
        $after = getInRedis('Football:matches', readOnly: true);
        $this->assertSame(0, $after['known']['provider_lifecycle']['failed_checks']);
        $this->assertSame($before['other'], $after['other']);
        $this->assertFalse($backup->recordRecheck('football', '999', false));
        $this->assertSame($after, getInRedis('Football:matches', readOnly: true));
    }

    public function test_indexed_watchdog_reconciles_one_match_without_changing_other_scores_or_prices(): void
    {
        config(['services.football_fixture_index' => true]);
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'betfair_match_id' => '456',
            'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Premier League', 'tournament_country' => 'England',
            'result_status' => 'Live', 'minutes_status' => '1st half', 'timestamp' => time() - 1800,
            'current_period_start_timestamp' => time() - 1800, 'home_score' => 0, 'away_score' => 0,
            'markets' => ['winner' => [['marketId' => 'm1', 'marketType' => 'MATCH_ODDS', 'runner' => 'Home Alpha', 'backOdds' => 2.1]]]];
        $other = array_replace($match, ['unique_key' => 'other', 'sportsApiPro_match_id' => '124', 'betfair_match_id' => '457']);
        storeInRedis('Football:matches', ['known' => $match, 'other' => $other], 30, false);
        $before = getInRedis('Football:matches', readOnly: true);
        $event = $this->sportsEvent(['id' => 123, 'status' => ['type' => 'inprogress', 'code' => 6], 'homeScore' => ['current' => 1],
            'startTimestamp' => $match['timestamp'], 'changes' => ['changeTimestamp' => time()]]);
        $delegate = Mockery::mock(DelegateHttpClient::class);
        $delegate->shouldReceive('request')->once()->andReturnUsing(static fn ($request) => new \Amp\Http\Client\Response(
            '1.1', 200, 'OK', ['content-type' => 'application/json'], json_encode(['event' => $event]), $request,
        ));
        $client = new HttpClient($delegate, []);
        $socket = Mockery::mock(WebsocketConnection::class);
        $socket->shouldReceive('sendText')->atLeast()->once();
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')['football'];
        $subscriptions = ['123' => ['last_frame_at' => 0, 'last_reconciled_at' => 0, 'reconciling' => false],
            '124' => ['last_frame_at' => time(), 'last_reconciled_at' => time(), 'reconciling' => false]];
        $cancellation = new NullCancellation;
        (new ReflectionMethod($listener, 'refreshMatchSubscriptions'))->invokeArgs($listener, ['football', $config, 'test-key', $socket, $client, &$subscriptions, $cancellation]);
        $after = getInRedis('Football:matches', readOnly: true);
        $this->assertSame(1, $after['known']['home_score']);
        $this->assertSame($before['known']['markets'], $after['known']['markets']);
        $this->assertSame($before['other'], $after['other']);
        $this->assertFalse($subscriptions['123']['reconciling']);
        $this->assertGreaterThan(0, $subscriptions['123']['last_frame_at']);
        Event::assertDispatched(FootballSportsScoreUpdated::class);
    }

    public function test_football_subscription_watchdog_reads_metadata_without_loading_market_histories(): void
    {
        config(['services.football_fixture_index' => true]);
        $base = ['unique_key' => 'live', 'sportsApiPro_match_id' => '123', 'betfair_match_id' => '456',
            'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Premier League', 'tournament_country' => 'England',
            'result_status' => 'Live', 'minutes_status' => '1st half', 'timestamp' => time() - 600,
            'data_sync_complete' => false, 'markets' => []];
        $matches = ['live' => $base,
            'prematch' => array_replace($base, ['unique_key' => 'prematch', 'sportsApiPro_match_id' => '124', 'result_status' => 'Prematch']),
            'finished' => array_replace($base, ['unique_key' => 'finished', 'sportsApiPro_match_id' => '125', 'result_status' => 'Finished']),
            'backup' => array_replace($base, ['unique_key' => 'backup', 'sportsApiPro_match_id' => '126', 'result_status' => 'Prematch', 'internal_backup' => ['since' => time()]]),
        ];
        storeInRedis('Football:matches', $matches, 30, false, replace: true);
        $index = getInRedis('Football:matches', fixtureIndex: true);
        $this->assertNotNull($index);
        $listener = app(ListenSportsApiPro::class);
        $method = new ReflectionMethod($listener, 'syncedMatchIds');
        $manager = Redis::getFacadeRoot();
        Redis::shouldReceive('get')->with('Football:matches')->never();
        Redis::shouldReceive('get')->with('Football:matches:fixtures')->andReturn(json_encode($index));
        Redis::shouldReceive('getrange')->andReturnUsing(static fn (...$arguments): mixed => $manager->getrange(...$arguments));
        try {
            $this->assertSame([123 => true, 126 => 'backup'], $method->invoke($listener, 'Football:matches'));
            $this->assertSame([126 => 'backup'], $method->invoke($listener, 'Football:matches', ['126']));
            $this->assertSame([123 => true], $method->invoke($listener, 'Football:matches', ['123'], ['live' => $base]));
        } finally {
            Redis::swap($manager);
        }
        Http::assertNothingSent();
    }

    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function test_betfair_updates_keep_other_fixtures_and_odds_history_intact(bool $indexed, bool $live): void
    {
        config(['services.football_fixture_index' => $indexed]);
        $now = time();
        $runner = ['marketId' => 'market-1', 'marketType' => 'MATCH_ODDS', 'runnerId' => '1', 'runner' => 'Home Alpha',
            'backOdds' => 2.1, 'currentBackOdds' => 2.1, 'backSize' => 100, 'layOdds' => 2.12, 'laySize' => 90,
            'monitoring_baseline_version' => 1, 'opening_odds_source' => 'first_observed',
            'initialBackOdds' => 2.1, 'initialBackOddsTimestamp' => $now - 60,
            'odds_history_version' => 1, 'backOddsHistory' => [['timestamp' => $now - 60, 'odds' => 2.1]]];
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'betfair_match_id' => '456',
            'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Premier League', 'tournament_country' => 'England',
            'result_status' => $live ? 'Live' : 'Prematch', 'minutes_status' => $live ? 'Half Time' : 'Prematch',
            'home_score' => 0, 'away_score' => 0, 'data_sync_complete' => true, 'timestamp' => $now + 3600,
            'markets' => ['market-1_MATCH_ODDS' => ['1|0' => $runner]]];
        $other = array_replace($match, ['unique_key' => 'other', 'sportsApiPro_match_id' => '124', 'betfair_match_id' => '457']);
        $finished = array_replace($match, ['unique_key' => 'finished', 'sportsApiPro_match_id' => '125',
            'betfair_match_id' => '458', 'result_status' => 'Finished', 'minutes_status' => 'Finished']);
        storeInRedis('Football:matches', ['known' => $match, 'other' => $other, 'finished' => $finished], 30, false, replace: true);
        $before = getInRedis('Football:matches', readOnly: true);
        $event = ['markets' => [array_replace($runner, ['backOdds' => 1.9, 'backSize' => 80, 'layOdds' => 1.91, 'laySize' => 120])],
            '_liquidity_feed' => $live ? 'live' : 'prematch', '_liquidity_session' => 10];
        $listener = app(ListenBetfairOdds::class);
        $this->assertTrue((new ReflectionMethod($listener, 'updateFootballCache'))->invoke($listener, ['456' => $event, '458' => $event], $live));
        $after = getInRedis('Football:matches', readOnly: true);
        $this->assertSame(array_diff_key($before['other'], ['timeline' => true]), array_diff_key($after['other'], ['timeline' => true]));
        $this->assertSame(array_diff_key($before['finished'], ['timeline' => true]), array_diff_key($after['finished'], ['timeline' => true]));
        $updated = $after['known']['markets']['market-1_MATCH_ODDS']['1|0'];
        $this->assertSame(1.9, $updated['backOdds']);
        $this->assertSame(80, $updated['backSize']);
        $this->assertSame(120, $updated['laySize']);
        $this->assertSame(2.1, $updated['initialBackOdds']);
        $this->assertSame([2.1, 1.9], array_column($updated['backOddsHistory'], 'odds'));
        $this->assertSame($match['result_status'], $after['known']['result_status']);
        $this->assertDatabaseHas('football_markets', ['football_match_unique_key' => 'known', 'current_back_odds' => 1.9, 'back_size' => 80]);
        if ($indexed) {
            $this->assertNotNull(getInRedis('Football:matches', fixtureIndex: true));
        }
    }

    public function test_betfair_large_snapshot_updates_every_event_across_batches(): void
    {
        config(['services.football_fixture_index' => true]);
        $matches = [];
        $events = [];
        for ($id = 1; $id <= 27; $id++) {
            $runner = ['marketId' => "market-$id", 'marketType' => 'MATCH_ODDS', 'runnerId' => '1',
                'runner' => "Home $id", 'backOdds' => 2.1, 'backSize' => 100, 'layOdds' => 2.12, 'laySize' => 90];
            $matches["fixture-$id"] = ['unique_key' => "fixture-$id", 'sportsApiPro_match_id' => $id, 'betfair_match_id' => $id,
                'team1' => "Home $id", 'team2' => "Away $id", 'tournament' => 'Premier League', 'tournament_country' => 'England',
                'result_status' => 'Live', 'minutes_status' => '1st half', 'data_sync_complete' => true,
                'timestamp' => time() - 600, 'markets' => ["market-{$id}_MATCH_ODDS" => ['1|0' => $runner]]];
            $events[$id] = ['markets' => [array_replace($runner, ['backOdds' => 1.9])]];
        }
        storeInRedis('Football:matches', $matches, 30, false, replace: true);
        $listener = app(ListenBetfairOdds::class);
        $this->assertTrue((new ReflectionMethod($listener, 'updateFootballCache'))->invoke($listener, $events, true));
        $after = getInRedis('Football:matches', readOnly: true);
        $this->assertCount(27, $after);
        foreach ($after as $match) {
            $this->assertSame(1.9, $match['markets'][array_key_first($match['markets'])]['1|0']['backOdds']);
        }
        $this->assertDatabaseCount('football_matches', 27);
        $this->assertDatabaseCount('football_markets', 27);
    }

    public function test_football_state_persistence_preserves_exchange_markets_without_loading_them(): void
    {
        $sync = $this->sync('Football');
        $matches = [];
        for ($id = 1; $id <= 12; $id++) {
            $key = "fixture-$id";
            $matches[$key] = ['unique_key' => $key, 'sportsApiPro_match_id' => $id,
                'team1' => "Home $id", 'team2' => "Away $id", 'tournament' => 'Test League',
                'timestamp' => time() + 3600, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch',
                'markets' => ['winner' => [['marketId' => "market-$id", 'marketType' => 'MATCH_ODDS',
                    'runnerId' => $id, 'runner' => "Home $id", 'backOdds' => 2.1, 'backSize' => 100]]]];
        }
        $sync->persistOddsSnapshots($matches);
        $this->assertDatabaseCount('football_matches', 12);
        $this->assertDatabaseCount('football_markets', 12);
        $before = DB::table('football_markets')->orderBy('selection_key')->get()->toJson();
        foreach ($matches as &$match) {
            $match['home_score'] = 1;
            $match['markets'] = [];
        }
        unset($match);
        DB::enableQueryLog();
        try {
            (new ReflectionMethod($sync, 'storeMatchesInDatabase'))->invoke($sync, $matches, false);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertSame([], array_values(array_filter($queries, static fn (array $query): bool => str_contains($query['query'], 'football_markets'))));
        $this->assertSame($before, DB::table('football_markets')->orderBy('selection_key')->get()->toJson());
        foreach (FootballMatch::all() as $match) {
            $this->assertSame(1, $match->payload['home_score']);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_football_sync_restores_future_fixtures_in_batches_and_preserves_quotes(bool $indexed): void
    {
        config(['services.football_fixture_index' => $indexed]);
        $sync = $this->sync('Football');
        $matches = [];
        for ($id = 1; $id <= 12; $id++) {
            $key = "fixture-$id";
            $matches[$key] = ['unique_key' => $key, 'sportsApiPro_match_id' => $id,
                'team1' => "Home $id", 'team2' => "Away $id", 'tournament' => 'Premier League', 'tournament_country' => 'England',
                'timestamp' => time() + 3600 + $id, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch',
                'markets' => ['winner' => [['marketId' => "market-$id", 'marketType' => 'MATCH_ODDS',
                    'runnerId' => $id, 'runner' => "Home $id", 'backOdds' => 2.1, 'backSize' => 100]]]];
        }
        $sync->persistOddsSnapshots($matches);
        storeInRedis('Football:matches', ['fixture-1' => $matches['fixture-1']], 30, false, replace: true);
        $event = $this->sportsEvent(['id' => 1, 'homeTeam' => ['name' => 'Renamed Home'],
            'awayTeam' => ['name' => 'Renamed Away'], 'startTimestamp' => $matches['fixture-1']['timestamp'],
            'tournament' => ['name' => 'Premier League', 'category' => ['name' => 'England']]]);
        $updated = (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$event]], 'Football:matches', false, 30);
        $after = getInRedis('Football:matches', readOnly: true);
        $this->assertCount(12, $after);
        $this->assertCount(12, $updated);
        foreach ($matches as $key => $match) {
            $this->assertSame(2.1, $after[$key]['markets'][array_key_first($after[$key]['markets'])][0]['backOdds']);
            $this->assertSame($match['sportsApiPro_match_id'], (int) $after[$key]['sportsApiPro_match_id']);
        }
        $event['status'] = ['code' => 7, 'type' => 'inprogress'];
        $event['homeScore'] = ['current' => 1];
        $event['startTimestamp'] -= 7200;
        $updated = (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$event]], 'Football:matches', true, 10);
        $after = getInRedis('Football:matches', readOnly: true);
        $this->assertCount(1, $updated);
        $this->assertCount(12, $after);
        $this->assertSame('Live', $after['fixture-1']['result_status']);
        $this->assertSame(1, $after['fixture-1']['home_score']);
        $this->assertSame(2.1, $after['fixture-1']['markets'][array_key_first($after['fixture-1']['markets'])][0]['backOdds']);
        $this->assertSame('Prematch', $after['fixture-12']['result_status']);
    }

    public function test_horse_estimated_pressure_counts_only_websocket_reductions_and_resets_after_suspension(): void
    {
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time(), 'session' => 10]);
        Cache::store('redis')->put('Betfair:racing:feed:horse_prematch', ['state' => 'live', 'at' => time()]);
        $sync = $this->sync('HorseRacing');
        $fixture = $this->betfair('HorseRacing', ['openTimestamp' => gmdate('c', time() + 240)]);
        $fixture['markets'][0] = array_replace($fixture['markets'][0], ['liquidity_session' => 10, 'liquidity_feed' => 'horse_prematch', 'backSize' => 10000, 'laySize' => 10000]);
        $sync->mergeBetfairWebSocketData(['456' => $fixture]);
        $fixture['markets'][0] = array_replace($fixture['markets'][0], ['backSize' => 2000, 'laySize' => 7000, 'backOdds' => 1.99]);
        $sync->mergeBetfairWebSocketData(['456' => $fixture]);
        $runner = array_values(getInRedis('HorseRacing:matches'))[0]['markets']['456_WIN']['11|0'];
        $this->assertSame(8000.0, (float) $runner['_estimated_pressure']['total']['back_activity']);
        $this->assertSame(0.0, (float) $runner['_estimated_pressure']['total']['lay_activity']);
        $fixture['markets'][0] = array_replace($fixture['markets'][0], ['laySize' => 4000, 'backOdds' => 2.0, 'layOdds' => 2.03]);
        $sync->mergeBetfairWebSocketData(['456' => $fixture]);
        $runner = array_values(getInRedis('HorseRacing:matches'))[0]['markets']['456_WIN']['11|0'];
        $this->assertSame(3000.0, (float) $runner['_estimated_pressure']['total']['lay_activity']);
        $rest = $fixture;
        unset($rest['markets'][0]['liquidity_session'], $rest['markets'][0]['liquidity_feed']);
        $rest['markets'][0]['backSize'] = 777;
        $sync->mergeBetfairWebSocketData(['456' => $rest]);
        $after = array_values(getInRedis('HorseRacing:matches'))[0]['markets']['456_WIN']['11|0'];
        $this->assertSame($runner['_estimated_pressure'], $after['_estimated_pressure']);
        $fixture['markets'][0]['backSize'] = 1000;
        $fixture['markets'][0]['backOdds'] = 1.99;
        $sync->mergeBetfairWebSocketData(['456' => $fixture]);
        $after = array_values(getInRedis('HorseRacing:matches'))[0]['markets']['456_WIN']['11|0'];
        $this->assertSame(9000.0, (float) $after['_estimated_pressure']['total']['back_activity']);
        $sync->mergeBetfairWebSocketData(['456' => ['win_market_status' => 'SUSPENDED']]);
        $sync->mergeBetfairWebSocketData(['456' => $fixture]);
        $after = array_values(getInRedis('HorseRacing:matches'))[0]['markets']['456_WIN']['11|0'];
        $this->assertSame(0, $after['_estimated_pressure']['total']['observations']);
    }

    #[DataProvider('racingSports')]
    public function test_racing_rest_refresh_preserves_only_confirmed_unchanged_session(string $prefix): void
    {
        $feed = $prefix === 'HorseRacing' ? 'horse_prematch' : 'greyhounds';
        $sync = $this->sync($prefix);
        $payload = $this->betfair($prefix);
        $payload['markets'][0] += ['liquidity_session' => 10, 'liquidity_feed' => $feed];
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time(), 'session' => 10]);
        Cache::store('redis')->put('Betfair:racing:feed:'.$feed, ['state' => 'live', 'at' => time()]);
        $sync->mergeBetfairWebSocketData(['456' => $payload]);
        unset($payload['markets'][0]['liquidity_session'], $payload['markets'][0]['liquidity_feed']);
        $payload['markets'][] = ['runnerId' => 'incomplete'];
        $sync->mergeBetfairWebSocketData(['456' => $payload]);
        $match = array_values(getInRedis($prefix.':matches'))[0];
        $this->assertSame(10, $match['markets']['456_WIN']['11|0']['liquidity_session']);
        $payload['markets'][0]['backSize'] = 101;
        $sync->mergeBetfairWebSocketData(['456' => $payload]);
        $match = array_values(getInRedis($prefix.':matches'))[0];
        $this->assertArrayNotHasKey('liquidity_session', $match['markets']['456_WIN']['11|0']);
    }

    #[DataProvider('allSports')]
    public function test_individual_cache_filters_before_pagination_and_preserves_all_books(string $prefix): void
    {
        $sport = strtolower($prefix);
        config(['services.'.$sport.'_match_cache' => true]);
        $now = time();
        $quote = $this->betfair($prefix)['markets'][0] + ['liquidity_updated_at' => $now];
        $quote['laySize'] = 600;
        $feed = match ($prefix) {
            'HorseRacing' => 'horse_prematch', 'Greyhounds' => 'greyhounds', default => 'prematch'
        };
        $quote['liquidity_updated_at'] = $now - 600;
        $quote['liquidity_session'] = 10;
        $quote['liquidity_feed'] = $feed;
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now, 'session' => 10]);
        Cache::store('redis')->put('Betfair:racing:feed:'.$feed, ['state' => 'live', 'at' => $now]);
        $type = $quote['marketType'];
        $base = ['team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Test League', 'timestamp' => $now + 120,
            'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'betfair_match_id' => '456', 'data_sync_complete' => true,
            'markets' => ['456_'.$type => ['11|0' => $quote]]];
        $matches = [];
        for ($i = 0; $i < 25; $i++) {
            $matches['thin-'.$i] = array_replace_recursive($base, ['unique_key' => 'thin-'.$i, 'betfair_match_id' => (string) (1000 + $i), 'team1' => 'Thin '.$i, 'timestamp' => $now + 120 + $i, 'markets' => ['456_'.$type => ['11|0' => ['laySize' => 1]]]]);
        }
        $matches['healthy'] = array_replace($base, ['unique_key' => 'healthy', 'timestamp' => $now + 180]);
        if (! in_array($prefix, ['HorseRacing', 'Greyhounds'], true)) {
            $matches['healthy']['markets']['457_'.$type] = ['11|0' => array_replace($quote, ['marketId' => '457'])];
        }
        Redis::setex($prefix.':matches', 600, json_encode($matches, JSON_THROW_ON_ERROR));
        $cache = sportsMatchRecordCache($prefix.':matches', activeOnly: false);
        $cache->migrate();
        $before = $cache->read(null, ['healthy'])['healthy']['markets'];
        $this->app->instance('request', Request::create('/'.$sport.'/market-activity', 'GET', ['per_page' => 1]));
        $controller = app('App\\Http\\Controllers\\Users\\'.$prefix.'\\'.$prefix.'Controller');
        $rows = $controller->getMarketActivites();
        $this->assertCount(1, $rows);
        $this->assertSame('healthy', $rows[0]['streamMatchKey'] ?? $rows[0]['unique_key']);
        $racing = in_array($prefix, ['HorseRacing', 'Greyhounds'], true);
        $flag = $racing ? $sport.'HasMore' : 'marketActivityHasMore';
        $this->assertSame(! $racing, (new \ReflectionProperty($controller, $flag))->getValue($controller));
        $this->assertSame($before, $cache->read(null, ['healthy'])['healthy']['markets']);
        $index = $cache->index(ordered: false);
        $this->assertArrayHasKey('_market_activity_books', $index['matches']['healthy']);
        $request = request();
        $request->merge(['page' => 2]);
        $second = $controller->getMarketActivites();
        $this->assertCount($racing ? 0 : 1, $second);
        if (! $racing) {
            $this->assertNotSame($rows[0]['streamMarketKey'], $second[0]['streamMarketKey']);
        }
        $this->assertFalse((new \ReflectionProperty($controller, $flag))->getValue($controller));
        $request->merge(['page' => 1]);
        Cache::store('redis')->put('Betfair:racing:feed:'.$feed, ['state' => 'stale', 'at' => $now]);
        $this->assertSame([], $controller->getMarketActivites());
        Cache::store('redis')->put('Betfair:racing:feed:'.$feed, ['state' => 'live', 'at' => $now]);
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now, 'session' => 11]);
        $this->assertSame([], $controller->getMarketActivites());
        foreach ($matches['healthy']['markets'] as &$runners) {
            foreach ($runners as &$runner) {
                $runner['liquidity_session'] = 11;
            }
            unset($runner);
        }
        unset($runners);
        $cache->store(['healthy' => $matches['healthy']], 30, false, []);
        $cache->releaseReadSnapshot();
        $this->assertCount(1, $controller->getMarketActivites());
    }

    public static function restContinuityCases(): array
    {
        $cases = [];
        foreach (['Football', 'Cricket', 'IceHockey', 'AmericanFootball', 'Baseball', 'Basketball', 'Tennis'] as $prefix) {
            foreach (['size', 'membership', 'session', 'disconnected'] as $change) {
                $cases[$prefix.' '.$change] = [$prefix, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('restContinuityCases')]
    public function test_rest_sync_preserves_only_unchanged_books_from_the_current_live_session(string $prefix, string $change): void
    {
        $sync = $this->sync($prefix);
        $now = time();
        $quote = $this->betfair($prefix)['markets'][0];
        $quote['laySize'] = 600;
        $runner = updateOddsMonitoring($quote + ['liquidity_session' => 10, 'liquidity_feed' => 'prematch'], [], $now - 600);
        $match = ['unique_key' => 'quiet-book', 'sportsApiPro_match_id' => 123, 'betfair_match_id' => '456',
            'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Test League',
            'timestamp' => $now + 60, 'result_status' => 'Prematch',
            'markets' => ['456_MATCH_ODDS' => ['11|0' => $runner]]];
        storeInRedis($prefix.':matches', ['quiet-book' => $match], 30, false, replace: true);
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => $now, 'session' => 10]);
        Cache::store('redis')->put('Betfair:racing:feed:prematch', ['state' => 'live', 'at' => $now]);
        $method = new ReflectionMethod($sync, 'readBetFairData');
        $payload = $this->betfair($prefix, ['openTimestamp' => gmdate('c', $now + 60), 'markets' => [$quote]]);
        $method->invoke($sync, ['liveMap' => ['456' => $payload]], $prefix.':matches', false, 30);
        $after = getInRedis($prefix.':matches', readOnly: true)['quiet-book']['markets']['456_MATCH_ODDS']['11|0'];
        $this->assertSame(10, $after['liquidity_session']);
        $this->assertSame('prematch', $after['liquidity_feed']);

        if ($change === 'size') {
            $payload['markets'][0]['laySize'] = 601;
        } elseif ($change === 'membership') {
            $payload['markets'][] = array_replace($quote, ['runnerId' => '12', 'runner' => 'Away Beta']);
        } else {
            Cache::store('redis')->put('Betfair:racing:connection', ['state' => $change === 'disconnected' ? 'disconnected' : 'connected', 'at' => $now, 'session' => 11]);
        }
        $method->invoke($sync, ['liveMap' => ['456' => $payload]], $prefix.':matches', false, 30);
        $changed = getInRedis($prefix.':matches', readOnly: true)['quiet-book']['markets']['456_MATCH_ODDS']['11|0'];
        $this->assertArrayNotHasKey('liquidity_session', $changed);
        $this->assertSame($change === 'size' ? 601.0 : 600.0, (float) $changed['laySize']);
    }

    public function test_indexed_pinnacle_merge_preserves_unrelated_fixtures_and_exchange_prices(): void
    {
        config(['services.football_fixture_index' => true]);
        $sync = $this->sync('Football');
        $kickoff = time() + 3600;
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'team1' => 'Home Alpha', 'team2' => 'Away Beta',
            'tournament' => 'Premier League', 'tournament_country' => 'England', 'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'timestamp' => $kickoff,
            'markets' => ['winner' => [['marketId' => '123', 'marketType' => 'MATCH_ODDS', 'runnerId' => '1',
                'runner' => 'Home Alpha', 'backOdds' => 2.1, 'backSize' => 100]]]];
        $other = array_replace($match, ['unique_key' => 'other', 'sportsApiPro_match_id' => '124', 'timestamp' => $kickoff + 7200]);
        storeInRedis('Football:matches', ['known' => $match, 'other' => $other], 30, false, replace: true);
        $before = getInRedis('Football:matches', readOnly: true);
        $this->assertNotNull(getInRedis('Football:matches', fixtureIndex: true));
        DB::enableQueryLog();
        try {
            $this->assertTrue($sync->mergePinnacleDrops([['sport' => 'soccer', 'is_live' => false, 'id' => 'p-123',
                'alerted' => time(), 'starts' => $kickoff, 'home' => 'Home Alpha', 'away' => 'Away Beta',
                'sect' => 'Moneyline', 'outcome' => 'Home', 'period' => 0, 'from_price' => 2.0, 'to_price' => 1.8]]));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $after = getInRedis('Football:matches', readOnly: true);
        $this->assertSame($before['other'], $after['other']);
        $this->assertSame($before['known']['markets'], $after['known']['markets']);
        $this->assertSame(1.8, array_values($after['known']['pinnacle_markets'])[0]['current_odds']);
        $this->assertSame([], array_values(array_filter($queries, static fn (array $query): bool => str_contains($query['query'], 'football_markets'))));
        $this->assertDatabaseHas('football_matches', ['unique_key' => 'known']);
    }

    public function test_football_provider_name_changes_reuse_existing_ids_and_keys(): void
    {
        $sync = $this->sync('Football');
        $sports = new ReflectionMethod($sync, 'readsportApiData');
        $betfair = new ReflectionMethod($sync, 'readBetFairData');
        $event = $this->sportsEvent(['homeTeam' => ['name' => 'Red Star FC'], 'awayTeam' => ['name' => 'Nancy']]);
        $sports->invoke($sync, ['events' => [$event]], 'Football:matches', false, 10);
        $originalKey = array_key_first(getInRedis('Football:matches'));
        $betfairFixture = $this->betfair('Football', ['team1' => 'Red Star', 'team2' => 'Nancy', 'openTimestamp' => gmdate('c', $event['startTimestamp'])]);

        $betfair->invoke($sync, ['liveMap' => ['456' => $betfairFixture]], 'Football:matches', false, 10);

        $matches = getInRedis('Football:matches');
        $this->assertSame([$originalKey], array_keys($matches));
        $this->assertSame($originalKey, $matches[$originalKey]['unique_key']);
        $this->assertSame('456', (string) $matches[$originalKey]['betfair_match_id']);
        $renamed = array_replace($event, ['homeTeam' => ['name' => 'Completely Renamed Club'], 'startTimestamp' => $event['startTimestamp'] + 300]);
        $sports->invoke($sync, ['events' => [$renamed, $renamed]], 'Football:matches', false, 10);
        $matches = getInRedis('Football:matches');
        $this->assertSame([$originalKey], array_keys($matches));
        $this->assertCount(1, $matches[$originalKey]['markets']);
        $sync->persistOddsSnapshots($matches);
        $this->assertDatabaseCount('football_matches', 1);
        $this->assertDatabaseCount('football_markets', 1);

        $sports->invoke($sync, ['events' => [array_replace($event, ['id' => 124])]], 'Football:matches', false, 10);
        $this->assertCount(2, getInRedis('Football:matches'));
    }

    #[TestWith(['Leeds', 'Tottenham', 0, false, true])]
    #[TestWith(['Leeds', 'Tottenham', 60, false, false])]
    #[TestWith(['Leeds', 'Spurs', 0, false, false])]
    #[TestWith(['Leeds', 'Tottenham', 0, true, false])]
    public function test_football_short_names_require_one_betfair_fixture_with_the_same_kickoff(string $homeShortName, string $awayShortName, int $kickoffOffset, bool $ambiguous, bool $merges): void
    {
        $sync = $this->sync('Football');
        $start = time() + 3600;
        $fixture = $this->betfair('Football', ['team1' => 'Leeds', 'team2' => 'Tottenham', 'openTimestamp' => gmdate('c', $start)]);
        (new ReflectionMethod($sync, 'readBetFairData'))->invoke($sync, ['liveMap' => ['456' => $fixture]], 'Football:matches', false, 10);
        $matches = getInRedis('Football:matches');
        $betfairKey = 'leeds|tottenham|'.$start;
        if ($ambiguous) {
            $duplicateKey = $betfairKey.'|789';
            $matches[$duplicateKey] = array_replace($matches[$betfairKey], ['unique_key' => $duplicateKey, 'betfair_match_id' => '789']);
            storeInRedis('Football:matches', $matches, 10, false, replace: true);
        }
        $event = $this->sportsEvent([
            'homeTeam' => ['name' => 'Leeds United', 'shortName' => $homeShortName],
            'awayTeam' => ['name' => 'Tottenham Hotspur', 'shortName' => $awayShortName],
            'startTimestamp' => $start + $kickoffOffset,
        ]);

        $updated = (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$event]], 'Football:matches', false, 10);
        $sync->persistOddsSnapshots($updated);

        $matches = getInRedis('Football:matches');
        $this->assertSame($merges, $matches[$betfairKey]['data_sync_complete']);
        if ($merges) {
            $this->assertSame([$betfairKey], array_keys($matches));
            $this->assertSame(123, $matches[$betfairKey]['sportsApiPro_match_id']);
            $this->assertDatabaseHas('football_matches', ['unique_key' => $betfairKey, 'sports_api_pro_match_id' => 123, 'betfair_match_id' => 456, 'data_sync_complete' => true]);
        } else {
            $this->assertArrayNotHasKey('sportsApiPro_match_id', $matches[$betfairKey]);
            $this->assertDatabaseHas('football_matches', ['sports_api_pro_match_id' => 123, 'betfair_match_id' => null, 'data_sync_complete' => false]);
        }
    }

    public function test_football_prematch_snapshots_preserve_live_state_and_true_prematch_hides_stale_events(): void
    {
        config(['services.football_fixture_index' => true]);
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $sync = $this->sync('Football');
        $event = $this->sportsEvent();
        $sports = new ReflectionMethod($sync, 'readsportApiData');
        $betfair = new ReflectionMethod($sync, 'readBetFairData');
        $sports->invoke($sync, ['events' => [$event]], 'Football:matches', false, 10);
        $betfair->invoke($sync, ['liveMap' => ['456' => $this->betfair('Football', ['openTimestamp' => gmdate('c', $event['startTimestamp'])])]], 'Football:matches', false, 10);
        $listener = app(ListenSportsApiPro::class);
        (new ReflectionMethod($listener, 'updateFootballCache'))->invoke($listener, 'match:123', [
            'id' => 123, 'homeScore.current' => 0, 'awayScore.current' => 1, 'status.code' => 6, 'status.type' => 'inprogress',
            'time.currentPeriodStartTimestamp' => time() - 120, 'changes.changeTimestamp' => 10,
        ]);
        (new ReflectionMethod($listener, 'updateFootballCache'))->invoke($listener, 'match:123:incidents', ['incidents' => [
            ['id' => 'away-goal', 'incidentType' => 'goal', 'isHome' => false, 'time' => 2, 'homeScore' => 0, 'awayScore' => 1],
            ['id' => 'home-yellow', 'incidentType' => 'card', 'incidentClass' => 'yellow', 'isHome' => true, 'time' => 1],
        ]]);
        $live = array_values(getInRedis('Football:matches', readOnly: true))[0];
        $key = $live['unique_key'];
        $betfair->invoke($sync, ['liveMap' => ['456' => $this->betfair('Football', ['openTimestamp' => gmdate('c', $event['startTimestamp']), 'markets' => [array_replace($this->betfair('Football')['markets'][0], ['backOdds' => 1.8])]])]], 'Football:matches', false, 10);
        $afterOdds = getInRedis('Football:matches', readOnly: true)[$key];
        $this->assertSame('Live', $afterOdds['result_status']);
        $stale = array_replace($event, ['time' => ['currentPeriodStartTimestamp' => time() + 3600, 'injuryTime1' => 5]]);
        $sports->invoke($sync, ['events' => [$stale]], 'Football:matches', false, 10);
        $after = getInRedis('Football:matches', readOnly: true)[$key];
        $this->assertSame('Live', $after['result_status']);
        $this->assertSame('1st half', $after['minutes_status']);
        $this->assertSame([0, 1], [$after['home_score'], $after['away_score']]);
        $this->assertSame($live['current_period_start_timestamp'], $after['current_period_start_timestamp']);
        $this->assertSame(['away-goal'], array_column($after['timeline']['away_goals'], 'id'));
        $this->assertSame(1.8, array_values($after['markets']['456_MATCH_ODDS'])[0]['currentBackOdds']);
        $sync->persistOddsSnapshots([$key => $after]);
        $this->assertSame('Live', DB::table('football_matches')->where('sports_api_pro_match_id', '123')->value('result_status'));
        $this->assertEquals($after['timeline'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $request = Request::create('/', 'POST', ['type' => 'upcoming']);
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        $this->assertSame([], app(FootballController::class)->getFootballMatches());
        $request->merge(['type' => 'all']);
        $prematch = array_replace($after, ['result_status' => 'Prematch', 'minutes_status' => 'Prematch']);
        storeInRedis('Football:matches', [$key => $prematch], 10, false, replace: true);
        $storedTimeline = DB::table('football_timeline')->where('match_id', '123')->value('timeline');
        $groups = app(FootballController::class)->getFootballMatches();
        $shown = array_values($groups)[0]['matches'][0];
        $this->assertSame('-', $shown['score']);
        $this->assertSame([], $shown['timeline']['events']);
        $this->assertNull($shown['card_counts']['home']['yellow']);
        $this->assertNull($shown['corners']['home']);
        $this->assertSame($storedTimeline, DB::table('football_timeline')->where('match_id', '123')->value('timeline'));
        (new ReflectionMethod($listener, 'updateFootballCache'))->invoke($listener, 'match:123', ['status.type' => 'inprogress', 'changes.changeTimestamp' => 11]);
        $resumed = getInRedis('Football:matches', readOnly: true)[$key];
        $this->assertSame('Live', $resumed['result_status']);
        $this->assertSame('Live', $resumed['minutes_status']);
        $this->assertSame(['away-goal'], array_column($resumed['timeline']['away_goals'], 'id'));
        Http::assertNothingSent();
    }

    public function test_football_existing_duplicate_rows_merge_before_live_updates_and_stale_writes(): void
    {
        $sync = $this->sync('Football');
        $start = time() - 3700;
        $base = ['sportsApiPro_match_id' => 123, 'team2' => 'Nancy', 'timestamp' => $start, 'result_status' => 'Live', 'minutes_status' => '2nd half', 'home_score' => 1];
        $fresh = $base + ['unique_key' => 'sports-key', 'team1' => 'Red Star FC', 'away_score' => 3, 'websocket_change_timestamps' => ['match:123' => 20]];
        $old = $base + ['unique_key' => 'betfair-key', 'team1' => 'Red Star', 'betfair_match_id' => '456', 'away_score' => 2, 'websocket_change_timestamps' => ['match:123' => 10], 'markets' => ['456_MATCH_ODDS' => $this->betfair('Football')['markets']]];
        Redis::set('Football:matches', json_encode(['sports-key' => $fresh, 'betfair-key' => $old]));
        Redis::expire('Football:matches', 500);

        $matches = getInRedis('Football:matches');

        $this->assertSame(['betfair-key'], array_keys($matches));
        $this->assertSame(3, $matches['betfair-key']['away_score']);
        $this->assertSame('Red Star', $matches['betfair-key']['team1']);
        $this->assertCount(1, $matches['betfair-key']['markets']);
        $this->assertLessThanOrEqual(500, Redis::ttl('Football:matches'));
        $this->assertGreaterThan(490, Redis::ttl('Football:matches'));
        $this->assertCount(1, json_decode(Redis::get('Football:matches'), true));
        $listener = app(ListenSportsApiPro::class);
        (new ReflectionMethod($listener, 'updateFootballCache'))->invoke($listener, 'match:123', ['id' => 123, 'homeScore' => ['current' => 1], 'awayScore' => ['current' => 4], 'status' => ['code' => 7, 'type' => 'inprogress'], 'changes' => ['changeTimestamp' => 21]]);
        storeInRedis('Football:matches', ['sports-key' => $fresh], 10, false);
        $matches = getInRedis('Football:matches');
        $this->assertSame(['betfair-key'], array_keys($matches));
        $this->assertSame(4, $matches['betfair-key']['away_score']);
        $correction = array_replace($fresh, ['away_score' => 2, 'websocket_change_timestamps' => ['match:123' => 22]]);
        storeInRedis('Football:matches', ['sports-key' => $correction], 10, false);
        $matches = getInRedis('Football:matches');
        $this->assertSame(['betfair-key'], array_keys($matches));
        $this->assertSame(2, $matches['betfair-key']['away_score']);
        $sync->persistOddsSnapshots($matches);
        $this->assertDatabaseCount('football_matches', 1);
        $this->assertSame(2, json_decode(DB::table('football_matches')->value('payload'), true)['away_score']);
        Bus::assertDispatched(CallQueuedClosure::class, static fn (CallQueuedClosure $job): bool => $job->queue === 'sports-timeline');
        $matches['betfair-key']['result_status'] = 'Finished';
        storeInRedis('Football:matches', $matches, 10, false);
        storeInRedis('Football:matches', ['sports-key' => array_replace($fresh, ['websocket_change_timestamps' => ['match:123' => 30]])], 10, false);
        $finished = getInRedis('Football:matches');
        $this->assertSame(['betfair-key'], array_keys($finished));
        $this->assertSame('Finished', $finished['betfair-key']['result_status']);
        $this->assertSame(2, $finished['betfair-key']['away_score']);
    }

    #[DataProvider('teamSports')]
    public function test_provider_payload_parsers_merge_by_utc_and_preserve_one_match_and_market(string $sport): void
    {
        $sync = $this->sync($sport);
        $betfair = new ReflectionMethod($sync, 'readBetFairData');
        $sports = new ReflectionMethod($sync, 'readsportApiData');
        $key = $sport.':matches';
        $fixture = $this->betfair($sport);
        $start = strtotime($fixture['openTimestamp']);
        $betfair->invoke($sync, ['liveMap' => ['456' => $fixture]], $key, false, 10);
        $this->assertCount(1, getInRedis($key));
        $this->assertFalse((bool) array_values(getInRedis($key))[0]['data_sync_complete']);

        $event = $this->sportsEvent(['startTimestamp' => $start]);
        $sports->invoke($sync, ['events' => [$event]], $key, false, 10);
        $sports->invoke($sync, ['events' => [$event, $event]], $key, false, 10);
        $matches = getInRedis($key);
        if ($sport === 'Football') {
            $sync->persistOddsSnapshots($matches);
        }
        $this->assertCount(1, $matches);
        $match = array_values($matches)[0];
        $this->assertSame('123', (string) $match['sportsApiPro_match_id']);
        $this->assertSame('456', (string) $match['betfair_match_id']);
        $this->assertSame($start, $match['timestamp']);
        $this->assertTrue($match['data_sync_complete']);
        $this->assertCount(1, $match['markets']);
        $model = 'App\\Models\\'.$sport.'Match';
        $this->assertSame(1, $model::query()->count());
        $this->assertSame((string) $match['sportsApiPro_match_id'], (string) $model::query()->first()->sports_api_pro_match_id);
        $before = Redis::get($key);
        $sports->invoke($sync, [], $key, false, 10);
        $this->assertSame($before, Redis::get($key));
    }

    public function test_football_prematch_sync_restores_missing_future_database_fixtures_and_markets(): void
    {
        $sync = $this->sync('Football');
        $future = ['unique_key' => 'future-fixture', 'sportsApiPro_match_id' => 123, 'betfair_match_id' => '456', 'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Test League', 'timestamp' => time() + 172800, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'data_sync_complete' => true, 'markets' => ['456_MATCH_ODDS' => $this->betfair('Football')['markets']]];
        $sync->persistOddsSnapshots(['future-fixture' => $future]);
        Redis::set('Football:matches', '[]');
        $started = $this->sportsEvent(['id' => 999, 'startTimestamp' => time() - 60, 'status' => ['code' => 7, 'type' => 'inprogress']]);

        (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$started]], 'Football:matches', false, 30);

        $restored = getInRedis('Football:matches');
        $this->assertSame(['future-fixture'], array_keys($restored));
        $this->assertSame(123, (int) $restored['future-fixture']['sportsApiPro_match_id']);
        $this->assertSame('Prematch', $restored['future-fixture']['result_status']);
        $this->assertSame($future['timestamp'], $restored['future-fixture']['timestamp']);
        $this->assertSame(2.0, (float) $restored['future-fixture']['markets']['456_MATCH_ODDS'][0]['backOdds']);
        $this->assertGreaterThan(0, Redis::ttl('Football:matches'));
    }

    public function test_football_database_recovery_keeps_newer_cache_and_does_not_restore_provider_terminal_or_past_matches(): void
    {
        $sync = $this->sync('Football');
        $future = ['unique_key' => 'cached-live', 'sportsApiPro_match_id' => 123, 'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Test League', 'timestamp' => time() + 3600, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'markets' => []];
        $cancelled = array_replace($future, ['unique_key' => 'cancelled', 'sportsApiPro_match_id' => 456]);
        $past = array_replace($future, ['unique_key' => 'past', 'sportsApiPro_match_id' => 789, 'timestamp' => time() - 60]);
        $sync->persistOddsSnapshots(['cached-live' => $future, 'cancelled' => $cancelled, 'past' => $past]);
        $live = array_replace($future, ['result_status' => 'Live', 'minutes_status' => '1st half', 'home_score' => 1]);
        Redis::set('Football:matches', json_encode(['cached-live' => $live]));
        $event = $this->sportsEvent(['id' => 456, 'status' => ['code' => 70, 'type' => 'canceled']]);

        (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$event]], 'Football:matches', false, 30);

        $restored = getInRedis('Football:matches');
        $this->assertSame(['cached-live'], array_keys($restored));
        $this->assertSame('Live', $restored['cached-live']['result_status']);
        $this->assertSame(1, $restored['cached-live']['home_score']);
    }

    public function test_hidden_football_database_restore_keeps_market_backups_and_recovers_quotes_on_resume(): void
    {
        $sync = $this->sync('Football');
        $match = ['unique_key' => 'hidden-football', 'sportsApiPro_match_id' => 123, 'betfair_match_id' => '456', 'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'tournament' => 'Test League', 'timestamp' => time() - 10800, 'result_status' => 'Live', 'minutes_status' => '2nd half', 'data_sync_complete' => true, 'home_score' => 0, 'away_score' => 0, 'internal_backup' => ['since' => time(), 'checks' => 0], 'markets' => ['456_MATCH_ODDS' => $this->betfair('Football')['markets']]];
        $match['markets']['456_MATCH_ODDS'][0] = updateOddsMonitoring($match['markets']['456_MATCH_ODDS'][0], [], time() - 60);
        $sync->persistOddsSnapshots(['hidden-football' => $match]);
        Redis::del('Football:matches');

        app(MatchBackup::class)->process('football');

        $restored = getInRedis('Football:matches')['hidden-football'];
        $this->assertArrayNotHasKey('markets', $restored);
        $this->assertSame(1, DB::table('football_markets')->count());
        $this->assertSame([], getVisibleSportsMatches('Football:matches'));
        $restored['home_score'] = 1;
        MatchBackup::observe($restored, 'football', ['status' => ['type' => 'inprogress'], 'changes' => ['changeTimestamp' => time()]], 'match:123');
        storeInRedis('Football:matches', ['hidden-football' => $restored], mergeLifecycle: false);
        $event = $this->betfair('Football');
        $event['markets'][0]['backOdds'] = 1.8;

        $this->mergeBetfair('Football', ['456' => $event], true);

        $resumed = getInRedis('Football:matches')['hidden-football'];
        $quote = array_values($resumed['markets']['456_MATCH_ODDS'])[0];
        $this->assertSame(1.8, $quote['backOdds']);
        $this->assertSame(2.0, (float) $quote['previousBackOdds']);
        $this->assertSame(1, $resumed['home_score']);
        $this->assertSame(1, DB::table('football_markets')->count());
    }

    #[DataProvider('teamSports')]
    public function test_sports_only_fixture_and_delayed_betfair_data_keep_existing_scores(string $sport): void
    {
        $sync = $this->sync($sport);
        $fixture = $this->sportsEvent();
        (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$fixture]], $sport.':matches', false, 10);
        $matches = getInRedis($sport.':matches');
        $this->assertCount(1, $matches);
        $this->assertFalse(array_values($matches)[0]['data_sync_complete']);
        $betfair = $this->betfair($sport, ['openTimestamp' => gmdate('c', $fixture['startTimestamp'])]);
        (new ReflectionMethod($sync, 'readBetFairData'))->invoke($sync, ['liveMap' => ['456' => $betfair]], $sport.':matches', false, 10);
        $match = array_values(getInRedis($sport.':matches'))[0];
        $this->assertSame('123', (string) $match['sportsApiPro_match_id']);
        $this->assertTrue($match['data_sync_complete']);
        $this->assertSame(0, $match['home_score']);
    }

    #[DataProvider('teamSports')]
    public function test_snapshot_update_duplicate_older_snapshot_and_delayed_finished_frames(string $sport): void
    {
        $sync = $this->sync($sport);
        $fixture = $this->sportsEvent();
        (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$fixture]], $sport.':matches', false, 10);
        if ($sport === 'Football') {
            $sync->persistOddsSnapshots(getInRedis($sport.':matches'));
        }
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')[strtolower($sport)];
        $socket = Mockery::mock(WebsocketConnection::class);
        $socket->shouldReceive('sendText')->andReturnNull();
        $subscriptions = ['123' => ['last_frame_at' => 0, 'last_reconciled_at' => 0, 'reconciling' => false]];
        $method = new ReflectionMethod($listener, 'processSportsFrame');
        $at = time();
        $states = [];
        foreach ([['snapshot', 2, 1, 'inprogress', 1], ['update', 2, 1, 'inprogress', 1], ['snapshot', 1, 0, 'notstarted', 0], ['update', 3, 2, 'finished', 100], ['update', 2, 1, 'inprogress', 1]] as [$type, $sequence, $score, $status, $code]) {
            if ($sport === 'Football' && $status === 'inprogress') {
                $code = 6;
            }
            $event = $this->sportsEvent(['homeScore' => ['current' => $score], 'status' => ['code' => $code, 'type' => $status], 'changes' => ['changeTimestamp' => $at + $sequence]]);
            $frame = ['type' => $type, 'channel' => 'match:123', 'timestamp' => $at + $sequence, 'data' => $event];
            if ($sport !== 'Football' && $status === 'inprogress') {
                $frame['channel'] = 'live-scores';
                $frame['data'] = ['events' => [array_replace($event, ['id' => 999]), $event]];
            }
            $method->invokeArgs($listener, [strtolower($sport), $config, $frame, $socket, &$subscriptions]);
            $match = array_values(getInRedis($sport.':matches'))[0];
            $states[] = [$match['home_score'], $match['result_status']];
        }
        $this->assertSame([[1, 'Live'], [1, 'Live'], [1, 'Live'], [2, 'Finished'], [2, 'Finished']], $states);
        $this->assertSame('Finished', $match['result_status']);
        if ($sport === 'Football') {
            app(MatchBackup::class)->process('football');
        }
        $model = 'App\\Models\\'.$sport.'Match';
        $this->assertSame('Finished', $model::query()->first()->result_status);
    }

    #[DataProvider('racingSports')]
    public function test_racing_snapshots_odds_updates_and_closed_markets_do_not_resurrect(string $sport): void
    {
        $sync = $this->sync($sport);
        $fixture = $this->betfair($sport);
        $sync->mergeBetfairWebSocketData(['456' => $fixture], false, true);
        $this->assertCount(1, getInRedis($sport.':matches'));
        $fixture['markets'][0]['backOdds'] = 1.8;
        $sync->mergeBetfairWebSocketData(['456' => $fixture]);
        $match = array_values(getInRedis($sport.':matches'))[0];
        $this->assertSame(1.8, array_values(array_values($match['markets'])[0])[0]['currentBackOdds']);
        $path = $sport === 'HorseRacing' ? 'horseracing' : 'greyhounds';
        $controllerClass = 'App\\Http\\Controllers\\Users\\'.$sport.'\\'.$sport.'Controller';
        $request = Request::create('/', 'GET', ['type' => 'all']);
        $this->app->instance('request', $request);
        $groups = app($controllerClass)->{'get'.$sport.'Matches'}();
        $html = view('users.sports.'.$path.'.'.$path.'Details', ['data' => $groups])->render();
        preg_match_all('/<!--bf-fixture:([a-f0-9]{16}):([a-f0-9]{16})-->/', $html, $markers, PREG_SET_ORDER);
        $this->assertCount(1, $markers);
        $request->merge(['_fixture_versions' => array_column($markers, 2, 1)]);
        $this->assertStringContainsString('<!--bf-fixture-reuse-->', view('users.sports.'.$path.'.'.$path.'Details', ['data' => $groups])->render());

        $sync->mergeBetfairWebSocketData(['456' => ['win_market_status' => 'CLOSED']]);
        $sync->mergeBetfairWebSocketData(['456' => $fixture]);
        $this->assertSame('Finished', array_values(getInRedis($sport.':matches'))[0]['result_status']);
        $model = 'App\\Models\\'.$sport.'Match';
        $this->assertSame('Finished', $model::query()->first()->result_status);
    }

    public function test_odds_buffer_preserves_distinct_updates_without_duplicate_quotes_or_handicap_collisions(): void
    {
        $listener = app(ListenBetfairOdds::class);
        $method = new ReflectionMethod($listener, 'bufferOddsEvent');
        $event = $this->betfair('Football');
        $event['markets'][0]['matched'] = 0;
        $pending = $method->invoke($listener, [], $event, 100.0);
        $pending = $method->invoke($listener, $pending, $event, 101.0);
        $this->assertCount(1, array_values($pending['_odds_updates'])[0]);
        $event['markets'][0]['backOdds'] = 1.8;
        $event['markets'][0]['matched'] = 20;
        $pending = $method->invoke($listener, $pending, $event, 102.0);
        $this->assertSame([2.0, 1.8], array_column(array_values($pending['_odds_updates'])[0], 'backOdds'));
        $this->assertSame([0, 20], array_column(array_values($pending['_odds_updates'])[0], 'matched'));
        $event['markets'][0]['handicap'] = -1.5;
        $pending = $method->invoke($listener, $pending, $event, 103.0);
        $this->assertCount(2, $pending['_odds_updates']);
    }

    #[DataProvider('allSports')]
    public function test_market_activity_maps_pink_to_back_interest_for_every_sport_without_swapping_quotes(string $sport): void
    {
        $fixture = $this->betfair($sport);
        $quote = $fixture['markets'][0];
        $fixture['markets'] = [];
        foreach ([[11, 899.69, 1300], [12, 2200, 194.87], [13, 1100, 77.76]] as [$id, $back, $lay]) {
            $fixture['markets'][] = array_replace($quote, ['runnerId' => (string) $id, 'runner' => 'Selection '.$id, 'backSize' => $back, 'laySize' => $lay]);
        }
        $sync = $this->sync($sport);
        if (in_array($sport, ['HorseRacing', 'Greyhounds'], true)) {
            $sync->mergeBetfairWebSocketData(['456' => $fixture], false, true);
        } else {
            (new ReflectionMethod($sync, 'readBetFairData'))->invoke($sync, ['liveMap' => ['456' => $fixture]], $sport.':matches', false, 10);
            (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$this->sportsEvent(['startTimestamp' => strtotime($fixture['openTimestamp'])])]], $sport.':matches', false, 10);
            $this->mergeBetfair($sport, ['456' => $fixture]);
        }
        $this->app->instance('request', Request::create('/', 'GET', ['type' => 'all']));
        $controller = app('App\\Http\\Controllers\\Users\\'.$sport.'\\'.$sport.'Controller');

        $rows = $controller->getMarketActivites();

        $this->assertCount(1, $rows);
        $indicator = $sport === 'Football' ? $rows[0] : $rows[0]['indicators'];
        $this->assertEqualsWithDelta(27.2443281, $indicator[$sport === 'Football' ? 'backPercent' : 'back_percent'], 0.001);
        $this->assertSame('lay', $indicator['balance']);
        $this->assertSame('low', $indicator['volatility']);
        $cached = array_values(getInRedis($sport.':matches'))[0];
        $runner = array_values(array_values($cached['markets'])[0])[0];
        $this->assertSame(899.69, (float) $runner['backSize']);
        $this->assertSame(1300.0, (float) $runner['laySize']);
        $this->assertSame(2.0, (float) $runner['backOdds']);
        $this->assertSame(2.02, (float) $runner['layOdds']);
        $this->assertNotEmpty($runner['liquidity_history']);

        foreach ($fixture['markets'] as &$runner) {
            $runner['backSize'] = 26;
            $runner['laySize'] = 74;
        }
        unset($runner);
        $this->mergeBetfair($sport, ['456' => $fixture]);
        $updated = $controller->getMarketActivites()[0];
        $indicator = $sport === 'Football' ? $updated : $updated['indicators'];
        $this->assertEqualsWithDelta(74.0, $indicator[$sport === 'Football' ? 'backPercent' : 'back_percent'], 0.001);
        $this->assertSame('back', $indicator['balance']);

        if ($sport !== 'Football') {
            $customer = CustomerFactory::new()->create(['admin_free_days' => -1, 'active_session_id' => str_repeat('a', 40), 'timezone' => 'UTC']);
            $this->actingAs($customer, 'customers')->withCookie(config('session.cookie'), $customer->active_session_id)->withCredentials();
            $endpoint = '/'.($sport === 'HorseRacing' ? 'horse-racing' : strtolower($sport)).'/market-activity';
            $legacy = $this->getJson($endpoint)->assertOk()->json('html');
            $this->assertStringContainsString('data-id=', $legacy);
            $compressed = $this->getJson($endpoint, ['Accept-Encoding' => 'gzip'])->assertOk()->assertHeader('Content-Encoding', 'gzip');
            $this->assertStringContainsString('data-id=', json_decode(gzdecode($compressed->getContent()), true)['html']);
            if ($sport !== 'Greyhounds') {
                $compactUrl = $endpoint.'?_market_rows=1';
                $compact = $this->getJson($compactUrl)->assertOk()->json('html');
                $this->assertSame(1, preg_match('/data-market-versions>([^<]+)</', $compact, $versions));
                $delta = $this->getJson($compactUrl.'&_market_versions='.rawurlencode($versions[1]))->assertOk()->json('html');
                $this->assertStringContainsString('data-market-order', $delta);
                $this->assertStringNotContainsString('data-id=', $delta);
            }
        }
    }

    public function test_betfair_book_sequences_reject_older_and_duplicate_deltas_but_allow_snapshot_chunks(): void
    {
        $listener = app(ListenBetfairOdds::class);
        $method = new ReflectionMethod($listener, 'recordRacingFeedHealth');
        $snapshot = ['type' => 'snapshot', 'feed' => 'live', 'meta' => ['seq' => 10]];
        $this->assertTrue($method->invoke($listener, $snapshot));
        $this->assertTrue($method->invoke($listener, $snapshot));
        $delta = ['type' => 'delta', 'feed' => 'live', 'meta' => ['seq' => 10, 'delta_seq' => 2]];
        $this->assertTrue($method->invoke($listener, $delta));
        $this->assertFalse($method->invoke($listener, $delta));
        $this->assertFalse($method->invoke($listener, array_replace($delta, ['meta' => ['seq' => 10, 'delta_seq' => 1]])));
        $this->assertFalse($method->invoke($listener, $snapshot));
        $this->assertTrue($method->invoke($listener, array_replace($snapshot, ['meta' => ['seq' => 11]])));
        $this->assertTrue($method->invoke($listener, array_replace($delta, ['feed' => 'prematch'])));
        $this->assertTrue($method->invoke($listener, ['type' => 'update', 'feed' => 'prematch', 'meta' => ['seq' => 10]]));
    }

    public function test_market_pressure_preserves_quiet_books_until_feed_stales_and_resets_after_reconnect_or_membership_changes(): void
    {
        $now = microtime(true);
        $listener = app(ListenBetfairOdds::class);
        (new \ReflectionProperty($listener, 'connectionStartedAt'))->setValue($listener, $now - 1000);
        $health = new ReflectionMethod($listener, 'recordRacingFeedHealth');
        $health->invoke($listener, ['type' => 'snapshot', 'feed' => 'prematch', 'meta' => ['seq' => 1]]);
        $buffer = new ReflectionMethod($listener, 'bufferOddsEvent');
        $fixture = $this->betfair('Football', ['_liquidity_session' => $now - 1000, '_liquidity_feed' => 'prematch']);
        $event = $buffer->invoke($listener, [], $fixture, $now - 960);
        $quote = $event['markets'][0];
        $runner = updateOddsMonitoring($quote, [], $now - 960);
        $match = ['result_status' => 'Prematch', 'markets' => ['market' => [$runner]]];

        $indicator = prepareMatchOddsMonitoring($match, true)['market_indicators']['market'];

        $this->assertFalse($indicator['stale']);
        $this->assertSame([60 => 0.0, 300 => 0.0, 900 => 0.0], $indicator['delta_windows']);
        $health->invoke($listener, ['type' => 'stale', 'feed' => 'prematch', 'stale' => true]);
        $indicator = prepareMatchOddsMonitoring($match, true)['market_indicators']['market'];
        $this->assertTrue($indicator['stale']);
        $this->assertSame('unknown', $indicator['momentum']);
        $this->assertNull($indicator['delta']);

        $quote['liquidity_session'] = $now;
        $reconnected = updateOddsMonitoring($quote, $runner, $now);
        $this->assertCount(1, $reconnected['liquidity_history']);
        $recent = updateOddsMonitoring($event['markets'][0], [], $now - 10);
        $reconnected = updateOddsMonitoring($quote, $recent, $now);
        $this->assertCount(2, $reconnected['liquidity_history']);
        $this->assertSame($now - 10, $reconnected['liquidity_history'][0]['timestamp']);
        $fixture['markets'][] = array_replace($fixture['markets'][0], ['runnerId' => '12']);
        $event = $buffer->invoke($listener, [], $fixture, $now);
        $changed = updateOddsMonitoring($event['markets'][0], $runner, $now);
        $this->assertCount(1, $changed['liquidity_history']);
        $this->assertNotSame($runner['liquidity_book'], $changed['liquidity_book']);
    }

    public function test_football_lock_contention_does_not_starve_other_sports_or_discard_pending_football_updates(): void
    {
        $listener = app(ListenBetfairOdds::class);
        $pending = ['live' => ['football' => $this->betfair('Football'), 'cricket' => $this->betfair('Cricket'), 'tennis' => $this->betfair('Tennis')]];
        $original = $pending['live'];
        $cricket = Mockery::mock(CricketSyncController::class);
        $cricket->shouldReceive('mergeBetfairWebSocketData')->twice()->with(['cricket' => $original['cricket']], true, true)->andReturn(null, true);
        $this->app->instance(CricketSyncController::class, $cricket);
        $tennis = Mockery::mock(TennisSyncController::class);
        $tennis->shouldReceive('mergeBetfairWebSocketData')->once()->with(['tennis' => $original['tennis']], true, true)->andReturn(true);
        $this->app->instance(TennisSyncController::class, $tennis);
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->twice()->andReturn(false);
        $store = Mockery::mock();
        $store->shouldReceive('lock')->with('Football:matches:write-lock', 30)->twice()->andReturn($lock);
        Cache::shouldReceive('store')->with('redis')->twice()->andReturn($store);
        $method = new ReflectionMethod($listener, 'flushPendingChanges');

        $this->assertFalse($method->invokeArgs($listener, [&$pending]));
        $this->assertSame(['football' => $original['football'], 'cricket' => $original['cricket']], $pending['live']);
        Event::assertNotDispatched(CricketSportsScoreUpdated::class);
        Event::assertDispatchedTimes(TennisSportsScoreUpdated::class, 1);
        $this->assertFalse($method->invokeArgs($listener, [&$pending]));
        $this->assertSame(['football' => $original['football']], $pending['live']);
        Event::assertDispatchedTimes(CricketSportsScoreUpdated::class, 1);
    }

    public function test_market_activity_page_renders_real_interest_and_rolling_window_definitions(): void
    {
        $customer = CustomerFactory::new()->create(['admin_free_days' => -1, 'active_session_id' => str_repeat('a', 40), 'timezone' => 'UTC']);
        $this->actingAs($customer, 'customers')->withCookie(config('session.cookie'), $customer->active_session_id)->withCredentials();
        $now = floor(microtime(true)) - 1;
        $runner = [];
        for ($offset = -920; $offset <= 0; $offset += 10) {
            $runner = updateOddsMonitoring(['marketId' => '456', 'marketType' => 'MATCH_ODDS', 'runnerId' => '11', 'runner' => 'Porto', 'name' => 'Match Odds', 'backOdds' => 1.88, 'layOdds' => 1.90, 'backSize' => $offset <= -60 ? 60 : 26, 'laySize' => $offset <= -60 ? 40 : 74], $runner, $now + $offset);
        }
        $matches = ['pressure-preview' => ['unique_key' => 'pressure-preview', 'sportsApiPro_match_id' => 123, 'betfair_match_id' => '456', 'team1' => 'Porto', 'team2' => 'Napoli', 'tournament' => 'Premier League', 'tournament_country' => 'England', 'timestamp' => time() + 3600, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'data_sync_complete' => true, 'markets' => ['456_MATCH_ODDS' => [$runner]]]];
        storeInRedis('Football:matches', $matches, 10, false);
        $endpoint = '/football/market-activity';
        $legacy = $this->getJson($endpoint)->assertOk()->json('data');
        $this->assertCount(1, $legacy);

        config(['services.football_fixture_index' => true]);
        storeInRedis('Football:matches', $matches, 10, false, replace: true);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($endpoint.'?match=123')->assertOk()->assertJsonPath('data', $legacy);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertFalse(array_any($queries, static fn (array $query): bool => str_contains($query['query'], 'football_timeline')));

        $response = $this->get($endpoint);

        $response->assertSee('data-filter="upcoming"', false)->assertDontSee('data-filter="live"', false)->assertDontSee('data-filter="all"', false)->assertSee('Porto vs Napoli')->assertSee('+34.0 pp')->assertSee('Back ↑')->assertSee('Change in Back interest over 5 minutes, in percentage points');
        $response->assertSee('"backPercent":74', false)->assertSee('"layPercent":26', false);
        $id = $legacy[0]['id'];
        $compactUrl = $endpoint.'?_market_rows=1';
        $compact = $this->getJson($compactUrl)->assertOk()->assertJsonPath('data', $legacy)->assertJsonPath('order', [$id]);
        $this->assertStringNotContainsString('data-market-events', $compact->json('html'));
        $versions = '&_market_versions='.rawurlencode(json_encode($compact->json('versions')));
        $delta = $this->getJson($compactUrl.$versions)->assertOk()->assertJsonPath('data', [])->assertJsonPath('order', [$id]);
        $this->assertStringNotContainsString('<tr', $delta->json('html'));
        $this->getJson($compactUrl.'&page=2')->assertOk()->assertJsonPath('data', [])->assertJsonPath('order', []);

        $compressed = $this->getJson($compactUrl, ['Accept-Encoding' => 'gzip'])->assertOk()->assertHeader('Content-Encoding', 'gzip');
        $this->assertSame($legacy, json_decode(gzdecode($compressed->getContent()), true)['data']);
        $compressedPage = $this->get($endpoint, ['Accept-Encoding' => 'gzip'])->assertOk()->assertHeader('Content-Encoding', 'gzip');
        $this->assertStringContainsString('Porto vs Napoli', gzdecode($compressedPage->getContent()));

        $matches['pressure-preview']['markets']['456_MATCH_ODDS'][0]['currentBackOdds'] = 1.85;
        storeInRedis('Football:matches', $matches, 10, false, replace: true);
        $this->getJson($compactUrl.$versions)->assertOk()->assertJsonPath('order', [$id])->assertJsonPath('data.0.back', 1.85);
        if ($directory = getenv('BFMARKETS_MARKET_PREVIEW_DIR')) {
            $this->assertStringStartsWith('/private/tmp/bfmarkets-market-preview-', $directory);
            file_put_contents($directory.'/index.html', $response->getContent());
        }
    }

    #[DataProvider('teamSports')]
    public function test_matching_normalizes_team_case_uses_utc_and_rejects_different_teams(string $sport): void
    {
        $sync = $this->sync($sport);
        $method = new ReflectionMethod($sync, 'checkIfRecordExistsOnAnotherApi');
        $start = strtotime('2026-10-30T18:00:00+05:30');
        $rows = ['known' => ['team1' => 'Home Alpha', 'team2' => 'Away Beta', 'timestamp' => $start, 'result_status' => 'Prematch']];
        $this->assertSame('known', $method->invoke($sync, 'different-key', 'HOME ALPHA', 'AWAY BETA', strtotime('2026-10-30T12:30:00Z'), $rows));
        $this->assertNull($method->invoke($sync, 'different-key', 'Unrelated Wolves', 'Unknown Eagles', $start, $rows));
        $this->assertNull($method->invoke($sync, 'different-key', 'Home Alpha', 'Away Beta', $start + 86400, $rows));
        $this->assertNull($method->invoke($sync, 'different-key', 'Home Alpha', 'Away Beta', $start, []));
        $normalize = new ReflectionMethod($sync, 'normalizeTeamName');
        $this->assertSame('saint_united_athletic', $normalize->invoke($sync, ' St. Útd Ath. '));
    }

    #[DataProvider('teamSports')]
    public function test_missing_markets_and_invalid_provider_rows_do_not_remove_an_existing_match(string $sport): void
    {
        $sync = $this->sync($sport);
        $method = new ReflectionMethod($sync, 'readBetFairData');
        $key = $sport.':matches';
        $fixture = $this->betfair($sport);
        $method->invoke($sync, ['liveMap' => ['456' => $fixture]], $key, false, 10);
        $this->mergeBetfair($sport, []);
        $fixture['markets'] = [];
        $method->invoke($sync, ['liveMap' => ['456' => $fixture]], $key, false, 10);
        $this->assertCount(1, getInRedis($key));
        $this->assertSame('456', (string) array_values(getInRedis($key))[0]['betfair_match_id']);
        $before = getInRedis($key);
        $method->invoke($sync, [], $key, false, 10);
        $this->assertSame(array_keys($before), array_keys(getInRedis($key)));
        $method->invoke($sync, ['liveMap' => ['invalid' => ['team1' => 'Incomplete']]], $key, false, 10);
        $this->assertSame(array_keys($before), array_keys(getInRedis($key)));
        foreach (['openTimestamp', 'team1', 'team2'] as $field) {
            $incomplete = $fixture;
            unset($incomplete[$field]);
            $method->invoke($sync, ['liveMap' => ['invalid' => $incomplete, '456' => $fixture]], $key, false, 10);
            $this->assertSame(array_keys($before), array_keys(getInRedis($key)), $field);
        }
    }

    #[DataProvider('teamSports')]
    public function test_provider_control_error_and_rate_limit_frames_leave_scores_unchanged(string $sport): void
    {
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')[strtolower($sport)];
        $key = $sport.':matches';
        $value = json_encode(['known' => ['sportsApiPro_match_id' => '123', 'home_score' => 2, 'away_score' => 1]], JSON_THROW_ON_ERROR);
        Redis::set($key, $value);
        $socket = Mockery::mock(WebsocketConnection::class);
        $socket->shouldNotReceive('sendText');
        $subscriptions = [];
        foreach (['error', 'rate_limit', 'subscribed', 'ping'] as $type) {
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, [strtolower($sport), $config, ['type' => $type, 'channel' => 'match:123', 'data' => ['code' => 429]], $socket, &$subscriptions]);
            $this->assertSame($value, Redis::get($key));
        }
        Event::assertNotDispatched($config['event']);
    }

    #[DataProvider('teamSports')]
    public function test_disconnect_recovery_is_queued_once_and_releases_its_lock_after_mocked_recovery(string $sport): void
    {
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')[strtolower($sport)];
        $controller = Mockery::mock($config['controller']);
        $controller->shouldReceive('syncSportsApiProLiveData')->once()->andReturn([]);
        $this->app->instance($config['controller'], $controller);
        $method = new ReflectionMethod($listener, 'queueLiveRecovery');
        $method->invoke($listener, strtolower($sport), $config, 'disconnect');
        $method->invoke($listener, strtolower($sport), $config, 'disconnect');
        Bus::assertDispatchedTimes(CallQueuedClosure::class, 1);
        $job = Bus::dispatched(CallQueuedClosure::class)->first();
        $this->assertSame('sports-recovery', $job->queue);
        $this->assertSame('sports-realtime', $job->connection);
        $this->assertNotNull(Cache::store('redis')->get($sport.':sports-api-pro-live-recovery'));
        $job->handle($this->app);
        Event::assertDispatched($config['event']);
        $lock = Cache::store('redis')->lock($sport.':sports-api-pro-recovery-pending', 3600);
        $this->assertTrue($lock->get());
        $lock->release();
        $method->invoke($listener, strtolower($sport), $config, 'disconnect');
        Bus::assertDispatchedTimes(CallQueuedClosure::class, 1);
    }

    public function test_football_startup_queues_fresh_prematch_sources_without_waiting_for_schedule(): void
    {
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')['football'];
        $method = new ReflectionMethod($listener, 'queueLiveRecovery');
        $method->invoke($listener, 'football', $config, 'startup', true);
        $method->invoke($listener, 'football', $config, 'startup', true);
        $jobs = Bus::dispatched(CallQueuedClosure::class);
        $this->assertCount(3, $jobs);
        $this->assertCount(2, $jobs->filter(static fn ($job): bool => $job->queue === 'sports-sync-prematch'));
        $this->assertCount(1, $jobs->filter(static fn ($job): bool => $job->queue === 'sports-recovery'));
        Http::assertNothingSent();
    }

    public function test_recovery_busy_lock_finishes_at_attempt_limit_and_releases_deduplication_lock(): void
    {
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')['football'];
        $controller = Mockery::mock(FootballSyncController::class);
        $controller->shouldReceive('syncSportsApiProLiveData')->times(3)->andThrow(new LockTimeoutException);
        $controller->shouldReceive('syncSportsApiProLiveData')->once()->andReturn([]);
        $this->app->instance(FootballSyncController::class, $controller);
        $method = new ReflectionMethod($listener, 'queueLiveRecovery');
        $method->invoke($listener, 'football', $config, 'disconnect');
        $job = Bus::dispatched(CallQueuedClosure::class)->first();
        foreach ([1, 2, 3] as $attempt) {
            $underlying = Mockery::mock(Job::class);
            $underlying->shouldReceive('attempts')->once()->andReturn($attempt);
            if ($attempt < 3) {
                $underlying->shouldReceive('release')->once()->with($attempt * 10);
            } else {
                $underlying->shouldNotReceive('release');
            }
            $job->setJob($underlying);
            $job->handle($this->app);
            $lock = Cache::store('redis')->lock('Football:sports-api-pro-recovery-pending', 3600);
            $this->assertSame($attempt === 3, $lock->get());
            if ($attempt === 3) {
                $lock->release();
            }
        }
        $method->invoke($listener, 'football', $config, 'disconnect', true);
        Bus::assertDispatchedTimes(CallQueuedClosure::class, 2);
        Bus::dispatched(CallQueuedClosure::class)->last()->handle($this->app);
        Event::assertDispatched($config['event']);
    }

    #[DataProvider('allSports')]
    public function test_real_cache_keys_json_ttl_expiry_and_client_reconnection(string $sport): void
    {
        $key = $sport.':matches';
        $fixture = ['known' => ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'timestamp' => time() + 60, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'markets' => []]];
        storeInRedis($key, $fixture, 1);
        $value = getInRedis($key);
        $this->assertSame('known', $value['known']['unique_key']);
        $this->assertSame([], $value['known']['markets']);
        $this->assertGreaterThan(0, Redis::ttl($key));
        $this->assertLessThanOrEqual(60, Redis::ttl($key));
        Redis::purge();
        $this->assertSame($value, getInRedis($key));
        Redis::expire($key, 0);
        $this->assertNull(getInRedis($key));
    }

    public function test_reusing_a_verified_cache_snapshot_preserves_the_full_write_and_ttl(): void
    {
        $snapshot = ['unchanged' => ['score' => 1], 'updated' => ['score' => 0, 'markets' => ['back' => 2.0]]];
        $updates = ['updated' => ['score' => 2, 'markets' => ['back' => 1.8]]];
        Redis::set('snapshot-original', json_encode($snapshot));
        Redis::set('snapshot-reused', json_encode($snapshot));

        storeInRedis('snapshot-original', $updates, 3, false);
        storeInRedis('snapshot-reused', $updates, 3, false, $snapshot);

        $this->assertSame(Redis::get('snapshot-original'), Redis::get('snapshot-reused'));
        $this->assertSame(['unchanged' => ['score' => 1], 'updated' => ['score' => 2, 'markets' => ['back' => 1.8]]], json_decode(Redis::get('snapshot-reused'), true));
        $this->assertGreaterThan(0, Redis::ttl('snapshot-reused'));
        $this->assertLessThanOrEqual(180, Redis::ttl('snapshot-reused'));
    }

    public function test_reusing_a_cache_snapshot_reads_newer_data_and_handles_expiry(): void
    {
        $old = ['unchanged' => ['score' => 0]];
        $fresh = ['unchanged' => ['score' => 3], 'new-match' => ['score' => 1]];
        Redis::set('snapshot-race', json_encode($fresh));

        storeInRedis('snapshot-race', ['changed' => ['score' => 2]], 3, false, $old);

        $this->assertSame($fresh + ['changed' => ['score' => 2]], json_decode(Redis::get('snapshot-race'), true));
        storeInRedis('snapshot-missing', ['changed' => ['score' => 2]], 3, false, $old);
        $this->assertSame(['changed' => ['score' => 2]], json_decode(Redis::get('snapshot-missing'), true));
    }

    public function test_malformed_and_missing_cache_data_is_not_converted_into_matches(): void
    {
        $this->assertNull(getInRedis('Basketball:matches'));
        Redis::set('Basketball:matches', '{broken');
        $this->assertNull(getInRedis('Basketball:matches'));
        Redis::set('Basketball:matches', '[]');
        $this->assertSame([], getInRedis('Basketball:matches'));
    }

    private function enableRealQueues(): void
    {
        Bus::swap(new Dispatcher($this->app, fn (?string $connection) => $this->app['queue']->connection($connection)));
        Event::swap(new \Illuminate\Events\Dispatcher($this->app));
    }

    private function work(string $queue, string $connection = 'sports-realtime', int $tries = 3): void
    {
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => $connection, '--queue' => $queue, '--once' => true, '--sleep' => 0, '--tries' => $tries, '--backoff' => 0]));
    }

    #[DataProvider('allSports')]
    public function test_real_realtime_queue_uniqueness_retries_and_reverb_transport_contract(string $sport): void
    {
        $this->enableRealQueues();
        $requests = [];
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}')]));
        $handler->push(Middleware::history($requests));
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'isolated-key', 'broadcasting.connections.reverb.secret' => 'isolated-secret', 'broadcasting.connections.reverb.app_id' => 'isolated-app', 'broadcasting.connections.reverb.client_options.handler' => $handler]);
        Broadcast::purge('reverb');
        $class = 'App\\Events\\'.$sport.'SportsScoreUpdated';
        $event = new $class;
        $queue = $event->broadcastQueue;
        $this->assertSame('realtime-'.strtolower($sport), $queue);
        $this->assertSame('sports.'.strtolower($sport).'.live', $event->broadcastOn()[0]->name);
        $this->assertSame('score.updated', $event->broadcastAs());
        Broadcast::queue($event);
        Broadcast::queue(new $class);
        $this->assertSame(1, Queue::connection('sports-realtime')->size($queue));
        $job = Queue::connection('sports-realtime')->pop($queue);
        $payload = $job->payload();
        $this->assertSame(6, $payload['maxTries']);
        $this->assertSame(10, $payload['timeout']);
        $job->release(0);
        $this->work($queue);
        $this->assertSame(0, Queue::connection('sports-realtime')->size($queue));
        $this->assertCount(1, $requests);
        $sent = json_decode((string) $requests[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $sent = $sent['batch'][0] ?? $sent;
        $this->assertSame(['sports.'.strtolower($sport).'.live'], $sent['channels'] ?? [$sent['channel']]);
        $this->assertSame('score.updated', $sent['name']);
        $this->assertTrue(json_decode($sent['data'], true, flags: JSON_THROW_ON_ERROR)['refresh']);
        Broadcast::queue(new $class);
        $this->assertSame(1, Queue::connection('sports-realtime')->size($queue));
        $this->work($queue);
        $this->assertCount(2, $requests);
    }

    public function test_default_and_sports_image_jobs_run_on_the_existing_database_queue_names(): void
    {
        $this->enableRealQueues();
        foreach (['default', 'sports-images'] as $queue) {
            $key = 'executed:'.$queue;
            Queue::connection('database')->pushOn($queue, CallQueuedClosure::create(static function () use ($key): void {
                Cache::store('redis')->increment($key);
            }));
            $this->work($queue, 'database');
            $this->assertSame(1, (int) Cache::store('redis')->get($key));
            $this->assertSame(0, Queue::connection('database')->size($queue));
        }
    }

    public function test_job_exception_is_retried_then_recorded_in_failed_jobs_after_its_attempt_limit(): void
    {
        $this->enableRealQueues();
        config(['queue.failed.driver' => 'database-uuids']);
        Queue::connection('sports-realtime')->pushOn('realtime-football', CallQueuedClosure::create(static function (): void {
            Cache::store('redis')->increment('failed-attempts');
            throw new \RuntimeException('Isolated expected queue failure');
        }));
        $this->work('realtime-football', tries: 2);
        $this->assertSame(1, Queue::connection('sports-realtime')->size('realtime-football'));
        $this->work('realtime-football', tries: 2);
        $this->assertSame(2, (int) Cache::store('redis')->get('failed-attempts'));
        $this->assertSame(0, Queue::connection('sports-realtime')->size('realtime-football'));
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString('Isolated expected queue failure', DB::table('failed_jobs')->value('exception'));
    }

    public function test_reserved_job_recovers_after_worker_loss_and_backlog_keeps_fifo_order(): void
    {
        $this->enableRealQueues();
        $queue = Queue::connection('sports-realtime');
        for ($index = 0; $index < 10; $index++) {
            $queue->pushOn('realtime-football', CallQueuedClosure::create(static function () use ($index): void {
                Redis::rpush('processed-order', (string) $index);
            }));
        }
        $reserved = $queue->pop('realtime-football');
        $this->assertSame(1, $reserved->attempts());
        $this->travel(91)->seconds();
        $this->work('realtime-football');
        $this->assertSame(['1'], Redis::lrange('processed-order', 0, -1));
        for ($index = 1; $index < 10; $index++) {
            $this->work('realtime-football');
        }
        $this->assertSame(['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'], Redis::lrange('processed-order', 0, -1));
        $this->assertSame(0, $queue->size('realtime-football'));
        $this->travelBack();
    }

    public function test_odds_monitoring_rejects_invalid_prices_and_keeps_distinct_history_without_duplicate_growth(): void
    {
        $quote = $this->betfair('Football')['markets'][0];
        $first = updateOddsMonitoring($quote, [], 1000.0);
        foreach ([0, -1, 1, 'invalid', INF, NAN, null] as $invalid) {
            $updated = updateOddsMonitoring(array_replace($quote, ['backOdds' => $invalid]), $first, 1001.0);
            $this->assertSame(0.0, $updated['currentBackOdds']);
            $this->assertSame($first['backOddsHistory'], $updated['backOddsHistory']);
            $this->assertSame($first['initialBackOdds'], $updated['initialBackOdds']);
        }
        $updated = $first;
        for ($index = 1; $index <= 1000; $index++) {
            $updated = updateOddsMonitoring(array_replace($quote, ['backOdds' => $index % 2 ? 1.9 : 2.0]), $updated, 1000.0 + $index);
        }
        $this->assertCount(1001, $updated['backOddsHistory']);
        $history = $updated['backOddsHistory'];
        for ($index = 0; $index < 1000; $index++) {
            $updated = updateOddsMonitoring($quote, $updated, 2001.0 + $index);
        }
        $this->assertSame($history, $updated['backOddsHistory']);
    }

    #[DataProvider('teamSports')]
    public function test_betfair_deltas_preserve_opening_odds_and_unchanged_quotes_do_not_duplicate_history(string $sport): void
    {
        $sync = $this->sync($sport);
        $fixture = $this->betfair($sport);
        $key = $sport.':matches';
        (new ReflectionMethod($sync, 'readBetFairData'))->invoke($sync, ['liveMap' => ['456' => $fixture]], $key, false, 10);
        (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$this->sportsEvent(['startTimestamp' => strtotime($fixture['openTimestamp'])])]], $key, false, 10);
        foreach ([1.8, 1.8, 1.9] as $price) {
            $fixture['markets'][0]['backOdds'] = $price;
            $this->mergeBetfair($sport, ['456' => $fixture]);
        }
        $match = array_values(getInRedis($key))[0];
        $runner = array_values(array_values($match['markets'])[0])[0];
        $this->assertSame(2.0, (float) $runner['initialBackOdds']);
        $this->assertSame(1.9, $runner['currentBackOdds']);
        $this->assertSame([2.0, 1.8, 1.9], array_map('floatval', array_column($runner['backOddsHistory'], 'odds')));
    }

    /** @return array<string, string> */
    private function processEnvironment(): array
    {
        return ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sports-realtime', 'QUEUE_FAILED_DRIVER' => 'null', 'BROADCAST_CONNECTION' => 'null', 'REDIS_HOST' => getenv('BFMARKETS_TEST_REDIS_SOCKET'), 'REDIS_PORT' => '0', 'REDIS_URL' => '', 'REDIS_PASSWORD' => '', 'REDIS_USERNAME' => '', 'REDIS_DB' => '0', 'REDIS_CACHE_DB' => '0', 'REDIS_PREFIX' => config('database.redis.options.prefix'), 'CACHE_PREFIX' => config('cache.prefix'), 'HTTP_PROXY' => 'http://127.0.0.1:1', 'HTTPS_PROXY' => 'http://127.0.0.1:1', 'ALL_PROXY' => 'http://127.0.0.1:1', 'http_proxy' => 'http://127.0.0.1:1', 'https_proxy' => 'http://127.0.0.1:1', 'all_proxy' => 'http://127.0.0.1:1', 'NO_PROXY' => '', 'no_proxy' => ''];
    }

    public function test_betfair_restart_waits_for_the_previous_listener_lock_to_expire(): void
    {
        $lockName = 'Football:betfair-odds-listener';
        $previousListener = Cache::store('redis')->lock($lockName, 4);
        $this->assertTrue($previousListener->get());
        $environment = $this->processEnvironment();
        $environment['Betfair_API_KEY'] = '';
        $listener = new Process([PHP_BINARY, 'artisan', 'betfair:listen', '--no-interaction'], base_path(), $environment, timeout: 15);

        $this->assertSame(1, $listener->run(), $listener->getOutput().$listener->getErrorOutput());
        $this->assertStringContainsString('BETFAIR_API_KEY is missing.', $listener->getOutput());
        $this->assertTrue(Cache::store('redis')->lock($lockName, 1)->get());
    }

    #[TestWith(['sports-api-pro:listen', 'SPORTS_API_PRO_KEY', 'SportsAPI Pro'])]
    #[TestWith(['pinnodds:listen', 'PINACLE_ODDS_KEY', 'Pinnodds'])]
    public function test_provider_listener_waits_while_the_previous_owner_holds_its_lock(string $command, string $key, string $provider): void
    {
        $names = $command === 'pinnodds:listen'
            ? ['Pinnacle:listener']
            : array_map(static fn (array $sport): string => $sport['prefix'].':sports-api-pro-listener', (new ReflectionClass(ListenSportsApiPro::class))->getConstant('SPORTS'));
        $locks = [];
        foreach ($names as $name) {
            $locks[] = $lock = Cache::store('redis')->lock($name, 30);
            $this->assertTrue($lock->get());
        }

        $environment = $this->processEnvironment();
        $environment[$key] = 'test-key';
        $listener = new Process([PHP_BINARY, 'artisan', $command, '--no-interaction'], base_path(), $environment, timeout: 10);
        try {
            $listener->start();
            $this->assertTrue($listener->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "Waiting for the previous {$provider} listener lock.")));
            $this->assertTrue($listener->isRunning());
            foreach ($locks as $lock) {
                $this->assertTrue($lock->isOwnedByCurrentProcess());
            }
        } finally {
            $listener->stop(2);
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    public function test_real_redis_lock_serializes_two_independent_php_writers(): void
    {
        Redis::set('pipeline-counter', '0');
        $code = 'require '.var_export(base_path('vendor/autoload.php'), true).'; $app = require '.var_export(base_path('bootstrap/app.php'), true).'; $app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();';
        $code .= <<<'PHP'
            for ($index = 0; $index < 25; $index++) {
                withRedisLock('pipeline-counter', static function (): void {
                    $before = (int) \Illuminate\Support\Facades\Redis::get('pipeline-counter');
                    usleep(1000);
                    \Illuminate\Support\Facades\Redis::set('pipeline-counter', (string) ($before + 1));
                });
            }
            PHP;
        $first = new Process([PHP_BINARY, '-r', $code], base_path(), $this->processEnvironment());
        $second = new Process([PHP_BINARY, '-r', $code], base_path(), $this->processEnvironment());
        $first->start();
        $second->start();
        $this->assertSame(0, $first->wait(), $first->getErrorOutput());
        $this->assertSame(0, $second->wait(), $second->getErrorOutput());
        $this->assertSame(50, (int) Redis::get('pipeline-counter'));
    }

    public function test_isolated_worker_timeout_stops_the_job_before_its_completion_side_effect(): void
    {
        if (! function_exists('pcntl_signal')) {
            $this->markTestSkipped('Worker timeout requires pcntl.');
        }
        $this->enableRealQueues();
        Queue::connection('sports-realtime')->pushOn('realtime-football', CallQueuedClosure::create(static function (): void {
            Cache::store('redis')->increment('timeout-started');
            sleep(3);
            Cache::store('redis')->put('timeout-finished', true, 60);
        }));
        $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'sports-realtime', '--queue=realtime-football', '--sleep=0', '--timeout=1', '--tries=1', '--max-jobs=1', '--stop-when-empty'], base_path(), $this->processEnvironment());
        $worker->setTimeout(8);
        try {
            $worker->run();
        } catch (ProcessSignaledException $exception) {
            $this->assertSame(9, $worker->getTermSignal());
        }
        $this->assertSame(1, (int) Cache::store('redis')->get('timeout-started'), $worker->getErrorOutput());
        $this->assertNull(Cache::store('redis')->get('timeout-finished'));
        $this->assertFalse($worker->isSuccessful());
    }

    public function test_actual_reverb_receives_each_sport_once_and_resubscribes_after_disconnect(): void
    {
        $this->enableRealQueues();
        $portSocket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($portSocket, false), ':'), 1);
        fclose($portSocket);
        $environment = array_replace($this->processEnvironment(), ['REVERB_APP_ID' => 'isolated-app', 'REVERB_APP_KEY' => 'isolated-key', 'REVERB_APP_SECRET' => 'isolated-secret', 'REVERB_SCALING_ENABLED' => 'false']);
        $server = new Process([PHP_BINARY, 'artisan', 'reverb:start', '--host=127.0.0.1', '--port='.$port], base_path(), $environment);
        $server->start();
        try {
            $ready = false;
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $probe = @stream_socket_client('tcp://127.0.0.1:'.$port, $errorCode, $errorMessage, 0.05);
                if ($probe !== false) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                usleep(20000);
            }
            $this->assertTrue($ready, $server->getErrorOutput().$server->getOutput());
            config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'isolated-key', 'broadcasting.connections.reverb.secret' => 'isolated-secret', 'broadcasting.connections.reverb.app_id' => 'isolated-app', 'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => $port, 'scheme' => 'http', 'useTLS' => false], 'broadcasting.connections.reverb.client_options' => ['proxy' => '', 'timeout' => 3]]);
            Broadcast::purge('reverb');
            foreach ([1, 2] as $connection) {
                $socket = \Amp\Websocket\Client\connect('ws://127.0.0.1:'.$port.'/app/isolated-key?protocol=7&client=js&version=8.6.0');
                $cancellation = new TimeoutCancellation(4);
                $greeting = json_decode($socket->receive($cancellation)->buffer($cancellation), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('pusher:connection_established', $greeting['event']);
                foreach (array_keys(MatchBackup::SPORTS) as $sport) {
                    $prefix = MatchBackup::SPORTS[$sport][0];
                    $channel = 'sports.'.$sport.'.live';
                    $subscription = json_encode(['event' => 'pusher:subscribe', 'data' => ['channel' => $channel]], JSON_THROW_ON_ERROR);
                    foreach ([1, 2] as $subscriptionAttempt) {
                        $socket->sendText($subscription);
                        $ack = json_decode($socket->receive($cancellation)->buffer($cancellation), true, flags: JSON_THROW_ON_ERROR);
                        $this->assertSame('pusher_internal:subscription_succeeded', $ack['event']);
                    }
                    $class = 'App\\Events\\'.$prefix.'SportsScoreUpdated';
                    Broadcast::queue(new $class);
                    $this->work('realtime-'.$sport);
                    $update = json_decode($socket->receive($cancellation)->buffer($cancellation), true, flags: JSON_THROW_ON_ERROR);
                    $this->assertSame($channel, $update['channel']);
                    $this->assertSame('score.updated', $update['event']);
                    $this->assertTrue(json_decode($update['data'], true, flags: JSON_THROW_ON_ERROR)['refresh']);
                }
                try {
                    $extra = $socket->receive(new TimeoutCancellation(0.05));
                    $this->fail('Duplicate subscription produced an unexpected extra message.');
                } catch (CancelledException $exception) {
                    $this->addToAssertionCount(1);
                }
                $socket->close();
            }
        } finally {
            $server->stop(2);
        }
    }

    public function test_database_timeline_rehydrates_real_redis_without_resetting_its_ttl(): void
    {
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'timestamp' => time() - 1200, 'current_period_start_timestamp' => time() - 1210, 'result_status' => 'Live', 'minutes_status' => '1st half', 'home_score' => 1, 'away_score' => 0, 'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'markets' => []];
        Redis::setex('Football:matches', 120, json_encode(['known' => $match], JSON_THROW_ON_ERROR));
        $sync = $this->sync('Football');
        $card = ['id' => 'yellow-1', 'incidentType' => 'card', 'incidentClass' => 'yellow', 'time' => 23, 'timestamp' => 1793362200, 'isHome' => true];
        $sync->storeTimeline($match, 'match:123:incidents', ['incidents' => [['id' => 'goal-1', 'incidentType' => 'goal', 'time' => 10, 'isHome' => true, 'homeScore' => 1, 'awayScore' => 0], $card]], 'snapshot');
        $this->assertSame(1, DB::table('football_timeline')->where('match_id', '123')->count());
        $restored = getInRedis('Football:matches');
        $this->assertSame('goal-1', $restored['known']['timeline']['home_goals'][0]['id']);
        $this->assertSame(10, $restored['known']['timeline']['home_goals'][0]['minute']);
        $this->assertSame($restored, json_decode(Redis::get('Football:matches'), true, flags: JSON_THROW_ON_ERROR));
        $this->assertGreaterThan(0, Redis::ttl('Football:matches'));
        $this->assertLessThanOrEqual(120, Redis::ttl('Football:matches'));
        $this->assertSame('2026-10-30T12:10:00Z', $restored['known']['timeline']['home_yellow_cards'][0]['timestamp']);
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')['football'];
        $socket = Mockery::mock(WebsocketConnection::class);
        $subscriptions = ['123' => ['last_frame_at' => 0, 'last_reconciled_at' => 0, 'reconciling' => false]];
        $frame = ['type' => 'update', 'channel' => 'match:123:incidents', 'data' => ['incidents' => [array_replace($card, ['time' => null, 'timestamp' => null]), array_replace($card, ['id' => 'yellow-2', 'time' => null, 'timestamp' => null, 'isHome' => false])]]];
        (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $frame, $socket, &$subscriptions]);
        Event::assertDispatched(FootballSportsScoreUpdated::class);
        $updated = getInRedis('Football:matches')['known']['timeline'];
        $this->assertSame($restored['known']['timeline']['home_yellow_cards'], $updated['home_yellow_cards']);
        $this->assertNull($updated['away_yellow_cards'][0]['timestamp']);
        $this->assertTrue($updated['away_yellow_cards'][0]['time_estimated']);
        $this->assertSame(20, $updated['away_yellow_cards'][0]['minute']);
        $this->assertEquals($updated, json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $this->assertSame($updated, json_decode(Redis::get('Football:matches'), true)['known']['timeline']);
        $frame['data']['incidents'] = [array_replace($card, ['id' => 'yellow-2', 'time' => 17, 'isHome' => false])];
        (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $frame, $socket, &$subscriptions]);
        $updated = getInRedis('Football:matches')['known']['timeline'];
        $this->assertCount(1, $updated['away_yellow_cards']);
        $this->assertSame(17, $updated['away_yellow_cards'][0]['minute']);
        $this->assertFalse($updated['away_yellow_cards'][0]['time_estimated']);
        $this->assertEquals($updated, json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $scoreFrame = ['type' => 'update', 'channel' => 'match:123', 'data' => ['id' => 123, 'homeScore.current' => 2, 'awayScore.current' => 0]];
        (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $scoreFrame, $socket, &$subscriptions]);
        $scored = getInRedis('Football:matches')['known'];
        $this->assertCount(2, $scored['timeline']['home_goals']);
        $this->assertSame(2, $scored['home_score']);
        $this->assertSame([10, 20], array_column($scored['timeline']['home_goals'], 'minute'));
        $this->assertTrue($scored['timeline']['home_goals'][1]['time_known']);
        $this->assertTrue($scored['timeline']['home_goals'][1]['time_estimated']);
        $this->assertSame($scored['timeline'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $withoutTimeline = $scored;
        unset($withoutTimeline['timeline']);
        Redis::setex('Football:matches', 120, json_encode(['known' => $withoutTimeline], JSON_THROW_ON_ERROR));
        $this->assertSame($scored['timeline'], getInRedis('Football:matches')['known']['timeline']);
        $goalFrame = ['type' => 'update', 'channel' => 'match:123:incidents', 'data' => ['incidents' => [['id' => 'goal-2', 'incidentType' => 'goal', 'time' => 19, 'isHome' => true, 'homeScore' => 2, 'awayScore' => 0]]]];
        (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $goalFrame, $socket, &$subscriptions]);
        $confirmed = getInRedis('Football:matches')['known'];
        $this->assertSame(['goal-1', 'goal-2'], array_column($confirmed['timeline']['home_goals'], 'id'));
        $this->assertSame(19, $confirmed['timeline']['home_goals'][1]['minute']);
        $this->assertFalse($confirmed['timeline']['home_goals'][1]['time_estimated']);
        $this->assertSame($confirmed['timeline'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $historyFrame = ['type' => 'snapshot', 'channel' => 'match:123:incidents', 'data' => ['incidents' => [
            ['incidentType' => 'period', 'text' => 'Second half', 'isLive' => true, 'homeScore' => 2, 'awayScore' => 0],
            ['id' => 'goal-1', 'incidentType' => 'goal', 'time' => 10, 'isHome' => true, 'homeScore' => 1, 'awayScore' => 0],
            $goalFrame['data']['incidents'][0],
            array_replace($card, ['id' => 'replacement-home', 'rescinded' => false]),
            array_replace($card, ['id' => 'replacement-away', 'time' => 17, 'isHome' => false, 'rescinded' => false]),
        ], 'home' => [], 'away' => []]];
        (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $historyFrame, $socket, &$subscriptions]);
        $reconciled = getInRedis('Football:matches')['known'];
        $this->assertSame(['replacement-home'], array_column($reconciled['timeline']['home_yellow_cards'], 'id'));
        $this->assertSame(['replacement-away'], array_column($reconciled['timeline']['away_yellow_cards'], 'id'));
        $this->assertSame($reconciled['timeline'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $this->assertSame($reconciled['timeline'], json_decode(Redis::get('Football:matches'), true)['known']['timeline']);
        (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $historyFrame, $socket, &$subscriptions]);
        $this->assertSame($reconciled['timeline'], getInRedis('Football:matches')['known']['timeline']);
        unset($reconciled['timeline']);
        Redis::setex('Football:matches', 120, json_encode(['known' => $reconciled], JSON_THROW_ON_ERROR));
        $rehydrated = getInRedis('Football:matches')['known']['timeline'];
        $this->assertSame(['replacement-home'], array_column($rehydrated['home_yellow_cards'], 'id'));
        $this->assertSame(['replacement-away'], array_column($rehydrated['away_yellow_cards'], 'id'));
        $this->assertGreaterThan(0, Redis::ttl('Football:matches'));
        $this->assertLessThanOrEqual(120, Redis::ttl('Football:matches'));

        config(['services.football_fixture_index' => true]);
        storeInRedis('Football:matches', ['known' => $reconciled], 2, false, replace: true);
        $cached = Redis::get('Football:matches');
        $index = getInRedis('Football:matches', fixtureIndex: true);
        $manager = Redis::getFacadeRoot();
        Redis::shouldReceive('get')->with('Football:matches')->never();
        Redis::shouldReceive('get')->with('Football:matches:fixtures')->andReturn(json_encode($index));
        Redis::shouldReceive('getrange')->andReturnUsing(static fn (...$arguments): mixed => $manager->getrange(...$arguments));
        Redis::shouldReceive('eval')->once()->withArgs(static fn (string $script, mixed ...$arguments): bool => ! str_contains($script, '"SET"'))->andReturnUsing(static fn (...$arguments): mixed => $manager->eval(...$arguments));
        try {
            $selected = getInRedis('Football:matches', matchIds: ['123']);
            $this->assertSame(['known'], array_keys($selected));
            $this->assertSame($rehydrated, $selected['known']['timeline']);
        } finally {
            Redis::swap($manager);
        }
        $this->assertSame($cached, Redis::get('Football:matches'));
        $this->assertGreaterThan(0, Redis::ttl('Football:matches'));
    }

    public function test_fixture_timeline_reads_are_page_scoped_without_row_locks_or_cache_writes(): void
    {
        $sync = $this->sync('Football');
        $matches = [];
        for ($id = 101; $id <= 124; $id++) {
            $match = ['unique_key' => 'match-'.$id, 'sportsApiPro_match_id' => (string) $id, 'timestamp' => time() - 600 + $id,
                'result_status' => 'Live', 'minutes_status' => '1st half', 'home_score' => 0, 'away_score' => 0,
                'tournament' => 'Test League', 'team1' => 'Home', 'team2' => 'Away', 'markets' => [], 'timeline' => ['initialized' => true]];
            $sync->storeTimeline($match, frameType: 'persist');
            $matches[$match['unique_key']] = $match;
        }
        $encoded = json_encode($matches);
        Redis::setex('Football:matches', 120, $encoded);
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $request = Request::create('/', 'POST', ['type' => 'live', 'page' => 2, 'per_page' => 3]);
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();

        $groups = app(FootballController::class)->getFootballMatches();

        $queries = array_values(array_filter(DB::connection()->getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'football_timeline')));
        $this->assertCount(1, $queries);
        $this->assertSame(['104', '105', '106'], $queries[0]['bindings']);
        $this->assertStringStartsWith('select', $queries[0]['query']);
        $this->assertStringNotContainsString('for update', $queries[0]['query']);
        $this->assertSame(['104', '105', '106'], array_column(array_values($groups)[0]['matches'], 'sportsApiPro_match_id'));
        $this->assertSame($encoded, Redis::get('Football:matches'));
        $this->assertGreaterThan(100, Redis::ttl('Football:matches'));
        Bus::assertNotDispatched(CallQueuedClosure::class);
        $closed = view('users.sports.football.footballDetails', ['data' => $groups])->render();
        $this->assertStringNotContainsString('data-statistics-content', $closed);
        $request->merge(['_statistics_match_id' => '104']);
        $opened = view('users.sports.football.footballDetails', ['data' => $groups])->render();
        $this->assertSame(1, substr_count($opened, 'data-statistics-content'));
        $this->assertGreaterThan(strlen($closed), strlen($opened));
    }

    public function test_fixture_byte_index_preserves_legacy_json_and_never_gets_the_whole_blob_for_selected_matches(): void
    {
        config(['services.football_fixture_index' => true]);
        $data = ['quoted"key/}' => ['unique_key' => 'quoted"key/}', 'sportsApiPro_match_id' => '123', 'team1' => 'თბილისი / "Home"', 'team2' => 'Away', 'timestamp' => time(), 'tournament' => 'Test', 'markets' => []],
            'large' => ['unique_key' => 'large', 'sportsApiPro_match_id' => '124', 'timestamp' => time(), 'tournament' => 'Test', 'markets' => ['456_MATCH_ODDS' => [['backOddsHistory' => array_fill(0, 4000, ['timestamp' => 1700000000, 'odds' => 2.15])]]]]];
        storeInRedis('Football:matches', $data, 2, false, replace: true);
        $this->assertSame($data, json_decode(Redis::get('Football:matches'), true));
        $this->assertSame(Redis::ttl('Football:matches'), Redis::ttl('Football:matches:fixtures'));
        $index = getInRedis('Football:matches', fixtureIndex: true);
        $this->assertCount(2, $index['matches']);
        $this->assertLessThan(strlen(Redis::get('Football:matches')) / 10, strlen(json_encode($index)));
        $manager = Redis::getFacadeRoot();
        Redis::shouldReceive('get')->with('Football:matches')->never();
        Redis::shouldReceive('get')->with('Football:matches:fixtures')->andReturn(json_encode($index));
        Redis::shouldReceive('getrange')->andReturnUsing(static fn (...$arguments): mixed => $manager->getrange(...$arguments));
        Redis::shouldReceive('eval')->andReturnUsing(static fn (...$arguments): mixed => $manager->eval(...$arguments));
        try {
            $selected = getInRedis('Football:matches', readOnly: true, matchIds: ['123']);
            $this->assertSame(['quoted"key/}' => $data['quoted"key/}']], $selected);
        } finally {
            Redis::swap($manager);
        }
        Redis::set('Football:matches', json_encode(['new' => array_replace($data['quoted"key/}'], ['unique_key' => 'new', 'team1' => 'Corrected'])]));
        $this->assertNull(getInRedis('Football:matches', fixtureIndex: true));
        $this->assertNull(getInRedis('Football:matches', readOnly: true, matchIds: ['123'], snapshot: $index));
        $this->assertSame('Corrected', getInRedis('Football:matches', readOnly: true, matchIds: ['123'])['new']['team1']);
        storeInRedis('Football:matches', array_values($data), 2, false, replace: true);
        $this->assertSame([0 => $data['quoted"key/}']], getInRedis('Football:matches', readOnly: true, matchIds: ['123']));
        $unchanged = Redis::get('Football:matches');
        storeInRedis('Football:matches', array_values($data), 5, false, replace: true);
        $this->assertSame($unchanged, Redis::get('Football:matches'));
        $this->assertGreaterThanOrEqual(299, Redis::ttl('Football:matches'));
        $index = getInRedis('Football:matches', fixtureIndex: true);
        $index['matches'][0]['result_status'] = 'Finished';
        Redis::set('Football:matches:fixtures', json_encode($index));
        $this->assertNull(getInRedis('Football:matches', fixtureIndex: true));
        storeInRedis('Football:matches', array_values($data), 2, false, replace: true);
        $this->assertArrayNotHasKey('result_status', getInRedis('Football:matches', fixtureIndex: true)['matches'][0]);
        Redis::del('Football:matches');
        $this->assertNull(getInRedis('Football:matches', fixtureIndex: true));
    }

    public function test_provider_and_backup_writers_keep_the_fixture_index_current_without_changing_match_identity(): void
    {
        config(['services.football_fixture_index' => true]);
        $sync = $this->sync('Football');
        $event = $this->sportsEvent();
        (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$event]], 'Football:matches', false, 10);
        $index = getInRedis('Football:matches', fixtureIndex: true);
        $this->assertNotNull($index);
        $key = $index['ids']['123'];
        (new ReflectionMethod($sync, 'readBetFairData'))->invoke($sync, ['liveMap' => ['456' => $this->betfair('Football')]], 'Football:matches', false, 10);
        $index = getInRedis('Football:matches', fixtureIndex: true);
        $this->assertSame($key, $index['ids']['123']);
        $selected = getInRedis('Football:matches', readOnly: true, matchIds: ['123']);
        $this->assertSame('456', (string) $selected[$key]['betfair_match_id']);
        $this->assertNotEmpty($selected[$key]['markets']);
        $this->assertSame($selected, getInRedis('Football:matches', readOnly: true));
        $sync->persistOddsSnapshots($selected);
        app(MatchBackup::class)->process('football');
        $after = getInRedis('Football:matches', fixtureIndex: true);
        $this->assertSame($key, $after['ids']['123']);
        $this->assertSame(Redis::ttl('Football:matches'), Redis::ttl('Football:matches:fixtures'));
        $selected[$key]['statistics_requests'] = array_fill_keys($sync::PREMATCH_STATISTICS_SECTIONS, ['at' => microtime(true), 'available' => true]);
        storeInRedis('Football:matches', $selected, 2, false, replace: true);
        $sync->queueMatchStatistics();
        $this->assertCount(0, Bus::dispatched(CallQueuedClosure::class)->where('queue', 'sports-prematch-statistics'));
        $selected[$key]['statistics_requests']['h2h'] = ['at' => microtime(true) - 121, 'available' => false];
        storeInRedis('Football:matches', $selected, 2, false, replace: true);
        $sync->queueMatchStatistics();
        $this->assertCount(1, Bus::dispatched(CallQueuedClosure::class)->where('queue', 'sports-prematch-statistics'));
        Http::assertNothingSent();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_statistics_updates_preserve_polling_timeline_and_other_matches(bool $indexed): void
    {
        config(['services.football_fixture_index' => $indexed]);
        $now = time();
        $live = ['unique_key' => 'live', 'sportsApiPro_match_id' => '123', 'timestamp' => $now - 600,
            'result_status' => 'Live', 'minutes_status' => '1st half', 'home_score' => 0, 'away_score' => 0,
            'team1' => 'Home', 'team2' => 'Away', 'tournament' => 'Test League', 'markets' => []];
        $prematch = array_replace($live, ['unique_key' => 'prematch', 'sportsApiPro_match_id' => '124',
            'timestamp' => $now + 600, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch',
            'markets' => ['winner' => [['backOdds' => 2.15]]]]);
        $cleaned = array_replace($prematch, ['unique_key' => 'cleaned', 'sportsApiPro_match_id' => '125']);
        storeInRedis('Football:matches', ['live' => $live, 'prematch' => $prematch, 'cleaned' => $cleaned], 10, replace: true);
        Redis::zadd('Football:matches:cleaned', $now + 300, 'cleaned');

        $sync = app(FootballSyncController::class);
        $payload = ['matchId' => 'v6-123', 'matchStats' => [['stats' => [123 => ['values' => [19, 11]], 124 => ['values' => [8, 4]], 102 => ['values' => [2, 1]]]]]];
        $this->assertTrue($sync->mergeV6TeamStats('123', 'v6-123', $payload, $now, 'version-1'));
        $saved = getInRedis('Football:matches', readOnly: true);
        $this->assertSame(['home' => 19, 'away' => 11], $saved['live']['live_stats']['attacks']);
        $this->assertSame($now + 60, $saved['live']['v6_stats']['next_poll_at']);
        $this->assertSame(2, $saved['live']['timeline']['reported_counts']['home_corners']);
        $this->assertSame($saved['live']['timeline'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $this->assertSame($prematch['markets'], $saved['prematch']['markets']);
        $this->assertArrayNotHasKey('cleaned', $saved);
        $this->assertFalse($sync->mergeV6TeamStats('123', 'v6-123', $payload, $now - 1));

        $states = new ReflectionMethod(FootballV6Stats::class, 'savePollingStates');
        $this->assertTrue($states->invoke(app(FootballV6Stats::class), ['123' => ['v6_id' => null, 'retry_after' => 300, 'clear_mapping' => true]]));
        $live = getInRedis('Football:matches', readOnly: true, matchIds: ['123'])['live'];
        $this->assertArrayNotHasKey('sportsApiPro_v6_match_id', $live);
        $this->assertSame(300, $live['v6_stats']['next_poll_at'] - $live['v6_stats']['last_attempt_at']);

        $controller = Mockery::mock(FootballSyncController::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $controller->shouldReceive('requestFootballStatistics')->twice()->andReturnUsing(static fn (array $urls): array => array_intersect_key([
            'h2h' => ['response' => ['data' => ['teamDuel' => ['draws' => 1]]], 'diagnostics' => ['http_status' => 200]],
        ], $urls));
        $loaded = $controller->loadMatchStatistics('124');
        $this->assertSame(1, $loaded['prematch_statistics']['h2h']['teamDuel']['draws']);
        $this->assertSame($prematch['markets'], $loaded['markets']);
        $this->assertSame($live, getInRedis('Football:matches', readOnly: true, matchIds: ['123'])['live']);
        if ($indexed) {
            $this->assertSame(2, getInRedis('Football:matches', fixtureIndex: true)['statistics_schedule']);
            $this->assertSame($loaded, getInRedis('Football:matches', readOnly: true, matchIds: ['124'])['prematch']);
        }
        Http::assertNothingSent();
    }

    public function test_indexed_fixture_filters_pagination_and_time_boundaries_match_the_legacy_path(): void
    {
        $this->freezeTime();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $base = ['unique_key' => 'base', 'sportsApiPro_match_id' => '100', 'timestamp' => time() - 1800, 'result_status' => 'Live',
            'minutes_status' => '1st half', 'home_score' => 0, 'away_score' => 0, 'team1' => 'Home', 'team2' => 'Away',
            'tournament' => 'Premier League', 'tournament_country' => 'England', 'tournament_id' => 'eng', 'markets' => [], 'timeline' => ['initialized' => true]];
        $runner = updateOddsMonitoring(['backOdds' => 2.0, 'layOdds' => 2.02, 'backSize' => 20, 'laySize' => 50], [], microtime(true));
        $cases = [[], ['minutes_status' => 'Half Time'], ['minutes_status' => '2nd half', 'current_period_start_timestamp' => time() - 1800],
            ['home_score' => 1, 'away_score' => 2, 'bet365_prematch' => ['favorite_side' => 'home', 'favorite_odds' => 1.8]],
            ['result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'timestamp' => time() + 600, 'markets' => ['m' => [array_replace($runner, ['prematch_drop_triggered' => true, 'market_shock_detected_at' => time()])]]],
            ['result_status' => 'Finished'], ['tournament_country' => 'Georgia', 'tournament_id' => 'geo'],
            ['timestamp' => time() - 86400, 'internal_backup' => ['since' => time()]],
            ['timestamp' => time() - 8000, 'provider_lifecycle' => ['active' => true, 'resumed_at' => time(), 'meaningful_at' => time()]]];
        $matches = [];
        foreach ($cases as $number => $changes) {
            $match = array_replace($base, $changes, ['unique_key' => 'm'.$number, 'sportsApiPro_match_id' => (string) (100 + $number)]);
            $matches[$match['unique_key']] = $match;
        }
        config(['services.football_fixture_index' => true]);
        storeInRedis('Football:matches', $matches, 30, false, replace: true);
        Favorite::query()->insert(['favorite_key' => hash('sha256', 'fixture-favorite'), 'customer_id' => auth('customers')->id(), 'sport' => 'football', 'event_key' => 'm3', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([0, 1260] as $offset) {
            if ($offset > 0) {
                $aged = $matches;
                $aged['m4']['markets']['m'][0]['market_shock_detected_at'] -= $offset;
                $aged['m8']['provider_lifecycle']['meaningful_at'] -= $offset;
                storeInRedis('Football:matches', $aged, 30, false, replace: true);
            }
            foreach (['all', 'by_time', 'live', 'upcoming', 'finished', 'favorites', 'ht00', '00_70', 'fav_losing', 'fav_not_winning', 'prematch_drops', 'market_shock'] as $type) {
                foreach ([1, 2, 3] as $page) {
                    $request = Request::create('/', 'POST', ['type' => $type, 'page' => $page, 'per_page' => 2]);
                    $request->setLaravelSession($this->app['session']->driver());
                    $this->app->instance('request', $request);
                    $controller = app(FootballController::class);
                    config(['services.football_fixture_index' => false]);
                    $legacy = $controller->getFootballMatches();
                    config(['services.football_fixture_index' => true]);
                    $indexed = $controller->getFootballMatches();
                    foreach ($indexed as &$group) {
                        foreach ($group['matches'] as &$event) {
                            $event['_fixture_data_version'] = null;
                        }
                        unset($event);
                    }
                    unset($group);
                    $this->assertSame($legacy, $indexed, $type.' page '.$page.' after '.$offset.'s');
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_indexed_refresh_reads_only_changed_rows_and_keeps_personalized_versions(): void
    {
        config(['services.football_fixture_index' => true]);
        $this->freezeTime();
        $base = ['unique_key' => 'm1', 'sportsApiPro_match_id' => '123', 'timestamp' => time() + 600, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch',
            'team1' => 'Home', 'team2' => 'Away', 'tournament' => 'Test League', 'tournament_logo' => '/league.png', 'home_score' => 0, 'away_score' => 0, 'timeline' => ['initialized' => true]];
        $matches = ['m1' => $base, 'm2' => array_replace($base, ['unique_key' => 'm2', 'sportsApiPro_match_id' => '124'])];
        storeInRedis('Football:matches', $matches, 10, false, replace: true);
        $request = Request::create('/', 'POST', ['type' => 'all']);
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        $controller = app(FootballController::class);
        $groups = $controller->getFootballMatches();
        $html = view('users.sports.football.footballDetails', ['data' => $groups])->render();
        preg_match_all('/<!--bf-fixture:([a-f0-9]+):([a-f0-9]+)-->/u', $html, $markers, PREG_SET_ORDER);
        $this->assertCount(2, $markers);
        $known = array_column($markers, 2, 1);
        $versions = array_column(array_values($groups)[0]['matches'], '_fixture_data_version', 'unique_key');
        $request->merge(['_fixture_versions' => $known, '_fixture_data_versions' => $versions]);

        $unchanged = $controller->getFootballMatches();

        $this->assertSame([true, true], array_column(array_values($unchanged)[0]['matches'], '_fixture_reuse'));
        $reuseHtml = view('users.sports.football.footballDetails', ['data' => $unchanged])->render();
        $this->assertSame(2, substr_count($reuseHtml, '<!--bf-fixture-reuse-->'));
        $this->assertStringNotContainsString('class="event-row', $reuseHtml);
        $matches['m1']['home_score'] = 1;
        storeInRedis('Football:matches', $matches, 10, false, replace: true);
        $updated = $controller->getFootballMatches();
        $events = array_values($updated)[0]['matches'];
        $this->assertSame(1, $events[0]['home_score']);
        $this->assertTrue($events[1]['_fixture_reuse']);
        $this->assertArrayNotHasKey('team1', $events[1]);
        app()->setLocale('ka');
        $translated = $controller->getFootballMatches();
        $this->assertSame(['Home', 'Home'], array_column(array_values($translated)[0]['matches'], 'team1'));
        $manager = Redis::getFacadeRoot();
        $races = 0;
        Redis::shouldReceive('get')->andReturnUsing(static fn (...$arguments): mixed => $manager->get(...$arguments));
        Redis::shouldReceive('getrange')->andReturnUsing(static fn (...$arguments): mixed => $manager->getrange(...$arguments));
        Redis::shouldReceive('eval')->andReturnUsing(static function (string $script, mixed ...$arguments) use ($manager, &$races): mixed {
            if (str_contains($script, 'local rows = {}')) {
                $races++;

                return false;
            }

            return $manager->eval($script, ...$arguments);
        });
        try {
            $fallback = $controller->getFootballMatches();
            $this->assertSame(2, $races);
            $this->assertTrue($request->attributes->get('football_fixture_index_disabled'));
            $this->assertSame([1, 0], array_column(array_values($fallback)[0]['matches'], 'home_score'));
            $this->assertArrayNotHasKey('_fixture_reuse', array_values($fallback)[0]['matches'][0]);
        } finally {
            Redis::swap($manager);
        }
        Http::assertNothingSent();
    }

    public function test_fixture_index_benchmark_reports_real_latency_memory_and_equivalent_rows(): void
    {
        $base = ['unique_key' => 'm0', 'sportsApiPro_match_id' => '1000', 'timestamp' => time() + 600, 'result_status' => 'Prematch', 'minutes_status' => 'Prematch',
            'team1' => 'Home', 'team2' => 'Away', 'tournament' => 'Test League', 'home_score' => 0, 'away_score' => 0, 'timeline' => ['initialized' => true], 'markets' => []];
        $history = array_fill(0, 80, ['timestamp' => 1700000000, 'odds' => 2.15]);
        for ($market = 0; $market < 6; $market++) {
            $base['markets']['market-'.$market] = array_fill(0, 3, ['backOdds' => 2.15, 'backOddsHistory' => $history]);
        }
        $matches = [];
        for ($number = 0; $number < 160; $number++) {
            $matches['m'.$number] = array_replace($base, ['unique_key' => 'm'.$number, 'sportsApiPro_match_id' => (string) (1000 + $number)]);
        }
        config(['services.football_fixture_index' => true]);
        storeInRedis('Football:matches', $matches, 10, false, replace: true);
        $request = Request::create('/', 'POST', ['type' => 'all', 'per_page' => 20]);
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        $controller = app(FootballController::class);
        $report = ['matches' => 160, 'page_size' => 20, 'payload_bytes' => Redis::strlen('Football:matches'), 'index_bytes' => Redis::strlen('Football:matches:fixtures')];
        foreach (['indexed' => true, 'legacy' => false] as $mode => $enabled) {
            config(['services.football_fixture_index' => $enabled]);
            $times = [];
            $peaks = [];
            for ($run = 0; $run < 5; $run++) {
                gc_collect_cycles();
                gc_mem_caches();
                memory_reset_peak_usage();
                $memory = memory_get_usage();
                $started = hrtime(true);
                $groups = $controller->getFootballMatches();
                $times[] = round((hrtime(true) - $started) / 1000000, 3);
                $peaks[] = memory_get_peak_usage() - $memory;
                $this->assertSame(range(1000, 1019), array_map('intval', array_column(array_values($groups)[0]['matches'], 'sportsApiPro_match_id')));
                unset($groups);
            }
            sort($times);
            $report[$mode] = ['median_ms' => $times[2], 'runs_ms' => $times, 'peak_increment_bytes' => max($peaks)];
        }
        $this->assertLessThan($report['legacy']['peak_increment_bytes'], $report['indexed']['peak_increment_bytes']);
        config(['services.football_fixture_index' => true]);
        $customer = CustomerFactory::new()->create(['admin_free_days' => -1, 'active_session_id' => str_repeat('b', 40), 'timezone' => 'UTC']);
        $this->actingAs($customer, 'customers')->withCookie(config('session.cookie'), $customer->active_session_id)->withCredentials();
        foreach (['initial' => '', 'page_2' => '?page=2', 'market_filter' => '?market_name=market-1'] as $scenario => $query) {
            $times = [];
            $peak = 0;
            for ($run = 0; $run <= 10; $run++) {
                gc_collect_cycles();
                gc_mem_caches();
                memory_reset_peak_usage();
                $memory = memory_get_usage();
                $started = hrtime(true);
                $response = $scenario === 'initial'
                    ? $this->get('/football/market-activity')
                    : $this->getJson('/football/market-activity'.$query);
                $elapsed = round((hrtime(true) - $started) / 1e6, 3);
                if ($run > 0) {
                    $times[] = $elapsed;
                    $peak = max($peak, memory_get_peak_usage() - $memory);
                }
                $response->assertOk();
                if ($scenario !== 'initial') {
                    $response->assertJsonCount(20, 'data');
                }
            }
            sort($times);
            $report['market_activity'][$scenario] = [
                'p50_ms' => $times[4], 'p95_ms' => $times[9],
                'peak_increment_bytes' => $peak, 'response_bytes' => strlen($response->getContent()),
            ];
            $headers = ['Accept-Encoding' => 'gzip'];
            $compressed = $scenario === 'initial'
                ? $this->get('/football/market-activity', $headers)
                : $this->getJson('/football/market-activity'.$query.'&_market_rows=1', $headers);
            $compressed->assertOk()->assertHeader('Content-Encoding', 'gzip');
            $report['market_activity'][$scenario]['gzip_bytes'] = strlen($compressed->getContent());
            if ($scenario !== 'initial') {
                $decoded = json_decode(gzdecode($compressed->getContent()), true);
                $this->assertSame($response->json('data'), $decoded['data']);
                $this->assertSame($response->json('has_more'), $decoded['has_more']);
                $this->assertSame($response->json('next_page'), $decoded['next_page']);
            }
        }
        $path = getenv('BFMARKETS_FIXTURE_BENCHMARK_REPORT');
        if (is_string($path) && str_starts_with($path, '/private/tmp/')) {
            file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT));
        }
        Http::assertNothingSent();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_read_only_timeline_reconciles_split_history_and_repairs_both_stores_without_provider_calls(bool $indexed): void
    {
        config(['services.football_fixture_index' => $indexed]);
        $sync = $this->sync('Football');
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'timestamp' => time() - 600,
            'result_status' => 'Live', 'minutes_status' => '1st half', 'home_score' => 2, 'away_score' => 0];
        $goals = [['id' => 'g1', 'incidentType' => 'goal', 'time' => 8, 'isHome' => true, 'homeScore' => 1, 'awayScore' => 0],
            ['id' => 'g2', 'incidentType' => 'goal', 'time' => 25, 'isHome' => true, 'homeScore' => 2, 'awayScore' => 0]];
        $sync->storeTimeline($match, 'match:123:incidents', ['incidents' => $goals], 'snapshot', microtime(true));
        $complete = $match['timeline'];
        $database = $complete;
        $database['home_goals'] = [$complete['home_goals'][0]];
        DB::table('football_timeline')->where('match_id', '123')->update(['timeline' => json_encode($database)]);
        $match['timeline']['home_goals'] = [$complete['home_goals'][1]];
        $match['timeline']['home_goals'][] = array_replace($complete['home_goals'][0], ['minute' => 30, 'seconds' => 1800]);
        $match['timeline']['incidents_updated_at'] = $database['incidents_updated_at'] - 1;
        $other = ['unique_key' => 'other', 'sportsApiPro_match_id' => '124', 'timestamp' => time() + 600,
            'result_status' => 'Prematch', 'tournament' => 'Other League', 'markets' => ['winner' => [['backOdds' => 2.15]]]];
        storeInRedis('Football:matches', ['known' => $match, 'other' => $other], 2, replace: true);
        $encoded = Redis::get('Football:matches');

        $sync->storeTimeline($match, frameType: 'read', storedTimeline: $database);

        $this->assertSame(['g1', 'g2'], array_column($match['timeline']['home_goals'], 'id'));
        $this->assertSame([8, 25], array_column($match['timeline']['home_goals'], 'minute'));
        $this->assertSame($encoded, Redis::get('Football:matches'));
        $this->assertSame($database, json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $jobs = Bus::dispatched(CallQueuedClosure::class)->filter(static fn (CallQueuedClosure $job): bool => $job->queue === 'sports-timeline');
        $this->assertCount(1, $jobs);
        $sync->storeTimeline($match, frameType: 'read', storedTimeline: $database);
        Bus::assertDispatchedTimes(CallQueuedClosure::class, 1);
        $manager = DB::getFacadeRoot();
        $job = $jobs->first()->withFakeQueueInteractions();
        DB::shouldReceive('transaction')->once()->andThrow(new LockTimeoutException);
        try {
            $job->handle($this->app);
        } finally {
            DB::swap($manager);
        }
        $job->assertReleased(10);
        $this->assertFalse(Cache::store('redis')->lock('Football:timeline-backfill:123:pending', 3600)->get());
        $this->assertSame($encoded, Redis::get('Football:matches'));

        $failure = new \RuntimeException('Disposable database temporarily unavailable');
        DB::shouldReceive('transaction')->once()->andThrow($failure);
        try {
            $jobs->first()->handle($this->app);
            $this->fail('Repair failure must remain retryable.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        } finally {
            DB::swap($manager);
        }
        $this->assertSame($encoded, Redis::get('Football:matches'));
        $jobs->first()->handle($this->app);

        $cached = json_decode(Redis::get('Football:matches'), true)['known']['timeline'];
        $stored = json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true);
        $this->assertSame($stored, $cached);
        $this->assertSame(['g1', 'g2'], array_column($cached['home_goals'], 'id'));
        $otherAfter = getInRedis('Football:matches', readOnly: true, matchIds: ['124'])['other'];
        $this->assertSame($other['markets'], $otherAfter['markets']);
        $this->assertSame($other['result_status'], $otherAfter['result_status']);
        if ($indexed) {
            $index = getInRedis('Football:matches', fixtureIndex: true);
            $selected = getInRedis('Football:matches', readOnly: true, matchIds: ['123'], snapshot: $index);
            $this->assertSame($cached, $selected['known']['timeline']);
            $otherAfter['markets']['winner'][0]['backOdds'] = 2.25;
            storeInRedis('Football:matches', ['other' => $otherAfter], 10, false, fixtureSnapshot: $index);
            storeInRedis('Football:matches', $selected, 10, false, fixtureSnapshot: $index);
            $this->assertSame(2.25, getInRedis('Football:matches', readOnly: true, matchIds: ['124'])['other']['markets']['winner'][0]['backOdds']);
        }
        $corrected = array_replace($match, ['home_score' => 1, 'timeline' => $cached]);
        $sync->storeTimeline($corrected, 'match:123:incidents', ['incidents' => [['id' => 'g1', 'isDeleted' => true]]], 'update');
        Redis::setex('Football:matches', 120, json_encode(['known' => $corrected]));
        $jobs->first()->handle($this->app);
        $afterCorrection = json_decode(Redis::get('Football:matches'), true)['known']['timeline'];
        $this->assertSame(['g2'], array_column($afterCorrection['home_goals'], 'id'));
        $this->assertSame($afterCorrection, json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        Redis::del('Football:matches');
        $jobs->first()->handle($this->app);
        $this->assertNull(Redis::get('Football:matches'));
        $this->assertSame(['g2'], array_column(json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true)['home_goals'], 'id'));
        Http::assertNothingSent();
    }

    public function test_prediction_and_statistics_requests_do_not_wait_for_the_football_write_lock(): void
    {
        $customer = CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]);
        $other = CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]);
        $this->actingAs($customer, 'customers');
        $this->withoutMiddleware(CustomerAuthService::class);
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'timestamp' => time() + 600,
            'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'team1' => 'Home Alpha', 'team2' => 'Away Beta'];
        $encoded = json_encode(['known' => $match]);
        Redis::setex('Football:matches', 120, $encoded);
        $lock = Cache::store('redis')->lock('Football:matches:write-lock', 30);
        $this->assertTrue($lock->get());
        try {
            $this->assertSame(0, app(MatchBackup::class)->process('football'));
            $this->assertFalse($this->sync('Football')->mergePinnacleDrops([
                ['sport' => 'soccer', 'is_live' => false, 'alerted' => time()],
            ], deferIfBusy: true));
            $this->postJson('/football/filter-football', ['prediction' => ['match_id' => '123', 'poll' => '1x2', 'value' => '1']])
                ->assertJsonPath('prediction.value', '1')->assertJsonPath('prediction.counts.1', 1)->assertJsonMissingPath('html');
            $this->postJson('/football/filter-football', ['prediction' => ['match_id' => '123', 'poll' => '1x2', 'value' => '2']])
                ->assertJsonPath('prediction.value', '1')->assertJsonPath('prediction.counts.1', 1);
            $this->actingAs($other, 'customers');
            $this->postJson('/football/filter-football', ['prediction' => ['match_id' => '123', 'poll' => '1x2', 'value' => '2']])
                ->assertJsonPath('prediction.counts.1', 1)->assertJsonPath('prediction.counts.2', 1);
            $this->getJson('/football/matches/123/statistics')->assertJsonPath('html', static fn (string $html): bool => str_contains($html, 'data-statistics-content'));
        } finally {
            $lock->release();
        }
        $this->assertDatabaseCount('prediction_votes', 2);
        $this->assertSame($encoded, Redis::get('Football:matches'));
        $this->assertGreaterThan(100, Redis::ttl('Football:matches'));
        Http::assertNothingSent();
        foreach (['Live', 'Finished'] as $status) {
            Redis::set('Football:matches', json_encode(['known' => array_replace($match, ['result_status' => $status])]));
            $this->postJson('/football/filter-football', ['prediction' => ['match_id' => '123', 'poll' => 'uo', 'value' => 'OVER']])->assertUnprocessable();
        }
        $this->assertDatabaseCount('prediction_votes', 2);
        $busy = Mockery::mock(Lock::class);
        $busy->shouldReceive('block')->once()->with(5, Mockery::type('callable'))->andThrow(LockTimeoutException::class);
        $store = Mockery::mock();
        $store->shouldReceive('lock')->once()->with('Tennis:matches:write-lock', 30)->andReturn($busy);
        Cache::shouldReceive('store')->once()->with('redis')->andReturn($store);
        $this->postJson('/tennis/filter-tennis', ['prediction' => ['match_id' => '123', 'poll' => '1x2', 'value' => '1']])
            ->assertStatus(503)->assertHeader('Retry-After', '1');
        $this->assertDatabaseCount('prediction_votes', 2);
    }

    public function test_tennis_interruption_and_cricket_innings_break_do_not_invent_elapsed_time_expiry(): void
    {
        foreach (['tennis' => 'Delayed', 'cricket' => 'Innings Break'] as $sport => $minutes) {
            $match = ['unique_key' => 'known', 'timestamp' => time() - 86400, 'result_status' => 'Live', 'minutes_status' => $minutes, 'home_score' => 2, 'away_score' => 1];
            $match = app(MatchBackup::class)->transition($match, $sport, time());
            $this->assertFalse(MatchBackup::isHidden($match, $sport));
            MatchBackup::observe($match, $sport, ['status' => ['type' => 'interrupted'], 'changes' => ['changeTimestamp' => time()]], 'match:123');
            $this->assertFalse($match['provider_lifecycle']['active']);
            $this->assertSame(2, $match['home_score']);
            $this->assertSame(1, $match['away_score']);
            $this->assertFalse(MatchBackup::isHidden($match, $sport));
        }
    }

    public function test_private_redis_outage_reconnect_and_database_market_recovery(): void
    {
        $binary = (new ExecutableFinder)->find('redis-server');
        if ($binary === null) {
            $this->markTestSkipped('Redis server executable is required for the disposable outage test.');
        }
        $sync = $this->sync('Basketball');
        $fixture = $this->betfair('Basketball');
        $key = 'Basketball:matches';
        (new ReflectionMethod($sync, 'readBetFairData'))->invoke($sync, ['liveMap' => ['456' => $fixture]], $key, false, 10);
        (new ReflectionMethod($sync, 'readsportApiData'))->invoke($sync, ['events' => [$this->sportsEvent(['startTimestamp' => strtotime($fixture['openTimestamp'])])]], $key, false, 10);
        $saved = getInRedis($key);
        $socket = dirname(getenv('BFMARKETS_TEST_REDIS_SOCKET')).'/outage-'.bin2hex(random_bytes(4)).'.sock';
        $server = null;
        try {
            foreach ([1, 2] as $cycle) {
                $server = new Process([$binary, '--port', '0', '--unixsocket', $socket, '--unixsocketperm', '700', '--save', '', '--appendonly', 'no', '--dir', dirname($socket)], base_path());
                $server->start();
                for ($attempt = 0; $attempt < 100 && ! file_exists($socket); $attempt++) {
                    usleep(10000);
                    clearstatcache(true, $socket);
                }
                $this->assertFileExists($socket, $server->getErrorOutput());
                foreach (['default', 'cache'] as $connection) {
                    config(['database.redis.'.$connection.'.host' => $socket]);
                    Redis::purge($connection);
                }
                Redis::swap(new RedisManager($this->app, config('database.redis.client'), config('database.redis')));
                Cache::purge('redis');
                if ($cycle === 1) {
                    storeInRedis($key, $saved, 1);
                    $this->assertSame($saved, getInRedis($key));
                    $server->stop(1);
                    try {
                        $unavailable = Redis::get($key);
                    } catch (\RedisException $exception) {
                        $unavailable = null;
                    }
                    $this->assertTrue($unavailable === false || $unavailable === null);
                } else {
                    $this->assertNull(getInRedis($key));
                    $sync->mergeBetfairWebSocketData(['456' => $fixture], false);
                    $restored = array_values(getInRedis($key))[0];
                    $this->assertSame('123', (string) $restored['sportsApiPro_match_id']);
                    $this->assertTrue($restored['data_sync_complete']);
                    $expected = array_values(array_values($saved[array_key_first($saved)]['markets'])[0])[0];
                    $actual = array_values(array_values($restored['markets'])[0])[0];
                    foreach (['marketId', 'runnerId', 'initialBackOdds', 'initialBackOddsTimestamp', 'currentBackOdds', 'backOddsHistory'] as $field) {
                        $this->assertEquals($expected[$field], $actual[$field], $field);
                    }
                    $this->assertSame(1, BasketballMatch::query()->count());
                }
            }
        } finally {
            $server?->stop(1);
        }
    }

    public function test_concurrent_api_pool_preserves_results_errors_and_bounds_in_flight_requests(): void
    {
        $script = <<<'PYTHON'
import json,time,threading
from http.server import ThreadingHTTPServer,BaseHTTPRequestHandler
active=0
peak=0
lock=threading.Lock()
class Handler(BaseHTTPRequestHandler):
 def log_message(self,*args):pass
 def do_GET(self):
  global active,peak
  if self.path=='/metrics':
   body=json.dumps({'peak':peak}).encode();code=200
  else:
   with lock:active+=1;peak=max(peak,active)
   time.sleep(1.2 if self.path=='/slow' else .12)
   body=(b'not-json' if self.path=='/invalid' else json.dumps({'path':self.path,'ok':self.path!='/error'}).encode())
   code=503 if self.path=='/error' else 200
   with lock:active-=1
  self.send_response(code);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body)
server=ThreadingHTTPServer(('127.0.0.1',0),Handler)
print(server.server_port,flush=True)
server.serve_forever()
PYTHON;
        $server = new Process(['python3', '-u', '-c', $script]);
        $server->start();
        try {
            $ready = $server->waitUntil(static fn (string $type, string $output): bool => preg_match('/^\d+$/m', $output) === 1);
            $this->assertTrue($ready);
            $base = 'http://127.0.0.1:'.trim($server->getOutput());
            $requests = [];
            foreach (['first' => '/first', 'second' => '/second', 'error' => '/error', 'invalid' => '/invalid'] as $name => $path) {
                $requests[$name] = ['url' => $base.$path, 'key' => ['x-test' => 'isolated'], 'options' => ['timeout' => 2]];
            }
            $results = ApiCallPool($requests, 2);

            $this->assertSame(array_keys($requests), array_keys($results));
            $this->assertSame(['path' => '/first', 'ok' => true], $results['first']['response']);
            $this->assertSame(503, $results['error']['diagnostics']['http_status']);
            $this->assertNull($results['invalid']['response']);
            $this->assertNotNull($results['invalid']['diagnostics']['json_error']);
            $this->assertSame(2, ApiCall($base.'/metrics', [])['peak']);
            $failures = ApiCallPool([
                'slow' => ['url' => $base.'/slow', 'key' => [], 'options' => ['timeout' => 1]],
                'refused' => ['url' => 'http://127.0.0.1:1/unavailable', 'key' => [], 'options' => ['timeout' => 1]],
                'healthy' => ['url' => $base.'/healthy', 'key' => [], 'options' => ['timeout' => 2]],
            ], 2);
            $this->assertNull($failures['slow']['response']);
            $this->assertSame(CURLE_OPERATION_TIMEDOUT, $failures['slow']['diagnostics']['curl_errno']);
            $this->assertNull($failures['refused']['response']);
            $this->assertSame(CURLE_COULDNT_CONNECT, $failures['refused']['diagnostics']['curl_errno']);
            $this->assertSame('/healthy', $failures['healthy']['response']['path']);

        } finally {
            $server->stop(1);
        }
    }

    public function test_scheduled_synchronization_is_deduplicated_and_released_after_worker_execution(): void
    {
        $controller = Mockery::mock(CricketSyncController::class);
        $controller->shouldReceive('syncSportsApiProLiveData')->once()->andReturn([]);
        $this->app->instance($controller::class, $controller);
        queueSportsSynchronization($controller::class, 'syncSportsApiProLiveData');
        queueSportsSynchronization($controller::class, 'syncSportsApiProLiveData');

        Bus::assertDispatchedTimes(CallQueuedClosure::class, 1);
        $job = Bus::dispatched(CallQueuedClosure::class)->first();
        $this->assertSame('sports-realtime', $job->connection);
        $this->assertSame('sports-sync-live', $job->queue);
        $job->handle($this->app);
        queueSportsSynchronization($controller::class, 'syncSportsApiProLiveData');
        Bus::assertDispatchedTimes(CallQueuedClosure::class, 2);

        $football = Mockery::mock(FootballSyncController::class);
        $football->shouldReceive('syncSportsApiProLiveData')->once()->andThrow(new LockTimeoutException);
        $football->shouldReceive('syncSportsApiProLiveData')->once()->andReturn([]);
        $this->app->instance(FootballSyncController::class, $football);
        queueSportsSynchronization(FootballSyncController::class, 'syncSportsApiProLiveData');
        $footballJob = Bus::dispatched(CallQueuedClosure::class)->last()->withFakeQueueInteractions();
        $footballJob->handle($this->app);
        $footballJob->assertReleased(2);
        queueSportsSynchronization(FootballSyncController::class, 'syncSportsApiProLiveData');
        Bus::assertDispatchedTimes(CallQueuedClosure::class, 3);
        $footballJob->handle($this->app);
        queueSportsSynchronization(FootballSyncController::class, 'syncSportsApiProLiveData');
        Bus::assertDispatchedTimes(CallQueuedClosure::class, 4);
    }

    public function test_pending_timeline_history_is_not_duplicated_while_waiting_for_a_worker(): void
    {
        $controller = $this->sync('Football');
        $match = ['unique_key' => 'timeline-test', 'sportsApiPro_match_id' => '123', 'result_status' => 'Live', 'minutes_status' => '1st half', 'timestamp' => time() - 1200, 'home_score' => 0, 'away_score' => 0];
        $controller->storeTimeline($match, payload: ['timeline_counts' => ['home_yellow_cards' => 1]]);
        Cache::store('redis')->forget('Football:timeline-backfill:123');
        $controller->storeTimeline($match, payload: ['timeline_counts' => ['home_yellow_cards' => 2]]);

        $jobs = Bus::dispatched(CallQueuedClosure::class)->filter(static fn (CallQueuedClosure $job): bool => $job->queue === 'sports-timeline');
        $this->assertCount(1, $jobs);
        $this->assertSame('sports-realtime', $jobs->first()->connection);
    }

    public function test_live_goal_keeps_its_observed_minute_until_the_provider_supplies_the_exact_time(): void
    {
        config(['services.football_fixture_index' => true]);
        $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => '123', 'timestamp' => time() - 1020,
            'current_period_start_timestamp' => time() - 1020, 'result_status' => 'Live', 'minutes_status' => '1st half',
            'home_score' => 0, 'away_score' => 0, 'team1' => 'Home', 'team2' => 'Away', 'tournament' => 'Serie A', 'tournament_country' => 'Italy', 'markets' => []];
        storeInRedis('Football:matches', ['known' => $match]);
        $listener = app(ListenSportsApiPro::class);
        $method = new ReflectionMethod($listener, 'updateFootballCache');
        $score = ['homeScore.current' => 1, 'changes.changeTimestamp' => 10];

        $method->invoke($listener, 'match:123', $score);

        $cached = getInRedis('Football:matches', readOnly: true, matchIds: ['123'])['known'];
        $goal = $cached['timeline']['home_goals'][0];
        $this->assertSame(17, $goal['minute']);
        $this->assertTrue($goal['time_known']);
        $this->assertTrue($goal['time_estimated']);
        $this->assertSame(['17'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('home_goals'), true));
        $this->assertSame($cached['timeline'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $shown = app(FootballController::class)->footballTimeline($cached, $cached['timeline']);
        $this->assertSame("~17'", $shown['events'][0]['minute_label']);
        $this->assertSame(17 / 90 * 100, $shown['events'][0]['left']);
        $this->assertSame([], $shown['untimed_events']['home']);
        $cached['current_period_start_timestamp'] -= 300;
        storeInRedis('Football:matches', ['known' => $cached]);
        $method->invoke($listener, 'match:123', $score);
        $incident = ['id' => 'real-goal', 'incidentType' => 'goal', 'isHome' => true, 'homeScore' => 1, 'awayScore' => 0];
        $method->invoke($listener, 'match:123:incidents', ['incidents' => [$incident]], 'update');
        $cached = getInRedis('Football:matches', readOnly: true, matchIds: ['123'])['known'];
        $this->assertSame(['real-goal'], array_column($cached['timeline']['home_goals'], 'id'));
        $this->assertSame([17], array_column($cached['timeline']['home_goals'], 'minute'));
        $this->assertTrue($cached['timeline']['home_goals'][0]['time_estimated']);
        $method->invoke($listener, 'match:123:incidents', ['incidents' => [array_replace($incident, ['time' => 16])]], 'update');
        $cached = getInRedis('Football:matches', readOnly: true, matchIds: ['123'])['known'];
        $this->assertSame([16], array_column($cached['timeline']['home_goals'], 'minute'));
        $this->assertFalse($cached['timeline']['home_goals'][0]['time_estimated']);
        $this->assertSame(['16'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('home_goals'), true));
        $this->assertSame($cached['timeline'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        $method->invoke($listener, 'match:123', ['homeScore.current' => 2, 'status.code' => 7, 'status.type' => 'inprogress', 'time.currentPeriodStartTimestamp' => time() - 2880, 'time.injuryTime2' => 3, 'changes.changeTimestamp' => 11]);
        $cached = getInRedis('Football:matches', readOnly: true, matchIds: ['123'])['known'];
        $this->assertSame([16, 90], array_column($cached['timeline']['home_goals'], 'minute'));
        $this->assertSame([0, 3], array_column($cached['timeline']['home_goals'], 'added_time'));
        $this->assertSame(['16', '90+3'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('home_goals'), true));
        $this->assertSame($cached['timeline'], json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true));
        Http::assertNothingSent();
    }

    public function test_football_live_frame_defers_on_a_busy_write_lock_and_can_be_replayed(): void
    {
        config(['services.football_fixture_index' => true]);
        $fixture = ['sportsApiPro_match_id' => 123, 'unique_key' => 'known', 'timestamp' => time() - 120,
            'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'home_score' => 0, 'away_score' => 0,
            'team1' => 'Home', 'team2' => 'Away', 'tournament' => 'Serie A', 'tournament_country' => 'Italy', 'markets' => []];
        storeInRedis('Football:matches', ['known' => $fixture, 'other' => [...$fixture, 'unique_key' => 'other', 'sportsApiPro_match_id' => 124]]);
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')['football'];
        $socket = Mockery::mock(WebsocketConnection::class);
        $subscriptions = [];
        $method = new ReflectionMethod($listener, 'processSportsFrame');
        $frame = ['type' => 'update', 'channel' => 'match:123', 'data' => [
            'id' => 123, 'status.code' => 6, 'status.type' => 'inprogress', 'homeScore.current' => 1,
            'changes.changeTimestamp' => time(),
        ]];
        $arguments = ['football', $config, $frame, $socket, &$subscriptions, null, true];
        $lock = Cache::store('redis')->lock('Football:matches:write-lock', 30);
        $this->assertTrue($lock->get());
        try {
            $this->assertThrows(fn () => $method->invokeArgs($listener, $arguments), LockTimeoutException::class);
            $this->assertSame('Prematch', getInRedis('Football:matches', readOnly: true, matchIds: [123])['known']['result_status']);
        } finally {
            $lock->release();
        }

        $method->invokeArgs($listener, $arguments);
        $method->invokeArgs($listener, $arguments);

        $matches = getInRedis('Football:matches', readOnly: true, matchIds: [123, 124]);
        $this->assertSame('Live', $matches['known']['result_status']);
        $this->assertSame(1, $matches['known']['home_score']);
        $this->assertCount(1, $matches['known']['timeline']['home_goals']);
        $this->assertSame('Prematch', $matches['other']['result_status']);
    }

    public function test_restart_snapshots_and_score_only_updates_recover_missing_goal_history(): void
    {
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $request = Request::create('/', 'POST', ['type' => 'finished']);
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        $listener = app(ListenSportsApiPro::class);
        $config = (new ReflectionClass($listener))->getConstant('SPORTS')['football'];
        $socket = Mockery::mock(WebsocketConnection::class);
        $subscriptions = [];
        foreach (['snapshot', 'update'] as $index => $type) {
            $id = (string) (123 + $index);
            $match = ['unique_key' => 'known', 'sportsApiPro_match_id' => $id, 'betfair_match_id' => null, 'tournament' => 'Test League', 'timestamp' => time() - 1800, 'current_period_start_timestamp' => time() - 1800, 'result_status' => 'Live', 'minutes_status' => '1st half', 'home_score' => $type === 'snapshot' ? 1 : 0, 'away_score' => 0, 'team1' => 'Home Alpha', 'team2' => 'Away Beta', 'markets' => []];
            Redis::setex('Football:matches', 120, json_encode(['known' => $match], JSON_THROW_ON_ERROR));
            $frame = ['type' => $type, 'channel' => 'match:'.$id, 'data' => ['id' => (int) $id, 'homeScore.current' => 1, 'awayScore.current' => 0, 'changes.changeTimestamp' => 20]];
            if ($type === 'snapshot') {
                $frame['data'] += ['status.code' => 6, 'status.type' => 'inprogress'];
            }

            $writer = Cache::store('redis')->lock('Football:matches:write-lock', 30);
            $this->assertTrue($writer->get());
            $timer = EventLoop::delay(0.05, static function () use ($writer): void {
                $writer->release();
            });
            try {
                (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $frame, $socket, &$subscriptions, new TimeoutCancellation(2)]);
            } finally {
                EventLoop::cancel($timer);
                $writer->release();
            }

            $updated = getInRedis('Football:matches')['known'];
            $this->assertSame(1, $updated['home_score']);
            $this->assertCount(1, $updated['timeline']['home_goals']);
            $this->assertTrue($updated['timeline']['home_goals'][0]['time_known']);
            $this->assertTrue($updated['timeline']['home_goals'][0]['time_estimated']);
            $this->assertSame(30, $updated['timeline']['home_goals'][0]['minute']);
            $this->assertSame('score', $updated['timeline']['home_goals'][0]['source']);
            $this->assertSame($updated['timeline'], json_decode(DB::table('football_timeline')->where('match_id', $id)->value('timeline'), true));
            $rendered = app(FootballController::class)->footballTimeline($updated, $updated['timeline']);
            $this->assertSame([], $rendered['untimed_events']['home']);
            $this->assertSame("~30'", $rendered['events'][0]['minute_label']);
            $this->assertSame([], app(FootballController::class)->getFootballMatches());
            $jobs = Bus::dispatched(CallQueuedClosure::class)->filter(static fn (CallQueuedClosure $job): bool => $job->queue === 'sports-timeline');
            $this->assertCount($index + 1, $jobs);
            $this->assertSame('sports-realtime', $jobs->last()->connection);
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $frame, $socket, &$subscriptions]);
            $this->assertCount($index + 1, Bus::dispatched(CallQueuedClosure::class)->filter(static fn (CallQueuedClosure $job): bool => $job->queue === 'sports-timeline'));
            $this->assertCount(1, getInRedis('Football:matches')['known']['timeline']['home_goals']);
            $manager = Redis::getFacadeRoot();
            $job = $jobs->last()->withFakeQueueInteractions();
            Redis::shouldReceive('eval')->once()->andThrow(new LockTimeoutException('Isolated recovery failure before outbound HTTP'));
            try {
                $job->handle($this->app);
            } finally {
                Redis::swap($manager);
            }
            $job->assertReleased(2);
            $this->assertFalse(Cache::store('redis')->lock('Football:timeline-backfill:'.$id.':pending', 3600)->get());
            $this->assertCount(1, getInRedis('Football:matches')['known']['timeline']['home_goals']);

            $quotaBlocked = Mockery::mock($manager);
            $quotaBlocked->shouldReceive('eval')->atLeast()->once()->andReturnUsing(
                static fn (string $script, mixed ...$args) => str_starts_with($script, 'local total = ') ? 0 : $manager->eval($script, ...$args)
            );
            $job->withFakeQueueInteractions();
            Redis::swap($quotaBlocked);
            try {
                $job->handle($this->app);
            } finally {
                Redis::swap($manager);
            }
            $job->assertReleased(60);
            $this->assertFalse(Cache::store('redis')->lock('Football:timeline-backfill:'.$id.':pending', 3600)->get());

            $incidents = ['type' => 'snapshot', 'channel' => 'match:'.$id.':incidents', 'data' => ['incidents' => [['id' => 'goal-'.$id, 'incidentType' => 'goal', 'time' => 25, 'isHome' => true, 'homeScore' => 1, 'awayScore' => 0]]]];
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $incidents, $socket, &$subscriptions]);
            $restored = getInRedis('Football:matches')['known']['timeline'];
            $this->assertSame([25], array_column($restored['home_goals'], 'minute'));
            $this->assertSame(['goal-'.$id], array_column($restored['home_goals'], 'id'));
            $this->assertSame($restored, json_decode(DB::table('football_timeline')->where('match_id', $id)->value('timeline'), true));

            $job->withFakeQueueInteractions();
            Redis::swap($quotaBlocked);
            try {
                $job->handle($this->app);
            } finally {
                Redis::swap($manager);
            }
            $job->assertNotReleased();

            $request->merge(['type' => 'live']);
            $groups = app(FootballController::class)->getFootballMatches();
            $html = view('users.sports.football.footballDetails', ['data' => $groups])->render();
            $this->assertStringContainsString('data-timeline-event="goal-'.$id.'"', $html);
            $request->merge(['type' => 'finished']);

            $frame['type'] = 'update';
            $frame['data'] = ['homeScore.current' => 3, 'changes.changeTimestamp' => 21];
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $frame, $socket, &$subscriptions]);
            $thirdGoal = ['id' => 'third-'.$id, 'incidentType' => 'goal', 'time' => 40, 'isHome' => true, 'homeScore' => 3, 'awayScore' => 0];
            $incidents['type'] = 'update';
            $incidents['data'] = ['incidents' => [$thirdGoal]];
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $incidents, $socket, &$subscriptions]);
            $partial = getInRedis('Football:matches')['known']['timeline'];
            $this->assertCount(3, $partial['home_goals']);
            $this->assertSame([25, 30, 40], array_column($partial['home_goals'], 'minute'));
            $this->assertSame('score-home-goal-2', $partial['home_goals'][1]['id']);
            $frame['data'] = ['homeScore.current' => 2, 'changes.changeTimestamp' => 22];
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $frame, $socket, &$subscriptions]);
            $incidents['data'] = ['incidents' => [['id' => 'third-'.$id, 'isDeleted' => true], array_replace($thirdGoal, ['id' => 'second-'.$id, 'time' => 35, 'homeScore' => 2])]];
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $incidents, $socket, &$subscriptions]);
            $corrected = getInRedis('Football:matches')['known']['timeline'];
            $this->assertSame([25, 35], array_column($corrected['home_goals'], 'minute'));
            $this->assertSame(['goal-'.$id, 'second-'.$id], array_column($corrected['home_goals'], 'id'));
            $this->assertSame($corrected, json_decode(DB::table('football_timeline')->where('match_id', $id)->value('timeline'), true));
            $frame['data'] = ['awayScore.current' => 1, 'changes.changeTimestamp' => 23];
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $frame, $socket, &$subscriptions]);
            $incidents['data'] = ['incidents' => [array_replace($thirdGoal, ['id' => 'own-'.$id, 'incidentClass' => 'ownGoal', 'homeScore' => 2, 'awayScore' => 1])]];
            (new ReflectionMethod($listener, 'processSportsFrame'))->invokeArgs($listener, ['football', $config, $incidents, $socket, &$subscriptions]);
            $ownGoal = getInRedis('Football:matches')['known']['timeline'];
            $this->assertCount(3, $ownGoal['home_goals']);
            $this->assertSame([], $ownGoal['away_goals']);
            $this->assertSame(['goal-'.$id, 'second-'.$id, 'own-'.$id], array_column($ownGoal['home_goals'], 'id'));
            $this->assertSame($ownGoal, json_decode(DB::table('football_timeline')->where('match_id', $id)->value('timeline'), true));
        }
        Http::assertNothingSent();
    }
}
