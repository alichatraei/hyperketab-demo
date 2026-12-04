# راه‌اندازی بک‌اند هایپر کتاب روی هاست (DirectAdmin)

## نمای کلی

| بخش | کجا | توضیح |
|---|---|---|
| سایت فعلی | `hyperketab.com` | وردپرس + ووکامرس + ترا والت — **دست نمی‌خورد** |
| بک‌اند اپ (لاراول) | `api.hyperketab.com` | پنل مدیریت کل `/admin` · پنل محتوا `/content` · API اپ `/api/v1` |
| دیتابیس اپ | `julaeico_hkapp` (جدید) | کتاب‌ها، نسخه‌ها، تنظیمات ارسال، سفارش‌های اپ، دستگاه‌ها، تیکت‌ها |
| دیتابیس سایت | `julaeico_db` (موجود) | کاربران وردپرس، محصولات، **کیف پول ترا والت** |

کیف پول یکی است: موجودی‌ای که مشتری در سایت دارد همان است که در اپ می‌بیند؛ خرید یا شارژ در اپ
روی همان کیف پول ترا والت سایت ثبت می‌شود. مشتری با همان شماره موبایلی که در سایت با پیامک تأیید کرده
(`dina_user_mobile` / `digits_phone_no`) وارد اپ می‌شود؛ «تلفن صورت‌حساب» (billing_phone) هیچ‌وقت برای ورود استفاده نمی‌شود.

---

## ۱. پیش‌نیازها در DirectAdmin

