<?php

namespace Tests\Feature;

use App\Console\Commands\ListenBetfairOdds;
use App\Http\Controllers\Users\HorseRacing\HorseRacingController;
use App\Services\CustomerAuthService;
use App\Services\HorseRacingMarketPressure as Pressure;
use App\Services\HorseRacingOddsStream;
use Database\Factories\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class HorseRacingMarketPressureTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_detail_endpoint_exposes_estimates_only_to_subscribed_customers_and_never_internal_state(bool $subscribed): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        if ($subscribed) {
            $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        }
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time(), 'session' => 10]);
        Cache::store('redis')->put('Betfair:racing:feed:horse_prematch', ['state' => 'live', 'at' => time()]);
        $race = $this->race() + ['team1' => 'Test Course', 'team2' => 'Test Race', 'tournament' => 'Meeting', 'status' => 'Prematch', 'minutes' => 'Soon', 'id' => '1.123'];
        $race['timestamp'] = time() + 200;
        $state = Pressure::observe($this->quote(), [], $race, microtime(true) - 2, $this->feed());
        $quote = $this->quote(['backSize' => 9000, 'backOdds' => 1.99]);
        $state = Pressure::observe($quote, $state, $race, microtime(true) - 1, $this->feed());
        $race['markets']['1.123_WIN'] = [$quote + ['_estimated_pressure' => $state]];
        $this->partialMock(HorseRacingController::class, function ($mock) use ($race): void {
            $mock->shouldReceive('getHorseRacingMatchDetail')->with('1.123')->andReturn($race);
        });
        $response = $this->getJson(route('horseracing.matches.show', ['matchId' => '1.123'], false));
        $response->assertDontSee('_estimated_pressure');
        if ($subscribed) {
            $response->assertOk()->assertJsonPath('markets.0.runners.0.estimated_pressure.total.back_activity', 1000);
        } else {
            $response->assertForbidden()->assertDontSee('estimated_pressure');
        }
    }

    private const START = 2000000000;

    private function race(): array
    {
        return ['timestamp' => self::START, 'market_status' => 'OPEN', 'result_status' => 'Prematch', 'betfair_match_id' => '1.123'];
    }

    private function feed(): array
    {
        return ['state' => 'live', 'session' => 10];
    }

    private function quote(array $changes = []): array
    {
        return array_replace(['marketId' => '1.123', 'runnerId' => 1, 'marketType' => 'WIN', 'handicap' => 0,
            'backOdds' => 2.0, 'layOdds' => 2.02, 'backSize' => 10000, 'laySize' => 10000,
            'liquidity_session' => 10, 'liquidity_feed' => 'horse_prematch', 'liquidity_book' => 'same-members'], $changes);
    }

    private function baseline(float $remaining = 500): array
    {
        return Pressure::observe($this->quote(), [], $this->race(), self::START - $remaining, $this->feed());
    }

    public function test_pressure_keeps_current_session_identity_after_json_precision_round_trip(): void
    {
        $session = 1796471899.712878;
        $feed = ['state' => 'live', 'session' => $session];
        $quote = $this->quote(['liquidity_session' => 1796471899.7129]);
        $state = Pressure::observe($quote, [], $this->race(), self::START - 500, $feed);
        $state = Pressure::observe(array_replace($quote, ['backSize' => 9000, 'backOdds' => 1.99, 'layOdds' => 2.01]), $state, $this->race(), self::START - 499, $feed);
        $precision = ini_get('serialize_precision');
        try {
            ini_set('serialize_precision', '14');
            $state = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', $precision);
        }
        $result = Pressure::summary($state, $this->race(), self::START - 499, $feed);
        $this->assertSame('monitoring', $result['status']);
        $this->assertSame(1000.0, $result['total']['back_activity']);
        $changed = Pressure::summary($state, $this->race(), self::START - 499, ['state' => 'live', 'session' => $session + 1]);
        $this->assertSame('stale', $changed['status']);
        $this->assertFalse($changed['total']['available']);
    }

    public function test_reductions_estimate_consumption_and_use_the_requested_net_formula(): void
    {
        $state = Pressure::observe($this->quote(['backSize' => 2000, 'backOdds' => 1.99, 'layOdds' => 2.01]),
            $this->baseline(), $this->race(), self::START - 499, $this->feed());
        $state = Pressure::observe($this->quote(['backSize' => 2000, 'laySize' => 7000]),
            $state, $this->race(), self::START - 498, $this->feed());
        $result = Pressure::summary($state, $this->race(), self::START - 498, $this->feed());
        $this->assertSame(8000.0, $result['total']['back_activity']);
        $this->assertSame(3000.0, $result['total']['lay_activity']);
        $this->assertEqualsWithDelta(45.45454545, $result['total']['net'], 0.00001);
        $this->assertEqualsWithDelta(100, $result['total']['back_percent'] + $result['total']['lay_percent'], 0.00001);
        $this->assertSame('BACK', $result['total']['direction']);
        $this->assertFalse($result['total']['mixed']);
        $this->assertSame(2.0, $result['baseline_back_odds']);
        $this->assertSame(2.02, $result['baseline_lay_odds']);
    }

    #[TestWith([10000, 2000, 2.01, 2.03, 0, 8000, 'LAY', false])]
    #[TestWith([2000, 10000, 1.99, 2.01, 8000, 0, 'BACK', false])]
    #[TestWith([2000, 9000, 2.01, 2.03, 0, 1000, 'NEUTRAL', true])]
    #[TestWith([9000, 2000, 1.99, 2.01, 1000, 0, 'NEUTRAL', true])]
    #[TestWith([9000, 9000, 2.0, 2.02, 0, 0, 'NEUTRAL', false])]
    public function test_each_update_requires_the_matching_price_move_before_accumulating_activity(int $back, int $lay, float $odds, float $layOdds, int $b, int $l, string $direction, bool $mixed): void
    {
        $state = Pressure::observe($this->quote(['backSize' => $back, 'laySize' => $lay, 'backOdds' => $odds, 'layOdds' => $layOdds]), $this->baseline(), $this->race(), self::START - 499, $this->feed());
        $total = Pressure::summary($state, $this->race(), self::START - 499, $this->feed())['total'];
        $this->assertSame((float) $b, $total['back_activity']);
        $this->assertSame((float) $l, $total['lay_activity']);
        $this->assertSame($direction, $total['direction']);
        $this->assertSame($mixed, $total['mixed']);
        if ($b + $l > 0 && ! $mixed) {
            $this->assertEqualsWithDelta(100 * ($b - $l) / ($b + $l), $total['net'], 0.00001);
        } else {
            $this->assertNull($total['net']);
            $this->assertNull($total['back_percent']);
            $this->assertNull($total['lay_percent']);
        }
    }

    #[TestWith([2.0, 1.99, 2.02])]
    #[TestWith([20.0, 19.5, 20.5])]
    public function test_activity_is_a_liquidity_amount_and_is_not_scaled_by_odds_or_the_size_of_the_price_move(float $initial, float $current, float $layOdds): void
    {
        $quote = $this->quote(['backOdds' => $initial, 'layOdds' => $layOdds]);
        $state = Pressure::observe($quote, [], $this->race(), self::START - 500, $this->feed());
        $state = Pressure::observe(array_replace($quote, ['backOdds' => $current, 'backSize' => 9000]), $state, $this->race(), self::START - 499, $this->feed());
        $total = Pressure::summary($state, $this->race(), self::START - 499, $this->feed())['total'];
        $this->assertSame(1000.0, $total['back_activity']);
        $this->assertSame(0.0, $total['lay_activity']);
        $this->assertSame(100.0, $total['net']);
    }

    public function test_additions_are_not_counted_as_consumption_and_zero_denominator_is_not_fabricated(): void
    {
        $baseline = $this->baseline();
        $this->assertNull(Pressure::summary($baseline, $this->race(), self::START - 500, $this->feed())['total']['back_activity']);
        $state = Pressure::observe($this->quote(['backSize' => 11000, 'laySize' => 12000]), $baseline, $this->race(), self::START - 499, $this->feed());
        $result = Pressure::summary($state, $this->race(), self::START - 499, $this->feed())['total'];
        $this->assertSame(1000.0, $result['back_added']);
        $this->assertSame(2000.0, $result['lay_added']);
        $this->assertSame(0.0, $result['back_activity']);
        $this->assertSame(0.0, $result['lay_activity']);
        $this->assertNull($result['net']);
        $this->assertNull($result['back_percent']);
        $this->assertSame('NEUTRAL', $result['direction']);
    }

    public function test_monitoring_starts_at_ten_minutes_and_freezes_at_the_scheduled_start(): void
    {
        $warm = Pressure::observe($this->quote(), [], $this->race(), self::START - 601, $this->feed());
        $waiting = Pressure::summary($warm, $this->race(), self::START - 601, $this->feed());
        $this->assertSame('waiting', $waiting['status']);
        $this->assertFalse($waiting['total']['available']);
        $state = $this->baseline(600);
        $state = Pressure::observe($this->quote(['backSize' => 9000, 'backOdds' => 1.99]), $state, $this->race(), self::START - 599, $this->feed());
        $this->assertSame($state, Pressure::observe($this->quote(['backSize' => 0]), $state, $this->race(), self::START, $this->feed()));
        $result = Pressure::summary($state, $this->race(), self::START + 100, []);
        $this->assertSame('stopped', $result['status']);
        $this->assertFalse($result['monitoring']);
        $this->assertSame(1000.0, $result['total']['back_activity']);
    }

    public function test_the_first_update_in_the_monitoring_window_uses_the_warm_websocket_baseline(): void
    {
        $state = Pressure::observe($this->quote(), [], $this->race(), self::START - 610, $this->feed());
        $state = Pressure::observe($this->quote(['backSize' => 9000, 'backOdds' => 1.99]), $state, $this->race(), self::START - 600, $this->feed());
        $result = Pressure::summary($state, $this->race(), self::START - 600, $this->feed());
        $this->assertSame('monitoring', $result['status']);
        $this->assertSame(1000.0, $result['total']['back_activity']);
        $this->assertSame(100.0, $result['total']['net']);
        $this->assertFalse($result['last_five']['available']);
    }

    public function test_final_five_direction_updates_back_mixed_back_lay_before_the_race_starts(): void
    {
        $state = $this->baseline(310);
        $observations = [
            [299, 9000, 10000, 1.99, 2.01, 'BACK', false],
            [269, 8500, 10000, 2.00, 2.02, 'NEUTRAL', true],
            [239, 8000, 10000, 1.98, 2.00, 'BACK', false],
            [209, 8000, 7000, 2.02, 2.04, 'LAY', false],
            [179, 3000, 7000, 1.97, 1.99, 'BACK', false],
        ];
        foreach ($observations as [$seconds, $backSize, $laySize, $backOdds, $layOdds, $direction, $mixed]) {
            $at = self::START - $seconds;
            $state = Pressure::observe($this->quote(compact('backSize', 'laySize', 'backOdds', 'layOdds')), $state, $this->race(), $at, $this->feed());
            $summary = Pressure::summary($state, $this->race(), $at, $this->feed());
            $this->assertTrue($summary['monitoring']);
            $this->assertSame('monitoring', $summary['status']);
            $this->assertSame($direction, $summary['last_five']['direction']);
            $this->assertSame($mixed, $summary['last_five']['mixed']);
        }
        $this->assertSame(6500.0, $summary['last_five']['back_activity']);
        $this->assertSame(3000.0, $summary['last_five']['lay_activity']);
    }

    public function test_final_five_minute_totals_update_on_the_first_observation_received_inside_the_window(): void
    {
        $state = $this->baseline(310);
        $state = Pressure::observe($this->quote(['backSize' => 9000, 'backOdds' => 1.99, 'layOdds' => 2.00]), $state, $this->race(), self::START - 299, $this->feed());
        $first = Pressure::summary($state, $this->race(), self::START - 299, $this->feed());
        $this->assertTrue($first['last_five']['available']);
        $this->assertSame(1000.0, $first['last_five']['back_activity']);
        $this->assertSame(100.0, $first['last_five']['net']);
        $state = Pressure::observe($this->quote(['backSize' => 8500, 'laySize' => 9900, 'backOdds' => 1.98, 'layOdds' => 2.01]), $state, $this->race(), self::START - 298, $this->feed());
        $result = Pressure::summary($state, $this->race(), self::START - 298, $this->feed());
        $this->assertTrue($result['final_five']);
        $this->assertSame(1500.0, $result['total']['back_activity']);
        $this->assertSame(1500.0, $result['last_five']['back_activity']);
        $this->assertSame(100.0, $result['last_five']['lay_activity']);
    }

    public function test_final_five_totals_exclude_earlier_activity_and_update_before_the_off(): void
    {
        $state = $this->baseline(400);
        $state = Pressure::observe($this->quote(['backSize' => 9000, 'backOdds' => 1.99]), $state, $this->race(), self::START - 310, $this->feed());
        $before = Pressure::summary($state, $this->race(), self::START - 301, $this->feed());
        $this->assertSame(1000.0, $before['total']['back_activity']);
        $this->assertFalse($before['last_five']['available']);

        $state = Pressure::observe($this->quote(['backSize' => 8500, 'backOdds' => 1.98]), $state, $this->race(), self::START - 300, $this->feed());
        $inside = Pressure::summary($state, $this->race(), self::START - 300, $this->feed());
        $this->assertTrue($inside['monitoring']);
        $this->assertSame(500.0, $inside['last_five']['back_activity']);
        $this->assertSame(1500.0, $inside['total']['back_activity']);

        $state = Pressure::observe($this->quote(['backSize' => 8000, 'backOdds' => 1.97]), $state, $this->race(), self::START - 33, $this->feed());
        $last = Pressure::summary($state, $this->race(), self::START - 33, $this->feed());
        $this->assertSame('monitoring', $last['status']);
        $this->assertSame(1000.0, $last['last_five']['back_activity']);
    }

    public function test_rest_duplicate_out_of_order_and_late_backlog_updates_do_not_inflate_totals(): void
    {
        $state = $this->baseline();
        $rest = $this->quote(['backSize' => 1]);
        unset($rest['liquidity_session']);
        $this->assertSame($state, Pressure::observe($rest, $state, $this->race(), self::START - 499, $this->feed()));
        $this->assertSame($state, Pressure::observe($this->quote(['backSize' => 1]), $state, $this->race(), self::START - 500, $this->feed()));
        $this->assertSame($state, Pressure::observe($this->quote(['backSize' => 1, '_observed_at' => self::START - 501]), $state, $this->race(), self::START - 499, $this->feed()));
        $this->assertSame($state, Pressure::observe($this->quote(['backSize' => 1, '_observed_at' => self::START - 500]), $state, $this->race(), self::START - 400, $this->feed()));
    }

    #[TestWith(['session'])]
    #[TestWith(['members'])]
    #[TestWith(['identity'])]
    public function test_reconnect_membership_and_selection_changes_require_a_new_baseline(string $change): void
    {
        $quote = $this->quote(['backSize' => 1]);
        $feed = $this->feed();
        $now = self::START - 499;
        if ($change === 'session') {
            $quote['liquidity_session'] = $feed['session'] = 11;
        } elseif ($change === 'members') {
            $quote['liquidity_book'] = 'new-members';
        } else {
            $quote['runnerId'] = 2;
        }
        $state = Pressure::observe($quote, $this->baseline(), $this->race(), $now, $feed);
        $this->assertNull(Pressure::summary($state, $this->race(), $now, $feed)['total']['back_activity']);
    }

    public function test_invalid_suspended_and_stale_data_is_not_presented_as_a_zero_signal(): void
    {
        $baseline = $this->baseline();
        $this->assertSame([], Pressure::observe($this->quote(['backSize' => -1]), $baseline, $this->race(), self::START - 499, $this->feed()));
        $this->assertSame([], Pressure::observe($this->quote(), $baseline, $this->race(), self::START - 499, ['state' => 'stale']));
        $state = Pressure::observe($this->quote(['backSize' => 9000]), $baseline, $this->race(), self::START - 499, $this->feed());
        $result = Pressure::summary($state, $this->race(), self::START - 400, ['state' => 'stale', 'session' => 10]);
        $this->assertSame('stale', $result['status']);
        $this->assertNull($result['total']['back_activity']);
        $this->assertNull($result['total']['net']);
    }

    public function test_quiet_delta_books_keep_accumulated_activity_and_compare_the_next_real_update(): void
    {
        $race = $this->race();
        $state = $this->baseline(600);
        $state = Pressure::observe($this->quote(['backSize' => 9000, 'backOdds' => 1.99]), $state, $race, self::START - 599, $this->feed());

        $quiet = Pressure::summary($state, $race, self::START - 408, $this->feed());
        $this->assertSame('monitoring', $quiet['status']);
        $this->assertSame(1000.0, $quiet['total']['back_activity']);
        $this->assertSame((float) (self::START - 599), $quiet['observed_at']);
        $this->assertSame((float) (self::START - 408), $quiet['validated_at']);

        $state = Pressure::observe($this->quote(['backSize' => 8500, 'backOdds' => 1.98]), $state, $race, self::START - 408, $this->feed());
        $result = Pressure::summary($state, $race, self::START - 408, $this->feed());
        $this->assertSame('monitoring', $result['status']);
        $this->assertSame(1500.0, $result['total']['back_activity']);
        $this->assertSame(100.0, $result['total']['net']);
        $this->assertSame('stale', Pressure::summary($state, $race, self::START - 400, ['state' => 'disconnected'])['status']);
    }

    public function test_receiver_diagnostics_distinguish_missing_frames_from_rejected_frames_without_caching_quotes(): void
    {
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        $listener = app(ListenBetfairOdds::class);
        $receive = new \ReflectionMethod($listener, 'recordRacingFeedHealth');
        $frame = ['type' => 'delta', 'feed' => 'horse_prematch',
            'meta' => ['seq' => 100, 'delta_seq' => 2, 'stale' => false],
            'events' => ['1.123' => ['rows' => [['runner' => 'Private runner quote', 'backSize' => 10]]]]];
        $this->assertTrue($receive->invoke($listener, $frame));
        $accepted = Cache::store('redis')->get('Betfair:racing:frames:horse_prematch');
        $this->assertSame(['accepted' => 1], $accepted['decisions']);
        $this->assertSame(1, $accepted['events']);
        $this->assertStringNotContainsString('Private runner quote', json_encode($accepted));

        $this->assertFalse($receive->invoke($listener, $frame));
        $duplicate = Cache::store('redis')->get('Betfair:racing:frames:horse_prematch');
        $this->assertSame('duplicate_sequence', $duplicate['last_decision']);
        $this->assertSame(1, $duplicate['decisions']['duplicate_sequence']);
        $this->assertSame($accepted['last_accepted_at'], $duplicate['last_accepted_at']);

        $frame['meta']['seq'] = 99;
        $this->assertFalse($receive->invoke($listener, $frame));
        $older = Cache::store('redis')->get('Betfair:racing:frames:horse_prematch');
        $this->assertSame('older_sequence', $older['last_decision']);
        $this->assertSame(['delta' => 3], $older['types']);
        $this->assertSame(1, $older['decisions']['older_sequence']);
    }

    public function test_coalesced_websocket_observations_keep_both_additions_and_reductions(): void
    {
        $quote = $this->quote(['_odds_updates' => [
            ['observed_at' => self::START - 499, 'backSize' => 9000, 'backOdds' => 1.99],
            ['observed_at' => self::START - 498, 'backSize' => 11000, 'backOdds' => 2.01],
            ['observed_at' => self::START - 497, 'backSize' => 8000, 'backOdds' => 1.98],
        ]]);
        $state = Pressure::observe($quote, $this->baseline(), $this->race(), self::START - 497, $this->feed());
        $total = Pressure::summary($state, $this->race(), self::START - 497, $this->feed())['total'];
        $this->assertSame(4000.0, $total['back_activity']);
        $this->assertSame(2000.0, $total['back_added']);
    }

    public function test_state_and_broadcast_payloads_remain_bounded_without_leaking_the_comparison_state(): void
    {
        $state = $this->baseline(600);
        for ($second = 1; $second < 600; $second++) {
            $state = Pressure::observe($this->quote(['backSize' => 10000 - $second, 'backOdds' => 2.0 - $second / 10000]), $state, $this->race(), self::START - 600 + $second, $this->feed());
        }
        $this->assertLessThan(1200, strlen(json_encode($state)));
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        $race = $this->race();
        $race['timestamp'] = time() + 60;
        $state['start'] = $race['timestamp'];
        $state['at'] = microtime(true);
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time(), 'session' => 10]);
        Cache::store('redis')->put('Betfair:racing:feed:horse_prematch', ['state' => 'live', 'at' => time()]);
        $race['markets']['1.123_WIN'] = array_fill(0, 20, $this->quote() + ['_estimated_pressure' => $state]);
        foreach (app(HorseRacingOddsStream::class)->packets($race) as $packet) {
            $this->assertLessThan(9000, strlen(json_encode($packet)));
            foreach ($packet['runners'] as $runner) {
                $this->assertArrayNotHasKey('_estimated_pressure', $runner);
                $this->assertSame(599.0, $runner['estimated_pressure']['total']['back_activity']);
            }
        }
    }
}
