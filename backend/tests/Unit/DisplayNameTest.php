<?php

namespace Tests\Unit;

use App\Support\DisplayName;
use PHPUnit\Framework\TestCase;

class DisplayNameTest extends TestCase
{
    public function test_first_name_and_last_initial_only(): void
    {
        $this->assertSame('سارا م.', DisplayName::short('سارا محمدی'));
        $this->assertSame('سارا م.', DisplayName::short('سارا م.'));                 // already short
        $this->assertSame('محمد ر.', DisplayName::short('  محمد   علی  رضایی '));
        $this->assertSame('عبدالله ط.', DisplayName::short("عبدالله\u{00A0}طاهری‌زاده"));
        $this->assertSame('علی', DisplayName::short('علی'));
        $this->assertSame('Sara M.', DisplayName::short('Sara Mohammadi'));
        $this->assertSame('سارا م.', DisplayName::short('<b>سارا</b> محمدی'));
    }

    public function test_never_emails_or_phone_numbers(): void
    {
        foreach ([null, '', '   ', 'kian@example.com', 'Kian Rezaei kian@example.com', '09121234567', '۰۹۱۲ ۱۲۳ ۴۵۶۷', '+98 912-123-4567'] as $name) {
            $this->assertSame(DisplayName::FALLBACK, DisplayName::short($name), (string) $name);
        }
    }
}
