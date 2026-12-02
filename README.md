# Kantina

**Campus canteen pre-ordering and table reservation system** for the Lawrence Bunzel Canteen, University of San Carlos.
IT 3206N Integrative Programming — final project, Group 5.

Students order ahead from several stalls in one cart, choose a pickup time, pay (demo GCash or at the counter), track their order live and reserve tables. Stall staff run their orders, menu, tables and sales from the store console. The canteen admin manages stock, sales and customer feedback on the admin pages.

Kantina is **one PHP app with one MySQL database**, made of:

| Part | Where | What it does |
|---|---|---|
| **Student app** | `kantina/*.html` | browse stalls, order, pay, track, reserve tables, feedback |
| **Store console** | `kantina/seller/` | orders board, menu, tables, refunds, analytics, stall settings, scan to claim |
| **REST API** | `kantina/api/` | everything the pages above use (JSON + JWT) |
| **ERP module** (internal) | `kantina/api/src/Erp.php` | item master (price, stock), stock movements, sales ledger, sales reports |
| **CRM module** (internal) | `kantina/api/src/Crm.php` | customers and their order history, feedback tickets and replies |
| **Admin pages** | `kantina/admin/` | the canteen admin's screens for the ERP and CRM modules |

It uses three **external APIs**: **Brevo** (transactional email), **Google Identity Services** (Sign in with Google) and **goQR.me** (QR codes).

---

## Repository layout

```
kantina/          student pages, seller/ (store console), admin/ (admin pages), js/, api/ (REST API)
database/         kantina.sql (schema + demo data), install.php, tools/build_history.php
docs/             API reference, architecture, testing and deployment guides, diagram
tests/            smoke.php (end-to-end test)
tools/            make-config.php, dev-router.php
dev.sh            run Kantina without Apache (Mac/Linux)
```

---

## Local setup (XAMPP)

You need **XAMPP** (PHP 8.1+ and MySQL/MariaDB) and Git.

