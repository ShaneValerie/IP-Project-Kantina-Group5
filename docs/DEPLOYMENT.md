# Deploying Kantina to the school server (dcism.org)

Step-by-step guide to put Kantina live on the DCISM server, test it, and update it later.
Kantina is one app with one database, so you need **one subdomain and one database**.

Plan for about **30 minutes**. One person with a `ver.dcism.org` account does it (Shane offered his in #5). The others can follow along and test on their phones at the end.

> Replace these placeholders everywhere below:
> - `<id>` = the account's student ID, e.g. `24104801`
> - `kantina` = the subdomain name you use in step 1 (the examples use `kantina.dcism.org`)
> - `s<id>_kantina` = the database name the panel gives you in step 2

---

## What we know about the server

From the server checks in [#5](https://github.com/ShaneValerie/IP-Project-Kantina-Group5/issues/5) and [#23](https://github.com/ShaneValerie/IP-Project-Kantina-Group5/issues/23):

| | |
|---|---|
| Control panel | https://webadmin.dcism.org (log in with your `ver.dcism.org` account) |
| SSH / SFTP | `ssh -p22072 <id>@ver.dcism.org`, works off-campus too |
| Subdomains | 10 per account, `name.dcism.org`, names shared by everyone on dcism.org; HTTPS works, no placeholder index file |
| Web folders | one per subdomain in your home folder, e.g. `~/kantina.dcism.org/` |
| Databases | 10 per account, MySQL/MariaDB, host `localhost`, port 3306; **the database user has the same name as the database** |
| phpMyAdmin | linked from the panel |
| PHP | 8.4, with `pdo_mysql` and `curl`; also on the SSH command line |
| `.htaccess` rewriting | works |
| Outbound HTTPS | works (reached Brevo) |
| Cron | allowed |
| Time zone | the server clock is US Pacific; Kantina sets PHP to `Asia/Manila` and MySQL to `+08:00` itself, so nothing to convert |
| Upload | SSH and SFTP; Git works over SSH. No file manager in the panel |

---

## Overview

```
GitHub ──git clone──▶ ~/kantina-src/        (a copy of the repo on the server; config.local.php is made here)
                          │ cp
                          ▼
              ~/kantina.dcism.org/          (contents of kantina/)
                          │
                    s<id>_kantina           (MySQL)
```

---

## Step 1 — The subdomain

In https://webadmin.dcism.org, create one subdomain with PHP hosting, e.g. `kantina` → `https://kantina.dcism.org`.
(Already made `kantina`, `kantina-erp` and `kantina-crm` earlier? Keep `kantina`; the other two aren't needed any more and can be deleted.)

Open it in the browser with `https://`. Use that exact address (with `https://`) everywhere below.

## Step 2 — The database

1. In the panel, create one database, e.g. `kantina`. The panel adds a prefix, e.g. `s24104801_kantina`.
2. Set a password and save it somewhere private (not in the group chat).
3. Remember: **the database user = the database name** (`s<id>_kantina`).

## Step 3 — Log in with SSH and get the code

On your laptop (Windows: PowerShell or Git Bash; Mac: Terminal):
```bash
ssh -p22072 <id>@ver.dcism.org
```
Then, on the server:
```bash
php -v            # should print PHP 8.x
git clone https://github.com/ShaneValerie/IP-Project-Kantina-Group5.git ~/kantina-src
cd ~/kantina-src
ls ~              # you should see the subdomain folder, e.g. kantina.dcism.org
```

## Step 4 — Generate the config (on the server)

`tools/make-config.php` writes `kantina/config.local.php` with the database settings, the public address and a new random login secret.
Run it **on the server, inside `~/kantina-src`** (not in your laptop's XAMPP copy: that would point your local setup at the live server).

```bash
cd ~/kantina-src
php tools/make-config.php \
  --kantina-url=https://kantina.dcism.org \
  --db-host=localhost --db-name=s<id>_kantina \
  --db-user=s<id>_kantina --db-pass='DB_PASSWORD'
```
Add `--brevo-key=xkeysib-… --from-email=you@gmail.com` now if you already have Brevo (step 8), or add it later.
Add `--google-client-id=….apps.googleusercontent.com --google-domain=usc.edu.ph` to turn on Sign in with Google (step 8b). Leave out `--google-domain` to accept any Google account.

It should print `✓ wrote kantina/config.local.php`.

## Step 5 — Create the tables and demo data

```bash
cd ~/kantina-src
php database/install.php --host=localhost --db=s<id>_kantina --user=s<id>_kantina --password='DB_PASSWORD' --yes
```
It should end with a `✓ … statements imported` line. Keep the single quotes around a password with symbols in it.

**If it fails with "Access denied … to database"**, import with phpMyAdmin instead: open phpMyAdmin from the panel, log in as `s<id>_kantina`, select the database, **Import**, choose `database/kantina.sql` from your laptop's copy of the repo, **Go**. The file is about 670 KB (it includes five weeks of demo sales).

## Step 5b — Change the admin password (do not skip)

The install creates the demo accounts with the password `kantina123`, and that password is written in this repo, which anyone can read. On the live site, give **`admin`** its own password right away. The admin can change prices and stock and reply to customers.

```bash
cd ~/kantina-src
php tools/set-password.php admin
```
It asks for the new password **twice, without showing it** (8–72 characters; it refuses `kantina123`), and saves only a bcrypt hash. Share the password with the team **privately** (not in GitHub or the group chat).

- The demo **student** (`21-0942` …) and **store** (`stall-01` …) accounts can keep `kantina123` for the defense demo. To change one: `php tools/set-password.php stall-01`.
- Running `database/install.php` again resets every password to `kantina123`, so run this step again after a reinstall.
- **No `php` command on the server?** On your laptop, make the hash without typing the password into the command:
  ```bash
  php -r 'echo password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT), PHP_EOL;'
  ```
  Type the new password, press Enter, and copy the line that starts with `$2y$`. In phpMyAdmin → `users` table → **SQL**:
  ```sql
  UPDATE users SET password_hash = '<the $2y$… line>' WHERE account = 'admin';
  ```

## Step 6 — Copy the app into the web folder

The `/.` copies the folder's contents, including the hidden `.htaccess` files and `config.local.php`:
```bash
cp -a ~/kantina-src/kantina/. ~/kantina.dcism.org/
ls -la ~/kantina.dcism.org/       # should list .htaccess, config.local.php, admin/, api/, seller/, index.html …
```

## Step 7 — Check that it works

1. **Health check**: `https://kantina.dcism.org/api/health` shows `"ok": true` and `"db": true`.
2. **Secrets are hidden**: `https://kantina.dcism.org/config.local.php` and `https://kantina.dcism.org/admin/_init.php` must show **403 Forbidden**. If not, stop and check that `.htaccess` was copied.
   **HTTPS only**: `http://kantina.dcism.org/signin.html` must redirect (301) to `https://kantina.dcism.org/signin.html` (`curl -sI http://kantina.dcism.org/api/health` shows `301` and a `Location: https://…` line). The rule is in `kantina/.htaccess` and `kantina/api/.htaccess` (#136), so both hidden files must be copied.
3. **Admin pages**: `https://kantina.dcism.org/admin/`, sign in as `admin` with the password from **Step 5b** (`kantina123` must be refused). The dashboard shows revenue, low stock and tickets.
4. **Automated test, from the server**. It signs in to the admin pages, so give it the new admin password (typed hidden, not in the command):
   ```bash
   cd ~/kantina-src
   read -s -p "Admin password: " ADMIN_PASSWORD; echo; export ADMIN_PASSWORD
   php tests/smoke.php https://kantina.dcism.org
   ```
   Expect `140 passed`. If something fails, see [Troubleshooting](#troubleshooting).
5. **Reset the demo data** (the test leaves a few orders behind): re-run the install command from step 5, **then step 5b again** (the install puts `admin` back to `kantina123`).
6. **On a phone, on mobile data:** open `https://kantina.dcism.org`, sign in as `21-0942`, place an order. On a laptop, move it through the store console (`/seller/login.html`, `stall-01`). Scan the order's QR code with the phone to try scan to claim.

## Step 8 — Turn on real emails (Brevo)

Optional, but it shows a real third-party API working. Without it, emails are only logged.

1. Create a free account at https://www.brevo.com.
2. **Senders:** add and verify the email address the emails will come from.
3. **SMTP & API → API keys:** generate a key (starts with `xkeysib-`).
4. **Authorised IPs:** Brevo can block API calls from IP addresses it doesn't know. Either add the server's IP (on the server: `curl -s https://api.ipify.org`), or turn the restriction off for this key.
5. Put the key in the config on the server:
   ```bash
   cd ~/kantina-src
   nano kantina/config.local.php
   ```
   In the `'email'` block, set `'brevo_api_key' => 'xkeysib-…'` and `'from_email' => '<the verified sender>'`. Save, then copy it to the live folder:
   ```bash
   cp kantina/config.local.php ~/kantina.dcism.org/
   ```
6. Test: create a student with your real email (sign-in page → **Create account**), place an order, and check your inbox and the admin dashboard → **Recent emails** (status *sent*).

## Step 8b — Turn on Sign in with Google

Optional, the second third-party API. Without a Client ID, the Google button is hidden.

1. Follow [TESTING.md Part F2](TESTING.md#part-f2--sign-in-with-google) to create the OAuth Client ID, and add `https://kantina.dcism.org` under **Authorized JavaScript origins**.
2. If you passed `--google-client-id` in step 4, it's already on. Otherwise, in `kantina/config.local.php` on the server, set the `'google'` block:
   ```php
   'google' => ['client_id' => '….apps.googleusercontent.com', 'allowed_domain' => 'usc.edu.ph'],
   ```
   (`'allowed_domain' => ''` accepts any Google account), then copy it to the live folder like in step 8.
   Only school accounts? Also **publish** the app in Google Cloud (Audience → Publish app); in *Testing* only the listed test users can sign in.
3. Open the live sign-in page: **Continue with Google** appears under the form.

## Step 9 — Background job (optional)

Kantina works without it. With cron, unpaid GCash orders, uncollected orders and no-show tables are also cleaned up when nobody is using the app.

```bash
crontab -e
```
Add this line (with your home folder; `echo $HOME` shows it, e.g. `/data/users/s24104801`), then save:
```
* * * * * php /data/users/<id>/kantina.dcism.org/api/cron.php >/dev/null 2>&1
```
It runs every minute, so the server's own time zone doesn't matter.

## Step 10 — Share the links

Post the URL, the demo accounts and the date you deployed as a comment on [#23](https://github.com/ShaneValerie/IP-Project-Kantina-Group5/issues/23). They also go into the paper (#25). Don't post the database password or the `config.local.php` contents anywhere.

---

## Updating the live site later

After new pull requests are merged into `main`:
```bash
ssh -p22072 <id>@ver.dcism.org
cd ~/kantina-src
git pull
cp -a kantina/. ~/kantina.dcism.org/
```
`config.local.php` isn't in Git, so `git pull` never touches it and the copy keeps the live settings.

If the pull changed anything in `database/`, re-run the step 5 install command (this resets the data), then run the smoke test (step 7.4) and reset again.

**The day before the defense:** re-run the step 5 install command so the demo data is fresh (the sales history is generated relative to the import day), then do the demo once on the live site.

---

## No PHP on the SSH command line

If the server has no `php` command for you, do the PHP steps on your laptop and upload the result.

1. **Make a separate copy** of the repo on your laptop (not your XAMPP working copy):
   ```bash
   git clone https://github.com/ShaneValerie/IP-Project-Kantina-Group5.git kantina-deploy
   cd kantina-deploy
   ```
2. Run the **step 4** `make-config` command there (Windows: `C:\xampp\php\php.exe tools/make-config.php …`).
3. **Import the database** with phpMyAdmin (see step 5, "If it fails"), then **change the admin password** (step 5b, "No `php` command on the server?").
4. **Upload** the *contents* of `kantina-deploy/kantina/` into `kantina.dcism.org/`:
   - **FileZilla** (or WinSCP): host `sftp://ver.dcism.org`, port `22072`, your student ID and password. Turn on hidden files first (FileZilla: *Server → Force showing hidden files*) so `.htaccess` is uploaded.
   - **Or scp**, from inside `kantina-deploy`: `scp -P 22072 -r kantina/. <id>@ver.dcism.org:~/kantina.dcism.org/`
5. Do **step 7**, running the smoke test on your laptop (`php tests/smoke.php https://kantina.dcism.org`).
6. Skip the cron step.

---

## Troubleshooting

| Problem | Likely cause and fix |
|---|---|
| Health check: **500** or a blank page | A PHP error. Temporarily set `'debug' => true` in the live `config.local.php` to see the message; set it back to `false` afterwards |
| Health check: **404** | `.htaccess` wasn't copied, or the files are one folder too deep. `ls -la ~/kantina.dcism.org`: `api/` and `.htaccess` must be directly inside it |
| Every page **500** after copying | The server may not allow `Options` in `.htaccess`. Delete the `Options -Indexes` line in `kantina/.htaccess` and add an empty `index.html` to folders that shouldn't be listed |
| `"db": false` or "Access denied for user" | Wrong database name, user or password in `config.local.php`. Remember: user = database name |
| Admin sign-in page loops back to sign-in | Cookies blocked, or the browser is on `http://` while the site redirects to `https://` (or the other way round). Use the same address everywhere |
| Smoke test: `Cannot continue without sign-in` | The tables are empty. Re-run step 5 |
| Students get logged out or "invalid token" right after deploying | You regenerated the config, so the login secret changed. Signing in again fixes it |
| Emails stay *logged* | No Brevo key or sender in the live `config.local.php` (step 8), or the address ends in `@example.com` (demo accounts) |
| Emails *failed* | The error is shown on the admin dashboard (**Recent emails**): wrong key, sender not verified, or the server's IP isn't authorised in Brevo (step 8.4) |
| `config.local.php already exists` | You're running `make-config` a second time. Add `--force` (it creates a new login secret) |
