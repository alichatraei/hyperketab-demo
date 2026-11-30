<?php

namespace Tests\Feature\Api;

class ShippingTest extends ApiTestCase
{
    public function test_rules_are_public_in_the_apps_shape(): void
    {
        $this->getJson('/api/v1/shipping/rules')->assertOk()
            ->assertJsonPath('packaging.0', ['min' => 1, 'max' => 1, 'cost' => 15000])
            ->assertJsonPath('methods.0.key', 'post')
            ->assertJsonPath('offers.0', ['type' => 'amount', 'threshold' => 300000, 'active' => true]);
    }

    public function test_quote_unlocks_the_free_shipping_offer_by_amount(): void
    {
        $this->postJson('/api/v1/shipping/quote', ['print_amount' => 350000, 'print_count' => 1, 'method' => 'post', 'city' => 'شیراز'])
            ->assertOk()
            ->assertJson(['packaging' => 0, 'shipping' => 0, 'total' => 0, 'free' => true, 'method' => 'post'])
            ->assertJsonPath('offer.unlocked', true);
    }

    public function test_quote_from_cart_lines_uses_server_prices(): void
    {
        $a = $this->book(['print' => 100000, 'ebook' => 20000]);

        // one print book (the ebook line does not count): packaging 15,000 + post 45,000
        $this->postJson('/api/v1/shipping/quote', ['lines' => [
            ['book_id' => $a->id, 'format' => 'print', 'qty' => 1],
            ['book_id' => $a->id, 'format' => 'ebook', 'qty' => 1],
        ], 'city' => 'شیراز'])->assertOk()
            ->assertJson(['packaging' => 15000, 'shipping' => 45000, 'total' => 60000, 'free' => false, 'printAmount' => 100000, 'printCount' => 1])
            ->assertJsonPath('offer.remainingAmount', 200000)
            ->assertJsonCount(1, 'methods'); // courier is Tehran-only

        // three print books → the count offer makes packaging and shipping free
        $this->postJson('/api/v1/shipping/quote', ['lines' => [['bookId' => $a->id, 'format' => 'print', 'qty' => 3]], 'city' => 'تهران', 'method' => 'courier'])
            ->assertOk()->assertJson(['packaging' => 0, 'shipping' => 0, 'free' => true, 'printCount' => 3])
            ->assertJsonCount(2, 'methods');
    }
}
