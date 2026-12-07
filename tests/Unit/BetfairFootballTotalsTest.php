<?php

namespace Tests\Unit;

use App\Services\BetfairFootballTotals;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class BetfairFootballTotalsTest extends TestCase
{
    #[TestWith(['Over +0.5', 0.5, 'OVER_UNDER_05', true])]
    #[TestWith(['Under +1.5', 1.5, 'OVER_UNDER_15', true])]
    #[TestWith(['Over +3.5', 3.5, 'OVER_UNDER_35', true])]
    #[TestWith(['Over +4.5', 4.5, 'OVER_UNDER_45', true])]
    #[TestWith(['Under +0.75', 0.75, 'OVER_UNDER_05', false])]
    #[TestWith(['Over -1.5', -1.5, 'OVER_UNDER_15', false])]
    #[TestWith(['Over 1.5 Goals', 0, 'OVER_UNDER_15', true])]
    #[TestWith(['Over 1.5 Goals', 0, 'OVER_UNDER_35', false])]
    #[TestWith(['Under 4.5 Goals', 0, 'OVER_UNDER_45', true])]
    #[TestWith(['Over', 3.5, 'OVER_UNDER_35', true])]
    #[TestWith(['Under', 0, 'OVER_UNDER_15', false])]
    #[TestWith(['Over 2.25 Goals', 0, 'OVER_UNDER_25', false])]
    #[TestWith(['Over 3 Goals', 0, 'OVER_UNDER_35', false])]
    #[TestWith(['Home', 1.5, 'OVER_UNDER_15', false])]
    public function test_alternative_totals_only_match_the_exact_line(string $name, float $handicap, string $target, bool $expected): void
    {
        $this->assertSame($expected, BetfairFootballTotals::matches(['marketType' => 'ALT_TOTAL_GOALS', 'runner' => $name, 'handicap' => $handicap], $target));
    }

    public function test_valid_alternative_price_is_used_when_dedicated_market_has_no_price(): void
    {
        $alternative = ['marketType' => 'ALT_TOTAL_GOALS', 'runner' => 'Over 2.5 Goals', 'backOdds' => 1.8];
        $native = ['marketType' => 'OVER_UNDER_25', 'runner' => 'Over 2.5 Goals', 'backOdds' => 0];
        $this->assertSame([$alternative], BetfairFootballTotals::preferDedicated([$native, $alternative], 'OVER_UNDER_25'));
        $native['backOdds'] = 1.9;
        $this->assertSame([$native], BetfairFootballTotals::preferDedicated([$native, $alternative], 'OVER_UNDER_25'));
    }
}