1. **Put the project inside `htdocs`**
   - Windows: `C:\xampp\htdocs\`
   - Mac: `/Applications/XAMPP/xamppfiles/htdocs/`
   ```bash
   cd C:\xampp\htdocs          # or the Mac path above
   git clone https://github.com/ShaneValerie/IP-Project-Kantina-Group5.git
   ```
   Already have the project somewhere else (e.g. in OneDrive)? Link it into `htdocs` instead of copying it (Windows PowerShell):
   `New-Item -ItemType Junction -Path "C:\xampp\htdocs\IP-Project-Kantina-Group5" -Target "<your project folder>"`
2. **Start Apache and MySQL** in the XAMPP control panel.
3. **Create the database** (from inside the project folder):
   ```bash
   cd IP-Project-Kantina-Group5
   php database/install.php
   ```
   Windows: if `php` is not recognised, use `C:\xampp\php\php.exe database/install.php`.
   Different MySQL port or password? Add `--port=3307 --password=yourpass` and see *Custom settings* below.
4. **Open the app**

   | | URL |
   |---|---|
   | Student app | http://localhost/IP-Project-Kantina-Group5/kantina/ |
   | Store console | http://localhost/IP-Project-Kantina-Group5/kantina/seller/login.html |
   | Admin pages (ERP + CRM) | http://localhost/IP-Project-Kantina-Group5/kantina/admin/ |
   | API health check | http://localhost/IP-Project-Kantina-Group5/kantina/api/health |

   (If you cloned into a different folder name, replace `IP-Project-Kantina-Group5` in the URLs.)

### Demo accounts (password for all: `kantina123`)

On the **live site** the `admin` password is changed after installing (`php tools/set-password.php admin`, see docs/DEPLOYMENT.md Step 5b), so `kantina123` only works there for the demo student and store accounts.

| Where | Login |
|---|---|
| Student app | `21-0942` (Ana Reyes) — also `22-1188`, `23-0571` |
| Store console | `stall-01` Lola's Silog · `stall-02` Kape Kanto · `stall-03` Noodle Bar · `stall-04` Grill Station |
| Admin pages | `admin` |

Reset everything back to the demo data any time with `php database/install.php` again.

### Custom settings

The defaults assume MySQL on `127.0.0.1:3306`, user `root`, no password, database `kantina`.
If yours differ, copy `kantina/config.sample.php` to `kantina/config.local.php` and edit it. `config.local.php` is ignored by Git, so your passwords never get committed.

### Mac/Linux alternative without Apache

```bash
DB_PORT=3306 ./dev.sh
```
Starts Kantina on http://localhost:8000 with PHP's built-in server (admin pages at `/admin/`).

---

## Documentation

| | |
|---|---|
| **API reference** (every endpoint with example responses) | [`docs/API.md`](docs/API.md) |
| **Interactive API docs** (Swagger UI, try requests) | `kantina/api/docs/` on any running server |
| **Architecture**: system map, modules, flows, tech stack | [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) · diagram [`docs/architecture.png`](docs/architecture.png) |
| **Testing guide**: run it, automated test, page-by-page walkthroughs | [`docs/TESTING.md`](docs/TESTING.md) |
| **Deployment guide**: step by step on the school server (dcism.org) | [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) |

---

## Testing

**Automated end-to-end test** (the app must be running):
```bash
php tests/smoke.php http://localhost/IP-Project-Kantina-Group5/kantina   # XAMPP
php tests/smoke.php                                                    # dev.sh (port 8000)
```
It checks sign-in and roles (students, staff, admin), ordering with stock and the sales ledger, payment (including after a partial cancellation), refunds, the store console workflow, cancelling (stock comes back), stock counts and sold-out items, store console menu editing, the admin pages (restock, availability, stock history, reports, walk-in sales), reservations (party size, daily limit, food for a table), pay-at-pickup counter orders, stalls cancelling while preparing (with the email), "not picked up" timing, kitchen capacity per slot, analytics, customer history, feedback tickets with admin replies, QR codes, and that config and helper files are not served (140 checks).

**Admin dashboard**: `kantina/admin/` (sign in as `admin`). It shows revenue, low stock, latest sales and tickets, top customers, and the **Recent emails** list (sent, logged or failed, with Brevo's error).

Full manual test plan (every page, the admin pages, failure cases): [`docs/TESTING.md`](docs/TESTING.md).

---

## Deployment (school server)

**Full step-by-step guide for the school server (dcism.org), including updates and troubleshooting: [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md).** The summary below is for any PHP host.

1. **Create one subdomain** (e.g. `kantina.<domain>`) and **one database** in the hosting panel.
2. **Import** `database/kantina.sql` (phpMyAdmin → *Import*, or `php database/install.php --db=… --user=… --password=…` on the server). The file is about 670 KB because of the demo sales history.
3. **Generate the config** on the server, or in a *separate* clone on your laptop (not your XAMPP working copy):
   ```bash
   php tools/make-config.php --kantina-url=https://kantina.<domain> \
     --db-host=localhost --db-name=<db name> --db-user=<db user> --db-pass=<db password>
   ```
   This writes `kantina/config.local.php` with a new random login secret. Add `--brevo-key=… --from-email=…` to send real emails, and `--google-client-id=… --google-domain=usc.edu.ph` for Sign in with Google.
4. **Upload** the contents of `kantina/` to the subdomain's web folder, including the hidden `.htaccess` files and `config.local.php`.
5. **Check** `…/api/health` says `"ok": true`, then run `php tests/smoke.php https://kantina.<domain>` and re-import the database to reset the demo data.

---

## Team workflow

Tasks are tracked as **GitHub Issues** with a milestone per day (Day 1 – Nov 27 … Day 4 – Nov 30).

1. `git checkout main && git pull`
2. `git checkout -b <issue-number>-<short-name>` (e.g. `13-catalog-pages`)
3. Commit in our style: `ADD: …`, `UPDATE: …`, `DELETE: …`
4. Push and open a pull request with **`Closes #<issue-number>`** in the description
5. Another member reviews and merges it

| Member | GitHub | Focus |
|---|---|---|
| Razel | `rizzerk` | Project lead, backend API, ERP integration |
| Dinnesh | `sodiumbicarbonate-29` | Student app pages ↔ API |
| Althea | `cincoalthea` | Store console pages ↔ API, QA |
| Shane | `ShaneValerie` | School server deployment, architecture diagram, paper |
