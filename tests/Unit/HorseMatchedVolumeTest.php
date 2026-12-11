<?php

namespace Tests\Unit;

use App\Services\BetfairMatchedVolume;
use App\Services\HorseMatchedVolume;
use PHPUnit\Framework\TestCase;

class HorseMatchedVolumeTest extends TestCase
{
    private function runners(float $delta = 0): array
    {
        return [['liquidity_session' => '10', 'marketId' => 'win', 'runnerId' => 1, 'matched' => 100 + $delta, 'backOdds' => 3 - $delta / 1000], ['liquidity_session' => '10', 'marketId' => 'win', 'runnerId' => 2, 'matched' => 200 + $delta * 2, 'backOdds' => 4 + $delta / 1000]];
    }

    private function observe(array $runners, array $previous, float $at, string $session = '10'): array
    {
        return HorseMatchedVolume::observe(array_map(static fn (array $runner): array => array_replace($runner, ['liquidity_session' => $session]), $runners), $previous, 1000, $at, $at, ['state' => 'live', 'session' => $session, 'last_frame_at' => $at]);
    }

    public function test_full_synchronized_window_and_opposite_price_directions(): void
    {
        $state = [];
        for ($at = 400; $at <= 700; $at += 10) {
            $state = $this->observe($this->runners($at - 400), $state, $at);
        }
        $summary = HorseMatchedVolume::summaries($this->runners(300), $state, 700);
        $one = $summary[BetfairMatchedVolume::identity($this->runners()[0])];
        $two = $summary[BetfairMatchedVolume::identity($this->runners()[1])];
        $this->assertEquals(300, $one['new_5m']);
        $this->assertEquals(900, $one['race_new_5m']);
        $this->assertEqualsWithDelta(100 / 3, $one['inflow_share_pct'], 0.001);
        $this->assertSame('back', $one['direction']);
        $this->assertSame('lay', $two['direction']);
        $this->assertEquals(300, $one['window_seconds']);
        $this->assertLessThan(0, $two['score']);
    }

    public function test_warmup_missing_volume_far_races_and_reset_boundaries(): void
    {
        $runners = $this->runners();
        $state = $this->observe($runners, [], 400);
        $this->assertNull(array_values(HorseMatchedVolume::summaries($runners, $state, 400))[0]['new_5m']);
        $this->assertSame([], $this->observe($runners, [], 399));
        $this->assertSame([], $this->observe([['liquidity_session' => '10', 'marketId' => 'win', 'runnerId' => 1, 'backSize' => 999]], [], 400));
        $state = $this->observe($this->runners(100), $state, 460);
        $this->assertCount(1, $this->observe($runners, $state, 470)['points']);
        $this->assertCount(1, $this->observe($runners, $state, 470, '11')['points']);
        $this->assertCount(1, $this->observe($this->runners(101), $state, 560)['points']);
        $this->assertSame($state, $this->observe($runners, $state, 450));
    }

    public function test_history_is_bounded_and_stale_signals_are_hidden(): void
    {
        $state = [];
        for ($at = 400; $at < 1000; $at += 1) {
            $state = $this->observe($this->runners($at - 400), $state, $at);
        }
        $this->assertLessThanOrEqual(38, count($state['points']));
        $this->assertNull(array_values(HorseMatchedVolume::summaries($this->runners(600), $state, 1100))[0]['new_5m']);
        $this->assertSame([], $this->observe($this->runners(600), $state, 1000));
    }

    public function test_minute_refreshes_and_repeated_boards_use_real_cumulative_money_without_double_counting(): void
    {
        $state = [];
        for ($at = 400; $at <= 700; $at += 5) {
            $delta = floor(($at - 400) / 60) * 100;
            $state = $this->observe($this->runners($delta), $state, $at);
        }
        $summaries = HorseMatchedVolume::summaries($this->runners(500), $state, 700);
        $one = $summaries[BetfairMatchedVolume::identity($this->runners()[0])];
        $this->assertSame('GBP', $one['currency']);
        $this->assertSame(60, $one['update_interval_seconds']);
        $this->assertEquals(500, $one['new_5m']);
        $this->assertEquals(1500, $one['race_new_5m']);
        $this->assertEquals(300, $one['window_seconds']);
        $this->assertCount(31, $state['points']);
        $this->assertSame('back', $one['direction']);
    }

    public function test_odds_changes_with_no_new_matched_money_are_neutral_and_counters_can_be_zero(): void
    {
        $state = [];
        for ($at = 400; $at <= 700; $at += 60) {
            $runners = $this->runners();
            $runners[0]['backOdds'] = $at === 700 ? 1.01 : 3;
            $state = $this->observe($runners, $state, $at);
        }
        $one = array_values(HorseMatchedVolume::summaries($runners, $state, 700))[0];
        $this->assertEquals(0, $one['new_5m']);
        $this->assertNull($one['inflow_share_pct']);
        $this->assertSame('neutral', $one['direction']);
        $this->assertEquals(0, $one['score']);
        foreach ($runners as &$runner) {
            $runner['matched'] = 0;
        }
        unset($runner);
        $this->assertEquals(0, array_values(HorseMatchedVolume::summaries($runners, [], 700))[0]['market_total']);
    }

    public function test_session_change_member_change_and_reset_hide_the_previous_window_immediately(): void
    {
        $state = [];
        for ($at = 400; $at <= 700; $at += 60) {
            $state = $this->observe($this->runners($at - 400), $state, $at);
        }
        $reset = array_values(HorseMatchedVolume::summaries($this->runners(), $state, 701))[0];
        $this->assertNull($reset['new_5m']);
        $removed = array_values(HorseMatchedVolume::summaries(array_slice($this->runners(300), 0, 1), $state, 701))[0];
        $this->assertNull($removed['new_5m']);
        $newSession = array_values(HorseMatchedVolume::summaries($this->runners(300), $state, 701, ['state' => 'live', 'session' => '11', 'last_frame_at' => 701]))[0];
        $this->assertNull($newSession['new_5m']);
    }

    public function test_json_rounding_of_real_feed_sessions_keeps_the_continuous_window(): void
    {
        $session = '1796471899.712878';
        $state = [];
        for ($at = 400; $at <= 700; $at += 60) {
            $state = $this->observe($this->runners($at - 400), $state, $at, $session);
            $state = json_decode(json_encode($state), true);
        }
        $runners = $this->runners(300);
        foreach ($runners as &$runner) {
            $runner['liquidity_session'] = 1796471899.7129;
        }
        unset($runner);
        $state = HorseMatchedVolume::observe($runners, $state, 1000, 710, 710, ['state' => 'live', 'session' => 1796471899.712878, 'last_frame_at' => 710]);
        $one = array_values(HorseMatchedVolume::summaries($runners, $state, 710, ['state' => 'live', 'session' => 1796471899.7129, 'last_frame_at' => 710]))[0];
        $this->assertNotNull($one['new_5m']);
        $this->assertGreaterThan(1, count($state['points']));
    }
}
