<?php

namespace Tests\Unit;

use App\Services\OddsMonitorBaseline;
use PHPUnit\Framework\TestCase;

class OddsMonitorBaselineTest extends TestCase
{
    public function test_unmatched_placeholders_and_offered_liquidity_cannot_establish_a_baseline(): void
    {
        foreach ([null, 0, -1, INF, NAN, 'invalid'] as $matched) {
            $this->assertNull(OddsMonitorBaseline::capture(['backOdds' => 1.01, 'matched' => $matched, 'backSize' => 100, 'laySize' => 100], [], 100));
        }
        $this->assertNull(OddsMonitorBaseline::capture(['backOdds' => 3, 'backSize' => 100], [], 100));
    }

    public function test_real_low_odds_with_matched_volume_are_valid(): void
    {
        foreach ([1.01, 1.05, 3.0] as $price) {
            $baseline = OddsMonitorBaseline::capture(['backOdds' => $price, 'matched' => 0.01], [], 100);
            $this->assertSame($price, $baseline['odds']);
            $this->assertTrue(OddsMonitorBaseline::valid($baseline));
        }
    }

    public function test_first_matched_quote_remains_fixed_across_drops_rises_and_restart_serialization(): void
    {
        $runner = updateOddsMonitoring(['marketId' => 'one', 'runnerId' => 10, 'backOdds' => 1.01, 'matched' => 0], [], 100);
        $this->assertNull($runner['monitor_matched_baseline']);
        $runner = updateOddsMonitoring(['marketId' => 'one', 'runnerId' => 10, 'backOdds' => 3, 'matched' => 10], $runner, 101);
        foreach ([2.5, 3.3, 3.65] as $offset => $price) {
            $runner = json_decode(json_encode($runner), true);
            $runner = updateOddsMonitoring(['marketId' => 'one', 'runnerId' => 10, 'backOdds' => $price, 'matched' => 20], $runner, 102 + $offset);
            $this->assertEquals(3, $runner['monitor_matched_baseline']['odds']);
            $this->assertEquals(101, $runner['monitor_matched_baseline']['observed_at']);
        }
        $runner = updateOddsMonitoring(['marketId' => 'different', 'runnerId' => 10, 'backOdds' => 2, 'matched' => 0], $runner, 110);
        $this->assertNull($runner['monitor_matched_baseline']);
    }

    public function test_batch_does_not_assign_a_later_matched_volume_to_an_earlier_placeholder(): void
    {
        $runner = updateOddsMonitoring(['backOdds' => 3.65, 'matched' => 20, '_odds_updates' => [
            ['backOdds' => 1.01, 'matched' => null, 'observed_at' => 100],
            ['backOdds' => 3, 'matched' => 10, 'observed_at' => 101],
            ['backOdds' => 3.65, 'matched' => 20, 'observed_at' => 102],
        ]], [], 102);
        $this->assertEquals(3, $runner['monitor_matched_baseline']['odds']);
        $this->assertEquals(101, $runner['monitor_matched_baseline']['observed_at']);
    }

    public function test_legacy_unproven_opening_and_incoming_baseline_are_not_trusted(): void
    {
        $runner = updateOddsMonitoring(['backOdds' => 2, 'matched' => 0, 'monitor_matched_baseline' => ['version' => 1, 'odds' => 1.01, 'matched' => 100, 'observed_at' => 90]], ['initialBackOdds' => 1.01], 100);
        $this->assertNull($runner['monitor_matched_baseline']);
        $this->assertNull(OddsMonitorBaseline::capture(['backOdds' => 2, 'matched' => 10], [], 100, false));
    }
}
