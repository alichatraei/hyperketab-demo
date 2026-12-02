<?php

namespace App\Services\WordPress;

use App\Exceptions\ApiException;
use App\Services\WooCommerce\Client as WooCommerce;
use App\Support\Phone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Website customers = WordPress users (wp_users + wp_usermeta on the 'wordpress' connection).
 * Lookups read the database directly; new accounts go through WooCommerce REST (or a direct insert when
 * WooCommerce is fake, i.e. development and tests).
 *
 * A user is returned as ['id' => int, 'name' => string, 'email' => ?string, 'phone' => ?string].
 */
class UserDirectory
{
    public function __construct(private readonly WooCommerce $woo, private readonly PasswordHasher $hasher) {}

    private function db(): ConnectionInterface
    {
        return DB::connection(config('hyperketab.wordpress.connection'));
    }

    private function t(string $table): string
    {
        return config('hyperketab.wordpress.prefix').$table;
    }

    public function find(int $id): ?array
    {
        $row = $this->db()->table($this->t('users'))->where('ID', $id)->first();

        return $row ? $this->present($row) : null;
    }

    public function findByEmail(string $email): ?array
    {
        $row = $this->userRowByEmail($email);

        return $row ? $this->present($row) : null;
    }

    /**
     * The website account an OTP sign-in with this number belongs to: only usermeta keys that the site's SMS-login
     * plugins write after verifying the number (hyperketab.wordpress.verified_phone_meta_keys), in every usual
     * spelling. billing_phone and the like are typed by the customer and never verified, so they never link an
     * account (anyone could put someone else's number there). Throws 409 `phone_ambiguous` when the number is
     * verified on more than one account.
     */
    public function findByPhone(string $phone): ?array
    {
        $normalized = Phone::normalize($phone);
        if (! $normalized) {
            return null;
        }
        $ids = $this->db()->table($this->t('usermeta'))
            ->whereIn('meta_key', $this->verifiedPhoneKeys())
            ->whereIn('meta_value', Phone::variants($normalized))
            ->distinct()->orderBy('user_id')
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return null;
        }
        if ($ids->count() > 1) {
            Log::warning('OTP sign-in refused: the number is verified on several website accounts', ['phone' => $normalized, 'wp_users' => $ids->all()]);
            throw new ApiException(
                'این شماره موبایل به بیش از یک حساب در سایت هایپر کتاب متصل است. لطفاً با ایمیل و رمز عبور وارد شوید و برای یکی کردن حساب‌ها با پشتیبانی تماس بگیرید.',
                409,
                ['code' => 'phone_ambiguous'],
            );
        }
        $user = $this->find($ids->first());