1. **ساب‌دامین**: Subdomain Management → `api` روی `hyperketab.com` بسازید و SSL (Let's Encrypt) را فعال کنید.
2. **نسخه PHP**: برای این ساب‌دامین PHP **۸.۲ یا بالاتر** انتخاب کنید (Domain Setup یا Select PHP Version).
   (بررسی‌شده در ۹ آذر ۱۴۰۵: دامنه hyperketab.com روی **PHP 8.3** است و ۸.۲ تا ۸.۴ در دسترس است؛ پیش‌فرض حساب ۸.۱ است،
   پس مطمئن شوید ساب‌دامین روی ۸.۳ باشد نه «Account's Default».)
   **سهمیه فایل‌ها (Inodes)**: حساب ۴۲۶٬۸۵۷ از ۵۱۲٬۰۰۰ را مصرف کرده؛ بسته بک‌اند حدود ۱۸ هزار فایل است. جا هست، ولی کم:
   بعد از Extract، فایل zip را پاک کنید و لاگ‌ها/کش‌های قدیمی سایت‌ها را مرتب کنید.
   افزونه‌های لازم: `pdo_mysql, mbstring, openssl, intl, fileinfo, zip, gd, curl, tokenizer, xml`.
   برای آپلود کتاب‌های تا ۱۰۰ مگابایت در PHP Options (یا از پشتیبانی هاست) این‌ها را تنظیم کنید:
   `upload_max_filesize = 110M` · `post_max_size = 110M` · `memory_limit = 512M` · `max_execution_time = 300`
   (فایل هنگام رمزنگاری یک بار کامل در حافظه خوانده می‌شود).
3. **دیتابیس جدید**: MySQL Management → دیتابیس `julaeico_hkapp` با یک کاربر جدید.
4. **دسترسی به دیتابیس سایت**: به همان کاربر (یا یک کاربر جدا) روی `julaeico_db` دسترسی بدهید.
   - با درایور کیف پول `terawallet_api` (پیشنهادی) فقط **SELECT** کافی است (ورود با موبایل، وارد کردن محصولات).
   - با درایور `terawallet_db` به `INSERT, UPDATE` روی جداول `wp_woo_wallet_transactions` و `wp_usermeta` هم نیاز است.
   - برای شمارش استفاده از کدهای تخفیف در سایت (سفارش‌های اپ کوپن را به‌صورت «هزینه» به ووکامرس می‌فرستند، پس خود ووکامرس
     شمارنده را بالا نمی‌برد) به `INSERT, UPDATE` روی `wp_postmeta` نیاز است. بدون آن پرداخت‌ها مشکلی پیدا نمی‌کنند،
     فقط شمارش انجام نمی‌شود و در لاگ هشدار می‌آید تا دسترسی داده شود؛ `hk:push-woo-orders` بعداً دوباره تلاش می‌کند.
5. **کلید REST ووکامرس**: پیشخوان وردپرس → ووکامرس → پیکربندی → پیشرفته → REST API → افزودن کلید،
   کاربر = یک مدیر، دسترسی **خواندن/نوشتن**. Consumer key و secret را فقط در `.env` بگذارید.
6. **زیبال**: کد مرچنت را از پنل زیبال بردارید و دامنه `api.hyperketab.com` را در پنل ثبت کنید.
7. **پیامک**: کاوه‌نگار (الگوی Verify Lookup با توکن کد) یا IPPanel/فراز اس‌ام‌اس (پترن با متغیر `code`).

## ۲. ساخت بسته و آپلود

روی سیستم خودتان (Docker لازم است):

```bash
./scripts/package-for-host.sh
```

خروجی `dist/hyperketab-backend-*.zip` است: کتابخانه‌های production، فایل‌های پنل، بدون `.env` و بدون تست.

1. در File Manager فایل zip را در پوشه خانه (`/home/julaeico/`) آپلود و Extract کنید → پوشه `hkapi`.
   **این پوشه نباید داخل public_html باشد.**
2. ریشه ساب‌دامین را به `hkapi/public` وصل کنید:
   - **با SSH** (پیشنهادی):
     ```bash
     rm -rf ~/domains/hyperketab.com/public_html/api && ln -s ~/hkapi/public ~/domains/hyperketab.com/public_html/api
     ```
   - **بدون SSH**: محتویات `hkapi/public` را داخل پوشه ساب‌دامین کپی کنید و در `index.php` آن پوشه،
     هر `__DIR__.'/../` را با `'/home/julaeico/hkapi/` عوض کنید و بعد از خط `$app = require_once …` این را اضافه کنید:
     `$app->usePublicPath(__DIR__);`

## ۳. فایل ‎.env

`hkapi/.env.example` را کپی کنید به `hkapi/.env` و پر کنید:

| کلید | مقدار |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` | `https://api.hyperketab.com` |
| `APP_KEY` | روی سیستم خودتان: `./dphp php artisan key:generate --show` |
| `DB_CONNECTION` | `mysql` |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | دیتابیس `julaeico_hkapp` |
| `WP_DB_DATABASE` / `WP_DB_USERNAME` / `WP_DB_PASSWORD` | دیتابیس سایت `julaeico_db` |
| `WC_CONSUMER_KEY` / `WC_CONSUMER_SECRET` | کلیدهای مرحله ۱ |
| `WC_FAKE` | `false` |
| `WC_AUTH` | `basic`؛ اگر هاست هدر Authorization را حذف می‌کند (خطای ۴۰۱ ووکامرس) `query` |
| `WALLET_DRIVER` | `terawallet_api` (اگر REST ترا والت در دسترس نبود: `terawallet_db`) |
| `ZIBAL_MERCHANT` | کد مرچنت واقعی (`zibal` فقط حالت آزمایشی است) |
| `SMS_DRIVER` و کلیدهای آن | `safirak` (پنل payam.safirak.com): `SAFIRAK_TOKEN` = «برنامه‌نویسان ← توکن امنیتی»، `SAFIRAK_OTP_PATTERN=1467` و `SAFIRAK_OTP_VARIABLE=verification-code` (الگوی فعال «کد تأیید شما در هایپر کتاب …»؛ الگوی ۲۹۶۵ با کلمه `code` هم ساخته شده و پس از تایید سامانه قابل استفاده است)، `SAFIRAK_FROM=21000051112` (خط خدماتی). بعد از تنظیم، `hk:doctor` توکن را بدون ارسال پیامک (با استعلام اعتبار) بررسی می‌کند. پنل‌های دیگر: `kavenegar` یا `ippanel` |
| `APP_RETURN_URL` | `hyperketab://pay/result` |
| `HK_ALLOW_SANDBOX` | `false`. با تنظیمات آزمایشی (`APP_DEBUG=true`، `WC_FAKE=true`، کیف پول `fake`، پیامک `log`، مرچنت `zibal`) برنامه در production اجرا نمی‌شود؛ `true` فقط برای اولین آزمایش روی هاست (نوار قرمز «حالت آزمایشی» در پنل‌ها) و بعد حتماً `false` |
| `HK_EMAIL_SIGNUP` | `false` (ثبت‌نام جدید در اپ فقط با موبایل؛ ورود با ایمیل/رمز کاربران فعلی سایت برقرار است) |

> ⚠️ **از `APP_KEY` نسخه پشتیبان نگه دارید.** کلید رمز فایل کتاب‌های الکترونیکی با آن رمز می‌شود؛
> اگر عوض یا گم شود، کتاب‌های آپلودشده دیگر باز نمی‌شوند و باید دوباره آپلود شوند.

## ۴. اجرای اولیه

**با SSH:**

```bash
cd ~/hkapi
php artisan migrate --force
php artisan storage:link
php artisan optimize
php artisan hk:make-admin admin@hyperketab.com --name="مدیر"
php artisan hk:import-woo --dry-run
php artisan hk:import-woo
```

`hk:make-admin` رمز را بی‌صدا می‌پرسد. با `--role=content` یک مدیر محتوا می‌سازید (فقط `/content`).
`hk:import-woo` محصولات ووکامرس را به‌عنوان کتاب با نسخه چاپی وارد می‌کند (لینک به همان محصول سایت).

**زمان‌بند (اجباری):** در DirectAdmin → Cron Jobs یک کار **هر دقیقه** بسازید:

```bash
cd /home/julaeico/hkapi && /usr/local/php82/bin/php artisan schedule:run >> /dev/null 2>&1
```

این کارها با آن اجرا می‌شوند:
- هر ۱۰ دقیقه `hk:reconcile-payments`: پرداخت‌های زیبال که بازگشت از بانک به سرور نرسید (بستن مرورگر، قطعی اینترنت)
  دوباره از زیبال استعلام می‌شوند؛ پرداخت موفق فقط **یک بار** اعمال می‌شود (سفارش پرداخت‌شده یا شارژ کیف پول).
- هر ۱۰ دقیقه `hk:push-woo-orders`: سفارش‌های پرداخت‌شده‌ای که هنگام پرداخت سایت در دسترس نبود، در ووکامرس ثبت می‌شوند
  و استفاده از کد تخفیفی که هنگام پرداخت در سایت شمرده نشد (`usage_count` و `_used_by` کوپن) ثبت می‌شود.
- روزانه پاک کردن توکن‌های ورود منقضی‌شده (ورود اپ ۱۸۰ روز اعتبار دارد).

**بدون SSH:** در DirectAdmin → Cron Jobs یک کار موقت (هر دقیقه) بسازید، یک بار اجرا شود، بعد پاکش کنید:

```bash
cd /home/julaeico/hkapi && /usr/local/php82/bin/php artisan migrate --force >> storage/logs/deploy.log 2>&1
```

(مسیر PHP بسته به هاست فرق دارد؛ از پشتیبانی هاست بپرسید.) برای ساختن اولین مدیر بدون SSH از پشتیبانی هاست
بخواهید SSH موقت فعال کند — رمز مدیر نباید در Cron یا فایل نوشته شود.

### بدون SSH روی این هاست (کرون محدود DirectAdmin)

کرون این هاست فقط دستورهای «`cd پوشه; /usr/local/php-8.3/bin/php اسکریپت`» را می‌پذیرد، پس هر مرحله یک کرون
«هر دقیقه» است که **بعد از یک بار اجرا پاک می‌شود**. خروجی همه در `hkapi/storage/logs/cron.log` (از File Manager ببینید).
پوشه: `/home/julaeico/domains/api.hyperketab.com/hkapi` (zip را در `domains/api.hyperketab.com` باز کنید).

| ترتیب | دستور (بعد از `cd /home/julaeico/domains/api.hyperketab.com/hkapi; /usr/local/php-8.3/bin/php artisan.php`) |
|---|---|
| ۱ | `about >> storage/logs/cron.log 2>&1` — آزمایش (نسخه PHP و تنظیمات) |
| ۲ | `hk:host-setup >> storage/logs/cron.log 2>&1` — ساب‌دامین را به اپ وصل می‌کند |
| ۳ | `migrate --force >> storage/logs/cron.log 2>&1` |
| ۴ | `hk:make-admin you@hyperketab.com --name=مدیر --password-file=/home/julaeico/hk-admin.txt >> storage/logs/cron.log 2>&1` — قبلش فایل `hk-admin.txt` را با رمز خودتان در پوشه خانه بسازید؛ دستور آن را پاک می‌کند |
| ۵ | `hk:import-woo >> storage/logs/cron.log 2>&1` |
| ۶ | `optimize >> storage/logs/cron.log 2>&1` |
| هر وقت لازم شد | `hk:doctor >> storage/logs/cron.log 2>&1` — بررسی همه اتصال‌ها (دیتابیس‌ها، ووکامرس، کیف پول، زیبال، پیامک) بدون نوشتن چیزی؛ بعد از یک اجرا پاک شود |
| همیشگی (هر ۱۰ دقیقه: `*/10`) | `hk:reconcile-payments >> /dev/null 2>&1` |
| همیشگی (هر ۱۰ دقیقه: `5-59/10`) | `hk:push-woo-orders >> /dev/null 2>&1` |
| همیشگی (روزانه: `15 4 * * *`) | `sanctum:prune-expired --hours=24 >> /dev/null 2>&1` |

> روی این هاست `proc_open` بسته است، پس `schedule:run` و `about` کار نمی‌کنند؛ به‌جای زمان‌بند لاراول همین سه کرون جدا را بگذارید.
> دیتابیس پیش‌فرض این هاست MyISAM است؛ اپ جدول‌هایش را خودش InnoDB می‌سازد (لازم برای تراکنش‌های کیف پول).
> هر کرون یک‌باره را **بلافاصله بعد از اجرا پاک کنید** — به‌خصوص `migrate:fresh` که هر بار همه جدول‌های اپ را پاک می‌کند.

## ۵. اتصال اپ

> کدهای تخفیف همان کوپن‌های ووکامرس سایت هستند. برای محدود کردن کوپن به یک نوع کتاب، در کوپن فیلد سفارشی
> `hk_format` = `ebook` / `audio` / `print` و برای سقف تخفیف درصدی `hk_max` (تومان) بگذارید.
> «محدودیت استفاده برای هر کاربر» و «محدودیت استفاده از کوپن» ووکامرس در اپ هم اعمال می‌شوند و خریدهای اپ در شمارنده کوپن سایت حساب می‌شوند
> (سفارش پرداخت‌نشده تا ۳۰ دقیقه یک بار استفاده حساب می‌شود). «حداکثر هزینه» و «به‌جز محصولات فروش ویژه» هم اعمال می‌شوند.
> کوپن‌هایی که به محصول یا دسته خاص محدودند، «تخفیف ثابت/درصدی محصول» هستند یا «محدودیت تعداد اقلام» دارند در اپ پذیرفته نمی‌شوند
> (پیام «فقط در سایت قابل استفاده است»).

اسکریپت‌های خروجی اپ به‌طور پیش‌فرض به همین سرور وصل می‌شوند (`EXPO_PUBLIC_API_BASE=https://api.hyperketab.com/api/v1`):

```bash
bash scripts/deploy-pages.sh            # وب‌اپ PWA روی GitHub Pages
bash scripts/build-android-release.sh   # APK اندروید
```

برای بیلد native آیفون همان متغیر را هنگام ساخت از ترمینال بدهید:
`EXPO_PUBLIC_API_BASE=https://api.hyperketab.com/api/v1 npx expo run:ios --configuration Release`.
بدون این متغیر (`npx expo start` معمولی) اپ در حالت نمایشی و بدون سرور اجرا می‌شود.

## آزمایش روی سیستم خودتان (بدون دست زدن به سایت)

```bash
cd backend
./dphp php artisan migrate
./dphp php artisan hk:dev-demo --pdf=path/to/sample.pdf
HK_PORT=8091 ./dphp php artisan serve --host=0.0.0.0 --port=8000
```

در `.env` محلی: `WP_DB_CONNECTION=wordpress_dev`، `WALLET_DRIVER=terawallet_db`، `WC_FAKE=true`، `SMS_DRIVER=log`.
`hk:dev-demo` یک کپی آزمایشی از جداول سایت (یک مشتری با شماره `09120000000` و ۵۰۰ هزار تومان کیف پول، کوپن‌های
`HYPER10` / `AUDIO20` / `WELCOME`) و ۸ کتاب می‌سازد؛ کتاب‌های صوتی ۳ فصل کوتاه WAV و یک نمونه رایگان دارند؛
هر کتاب ۲ تا ۳ نظر تأییدشده دارد (نیمی از کتاب‌ها به یک محصول ووکامرس آزمایشی وصل‌اند و نظرهایشان از جدول نظرهای سایت می‌آید)
و تنظیمات پشتیبانی پیش‌فرض (تلفن نمونه `021-00000000`) پر می‌شود؛
کد ورود در `storage/logs/laravel.log` نوشته می‌شود. پنل‌ها: `admin@hyperketab.test` و `content@hyperketab.test` با رمز محلی `password`.
اپ وب را به همین سرور وصل کنید:

```bash
EXPO_PUBLIC_API_BASE=http://localhost:8091/api/v1 npx expo start --web --port 8082
```

## ۶. چک‌لیست پیش از انتشار

- [ ] `/admin` و `/content` با مدیر جدید باز می‌شوند؛ `/api/v1/shipping/rules` JSON برمی‌گرداند.
- [ ] ورود با شماره موبایل یک مشتری واقعی سایت → همان موجودی کیف پول سایت در اپ دیده می‌شود.
- [ ] یک شارژ کیف پول کوچک با زیبال → تراکنش در «کیف پول» سایت (ترا والت) ثبت می‌شود.
- [ ] یک سفارش آزمایشی چاپی → سفارش در ووکامرس با «هزینه چاپ و بسته‌بندی» و هزینه ارسال ثبت می‌شود.
- [ ] پیشنهاد ارسال رایگان را در پنل فعال کنید و در صفحه پرداخت اپ پیام و دکمه «بازگشت و خرید بیشتر» را ببینید.
- [ ] در «سیستم ← تنظیمات اپ» تلفن، ایمیل و ساعات پاسخگویی پشتیبانی (و در صورت نیاز پرسش‌های پرتکرار) را وارد کنید؛ خالی بماند، اپ متن پیش‌فرض خودش را نشان می‌دهد.
- [ ] «نظرها» (در هر دو پنل): نظرهای اپ تا تأیید مدیر نمایش داده نمی‌شوند. نظرهای محصولات سایت (ووکامرس) همان‌جا در وردپرس بررسی می‌شوند
  و برای خواندنشان همان دسترسی SELECT روی `wp_comments` و `wp_commentmeta` کافی است.
- [ ] رمز پنل DirectAdmin که در گفتگو فرستاده شد را عوض کنید.
