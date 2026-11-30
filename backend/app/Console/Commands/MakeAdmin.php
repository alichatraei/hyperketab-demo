<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Create (or reset) a panel administrator from the server shell — e.g. the first super admin:
 *   php artisan hk:make-admin admin@hyperketab.com --name="مدیر" --role=super
 * The password is asked twice, hidden.
 */
class MakeAdmin extends Command
{
    protected $signature = 'hk:make-admin
        {email : ایمیل ورود به پنل}
        {--name= : نام نمایشی (پیش‌فرض: بخش اول ایمیل)}
        {--role=super : super (مدیریت کل + محتوا) یا content (فقط مدیریت محتوا)}';

    protected $description = 'Create or update a Hyper Ketab panel admin (prompts for a hidden password)';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $role = (string) $this->option('role');
        $name = trim((string) ($this->option('name') ?: strstr($email, '@', true) ?: $email));

        $validator = Validator::make(compact('email', 'role', 'name'), [
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'in:super,content'],
            'name' => ['required', 'max:255'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::INVALID;
        }

        $existing = User::query()->where('email', $email)->first();
        if ($existing && ! $this->confirm("کاربر {$email} وجود دارد. رمز، نام و نقش او به‌روز شود؟", true)) {
            return self::FAILURE;
        }

        $password = (string) $this->secret('رمز عبور (حداقل ۸ کاراکتر)');
        if (mb_strlen($password) < 8) {
            $this->error('رمز عبور باید حداقل ۸ کاراکتر باشد.');

            return self::INVALID;
        }
        if ($password !== (string) $this->secret('تکرار رمز عبور')) {
            $this->error('تکرار رمز عبور یکسان نیست.');

            return self::INVALID;
        }

        $user = $existing ?? new User(['email' => $email]);
        $user->fill([
            'name' => $name,
            'password' => $password,   // hashed by the model cast
            'role' => $role,
            'is_active' => true,
        ])->save();

        $panel = $role === 'super' ? '/admin و /content' : '/content';
        $this->info(($existing ? 'به‌روز شد' : 'ساخته شد').": {$user->email} ({$role}) — ورود از {$panel}");

        return self::SUCCESS;
    }
}
