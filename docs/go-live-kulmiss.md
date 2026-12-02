# Go live on iibsom.kulmiss.com (+ demo site)

Two sites from the same code, each with **its own folder, database and `.env`**:

| | Main site | Demo site |
|---|---|---|
| Address | https://iibsom.kulmiss.com | https://demo-iibsom.kulmiss.com |
| Folder (home, not public_html) | `~/iibsom` | `~/iibsom-demo` |
| Database | `user_iibsom` | `user_iibsomdemo` |
| Zip | `iibsom-release-….zip` | `iibsom-demo-release-….zip` (has the demo photos) |
| `APP_ENV` | `production` | `staging` (demo data refuses to run in production) |
| Ads | real only (starts empty) | 500 demo ads, every seller shows your number (DEMO_PHONE) |
| Google | can index it | blocked (robots.txt: `Disallow: /`) |

Rehearsed on 2 Dec 2026 exactly like below (shared mode, `database` cache/queue, cron): register → email link → sign in → post with photo → cron makes the photo → admin 2FA → approve → live. Demo site: 500 live ads, all with photos, filters work.

## 0. Before you start (10 min)
- cPanel → **MultiPHP Manager**: both sub-domains on **PHP 8.3**. **Select PHP Version → Extensions**: `pdo_mysql, mbstring, openssl, curl, fileinfo, intl, zip, bcmath` and `gd` (turn on `imagick` too if listed).
- cPanel → **Terminal** (or SSH). You need it once for each site (step 5). No Terminal? Ask the host to turn on SSH.
- Make the two zips on your PC (Git Bash in Laragon): `bash tools/make-release` and `bash tools/make-release --demo`.
  Or ask Claude to make them and send them to you.

## 1. Sub-domains
cPanel → **Domains** → **Create a new domain**:
- `iibsom.kulmiss.com` → Document root: `iibsom/public` (untick "Share document root").
- `demo-iibsom.kulmiss.com` → Document root: `iibsom-demo/public`.

cPanel → **SSL/TLS Status** → **Run AutoSSL** (both get https in a few minutes).

## 2. Databases
cPanel → **MySQL Databases**: make `user_iibsom` and `user_iibsomdemo`, one user each with a strong password, **ALL PRIVILEGES** on its own database.

## 3. Upload
File Manager → home folder → make `iibsom` and `iibsom-demo` → upload each zip into its folder → **Extract**.

## 4. Email (for sign-up and password-reset emails)
cPanel → **Email Accounts** → create `no-reply@kulmiss.com` with a strong password.
Then **Connect Devices** for that account shows the SMTP settings (usually `mail.kulmiss.com`, port **465**, SSL).
Only the main site sends real email. The demo site writes emails to its log.

## 5. `.env` for each site
File Manager → in each folder copy `.env.example` to `.env` and edit it. Passwords go **only** here (never in chat, never in git).

**Main site** `~/iibsom/.env`:
```dotenv
APP_NAME=iibsom
APP_ENV=production
APP_DEBUG=false
APP_URL=https://iibsom.kulmiss.com
HOSTING_MODE=shared

DB_HOST=localhost
DB_DATABASE=user_iibsom
DB_USERNAME=user_iibsom
DB_PASSWORD=...

CACHE_STORE=database
SESSION_DRIVER=database
QUEUE_CONNECTION=database
PHOTOS_DISK=public

MAIL_MAILER=smtp
MAIL_HOST=mail.kulmiss.com
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=no-reply@kulmiss.com
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=no-reply@kulmiss.com
MAIL_FROM_NAME=iibsom

# Google sign-in (optional, docs/google-signin-setup.md). Redirect URL in Google:
# https://iibsom.kulmiss.com/auth/google/callback
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
```

**Demo site** `~/iibsom-demo/.env`: the same, but change these:
```dotenv
APP_ENV=staging
APP_URL=https://demo-iibsom.kulmiss.com
DB_DATABASE=user_iibsomdemo
DB_USERNAME=user_iibsomdemo
DB_PASSWORD=...
SESSION_SECURE_COOKIE=true
MAIL_MAILER=log
DEMO_PHONE=+251…   # your number, with country code
```
On the demo site, **never** add Facebook or Telegram keys: auto-post would share the demo ads.

## 6. First run (cPanel → Terminal)
Main site:
```bash
cd ~/iibsom
php artisan key:generate --force
php artisan migrate --seed --force
php artisan storage:link
php artisan optimize
php artisan iibsom:staff you@kulmiss.com --name="Your name"   # asks you to type a password (12+ letters and numbers)
php artisan iibsom:health
```
Demo site:
```bash
cd ~/iibsom-demo
php artisan key:generate --force
php artisan migrate --seed --force
php artisan storage:link
php artisan iib:demo-reset --force     # about 2 minutes; prints the demo staff logins
php artisan optimize
```

## 7. Cron jobs (required, both sites)
cPanel → **Cron Jobs** → **Once Per Minute** (`* * * * *`):
```
cd ~/iibsom && php artisan schedule:run >> /dev/null 2>&1
cd ~/iibsom-demo && php artisan schedule:run >> /dev/null 2>&1
```
Without the cron job, photos stay "Uploading…" and emails are never sent.

## 8. Check (15 min)
1. https://iibsom.kulmiss.com opens, padlock shown, no ads yet.
2. `/admin` → sign in → scan the 2FA code with your phone. **System health** = all green (Imagick warning is OK).
3. Register with a real email → the confirm email arrives (check spam) → post a test ad with a photo → it shows "waiting" → approve it in admin → it shows on the home page → delete it.
4. https://iibsom.kulmiss.com/login/test → must say **404**.
5. Demo site: 500 ads; open one → "Show number" → your number; `/robots.txt` says `Disallow: /`.
6. Chrome F12 → Network → first line → `content-encoding: gzip`. If missing, ask the host for **mod_deflate**.

## Updating later
1. New zips (step 0).
2. Upload and extract over each folder (`.env` and `storage/` are not in the zip, so they stay).
3. Terminal: `php artisan migrate --force && php artisan optimize` in each folder.
4. Demo site only, to start fresh: `php artisan iib:demo-reset --force`.

**Backup first** (main site): cPanel → **Backup** → download the `user_iibsom` database, or in Terminal:
`mysqldump -u user_iibsom -p user_iibsom | gzip > ~/backup-$(date +%F).sql.gz` (it asks for the database password)

**Rollback:** extract the previous zip again, then `php artisan optimize`. If a migration ran, restore the backup.

## Problems
| You see | Fix |
|---|---|
| 500 error | `storage/logs/laravel.log`: usually the DB password or a missing `APP_KEY` |
| Page without styles | Document root is not `…/public` (step 1) |
| Photos stay "Uploading…" | Cron job missing (step 7) |
| No emails | Step 4 settings; try `MAIL_PORT=587` with `MAIL_SCHEME=smtp` |
| "Refused: this is production" on the demo site | Demo `.env` needs `APP_ENV=staging` |
