<?php

namespace App\Services\WordPress;

/**
 * Checks passwords against the hashes WordPress keeps in wp_users.user_pass:
 *  - WordPress ≥ 6.8:  $wp$2y$…   bcrypt of base64(HMAC-SHA384(password, "wp-sha384"))
 *  - phpass portable:  $P$… / $H$… (WordPress < 6.8, still on most old accounts)
 *  - plain bcrypt:     $2y$… (plugins that call password_hash directly)
 *  - legacy md5:       32 hex chars (very old installs / imported users)
 */
class PasswordHasher
{
    private const ITOA64 = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public function check(string $plain, string $hash): bool
    {
        if ($hash === '' || strlen($plain) > 4096) {
            return false;
        }
        if (str_starts_with($hash, '$wp')) {
            return password_verify($this->prehash($plain), substr($hash, 3));
        }
        if (str_starts_with($hash, '$P$') || str_starts_with($hash, '$H$')) {
            $computed = $this->phpassCrypt($plain, $hash);

            return $computed[0] !== '*' && hash_equals($hash, $computed);
        }
        if (preg_match('/^\$2[abxy]\$/', $hash) || str_starts_with($hash, '$argon2')) {
            return password_verify($plain, $hash);
        }
        if (strlen($hash) === 32 && ctype_xdigit($hash)) {
            return hash_equals(strtolower($hash), md5($plain));
        }

        return false;
    }

    /** A WordPress 6.8 hash ($wp$2y$…), accepted by wp_check_password(). */
    public function hash(string $plain): string
    {
        return '$wp'.password_hash($this->prehash($plain), PASSWORD_BCRYPT);
    }

    /** phpass portable hash (for tests / migrating old fixtures). */
    public function phpassHash(string $plain, int $iterationLog2 = 13): string
    {
        $setting = '$P$'.self::ITOA64[min(max($iterationLog2, 7), 30)].$this->encode64(random_bytes(6), 6);

        return $this->phpassCrypt($plain, $setting);
    }

    private function prehash(string $plain): string
    {
        return base64_encode(hash_hmac('sha384', trim($plain), 'wp-sha384', true));
    }

    /** phpass crypt_private(). */
    private function phpassCrypt(string $password, string $setting): string
    {
        $output = str_starts_with($setting, '*0') ? '*1' : '*0';
        $id = substr($setting, 0, 3);
        if ($id !== '$P$' && $id !== '$H$') {
            return $output;
        }
        $countLog2 = strpos(self::ITOA64, $setting[3] ?? '');
        if ($countLog2 === false || $countLog2 < 7 || $countLog2 > 30) {
            return $output;
        }
        $count = 1 << $countLog2;
        $salt = substr($setting, 4, 8);
        if (strlen($salt) !== 8) {
            return $output;
        }
        $hash = md5($salt.$password, true);
        do {
            $hash = md5($hash.$password, true);
        } while (--$count);

        return substr($setting, 0, 12).$this->encode64($hash, 16);
    }

    private function encode64(string $input, int $count): string
    {
        $output = '';
        $i = 0;
        do {
            $value = ord($input[$i++]);
            $output .= self::ITOA64[$value & 0x3F];
            if ($i < $count) {
                $value |= ord($input[$i]) << 8;
            }
            $output .= self::ITOA64[($value >> 6) & 0x3F];
            if ($i++ >= $count) {
                break;
            }
            if ($i < $count) {
                $value |= ord($input[$i]) << 16;
            }
            $output .= self::ITOA64[($value >> 12) & 0x3F];
            if ($i++ >= $count) {
                break;
            }
            $output .= self::ITOA64[($value >> 18) & 0x3F];
        } while ($i < $count);

        return $output;
    }
}
