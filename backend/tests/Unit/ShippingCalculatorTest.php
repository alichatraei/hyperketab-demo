<?php

namespace Tests\Unit;

use App\Models\ShippingOffer;
use App\Services\ShippingCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Same cases as the app's src/data/shipping.ts so both sides compute identical numbers (default seeded rules). */
class ShippingCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private function calc(): ShippingCalculator
    {
        return app(ShippingCalculator::class);
    }

    public function test_packaging_tiers_by_number_of_books(): void
    {
        $c = $this->calc();
        $this->assertSame(0, $c->packagingCost(0));
        $this->assertSame(15000, $c->packagingCost(1));
        $this->assertSame(22000, $c->packagingCost(2));
        $this->assertSame(30000, $c->packagingCost(3));
        $this->assertSame(30000, $c->packagingCost(5));
        $this->assertSame(30000, $c->packagingCost(6));
        $this->assertSame(38000, $c->packagingCost(8)); // open tier: 30,000 + 2 × 4,000
    }

    public function test_quote_without_offer(): void
    {
        $q = $this->calc()->quote(100000, 1, 'post', 'شیراز');
        $this->assertSame(15000, $q['packaging']);
        $this->assertSame(45000, $q['shipping']);
        $this->assertSame(60000, $q['total']);
        $this->assertFalse($q['free']);
        $this->assertTrue($q['offer']['available']);
        $this->assertSame(200000, $q['offer']['remainingAmount']);
        $this->assertSame(2, $q['offer']['remainingCount']);
    }

    public function test_per_extra_shipping_and_city_limited_method(): void
    {
        $c = $this->calc();
        // two books by post: 45,000 + 5,000
        $this->assertSame(50000, $c->quote(200000, 2, 'post', 'تهران')['shipping']);
        // courier is Tehran-only → falls back to post elsewhere
        $this->assertSame('post', $c->quote(100000, 1, 'courier', 'مشهد')['method']);
        $this->assertSame('courier', $c->quote(100000, 1, 'courier', 'تهران')['method']);
    }

    public function test_amount_offer_makes_packaging_and_shipping_free(): void
    {
        $q = $this->calc()->quote(300000, 1, 'post', 'تهران');
        $this->assertTrue($q['free']);
        $this->assertSame(0, $q['packaging']);
        $this->assertSame(0, $q['shipping']);
        $this->assertTrue($q['offer']['unlocked']);
    }

    public function test_count_offer_makes_packaging_and_shipping_free(): void
    {
        $q = $this->calc()->quote(90000, 3, 'post', 'تهران');
        $this->assertTrue($q['free']);
        $this->assertSame(0, $q['total']);
    }

    public function test_inactive_or_expired_offers_are_ignored(): void
    {
        ShippingOffer::where('type', 'amount')->update(['is_active' => false]);
        ShippingOffer::where('type', 'count')->update(['ends_at' => now()->subDay()]);
        $q = $this->calc()->quote(500000, 4, 'post', 'تهران');
        $this->assertFalse($q['free']);
        $this->assertFalse($q['offer']['available']);
        $this->assertSame(30000 + 45000 + 3 * 5000, $q['total']);
    }

    public function test_rules_payload_shape(): void
    {
        $r = $this->calc()->rules();
        $this->assertCount(4, $r['packaging']);
        $this->assertSame(['min' => 6, 'max' => null, 'cost' => 30000, 'perExtra' => 4000], $r['packaging'][3]);
        $this->assertSame(['تهران'], $r['methods'][1]['cities']);
        $this->assertSame([['type' => 'amount', 'threshold' => 300000, 'active' => true], ['type' => 'count', 'threshold' => 3, 'active' => true]], $r['offers']);
    }
}
