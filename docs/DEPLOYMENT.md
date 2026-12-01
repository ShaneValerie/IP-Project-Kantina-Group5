# Deploying Kantina to the school server (dcism.org)

Step-by-step guide to put Kantina, the ERP and the CRM live on the DCISM server, test them, and update them later.

Plan for about **1 hour**. One person with a `ver.dcism.org` account does it (Shane offered his in #5). The others can follow along and test on their phones at the end.

> Replace these placeholders everywhere below:
> - `<id>` = the account's student ID, e.g. `24104801`
> - `kantina-g5`, `kantina-g5-erp`, `kantina-g5-crm` = the subdomain names you pick in step 1
> - `s<id>_kantina` etc. = the database names the panel gives you in step 3

---

## What we know about the server

From the server check in [#5](https://github.com/ShaneValerie/IP-Project-Kantina-Group5/issues/5):

| | |
|---|---|
| Control panel | https://webadmin.dcism.org (log in with your `ver.dcism.org` account) |
| SSH / SFTP | `ssh -p22072 <id>@ver.dcism.org`, works off-campus too |
| Subdomains | 10 per account, `name.dcism.org`, names shared by everyone on dcism.org |
| Web folders | one per subdomain in your home folder, e.g. `~/kantina-g5.dcism.org/` |
| Databases | 10 per account, MySQL/MariaDB, host `localhost`, port 3306; **the database user has the same name as the database** |
| phpMyAdmin | linked from the panel |
| PHP | 8.4, with `pdo_mysql` and `curl` |
| `.htaccess` rewriting | works |
| Outbound HTTPS | works (reached Brevo) |
| Upload | SSH and SFTP; Git works over SSH. No file manager in the panel |

**Not checked yet**, so look out for these: whether the new subdomains have **HTTPS**, whether `php` works **on the SSH command line**, whether **cron** is allowed, and whether the panel puts a placeholder `index` file in new web folders. Each step below says what to do either way.

---

## Overview

```
GitHub ──git clone──▶ ~/kantina-src/   (a copy of the repo on the server; config.local.php files are made here)
                          │ cp
          ┌───────────────┼────────────────┐
          ▼               ▼                ▼
~/kantina-g5.dcism.org/  ~/kantina-g5-erp.dcism.org/  ~/kantina-g5-crm.dcism.org/
   (kantina/)               (erp/)                       (crm/)
          │               │                │
   s<id>_kantina     s<id>_kantina_erp   s<id>_kantina_crm   (MySQL)
```

---

## Step 1 — Pick three subdomain names

Subdomain names are shared across all of dcism.org, so `kantina` is probably taken. Pick three that go together, for example:

| App | Subdomain | URL |
|---|---|---|
| Kantina (student app, store console, API) | `kantina-g5` | `https://kantina-g5.dcism.org` |
| ERP | `kantina-g5-erp` | `https://kantina-g5-erp.dcism.org` |
| CRM | `kantina-g5-crm` | `https://kantina-g5-crm.dcism.org` |

Write the final three URLs down; you'll type them several times.

## Step 2 — Create the subdomains

1. Log in to https://webadmin.dcism.org.
2. Create the three subdomains, with PHP hosting.
3. Open each one in the browser. Try `https://` first.
   - **HTTPS works** (padlock, no warning): use `https://` URLs everywhere below.
   - **Certificate warning or no HTTPS:** use `http://` URLs everywhere instead. Whatever you choose, use the **same** form in every step: the three apps call each other with these exact URLs.

## Step 3 — Create the three databases

1. In the panel, create three databases, e.g. `kantina`, `kantina_erp`, `kantina_crm`. The panel will likely add a prefix, e.g. `s24104801_kantina`.
2. Set a password for each and save it somewhere private (not in the group chat).
3. Fill in this table for yourself. Remember: **user = database name**.

| App | Database name | Database user | Password |
|---|---|---|---|
| Kantina | `s<id>_kantina` | `s<id>_kantina` | … |
| ERP | `s<id>_kantina_erp` | `s<id>_kantina_erp` | … |
| CRM | `s<id>_kantina_crm` | `s<id>_kantina_crm` | … |

> Only allowed one database? Use one for all three apps: the ERP and CRM tables have their own prefixes (`erp_`, `crm_`). Add `--single-db=<name>` in steps 5 and 6. We lose the "three separate databases" talking point, so prefer three.

## Step 4 — Log in with SSH and get the code

On your laptop (Windows: PowerShell or Git Bash; Mac: Terminal):
```bash
ssh -p22072 <id>@ver.dcism.org
```
Then, on the server:
```bash
php -v            # should print PHP 8.x
git --version
git clone https://github.com/ShaneValerie/IP-Project-Kantina-Group5.git ~/kantina-src
cd ~/kantina-src
ls ~              # you should see the three subdomain folders, e.g. kantina-g5.dcism.org
```

If `php -v` says "command not found", try `ls /usr/bin/php*` and use the full name it shows (e.g. `/usr/bin/php8.4`) instead of `php` below. If there's no PHP at all, follow [No PHP on the SSH command line](#no-php-on-the-ssh-command-line) at the end.

## Step 5 — Generate the config files (on the server)

The three apps must share matching API keys and webhook secrets. `tools/make-config.php` creates all of them at once and writes a `config.local.php` into `kantina/`, `erp/` and `crm/`.

Run it **on the server, inside `~/kantina-src`**. Don't run it in your laptop's working copy: it would point your local XAMPP at the live server's settings.

```bash
cd ~/kantina-src
php tools/make-config.php \
  --kantina-url=https://kantina-g5.dcism.org \
  --erp-url=https://kantina-g5-erp.dcism.org \
  --crm-url=https://kantina-g5-crm.dcism.org \
  --db-host=localhost \
  --db-user=s<id>_kantina --db-pass='KANTINA_DB_PASSWORD' \
  --kantina-db=s<id>_kantina --erp-db=s<id>_kantina_erp --crm-db=s<id>_kantina_crm
```
Add `--brevo-key=xkeysib-… --from-email=you@gmail.com` now if you already have Brevo (step 9), or add it later.
Add `--google-client-id=….apps.googleusercontent.com --google-domain=usc.edu.ph` to turn on Sign in with Google (step 9b). Leave out `--google-domain` to accept any Google account. The script refuses a Client ID that doesn't end in exactly one `.apps.googleusercontent.com`.

It should print three `✓ wrote …/config.local.php` lines.

**Fix the ERP and CRM database users.** `make-config` writes the Kantina database user into all three files, but on DCISM each database has its own user. Edit the other two:
```bash
nano erp/config.local.php
```
Find the `'db'` block and change `'user'` and `'pass'` to the ERP database's user and password:
```php
  'db' =>
  array (
    'host' => 'localhost',
    'port' => 3306,
    'name' => 's<id>_kantina_erp',
    'user' => 's<id>_kantina_erp',      // ← was s<id>_kantina
    'pass' => 'ERP_DB_PASSWORD',        // ← the ERP database's password
  ),
```
Save with Ctrl+O, Enter, then exit with Ctrl+X. Do the same in `crm/config.local.php` with the CRM database's user and password.

Don't change the keys or secrets: they must match across the three files.

## Step 6 — Create the tables and demo data

Run the installer once per app, each with its own database user:
```bash
cd ~/kantina-src
php database/install.php --host=localhost --only=kantina --kantina-db=s<id>_kantina --user=s<id>_kantina --password='KANTINA_DB_PASSWORD' --yes
php database/install.php --host=localhost --only=erp --erp-db=s<id>_kantina_erp --user=s<id>_kantina_erp --password='ERP_DB_PASSWORD' --yes
php database/install.php --host=localhost --only=crm --crm-db=s<id>_kantina_crm --user=s<id>_kantina_crm --password='CRM_DB_PASSWORD' --yes
```
Each should end with a `✓ … statements imported` line. Keep the single quotes around passwords with symbols in them.

**If it fails with "Access denied … to database"**, import with phpMyAdmin instead: open phpMyAdmin from the panel, log in as that database's user, select the database, **Import**, choose `database/kantina.sql` (or `kantina_erp.sql`, `kantina_crm.sql`) from your laptop's copy of the repo, **Go**. `kantina_erp.sql` is about 650 KB.

## Step 7 — Copy each app into its web folder

```bash
cd ~
ls -la kantina-g5.dcism.org/      # anything already in there?
```
If the panel put a placeholder file there (e.g. `index.php` or `index.html` saying "it works"), delete it: it would hide our pages. If the web folder has a `public_html` (or similar) folder inside, copy into that instead.

Then copy (the `/.` copies the folder's contents, including the hidden `.htaccess` files and `config.local.php`):
```bash
cp -a ~/kantina-src/kantina/. ~/kantina-g5.dcism.org/
cp -a ~/kantina-src/erp/.     ~/kantina-g5-erp.dcism.org/
cp -a ~/kantina-src/crm/.     ~/kantina-g5-crm.dcism.org/
ls -la ~/kantina-g5.dcism.org/    # should list .htaccess, config.local.php, api/, seller/, index.html …
```

## Step 8 — Check that it works

1. **Health checks** in the browser. Each should show `"ok": true` and `"db": true`:
   - `https://kantina-g5.dcism.org/api/health`
   - `https://kantina-g5-erp.dcism.org/api/v1/health`
   - `https://kantina-g5-crm.dcism.org/api/v1/health`
2. **Secrets are hidden:** `https://kantina-g5.dcism.org/config.local.php` must show **403 Forbidden**. If it doesn't, stop and check that `.htaccess` was copied.
3. **Integrations page:** `https://kantina-g5.dcism.org/admin/integrations.html`, sign in as `stall-01` / `kantina123`. ERP and CRM must both be **online**.
4. **Automated test, from the server** (it reads the keys from `~/kantina-src`):
   ```bash
   cd ~/kantina-src
   php tests/smoke.php https://kantina-g5.dcism.org https://kantina-g5-erp.dcism.org https://kantina-g5-crm.dcism.org
   ```
   Expect `119 passed`. If something fails, see [Troubleshooting](#troubleshooting).
5. **Reset the demo data** (the test leaves a few orders behind): re-run the three install commands from step 6.
6. **On a phone, on mobile data:** open `https://kantina-g5.dcism.org`, sign in as `21-0942`, place an order. On a laptop, move it through the store console (`/seller/login.html`, `stall-01`). Then go through the demo in the cheat sheet once.

## Step 9 — Turn on real emails (Brevo)

Optional, but it shows a real third-party API working. Without it, emails are only logged.

1. Create a free account at https://www.brevo.com.
2. **Senders:** add and verify the email address the emails will come from (Brevo sends you a confirmation email).
3. **SMTP & API → API keys:** generate a key (starts with `xkeysib-`).
4. **Authorised IPs:** Brevo can block API calls from IP addresses it doesn't know. Either add the server's IP, or turn the restriction off for this key. To find the server's outgoing IP, on the server run `curl -s https://api.ipify.org`. If you skip this and Brevo blocks the server, the Integrations page shows the email as *failed* with an "unrecognised IP address" message.
5. Put the key in the config on the server:
   ```bash
   cd ~/kantina-src
   nano kantina/config.local.php
   ```
   In the `'email'` block, set `'brevo_api_key' => 'xkeysib-…'` and `'from_email' => '<the verified sender>'`. Save, then copy it to the live folder:
   ```bash
   cp kantina/config.local.php ~/kantina-g5.dcism.org/
   ```
6. Test: create a student with your real email (on the sign-in page click **Create account**, or from the server):
   ```bash
   curl -s -X POST https://kantina-g5.dcism.org/api/auth/register -H "Content-Type: application/json" \
     -d '{"student_id":"24123456","name":"Your Name","email":"you@gmail.com","password":"atleast8chars"}'
   ```
   Sign in with that student ID, place an order, and check your inbox and the Integrations page → Emails (status *sent*).

## Step 9b — Turn on Sign in with Google

Optional, the second third-party API. Without a Client ID, the Google button is hidden.

1. Follow [TESTING.md Part F2](TESTING.md#part-f2--sign-in-with-google) to create the OAuth Client ID, and add the live address `https://kantina-g5.dcism.org` under **Authorized JavaScript origins**.
2. If you passed `--google-client-id` in Step 5, it's already on. Otherwise, in `kantina/config.local.php` on the server, set the `'google'` block:
   ```php
   'google' => ['client_id' => '….apps.googleusercontent.com', 'allowed_domain' => 'usc.edu.ph'],
   ```
   (`'allowed_domain' => ''` accepts any Google account), then copy it to the live folder like in Step 9.
   Only school accounts? Also **publish** the app in Google Cloud (Audience → Publish app); in *Testing* only the listed test users can sign in.
3. Open the live sign-in page: **Continue with Google** appears under the form.

## Step 10 — Background job (optional)

Kantina works without it: failed ERP/CRM messages are retried whenever staff use the console. With cron, retries also happen on time when nobody is using it.

```bash
crontab -l        # "not allowed" = skip this step
crontab -e
```
Add this line (with your home folder; `echo $HOME` shows it), then save:
```
* * * * * php /home/<you>/kantina-g5.dcism.org/api/cron.php >/dev/null 2>&1
```

## Step 11 — Share the links

Post the three URLs, the demo accounts and the date you deployed as a comment on [#23](https://github.com/ShaneValerie/IP-Project-Kantina-Group5/issues/23). They also go into the paper (#25). Don't post the database passwords or the `config.local.php` contents anywhere.

---

## Updating the live site later

After new pull requests are merged into `main`:
```bash
ssh -p22072 <id>@ver.dcism.org
cd ~/kantina-src
git pull
cp -a kantina/. ~/kantina-g5.dcism.org/
cp -a erp/.     ~/kantina-g5-erp.dcism.org/
cp -a crm/.     ~/kantina-g5-crm.dcism.org/
```
`config.local.php` isn't in Git, so `git pull` never touches it and the copy keeps the live settings.

If the pull changed anything in `database/`, re-run the step 6 install commands (this resets the data), then run the smoke test (step 8.4) and reset again.

**The day before the defense:** re-run the step 6 install commands so the demo data is fresh (the ERP's sales history is generated relative to the import day), then do the demo once on the live site.

---

## No PHP on the SSH command line

If the server has no `php` command for you, do the PHP steps on your laptop and upload the result.

1. **Make a separate copy** of the repo on your laptop (not your XAMPP working copy):
   ```bash
   git clone https://github.com/ShaneValerie/IP-Project-Kantina-Group5.git kantina-deploy
   cd kantina-deploy
   ```
2. Run the **step 5** `make-config` command there (Windows: `C:\xampp\php\php.exe tools/make-config.php …`), and fix the ERP and CRM database users the same way.
3. **Import the databases** with phpMyAdmin (see step 6, "If it fails").
4. **Upload** each app folder's *contents* into its web folder:
   - **FileZilla** (or WinSCP): host `sftp://ver.dcism.org`, port `22072`, your student ID and password. Turn on hidden files first (FileZilla: *Server → Force showing hidden files*) so `.htaccess` is uploaded. Upload the contents of `kantina-deploy/kantina/` into `kantina-g5.dcism.org/`, and the same for `erp/` and `crm/`.
   - **Or scp**, from inside `kantina-deploy`:
     ```bash
     scp -P 22072 -r kantina/. <id>@ver.dcism.org:~/kantina-g5.dcism.org/
     scp -P 22072 -r erp/.     <id>@ver.dcism.org:~/kantina-g5-erp.dcism.org/
     scp -P 22072 -r crm/.     <id>@ver.dcism.org:~/kantina-g5-crm.dcism.org/
     ```
5. Do **step 8**, running the smoke test on your laptop from inside `kantina-deploy` (it needs that copy's keys).
6. Skip the cron step.

---

## Troubleshooting

| Problem | Likely cause and fix |
|---|---|
| Health check: **500** or a blank page | A PHP error. Temporarily set `'debug' => true` in that app's live `config.local.php` to see the message; set it back to `false` afterwards |
| Health check: **404** | `.htaccess` wasn't copied, or the files are one folder too deep. `ls -la` the web folder: `api/` and `.htaccess` must be directly inside it |
| `"db": false` or "Access denied for user" | Wrong database user or password in that app's `config.local.php`. Remember: user = database name (step 5) |
| A placeholder page shows instead of Kantina | Delete the panel's placeholder `index` file (step 7) |
| Integrations page: ERP or CRM **offline** | The URLs in `config.local.php` don't match the real addresses, or `http` vs `https` differs. Open the health URL from the error yourself |
| Orders work, but price/stock changes from the ERP don't reach Kantina; smoke test "webhook" checks fail with 401 | The secrets don't match. Re-run step 5 with `--force`, redo the user fixes, and re-copy **all three** apps (step 7) |
| Smoke test: `Cannot continue without sign-in` | The Kantina tables are empty. Re-run step 6 |
| Students get logged out or "invalid token" right after deploying | You regenerated the config, so the login secret changed. Signing in again fixes it |
| Emails stay *logged* | No Brevo key or sender in the live `kantina/config.local.php` (step 9), or the address ends in `@example.com` (demo accounts) |
| Emails *failed* | The error is shown on the Integrations page: wrong key, sender not verified, or the server's IP isn't authorised in Brevo (step 9.4) |
| `config.local.php already exists` | You're running `make-config` a second time. Add `--force` (it creates new secrets, so re-copy all three apps) |

## Only one subdomain?

Put the three folders side by side in it and use folder URLs:
```bash
php tools/make-config.php --kantina-url=https://kantina-g5.dcism.org/kantina \
  --erp-url=https://kantina-g5.dcism.org/erp --crm-url=https://kantina-g5.dcism.org/crm …
cp -a ~/kantina-src/kantina ~/kantina-g5.dcism.org/
cp -a ~/kantina-src/erp     ~/kantina-g5.dcism.org/
cp -a ~/kantina-src/crm     ~/kantina-g5.dcism.org/
```
Then the health checks are `…/kantina/api/health`, `…/erp/api/v1/health` and `…/crm/api/v1/health`.
