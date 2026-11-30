<?php

namespace Tests\Unit;

use App\Exceptions\InsufficientBalance;
use App\Services\Wallet\TeraWalletDb;
use Tests\Concerns\WordPressDatabase;
use Tests\TestCase;

class TeraWalletDbTest extends TestCase
{
    use WordPressDatabase;

    private TeraWalletDb $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWordPress();
        $this->wallet = app(TeraWalletDb::class);
    }

    public function test_balance_is_credits_minus_debits_of_live_rows(): void
    {
        $u = $this->wpUser();
        $other = $this->wpUser();
        $this->walletRow($u, 'credit', 100000);
        $this->walletRow($u, 'debit', 30000);
        $this->walletRow($u, 'credit', 500000, deleted: true);
        $this->walletRow($other, 'credit', 999);

        $this->assertSame(70000, $this->wallet->balance($u));
        $this->assertSame(0, $this->wallet->balance($this->wpUser()));
    }

    public function test_credit_writes_a_terawallet_row_and_the_cached_balance(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 11, 30)->setTime(10, 0));
        $u = $this->wpUser();
        $this->walletRow($u, 'credit', 1000);

        $id = $this->wallet->credit($u, 25000, 'افزایش موجودی', 'topup');

        $row = $this->wp()->table('wp_woo_wallet_transactions')->where('transaction_id', $id)->first();
        $this->assertSame('credit', $row->type);
        $this->assertSame('topup', $row->category);
        $this->assertEquals(25000, $row->amount);
        $this->assertEquals(25000, $row->original_amount);
        $this->assertSame('IRT', $row->currency);
        $this->assertSame('IRT', $row->original_currency);
        $this->assertEquals(1, $row->original_rate);
        $this->assertEquals(0, $row->mode);
        $this->assertEquals(0, $row->deleted);
        $this->assertEquals(1, $row->blog_id);
        $this->assertEquals($u, $row->created_by);
        $this->assertSame('2026-11-30 13:30:00', $row->date); // site-local (Asia/Tehran) like current_time('mysql')
        $this->assertSame('26000', $this->usermeta($u, '_current_woo_wallet_balance'));
        $this->assertSame(26000, $this->wallet->balance($u));
    }

    public function test_debit_checks_the_balance(): void
    {
        $u = $this->wpUser();
        $this->walletRow($u, 'credit', 50000);

        $this->wallet->debit($u, 20000, 'خرید');
        $this->assertSame(30000, $this->wallet->balance($u));
        $this->assertSame('30000', $this->usermeta($u, '_current_woo_wallet_balance'));

        try {
            $this->wallet->debit($u, 30001, 'خرید');
            $this->fail('expected InsufficientBalance');
        } catch (InsufficientBalance $e) {
            $this->assertSame(30000, $e->balance);
            $this->assertSame(30001, $e->needed);
        }
        $this->assertSame(2, $this->wp()->table('wp_woo_wallet_transactions')->count());
        $this->wallet->debit($u, 30000, 'خرید');
        $this->assertSame(0, $this->wallet->balance($u));
        $this->expectException(InsufficientBalance::class);
        $this->wallet->debit($u, 1, 'خرید');
    }

    public function test_find_by_marker_matches_live_rows_of_that_user_only(): void
    {
        $u = $this->wpUser();
        $other = $this->wpUser();
        $this->walletRow($u, 'credit', 1000);
        $id = $this->wallet->credit($u, 500, 'افزایش موجودی [HK-PAY-12]', 'topup');
        $this->wallet->credit($other, 500, 'افزایش موجودی [HK-PAY-13]', 'topup');
        $this->wp()->table('wp_woo_wallet_transactions')->insert([
            'blog_id' => 1, 'user_id' => $u, 'type' => 'credit', 'amount' => 1, 'currency' => 'IRT',
            'details' => 'reversed [HK-PAY-99]', 'deleted' => 1, 'date' => now()->format('Y-m-d H:i:s'), 'created_by' => 1,
        ]);

        $this->assertSame($id, $this->wallet->findByMarker($u, '[HK-PAY-12]'));
        $this->assertNull($this->wallet->findByMarker($u, '[HK-PAY-1]'));    // no prefix matches
        $this->assertNull($this->wallet->findByMarker($u, '[HK-PAY-13]'));   // someone else's
        $this->assertNull($this->wallet->findByMarker($u, '[HK-PAY-99]'));   // deleted in TeraWallet
        $this->assertNull($this->wallet->findByMarker($u, '%'));              // LIKE wildcards are literal
    }

    public function test_transactions_newest_first(): void
    {
        $u = $this->wpUser();
        $this->walletRow($u, 'credit', 1000);
        $this->wallet->debit($u, 400, '<b>خرید</b> HK-1');

        $t = $this->wallet->transactions($u, 10);
        $this->assertCount(2, $t);
        $this->assertSame(['type' => 'debit', 'amount' => 400, 'note' => 'خرید HK-1'], array_intersect_key($t[0], array_flip(['type', 'amount', 'note'])));
        $this->assertSame('credit', $t[1]['type']);
    }
}
