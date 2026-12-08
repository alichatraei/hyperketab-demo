<?php

namespace Tests\Unit;

use App\Services\Push\WebPushCrypto as C;
use PHPUnit\Framework\TestCase;

class WebPushCryptoTest extends TestCase
{
    /** RFC 8291 Appendix A: the same keys and salt give exactly the RFC's message body. */
    public function test_encrypts_the_rfc_8291_example(): void
    {
        $body = C::encrypt(
            C::b64d('V2hlbiBJIGdyb3cgdXAsIEkgd2FudCB0byBiZSBhIHdhdGVybWVsb24'),
            'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4',
            'BTBZMqHH6r4Tts7J_aSIgg',
            [C::b64d('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'), C::b64d('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8')],
            C::b64d('DGv6ra1nlYgDCS1FRnbzlw'),
        );

        $this->assertSame(
            bin2hex(C::b64d('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN')),
            bin2hex($body),
        );
        $this->assertSame(144, strlen($body));
    }

    public function test_a_fresh_message_decrypts_with_the_subscribers_key(): void
    {
        [$uaD, $uaPublic] = C::newKeyPair();
        $auth = random_bytes(16);
        $body = C::encrypt('{"title":"سلام"}', C::b64e($uaPublic), C::b64e($auth));

        // what the browser does (RFC 8291 §3.4 from the receiving side)
        $salt = substr($body, 0, 16);
        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $asPublic = substr($body, 21, ord($body[20]));
        $record = substr($body, 21 + strlen($asPublic));
        $secret = openssl_pkey_derive(C::publicKey($asPublic), C::privateKey($uaD, $uaPublic), 32);
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$uaPublic.$asPublic, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $plain = openssl_decrypt(substr($record, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($record, -16));

        $this->assertSame("{\"title\":\"سلام\"}\x02", $plain);
    }

    public function test_vapid_header_is_an_es256_jwt_for_the_endpoint_origin(): void
    {
        $keys = C::generateVapidKeys();
        $this->assertTrue(C::vapidKeysMatch($keys['public'], $keys['private']));
        $this->assertFalse(C::vapidKeysMatch($keys['public'], C::generateVapidKeys()['private']));
        $this->assertSame(87, strlen($keys['public']));
        $this->assertSame(43, strlen($keys['private']));

        $header = C::vapidHeader('https://web.push.apple.com/QGuQ-abc?x=1', $keys['public'], $keys['private'], 'https://hyperketab.com', 1_800_000_000);
        $this->assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k='.preg_quote($keys['public'], '/').'$/', $header);
        preg_match('/t=([\w-]+)\.([\w-]+)\.([\w-]+)/', $header, $m);

        $this->assertSame(['typ' => 'JWT', 'alg' => 'ES256'], json_decode(C::b64d($m[1]), true));
        $this->assertSame(['aud' => 'https://web.push.apple.com', 'exp' => 1_800_000_000 + 43200, 'sub' => 'https://hyperketab.com'], json_decode(C::b64d($m[2]), true));

        // r‖s back to DER, then verify with the public key
        $raw = C::b64d($m[3]);
        $this->assertSame(64, strlen($raw));
        $int = fn (string $v) => ($v = ltrim($v, "\0")) !== '' && ord($v[0]) > 127 ? "\0".$v : $v;
        [$r, $s] = [$int(substr($raw, 0, 32)), $int(substr($raw, 32))];
        $seq = "\x02".chr(strlen($r)).$r."\x02".chr(strlen($s)).$s;
        $der = "\x30".chr(strlen($seq)).$seq;
        $this->assertSame(1, openssl_verify($m[1].'.'.$m[2], $der, C::publicKey(C::b64d($keys['public'])), OPENSSL_ALGO_SHA256));
    }
}
