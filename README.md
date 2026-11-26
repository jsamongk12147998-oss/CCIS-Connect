# CCIS Connect
Native PHP 8.2+ / MySQL (MariaDB) / Bootstrap. Faculty feed & networking, water-bill assignment, PayMongo checkout, receipts, activity log.

## Install (XAMPP)
1. Copy the folder to `C:\xampp\htdocs\ccis-connect\`; start Apache + MySQL. Enable `extension=curl`, `mbstring`, `sodium`, `pdo_mysql` in php.ini (sodium is on by default in PHP 8).
2. phpMyAdmin → import `database/ccis_connect.sql`, then `patch_social.sql`, `patch_network.sql` (**fresh install: skip it** — `ccis_connect.sql` already contains those columns and the script fails with "Duplicate column name"), `migration_001_security_notifications.sql` and `migration_002_faculty_2fa.sql` **`migration_003_community.sql`** and **`migration_004_hardening_search.sql`**, **`migration_005_security_center.sql`** (fresh install: in that order; existing install: only the ones you have not run).
3. Copy `.env.example` to `.env` and fill it in (see below). **`APP_KEY` is required** for faculty 2FA.
4. `http://localhost/ccis-connect/seed.php` once (local only), then delete `seed.php`. Demo logins: `admin / Admin@12345`, `juan.delacruz / Faculty@12345` — change before real use.

Dependencies are **bundled in `vendor/`** (no Composer needed): `chillerlan/php-authenticator` 5.4.1 (RFC 4226/6238 TOTP), `chillerlan/php-qrcode` 5.0.5 (local QR as SVG), `chillerlan/php-settings-container` 3.2.1, `paragonie/constant_time_encoding` 3.1.3, `phpmailer/phpmailer` 6.10.0. `composer.json` lists the same packages if you prefer `composer install`. `vendor/` is blocked from the web by `.htaccess` (Nginx: deny `/vendor/`).

## Authentication
| Role | Flow |
|---|---|
| **Admin** | username/email + password → Admin Dashboard. **No OTP.** |
| **Faculty, first login** | password → *Secure Your Account* (`/faculty/setup-2fa.php`) → scan QR → enter 6-digit code → **Verify & Enable 2FA** → save backup codes → dashboard |
| **Faculty, normal login** | password → 6-digit Google Authenticator code (`/auth/verify-2fa.php`) → dashboard |
| **Lost phone** | password → *Use a backup code*, **or** admin clicks *Reset 2FA* (Admin → Faculty) and the faculty member enrolls again |

* The role always comes from the database row, never from the request.
* After the password, a faculty member only has a *pending* state (`2fa_pending_user_id` + timestamp, 10-minute expiry). No `$_SESSION['user']` exists, so every protected page, API and receipt redirects to the 2FA page. The real session (new session id) is created only after the second factor passes, and `require_login()` re-checks on **every request** that the session came through 2FA and that TOTP is still enabled (an admin reset ends live sessions immediately).
* TOTP: SHA-1, 6 digits, 30 s, ±1 step drift, each time-step usable once per user (replay protection). Wrong codes: 5 per login attempt (then the pending login is destroyed and the password is required again) and 10 per account per 15 minutes. Accounts are never disabled by wrong codes.
* The secret is encrypted at rest (libsodium XChaCha20-Poly1305, key derived from `APP_KEY`, bound to the user id). Backup codes (10, 50-bit) are stored only as keyed HMAC-SHA256 hashes, shown once, single-use; faculty can regenerate them under **Security (2FA)** with password + a current code.
* **Remember me works for administrators only.** Faculty never get a persistent token, and legacy faculty tokens are deleted and ignored.
* Email is for password reset and notices only — never for 2FA codes. Password reset → login → Google Authenticator (reset tokens and TOTP secrets are unrelated).
* Logout needs the CSRF token (sidebar link carries it).
* Activity log actions: `admin_login`, `faculty_password_verified`, `faculty_2fa_setup`, `faculty_2fa_verified`, `faculty_2fa_failed`, `faculty_2fa_backup_used`, `faculty_2fa_backup_regenerated`, `faculty_2fa_reset`, `login_failed`, `logout`. Codes, secrets, backup codes and keys are never logged.

## Configuration (`.env`)
See `.env.example` (placeholders only). Generate the key once: `php -r "echo base64_encode(random_bytes(32));"` → `APP_KEY=`. **Back it up**: losing/changing it makes stored TOTP secrets unreadable and every faculty member must re-enroll (an admin reset does this per user). Never commit `.env`.
SMTP: `MAIL_HOST/PORT/USERNAME/PASSWORD/ENCRYPTION(tls|ssl|none)/FROM/FROM_NAME`. Empty `MAIL_HOST` falls back to PHP `mail()` when `MAIL_FROM` is set.

