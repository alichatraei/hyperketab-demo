<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    public function test_normalises_every_usual_spelling(): void
    {
        foreach (['09121234567', '۰۹۱۲۱۲۳۴۵۶۷', '٠٩١٢١٢٣٤٥٦٧', '+989121234567', '00989121234567', '989121234567', '9121234567', '0912 123 4567', '+98 (912) 123-4567'] as $in) {
            $this->assertSame('09121234567', Phone::normalize($in), $in);
        }
        foreach (['', null, '12345', '02112345678', '0912123456', '091212345678', 'abc'] as $bad) {
            $this->assertNull(Phone::normalize($bad));
        }
    }

    public function test_variants_and_mask(): void
    {
        $v = Phone::variants('09121234567');
        foreach (['09121234567', '9121234567', '989121234567', '+989121234567', '00989121234567', '۰۹۱۲۱۲۳۴۵۶۷'] as $x) {
            $this->assertContains($x, $v);
        }
        $this->assertSame('۰۹۱۲•••۴۵۶۷', Phone::mask('+989121234567'));
        $this->assertNull(Phone::mask(null));
    }
}
