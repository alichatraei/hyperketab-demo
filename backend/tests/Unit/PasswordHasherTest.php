<?php

namespace Tests\Unit;

use App\Services\WordPress\PasswordHasher;
use PHPUnit\Framework\TestCase;

class PasswordHasherTest extends TestCase
{
    private PasswordHasher $h;

    protected function setUp(): void
    {
        $this->h = new PasswordHasher;
    }

    public function test_wordpress_68_prefixed_bcrypt(): void
    {
        // generated exactly like WordPress 6.8 wp_hash_password()
        $hash = '$wp'.password_hash(base64_encode(hash_hmac('sha384', 'Correct Horse 9', 'wp-sha384', true)), PASSWORD_BCRYPT, ['cost' => 5]);
        $this->assertStringStartsWith('$wp$2y$05$', $hash);
        $this->assertTrue($this->h->check('Correct Horse 9', $hash));
        $this->assertTrue($this->h->check(' Correct Horse 9 ', $hash)); // WordPress trims
        $this->assertFalse($this->h->check('correct horse 9', $hash));

        $own = $this->h->hash('s3cret!');
        $this->assertStringStartsWith('$wp$2y$', $own);
        $this->assertTrue($this->h->check('s3cret!', $own));
    }

    public function test_phpass_portable(): void
    {
        // reference vector from phpass's own test.php
        $this->assertTrue($this->h->check('test12345', '$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0'));
        $this->assertFalse($this->h->check('test12346', '$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0'));

        $hash = $this->h->phpassHash('رمز فارسی');
        $this->assertMatchesRegularExpression('#^\$P\$B[./0-9A-Za-z]{30}$#', $hash);
        $this->assertTrue($this->h->check('رمز فارسی', $hash));
        $this->assertFalse($this->h->check('رمز', $hash));
        // phpBB-style $H$ uses the same algorithm
        $this->assertTrue($this->h->check('رمز فارسی', '$H$'.substr($hash, 3)));
        // malformed settings never match
        $this->assertFalse($this->h->check('x', '$P$'));
        $this->assertFalse($this->h->check('x', '*0'));
    }

    public function test_plain_bcrypt_and_legacy_md5(): void
    {
        $bcrypt = password_hash('plugin-pass', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->assertTrue($this->h->check('plugin-pass', $bcrypt));
        $this->assertFalse($this->h->check('plugin-pas', $bcrypt));

        $this->assertTrue($this->h->check('password', '5f4dcc3b5aa765d61d8327deb882cf99'));
        $this->assertTrue($this->h->check('password', strtoupper('5f4dcc3b5aa765d61d8327deb882cf99')));
        $this->assertFalse($this->h->check('Password', '5f4dcc3b5aa765d61d8327deb882cf99'));
        $this->assertFalse($this->h->check('password', ''));
        $this->assertFalse($this->h->check('password', 'not-a-hash'));
    }
}
