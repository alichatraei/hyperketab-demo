<?php

namespace App\Services\WordPress;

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

    /** Searches every phone meta key (billing_phone, dina_user_mobile, …) in every usual spelling. */
    public function findByPhone(string $phone): ?array
    {
        $normalized = Phone::normalize($phone);
        if (! $normalized) {
            return null;
        }
        $keys = config('hyperketab.wordpress.phone_meta_keys');
        $rows = $this->db()->table($this->t('usermeta'))
            ->whereIn('meta_key', $keys)
            ->whereIn('meta_value', Phone::variants($normalized))
            ->orderBy('user_id')
            ->get(['user_id', 'meta_key']);
        if ($rows->isEmpty()) {
            return null;
        }
        // prefer the key listed first in the config, then the oldest account
        $best = $rows->sortBy(fn ($r) => [array_search($r->meta_key, $keys, true), $r->user_id])->first();
        $user = $this->find((int) $best->user_id);

        return $user ? ['phone' => $normalized] + $user : null;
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

    /** Name / e-mail edits from the app, mirrored to the website. */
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
        $meta = $this->db()->table($this->t('usermeta'))->where('user_id', $row->ID)
            ->whereIn('meta_key', array_merge(['first_name', 'last_name', 'billing_first_name', 'billing_last_name'], config('hyperketab.wordpress.phone_meta_keys')))
            ->pluck('meta_value', 'meta_key');
        $full = trim(($meta['first_name'] ?? '').' '.($meta['last_name'] ?? ''))
            ?: trim(($meta['billing_first_name'] ?? '').' '.($meta['billing_last_name'] ?? ''));
        $phone = null;
        foreach (config('hyperketab.wordpress.phone_meta_keys') as $k) {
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