        return $user ? ['phone' => $normalized] + $user : null;
    }

    /**
     * sha256 of the user's current password hash, to sign app sessions out when the website password changes.
     * null for accounts that have no real password of their own — phone-only signups (placeholder e-mail) and
     * empty passwords — and for unknown users.
     */
    public function passwordFingerprint(int $id): ?string
    {
        $row = $this->db()->table($this->t('users'))->where('ID', $id)->first(['user_pass', 'user_email']);
        if (! $row || trim((string) $row->user_pass) === '' || $this->isPlaceholderEmail((string) $row->user_email)) {
            return null;
        }

        return hash('sha256', (string) $row->user_pass);
    }

    /** User + password hash for e-mail (or username) login. */
    public function credentials(string $login): ?array
    {
        $row = $this->userRowByEmail($login)
            ?? $this->db()->table($this->t('users'))->where('user_login', trim($login))->first();

        return $row ? $this->present($row) + ['hash' => (string) $row->user_pass] : null;
    }

    public function checkPassword(string $login, string $password): ?array
    {
        $cred = $this->credentials($login);
        if (! $cred || ! $this->hasher->check($password, $cred['hash'])) {
            return null;
        }
        unset($cred['hash']);

        return $cred;
    }

    /**
     * New website customer. Phone-only signups get a placeholder e-mail ({phone}@app.hyperketab.com).
     *
     * @return array the created user
     */
    public function create(?string $name = null, ?string $email = null, ?string $phone = null, ?string $password = null): array
    {
        $phone = Phone::normalize($phone);
        $email = $email ? Str::lower(trim($email)) : null;
        $email ??= $phone ? $phone.'@'.config('hyperketab.wordpress.placeholder_email_domain') : null;
        if (! $email) {
            throw new \InvalidArgumentException('An e-mail or a phone number is required.');
        }
        $name = $name ? trim($name) : null;
        $password ??= Str::password(20);
        $login = $this->uniqueLogin($phone ?? Str::before($email, '@'));

        if ($this->woo->fake()) {
            $id = $this->insertUser($login, $email, $name, $phone, $password);
        } else {
            $id = $this->woo->createCustomer($email, $name, $phone, $password, $login);
        }

        return ['id' => $id, 'name' => $name ?? ($phone ?? $login), 'email' => $email, 'phone' => $phone];
    }

    /** Name edits from the app, mirrored to the website (e-mail only from trusted callers: the app cannot change it). */
    public function update(int $id, ?string $name, ?string $email): void
    {
        if ($this->woo->fake()) {
            $db = $this->db();
            $set = array_filter(['display_name' => $name, 'user_email' => $email]);
            if ($set) {
                $db->table($this->t('users'))->where('ID', $id)->update($set);
            }
            if ($name) {
                $this->setMeta($id, 'first_name', $name);
            }

            return;
        }
        $this->woo->updateCustomer($id, array_filter(['first_name' => $name, 'email' => $email]));
    }

    public function emailTaken(string $email, ?int $exceptId = null): bool
    {
        $row = $this->userRowByEmail($email);

        return $row && (int) $row->ID !== $exceptId;
    }

    /** WordPress "lost password" e-mail (wp-login.php?action=lostpassword). Never reveals whether the account exists. */
    public function sendPasswordReset(string $email): void
    {
        try {
            Http::asForm()->timeout(15)->withoutRedirecting()
                ->post(rtrim((string) config('hyperketab.wordpress.url'), '/').'/wp-login.php?action=lostpassword', [
                    'user_login' => trim($email),
                    'redirect_to' => '',
                    'wp-submit' => 'Get New Password',
                ]);
        } catch (Throwable $e) {
            Log::warning('WordPress lost-password request failed', ['error' => $e->getMessage()]);
        }
    }

    public function isPlaceholderEmail(?string $email): bool
    {
        return $email !== null && str_ends_with(Str::lower($email), '@'.config('hyperketab.wordpress.placeholder_email_domain'));
    }

    // ---------------------------------------------------------------------------------------------

    private function userRowByEmail(string $email): ?object
    {
        $email = Str::lower(trim($email));
        if ($email === '') {
            return null;
        }

        return $this->db()->table($this->t('users'))->whereRaw('LOWER(user_email) = ?', [$email])->orderBy('ID')->first();
    }

    private function present(object $row): array
    {
        $phoneKeys = array_merge($this->verifiedPhoneKeys(), (array) config('hyperketab.wordpress.phone_meta_keys', []));
        $meta = $this->db()->table($this->t('usermeta'))->where('user_id', $row->ID)
            ->whereIn('meta_key', array_merge(['first_name', 'last_name', 'billing_first_name', 'billing_last_name'], $phoneKeys))
            ->pluck('meta_value', 'meta_key');
        $full = trim(($meta['first_name'] ?? '').' '.($meta['last_name'] ?? ''))
            ?: trim(($meta['billing_first_name'] ?? '').' '.($meta['billing_last_name'] ?? ''));
        // for display / prefill only (verified keys first); never used to link an account
        $phone = null;
        foreach ($phoneKeys as $k) {
            if ($phone = Phone::normalize($meta[$k] ?? null)) {
                break;
            }
        }

        return [
            'id' => (int) $row->ID,
            'name' => $full ?: (string) ($row->display_name ?: $row->user_login),
            'email' => $row->user_email ?: null,
            'phone' => $phone,
        ];
    }

    /** The website account's login-verified mobile (normalized), if it has one. */
    public function verifiedPhone(int $id): ?string
    {
        $values = $this->db()->table($this->t('usermeta'))->where('user_id', $id)
            ->whereIn('meta_key', $this->verifiedPhoneKeys())->pluck('meta_value');
        foreach ($values as $v) {
            if ($phone = Phone::normalize($v)) {
                return $phone;
            }
        }

        return null;
    }

    /**
     * Saves $phone (already proven with an SMS code) as the account's login-verified mobile — the key the site's
     * own mobile login uses — so phone sign-ins in the app and on the website find this account. Also fills the
     * billing phone when it is empty.
     */
    public function setVerifiedPhone(int $id, string $phone): void
    {
        $phone = Phone::normalize($phone) ?? throw new \InvalidArgumentException('Invalid phone number.');
        $db = $this->db();
        $t = $this->t('usermeta');
        $upsert = function (string $key) use ($db, $t, $id, $phone): void {
            $q = $db->table($t)->where('user_id', $id)->where('meta_key', $key);
            (clone $q)->exists() ? $q->update(['meta_value' => $phone]) : $db->table($t)->insert(['user_id' => $id, 'meta_key' => $key, 'meta_value' => $phone]);
        };
        $db->transaction(function () use ($db, $t, $id, $upsert): void {
            $upsert($this->verifiedPhoneKeys()[0] ?? 'dina_user_mobile');
            if (! $db->table($t)->where('user_id', $id)->where('meta_key', 'billing_phone')->where('meta_value', '!=', '')->exists()) {
                $upsert('billing_phone');
            }
        });
    }

    /** @return list<string> */
    private function verifiedPhoneKeys(): array
    {
        return array_values((array) config('hyperketab.wordpress.verified_phone_meta_keys', ['dina_user_mobile', 'digits_phone_no']));
    }

    private function uniqueLogin(string $base): string
    {
        $base = Str::lower(preg_replace('/[^A-Za-z0-9_.\-@]/', '', $base) ?: 'user');
        $login = $base;
        $i = 1;
        while ($this->db()->table($this->t('users'))->where('user_login', $login)->exists()) {
            $login = $base.'-'.(++$i);
        }

        return $login;
    }

    private function insertUser(string $login, string $email, ?string $name, ?string $phone, string $password): int
    {
        $db = $this->db();

        return $db->transaction(function () use ($db, $login, $email, $name, $phone, $password) {
            $id = (int) $db->table($this->t('users'))->insertGetId([
                'user_login' => $login,
                'user_pass' => $this->hasher->hash($password),
                'user_nicename' => Str::slug($login) ?: $login,
                'user_email' => $email,
                'user_url' => '',
                'user_registered' => now('UTC')->format('Y-m-d H:i:s'),
                'user_activation_key' => '',
                'user_status' => 0,
                'display_name' => $name ?? $phone ?? $login,
            ], 'ID');
            $meta = [
                config('hyperketab.wordpress.prefix').'capabilities' => serialize(['customer' => true]),
                config('hyperketab.wordpress.prefix').'user_level' => '0',
                'nickname' => $login,
                'first_name' => $name ?? '',
                'billing_first_name' => $name ?? '',
                'billing_email' => $email,
            ];
            if ($phone) {
                $meta['billing_phone'] = $phone;
                $meta['dina_user_mobile'] = $phone;
            }
            foreach ($meta as $k => $v) {
                $db->table($this->t('usermeta'))->insert(['user_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
            }

            return $id;
        });
    }

    private function setMeta(int $userId, string $key, string $value): void
    {
        $this->db()->table($this->t('usermeta'))->updateOrInsert(['user_id' => $userId, 'meta_key' => $key], ['meta_value' => $value]);
    }
}
