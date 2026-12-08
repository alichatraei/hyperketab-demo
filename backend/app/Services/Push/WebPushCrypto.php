<?php

namespace App\Services\Push;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Web Push without a library (no new vendor files on the host): message encryption (RFC 8291, aes128gcm content
 * coding of RFC 8188, one record) and VAPID (RFC 8292, ES256 JWT) with PHP's openssl. Keys are P-256 in the usual
 * base64url forms: public = the 65-byte uncompressed point, private = the 32-byte scalar.
 */
final class WebPushCrypto
{
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    private const RECORD_SIZE = 4096;

    /**
     * The request body for one push: header (salt, rs, keyid = our ephemeral public key) + the encrypted record.
     * $asPrivate / $salt are only given by tests (RFC 8291 Appendix A); normally both are fresh for every message.
     *
     * @param  string  $p256dh  the subscription's keys.p256dh (base64url)
     * @param  string  $auth  the subscription's keys.auth (base64url)
     * @param  array{0: string, 1: string}|null  $asPrivate  [private scalar, public point], raw bytes
     */
    public static function encrypt(string $payload, string $p256dh, string $auth, ?array $asPrivate = null, ?string $salt = null): string
    {
        $uaPublic = self::b64d($p256dh);
        $authSecret = self::b64d($auth);
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($authSecret) < 16) {
            throw new RuntimeException('invalid subscription keys');
        }
        [$asD, $asPublic] = $asPrivate ?? self::newKeyPair();
        $secret = openssl_pkey_derive(self::publicKey($uaPublic), self::privateKey($asD, $asPublic), 32);
        if ($secret === false) {
            throw new RuntimeException('ECDH failed: '.openssl_error_string());
        }

        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $salt ??= random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        // one record: the payload, then the 0x02 "last record" delimiter, no padding
        $tag = '';
        $cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('AES-GCM failed');
        }

        return $salt.pack('N', self::RECORD_SIZE).chr(strlen($asPublic)).$asPublic.$cipher.$tag;
    }

    /**
     * Authorization header value for a push service: "vapid t=<ES256 JWT>, k=<public key>".
     * The JWT's audience is the origin of the subscription endpoint; it is valid 12 hours.
     */
    public static function vapidHeader(string $endpoint, string $publicKey, string $privateKey, string $subject, ?int $now = null): string
    {
        $parts = parse_url($endpoint);
        if (! isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('invalid push endpoint');
        }
        $aud = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $public = self::b64d($publicKey);
        $d = self::b64d($privateKey);
        if (strlen($public) !== 65 || strlen($d) !== 32) {
            throw new RuntimeException('VAPID keys are not P-256 base64url keys (run hk:vapid-keys)');
        }

        $header = self::b64e(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64e(json_encode(['aud' => $aud, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => $subject], JSON_UNESCAPED_SLASHES));
        $der = '';
        if (! openssl_sign($header.'.'.$claims, $der, self::privateKey($d, $public), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('VAPID signing failed');
        }

        return 'vapid t='.$header.'.'.$claims.'.'.self::b64e(self::derToRaw($der)).', k='.$publicKey;
    }

    /** @return array{public: string, private: string} base64url, for .env */
    public static function generateVapidKeys(): array
    {
        [$d, $public] = self::newKeyPair();

        return ['public' => self::b64e($public), 'private' => self::b64e($d)];
    }

    /** true when the two .env keys belong together (signs and verifies a sample) */
    public static function vapidKeysMatch(string $publicKey, string $privateKey): bool
    {
        try {
            $public = self::b64d($publicKey);
            $d = self::b64d($privateKey);
            if (strlen($public) !== 65 || strlen($d) !== 32) {
                return false;
            }
            $sig = '';
            openssl_sign('hk', $sig, self::privateKey($d, $public), OPENSSL_ALGO_SHA256);

            return openssl_verify('hk', $sig, self::publicKey($public), OPENSSL_ALGO_SHA256) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{0: string, 1: string} [private scalar (32 bytes), public point (65 bytes)] */
    public static function newKeyPair(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new RuntimeException('cannot create a P-256 key: '.openssl_error_string());
        }
        $ec = openssl_pkey_get_details($key)['ec'];

        return [self::pad($ec['d']), "\x04".self::pad($ec['x']).self::pad($ec['y'])];
    }

    public static function publicKey(string $point): OpenSSLAsymmetricKey
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin(self::SPKI_PREFIX).$point), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new RuntimeException('invalid P-256 public key');
        }

        return $key;
    }

    /** SEC1 ECPrivateKey (RFC 5915) built from the scalar and its public point */
    public static function privateKey(string $d, string $point): OpenSSLAsymmetricKey
    {
        $der = hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$point;
        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new RuntimeException('invalid P-256 private key');
        }

        return $key;
    }

    /** openssl's DER ECDSA signature → the JWS form r‖s (32 + 32 bytes) */
    public static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7F;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $out .= self::pad(ltrim($int, "\0"));
            $pos += 2 + $len;
        }

        return $out;
    }

    public static function b64e(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function b64d(string $text): string
    {
        $raw = base64_decode(strtr(trim($text), '-_', '+/'), false);

        return $raw === false ? '' : $raw;
    }

    private static function pad(string $bytes): string
    {
        return str_pad($bytes, 32, "\0", STR_PAD_LEFT);
    }
}