## PayMongo
```
PAYMONGO_SECRET_KEY=sk_test_...      # server only; never sent to the browser
PAYMONGO_PUBLIC_KEY=pk_test_...
PAYMONGO_WEBHOOK_SECRET=whsk_...
PAYMENT_MODE=test                     # test | live (a sk_live_ key selects live automatically)
```
* **Test mode:** use `sk_test_`/`pk_test_` keys and PayMongo's test GCash/Maya/card details. **Live mode:** swap in `sk_live_`/`pk_live_` keys and the live webhook secret, set `APP_ENV=production`, serve over HTTPS.
* **Webhook:** in the PayMongo dashboard (Developers → Webhooks) register `https://<your-domain>/ccis-connect/api/payments/webhook.php` for `checkout_session.payment.paid`, `payment.refunded` (and optionally `payment.refund.updated`, `payment.failed`); copy the signing secret into `PAYMONGO_WEBHOOK_SECRET`. The endpoint refuses everything while the secret is blank/placeholder.
* **Local development:** PayMongo cannot reach `localhost`; use a secure tunnel (ngrok, Cloudflare Tunnel) and register that URL. Without a webhook the success page still verifies the payment server-side, and Admin → Billing → *Reconcile pending payments* settles stragglers.
* **How a payment is trusted:** amount always from the database; ownership checked server-side; one checkout creation per bill at a time (DB lock); the success page and webhook both re-fetch the checkout from PayMongo and require status `paid`, same amount in centavos, `PHP`, and the same reference/metadata as the local payment; payments are applied once inside a transaction with row locks; duplicate webhook deliveries are recorded in `webhook_events` and ignored. States: `pending → paid | failed | cancelled`, `paid → refunded` (terminal). A `failed`/`cancelled → paid` correction exists only when PayMongo itself reports the checkout paid.
* Users only ever see *"Payment could not be processed. Please try again later."* Technical detail goes to the server log (and into the page only when `APP_ENV=local`).

## Database
`database/migration_002_faculty_2fa.sql` (idempotent, drops no data) adds `faculty_totp`, `faculty_backup_codes`, `webhook_events`, and revokes existing faculty remember-me tokens. Existing faculty are sent to enrollment at their next login.
`mysql -u root -p ccis_connect < database/migration_002_faculty_2fa.sql`

## Hardening checklist
Run all migrations · set `APP_ENV=production` · set `APP_KEY` · real PayMongo keys + webhook secret · HTTPS (cookies become `Secure`, HSTS is sent) · delete `seed.php` · Nginx: deny `.env`, `inc/`, `database/`, `vendor/`, `*.sql`, and PHP execution under `/uploads/`.


## UI/UX + community upgrade (migration 003)
`database/migration_003_community.sql` (idempotent, drops no data) adds: `events`, `event_attendees`, `event_reminders_sent`, `research_projects`, `research_members`, `discussion_threads/replies/follows/votes`, `reports`, `mentions`; soft-delete/moderation columns on `posts` and `comments`; `posts.link_url` and `posts.announcement_id`; and back-fills a feed post for every legacy announcement.

New pages: `directory.php` (Network), `events.php`, `research.php`, `discussions.php`, `announcements.php`, `search.php`, `admin/moderation.php`, `admin/analytics.php`, `admin/security.php`. Reworked: `feed.php`, `profile.php`, `notifications.php`, `faculty/dashboard.php`, `admin/dashboard.php`, `admin/faculty.php`, `faculty/security.php`, `faculty/billing.php`. `network.php` now only handles connection actions.

Design system: `assets/css/ui.css` (tokens at the top). Shell/widgets: `inc/layout.php`. Post rendering, mentions, announcements: `inc/social.php`.

Notes
- Deleting a post/comment is now a soft delete; admins restore or permanently purge it under Moderation.
- "Event reminders" are generated lazily (once per event per user, within 24 h of start) when a faculty member opens the feed or dashboard. No cron job is needed.
- Private messaging is not implemented (no `messages` table); the profile page has no Message button.
- `.env`: `APP_ENV` must be exactly `local` or `production`. Remove any trailing text on that line.


## Hardening, search and Priority A upgrade (migration 004)
`database/migration_004_hardening_search.sql` (idempotent) adds `rate_limits`, `bookmarks`, `notification_preferences` and search/feed indexes.

**Validation (server-side is authoritative; `assets/js/validate.js` gives live feedback)**
* Passwords (new or changed: change-password, reset link, admin-created accounts): 8+ characters, at least one number, at least one special character, no whitespace. Upper/lower case is no longer required. Existing accounts are not invalidated. See `password_error()` in `inc/bootstrap.php`.
* Contact number (admin Add/Edit faculty): empty, or exactly 11 digits. Never trimmed or rewritten. See `contact_error()`. Forms use `type="tel"`, `inputmode="numeric"`, `maxlength/minlength=11`, `pattern="[0-9]{11}"`.

