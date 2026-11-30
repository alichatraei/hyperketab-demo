# Hyper Ketab backend

Laravel 12 + Filament 4 backend for the Hyper Ketab app. It sits next to the existing website
(hyperketab.com: WordPress + WooCommerce + TeraWallet) and links to it instead of duplicating it:
customers sign in with the same mobile/email as on the site, and there is **one wallet** — TeraWallet.

| Part | Where |
|---|---|
| Admin panel (`/admin`, role `super`) | `app/Filament/Admin`, shared resources in `app/Filament/Shared` |
| Content panel (`/content`, roles `super`/`content`) | books, editions, encrypted ebook/sample upload, audio chapters + free audio sample, categories |
| App API (`/api/v1`, Sanctum tokens) | `routes/api.php`, `app/Http/Controllers/Api/V1` |
| Shipping: printing/packaging tiers, methods, free-shipping offers | `app/Services/ShippingCalculator.php` (same rules as the app's `src/data/shipping.ts`) |
| Website links | `app/Services/WordPress`, `Wallet/TeraWallet{Api,Db}`, `WooCommerce/Client`, `Payments/Zibal` |
| Secure reader files | `app/Services/ReaderCrypto.php`, `LicenceService.php` |
| Audiobooks (signed 6 h stream URLs, Range/206) | `app/Services/AudioService.php`, `GET /api/v1/audio/{book}` |
| Coupon usage counted on the website | `app/Services/WordPress/CouponUsage.php` (from `OrderService::markPaid`) |
| Book reviews: app reviews (moderated in «نظرها», both panels) + the website's WooCommerce product reviews | `app/Services/ReviewService.php`, `WordPress/ProductReviews.php`, `GET/POST /api/v1/books/{book}/reviews` |
| App settings (support contacts, FAQ, invite switch) — «تنظیمات اپ» in `/admin` | `app/Support/Settings.php`, `GET /api/v1/app/config` |

PHP runs in Docker, no local install needed:

```bash
./dphp php artisan test --compact        # all tests
./dphp php artisan hk:dev-demo --pdf=…   # local demo data (see DEPLOY.md)
```

Commands: `hk:make-admin`, `hk:import-woo`, `hk:push-woo-orders`, `hk:reconcile-payments`, `hk:dev-demo` (local only).
Deployment to the DirectAdmin host: **[DEPLOY.md](DEPLOY.md)** (Persian).
