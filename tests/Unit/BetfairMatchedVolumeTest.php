<?php

namespace Tests\Unit;

use App\Services\BetfairMatchedVolume;
use PHPUnit\Framework\TestCase;

class BetfairMatchedVolumeTest extends TestCase
{
    public function test_actual_volume_shares_and_duplicate_identity(): void
    {
        $one = ['marketId' => 'win', 'runnerId' => 1, 'matched' => 4500];
        $two = ['marketId' => 'win', 'runnerId' => 2, 'matched' => 5500];
        $book = BetfairMatchedVolume::book([$one, $two, $one]);
        $this->assertEquals(10000, $book['total']);
        $this->assertEquals(45, $book['shares'][BetfairMatchedVolume::identity($one)]);
        $this->assertSame('GBP', $book['currency']);
    }

    public function test_missing_invalid_or_mixed_markets_never_invent_a_total(): void
    {
        foreach ([null, -1, INF, NAN, 'bad'] as $value) {
            $this->assertNull(BetfairMatchedVolume::book([['marketId' => 'one', 'runnerId' => 1, 'matched' => $value, 'backSize' => 1000]])['total']);
        }
        $this->assertNull(BetfairMatchedVolume::book([['marketId' => 'win', 'runnerId' => 1, 'matched' => 10], ['marketId' => 'place', 'runnerId' => 1, 'matched' => 10]])['total']);
        $this->assertEquals(0, BetfairMatchedVolume::book([['marketId' => 'win', 'runnerId' => 1, 'matched' => 0]])['total']);
    }
}