**Search** — toolbar suggestions (`api/search.php`, 90 req/min/user), full results page with category tabs, counts, ranking, sort and pagination (`search.php`, engine in `inc/search.php`). Only visible/published content, active authors and faculty-role accounts are searched.

**Saved items** — Save buttons on posts, research, discussions and events (`api/bookmarks.php`, `saved.php`). **Notification settings** — `notification-settings.php`; muted categories are skipped in `notify()`, security notices are never muted. **Calendar export** — `events.php?ics=ID`. **Analytics** — date range and CSV export on `admin/analytics.php`.

**Tests** (need a running instance with seeded DB and `APP_ENV=local`): `php tests/validation_test.php`; then `php -S 127.0.0.1:8088 -t .` and `php tests/http_test.php`, `tests/features_test.php`, `tests/analytics_test.php`. Never run them against production data: they create and delete rows and reset `rate_limits`.

**Secrets** — `.env` must never be shipped. `.env.example` has no real key; generate `APP_KEY` yourself. If an earlier archive containing `.env` was shared, rotate `APP_KEY` (faculty must re-enroll 2FA) and any PayMongo/SMTP credentials.


## Application shell + Security Center (migration 005)
`database/migration_005_security_center.sql` (idempotent) adds `user_sessions` (session registry) and `activity_logs.target_user_id/result` (audit actor + target).

**Shell** — fixed white top bar (brand, Home/Dashboard/Events/Members/Research/Discussions, search, Create, saved, notifications, avatar menu), light grouped sidebar (admin-only "Administration" group), page-header strip, centred 680px feed + 300px rail. All defined in `inc/layout.php` and `assets/css/ui.css` ("Application shell v2" block). Post cards: `render_post()` in `inc/social.php`.

**Security Center** — `faculty/security.php`, `admin/security.php`, logic in `inc/security.php`:
* Both pages call `sec_gate()` first: until the password is confirmed (server-side timestamp `$_SESSION['sec_verified_at']`; 10 min faculty, 5 min admin) nothing sensitive is queried or rendered. The password is never stored. 5 wrong attempts in 15 minutes pause verification temporarily (audited, user notified); this is not an account lock.
* Faculty tabs: Overview, Password (signs out other sessions), Two-factor (new backup codes, reconfigure authenticator; both need password + a live code), Sessions (own only, revoke one/all others), Activity & logs (own events only, filters + pagination). Faculty 2FA is mandatory in this app, so there is deliberately no "Disable 2FA".
* Admin tabs: Overview, Security events (filter by event/role/result/date/search), User security (unlock throttled sign-in, revoke sessions, require password reset, reset 2FA), Active sessions, Audit log. Admins can never see passwords, hashes, TOTP secrets, session keys or CSRF tokens. Deactivate / reset link / reset 2FA in `admin/faculty.php` now also require the recent verification.
* Sessions: random per-login key (only its sha256 is stored), revocation enforced on the next request (401 for API calls), 30 min idle + 8 h absolute lifetime, `Cache-Control: no-store` on authenticated pages.
* Tests: `php tests/security_test.php`, `php tests/admin_security_test.php` (need a seeded DB; they create/delete `tsf_*` / `tsa_*` users and clear `login_attempts`).


## Upgrading an existing installation (fixes Settings / Saved Items HTTP 500)
Settings and Saved Items read tables created by `migration_004_hardening_search.sql` (`bookmarks`, `notification_preferences`, `rate_limits`) and `migration_005_security_center.sql` (`user_sessions`, audit columns). If those files were never imported, those pages used to fail with *"Base table or view not found"* (HTTP 500).

* **Automatic:** `inc/schema.php` (`schema_ensure()`) checks once per login session and creates anything missing (idempotent: `CREATE TABLE IF NOT EXISTS`, columns/indexes only when absent, nothing dropped). It also removes duplicate legacy connection rows. It needs a database user with CREATE/ALTER; otherwise it writes `schema upgrade FAILED ...` to the PHP error log.
* **Manual:** import the two SQL files with phpMyAdmin or `mysql`.

## Connections
All connection rules live in `inc/social.php`: `conn_request`, `conn_respond` (accept/decline), `conn_end` (withdraw/remove), `conn_state`, `conn_row`. One row per unordered pair; every write holds a per-pair `GET_LOCK` so simultaneous A->B and B->A requests cannot create two rows. If B had already asked A, A's "Connect" simply accepts it. **Administrators are administrative-only: they are not listed, have no Connect button and cannot be connected with** (the server rejects it with a clear message).

## More tests
`php tests/connections_test.php`, `php tests/connections_race_test.php` (needs a multi-worker server: `PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:8088 -t .`), `php tests/saved_settings_test.php`, `php tests/route_sweep_test.php`. `CCIS_TEST_DB=<name>` selects the database used by the test helpers.
