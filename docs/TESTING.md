# Testing Kantina

How to run Kantina, the ERP and the CRM on your laptop and test everything: the automated test, a click-through of every page, and the integration and failure cases.

A full run takes about an hour. If you only have 10 minutes, do **Part A**, then **Part B**.

| Part | What | Time |
|---|---|---|
| [A](#part-a--run-it-on-your-laptop) | Run it on your laptop | 15 min the first time |
| [B](#part-b--automated-end-to-end-test) | Automated end-to-end test | 2 min |
| [C](#part-c--manual-walkthroughs) | Click through every page | 30 min |
| [D](#part-d--integration-and-failure-tests) | Integration and failure tests | 15 min |
| [E](#part-e--test-the-api-directly) | Test the API directly (Swagger, curl) | optional |
| [F](#part-f--real-emails-brevo) | Real emails (Brevo) | optional |
| [G](#part-g--reset-the-demo-data) | Reset the demo data | 1 min |

For the live school server, see [DEPLOYMENT.md](DEPLOYMENT.md).

---

## Part A — Run it on your laptop

### A1. Install once

- **XAMPP** with PHP 8.1 or newer (it includes Apache, MySQL/MariaDB and PHP): https://www.apachefriends.org
- **Git**: https://git-scm.com (on Windows this also gives you **Git Bash**, which you need for the `curl` examples in Parts D and E)

### A2. Get the code

The project has to be inside XAMPP's `htdocs` folder.

**First time:**
```bash
# Windows: C:\xampp\htdocs     Mac: /Applications/XAMPP/xamppfiles/htdocs
cd C:\xampp\htdocs
git clone https://github.com/ShaneValerie/IP-Project-Kantina-Group5.git
cd IP-Project-Kantina-Group5
```

**Already cloned:** get the latest version.
```bash
cd C:\xampp\htdocs\IP-Project-Kantina-Group5
git checkout main
git pull
```

### A3. Start Apache and MySQL

Open the XAMPP Control Panel (Mac: `manager-osx`) and press **Start** for **Apache** and **MySQL**. Both should turn green.

### A4. Create the databases

From inside the project folder:
```bash
php database/install.php
```
On Windows, if `php` is "not recognized", use the full path:
```bash
C:\xampp\php\php.exe database/install.php
```
Type `y` when it asks. You should see three ✓ lines (kantina, erp, crm).

> **Run this again after every `git pull` that changes files in `database/`.** If you see an error like `Table 'kantina.feedback' doesn't exist`, your database is older than the code. Re-running the installer fixes it, but it **resets all data** back to the demo data.

### A5. Open the apps

| App | XAMPP (Apache) URL | Mac `./dev.sh` URL |
|---|---|---|
| Student app | http://localhost/IP-Project-Kantina-Group5/kantina/ | http://localhost:8000/ |
| Store console | http://localhost/IP-Project-Kantina-Group5/kantina/seller/login.html | http://localhost:8000/seller/login.html |
| Integrations status | http://localhost/IP-Project-Kantina-Group5/kantina/admin/integrations.html | http://localhost:8000/admin/integrations.html |
| API docs (Swagger) | http://localhost/IP-Project-Kantina-Group5/kantina/api/docs/ | http://localhost:8000/api/docs/ |
| ERP admin | http://localhost/IP-Project-Kantina-Group5/erp/admin/ | http://localhost:8001/admin/ |
| CRM admin | http://localhost/IP-Project-Kantina-Group5/crm/admin/ | http://localhost:8002/admin/ |
| Health checks | `…/kantina/api/health` · `…/erp/api/v1/health` · `…/crm/api/v1/health` | `:8000/api/health` · `:8001/api/v1/health` · `:8002/api/v1/health` |

Each health check should show `"ok": true` and `"db": true`.

If you cloned into a different folder name, replace `IP-Project-Kantina-Group5` in the URLs.

### A6. Demo accounts

Password for all: **`kantina123`**

| Where | Login |
|---|---|
| Student app | `21-0942` (Ana Reyes), `22-1188` (Leo Martinez), `23-0571` (Mia Santos) |
| Store console | `stall-01` Lola's Silog · `stall-02` Kape Kanto · `stall-03` Noodle Bar · `stall-04` Grill Station |
| ERP admin, CRM admin | `admin` |

> **One browser = one Kantina login.** The student app and the store console keep their login in the same place, so signing in as `stall-01` signs the student out in that browser. Test the student side in one browser (e.g. Chrome) and the store console in another (e.g. Edge, or a private window). The ERP and CRM admin pages have their own logins and work in either.

### A7. MySQL on a different port or with a password

The defaults are MySQL on `127.0.0.1:3306`, user `root`, no password.

If yours differ:

1. Run the installer with your settings: `php database/install.php --port=3307 --password=yourpass`
2. In **each** of `kantina/`, `erp/` and `crm/`, create a file named `config.local.php` with only what differs:
   ```php
   <?php
   return [
       'db' => ['port' => 3307, 'pass' => 'yourpass'],
   ];
   ```
`config.local.php` is ignored by Git, so your password is never committed.

### A8. Mac/Linux alternative without Apache

```bash
DB_PORT=3306 ./dev.sh
```
This starts Kantina on :8000, the ERP on :8001 and the CRM on :8002 with PHP's built-in server. Use your MySQL port (XAMPP on Mac is sometimes 3310). Press Ctrl+C to stop all three.

---

## Part B — Automated end-to-end test

`tests/smoke.php` places real orders through all three systems and checks 122 things, including the failure cases. All three apps must be running.

**XAMPP (Windows or Mac):**
```bash
php tests/smoke.php http://localhost/IP-Project-Kantina-Group5/kantina http://localhost/IP-Project-Kantina-Group5/erp http://localhost/IP-Project-Kantina-Group5/crm
```
(Windows: `C:\xampp\php\php.exe tests/smoke.php …`)

**Mac `./dev.sh`** (in a second terminal):
```bash
php tests/smoke.php
```

**A pass ends with:** `122 passed` (no red line before it).

What it checks, section by section:

| Section | What it proves |
|---|---|
| Health | All three apps and the API docs page respond |
| Authentication & access control | Logins work; wrong password → 401; no token → 401; a student on the store console API → 403 |
| Catalog | Stalls and menus load; the ERP only answers with the right API key |
| Ordering → ERP sales orders | An order creates an ERP sales order, stock goes down by 1, paying marks it paid, another student can't see it |
| Store console workflow | Another stall can't touch the order; skipping a step → 409; preparing → ready → completed |
| CRM: history | The CRM recorded the completed order |
| Cancelling | Cancelling puts the stock back in the ERP |
| Stock checks | An ERP stock change reaches Kantina by webhook; ordering more than the stock → 409 sold out |
| Payments after cancellations | Paying after a partial cancel charges only what's left; cancelling a paid order flags a refund, with the ₱5 fee when it was the last order of the checkout |
| Pay at pickup, not picked up, stall cancels | Counter orders have no service fee, can be started before paying (the ERP sale stays open), and are paid (also in the ERP) when picked up; a two-stall counter checkout is paid only once nothing is owed; tracking shows payment last; "Not picked up" too early → 409; an unpaid GCash order can't be started; the stall can cancel while preparing and the student is emailed |
| Pickup slots count food items | An empty slot takes 25 drinks (more than the 20-item limit); after that, even 1 more item is refused (409 slot_full); cancelling frees the slot. It picks an empty slot tomorrow itself and puts back any stock it adds |
| Refunds | Cancelling one of two paid orders refunds only that order; the stall sees it under refunds due, marks it refunded with a note, and the student sees "Refunded"; another stall can't mark it (404), a student can't see the list (403), marking twice → 409; a paid counter order cancelled by the stall refunds the food price only |
| Store console menu editing | Description saved in Kantina, price saved in the ERP; another stall can't edit it |
| ERP webhooks | A signed webhook is accepted, the same one again is ignored, a forged one → 401 |
| Reservations | Booking works; 1 person on a 6-seat table → 409; the same table and time for someone else → 409; it shows on the store console map; food for the table with a pickup far from the table time → 409, close to it → accepted; a third table on the same day → 409; cancelling the table turns its food order into takeout |
| CRM: feedback | Feedback becomes a CRM ticket; the CRM's reply and point changes come back by webhook |
| Analytics & integration status | Analytics come from the ERP; the status page sees the ERP and CRM online |

**If you see a red ✗:**

| Message | Cause and fix |
|---|---|
| `Cannot continue without sign-in` | The demo data isn't installed. Run `php database/install.php` |
| `Table '…' doesn't exist` or `Unknown column '…'` | Your database is older than the code. Re-run the installer (or, to keep your data, import the matching file in `database/upgrades/`) |
| `is up` fails / `Connection refused` | That app isn't running: Apache stopped, or the URL/folder name is wrong |
| `a pickup slot is available` fails | Rare: every slot for the rest of the day is full. Re-run the installer |
| Anything else | Copy the whole output and post it in the group chat or as a GitHub issue |

The test leaves a few orders, one cancelled reservation and one feedback ticket behind (it puts the stock back). Re-run the installer afterwards if you want clean demo data.

---

## Part C — Manual walkthroughs

Go through each table in order. If a result doesn't match, note the step number, what you saw, and a screenshot. Report it as a GitHub issue.

### C1. Student app (Browser 1, signed in as `21-0942`)

| # | Do this | Expect |
|---|---|---|
| 1 | Open the student app. Sign in with `21-0942` / `kantina123` | Home page with the stalls and category filters |
| 2 | Try signing in with a wrong password | An error message; you stay on the sign-in page |
| 3 | Tap a category filter, then **All** | The stall list filters, then shows everything again |
| 4 | Open **Lola's Silog** | Menu grouped into sections, with prices |
| 5 | Open **Tapsilog**, pick an add-on, type a note, press **Add** | The item is added to your tray |
| 6 | Go back and add an item from **Kape Kanto** (a second stall) | The tray shows both stalls |
| 7 | Open the tray. Change a quantity with **Edit**, then **Done**. **Remove** one item | Totals update each time |
| 8 | Go to checkout. Choose a **Pickup time** | Only open times are offered |
| 9 | Choose **GCash** and continue | The demo GCash page, clearly labelled as a demo |
| 10 | Press **Authorize payment** | Receipt page "You're all set!" with your order numbers (`KTN-…`) |
| 11 | Press **Track order** | Tracking page with the order steps and a timeline |
| 12 | Leave tracking open. In Browser 2, move the order forward (C2 step 4) | Within about 5 seconds the tracking page updates by itself |
| 13 | Place another order and choose **pay at the counter** | No service fee. The order shows as "Pay at pickup", and tracking says to pay at the counter when you pick it up |
| 14 | Open it from **Orders** and press **Cancel order** | It moves to **History** as cancelled |
| 15 | Open **Orders**: check **Active** and **History** | Your orders are in the right tab |
| 16 | Reservations: pick a date, time and party size, then **Pick a table** on the map | The confirmation page shows the table, date and time |
| 17 | Do C2 step 9 (the store console sees it), then open **Your reservations** and **Cancel** it | It's marked cancelled, and the slot is free again on the store console map |
| 17a | Reserve a table again, press **Add food to this table**, and at checkout pick a pickup time an hour or more after the table time | Refused: "Your table … is at …, so pick up your food between … and …". Pick a time inside that window: accepted |
| 17b | Open **Your reservations** and **Cancel** that table | The confirmation says the food order won't be cancelled and becomes takeout. After cancelling, the reservation shows Cancelled, the order is still under **Orders → Active**, and on the store console board it no longer shows a table |
| 17c | Reserve: set the party size to **1** and look at a 6-seat table on the map | It says "6 seats · for 3+ people" and can't be picked |
| 17d | Reserve a third table for the same day | Refused: you can reserve up to 2 tables a day |
| 18 | Open **Profile** | Your name, student ID, order and reservation counts |
| 19 | Open **Help and feedback**. Choose **Problem with an order**, pick an order, write a message, **Send feedback** | Your feedback appears in the list with a ticket number |
| 20 | Sign out | Back to the sign-in page |

### C2. Store console (Browser 2, signed in as `stall-01`)

| # | Do this | Expect |
|---|---|---|
| 1 | Open the store console login. Sign in with `stall-01` / `kantina123` | The orders board for Lola's Silog only |
| 2 | Place a new counter order in Browser 1 and look at it on the board | Today's board still shows **Accept** (take the cash first), which works. Once the board update for #82 is in: **Start** right away, "Collect ₱…" on the card, and **Paid and picked up** as the last button |
| 3 | Look at the GCash order from C1 step 10 | It's already **Paid** |
| 4 | Press **Start**, then **Mark ready**, then **Complete** | The order moves through Preparing → Ready → Completed; the student's tracking page follows |
| 5 | Open **Menu**. **Edit** an item: change the description and the price, **Save item** | The student app shows the new description and price |
| 6 | Untick **Available to order** on an item and save | The student app shows it as unavailable |
| 7 | **+ Add item**: name, section, price, stock, **Save item** | It appears on the menu and in the ERP admin's Products with a new SKU |
| 8 | Open **Tables**. Click a free slot | It turns **Blocked**. Click again to free it |
| 9 | Pick the date of the reservation from C1 step 16 | Its table and time show as reserved (the page refreshes every 15 seconds) |
| 10 | Open **Analytics**. Switch **7 days** / **30 days** | Revenue by day, top items and peak hours, with numbers from the ERP |
| 11 | Sign in as `stall-02` and look at the orders board | You only see Kape Kanto's orders, never Lola's Silog's |
| 12 | Back as `stall-01`: in the student app (Browser 1), pay for a Lola's Silog order with GCash, then **Cancel order** before the stall starts it. Open **Refunds** in the store console | It's under **To refund** with the amount (₱5 service fee included if it was the only order of that checkout) |
| 13 | Type a note (e.g. "GCash ref 1234") and press **Mark refunded**, then confirm | It moves to **Refunded in the last 30 days**. The student's order shows "refunded" in **Orders → History**, and its tracking page shows a **Refunded** step |

### C3. ERP admin (signed in as `admin`)

| # | Do this | Expect |
|---|---|---|
| 1 | Open the ERP admin and sign in | Dashboard: revenue for the last 7 days, items that need restocking, latest sales orders |
| 2 | Open **Sales ledger** | The orders from C1 appear with your `KTN-…` reference, channel *kantina*, status *paid* / *cancelled* |
| 3 | Open **Products & stock**. Find **Tapsilog** | Its stock went down by what you ordered |
| 4 | Change Tapsilog's price and **Save** | Refresh the item page in the student app: the new price shows. (Change it back afterwards) |
| 5 | Restock an item with **Restock / adjust** (e.g. +10) and **Apply** | The stock movement is listed below; the student app's stock follows |
| 6 | Set an item's stock to **0** | The student app shows it as sold out |
| 7 | Open **Sales report**, choose a range, **Show** | Revenue by day, top items, orders by hour |
| 8 | Open **Webhooks to Kantina** | Each price/stock change you made is listed as *delivered*. **Resend** one: it's accepted again (Kantina ignores the duplicate) |

### C4. CRM admin (signed in as `admin`)

| # | Do this | Expect |
|---|---|---|
| 1 | Open the CRM admin and sign in | Dashboard: latest tickets, top customers by spending |
| 2 | Open **Customers** → **Ana Reyes** | Her timeline shows the order completed in C2 step 4 |
| 3 | Open **Feedback tickets** → the ticket from C1 step 19 | The student's message, rating and order |
| 4 | Write a reply, set the status to resolved, **Save and notify Kantina** | In the student app, **Help and feedback** shows your reply and "resolved" |
| 5 | Open **Webhooks to Kantina** | `ticket.updated` is listed as delivered |

### C5. Integrations status page (signed in as a staff account)

| # | Do this | Expect |
|---|---|---|
| 1 | Open `kantina/admin/integrations.html` and sign in as `stall-01` | ERP and CRM both **online** |
| 2 | Look at the outbox | Messages to the ERP/CRM, all *sent* |
| 3 | Look at **Webhooks received** and **Emails** | The webhooks from C3/C4, and an entry for each email Kantina tried to send (status *logged* unless Brevo is set up, see Part F) |
| 4 | Press **Sync from ERP now** | Prices and stock refresh from the ERP |

---

## Part D — Integration and failure tests

These show that the systems keep working when something goes wrong. They're also good demo material.

### D1. ERP offline: the order is not lost

1. **Take the ERP "offline"**
   - **XAMPP:** Apache serves all three apps, so instead point Kantina at an address where nothing is running. Create `kantina/config.local.php` (or add the `urls` line to yours if it exists):
     ```php
     <?php
     return [
         'urls' => ['erp' => 'http://localhost:9'],
     ];
     ```
     Don't rename `erp/api/index.php` or the `erp` folder: the ERP would answer "404 not found", which Kantina treats as the ERP *refusing* the order, and cancels it.
   - **Mac `./dev.sh`:** in a second terminal, stop only the ERP:
     ```bash
     pkill -f "php -S localhost:8001"
     ```
2. Integrations page: the ERP shows **offline**.
3. As a student, place an order. **Expect:** it still succeeds and you get a receipt.
4. Integrations page → outbox: the order's `erp.sales_order.create` message is **failed** with "Connection refused", and a retry time.
5. **Bring the ERP back**
   - **XAMPP:** delete `kantina/config.local.php` (or remove the `urls` line).
   - **Mac `./dev.sh`:** start the ERP again (use your DB port):
     ```bash
     KANTINA_URL=http://localhost:8000 ERP_URL=http://localhost:8001 CRM_URL=http://localhost:8002 DB_PORT=3306 php -S localhost:8001 -t erp tools/dev-router.php
     ```
6. Integrations page → **Retry now**. **Expect:** the message turns **sent**, and the sales order appears in the ERP admin's **Sales ledger**.

Without pressing Retry now, Kantina retries by itself after 30 s, 2 min, 10 min, then every 30 min, whenever staff use the console.

### D2. CRM offline: orders arrive later

Same as D1, but with the CRM: `'urls' => ['crm' => 'http://localhost:9']` (XAMPP) or `pkill -f "php -S localhost:8002"` (dev.sh; restart with `-t crm` on port 8002). Complete an order in the store console. The `crm.order.completed` message waits as *failed*; after the CRM is back and you press **Retry now**, the order shows on the student's CRM timeline.

### D3. Sold out

1. ERP admin → Products: set **Longsilog** stock to **1**.
2. Student app: Longsilog now allows at most 1.
3. Put 1 Longsilog in the tray. In the ERP admin, set its stock to **0**. Check out.

**Expect:** the checkout is refused with a "sold out" message, and nothing is charged. Put the stock back afterwards.

### D3b. Unpaid GCash order expires on the tracking page

1. Place a GCash order, and on the demo GCash page don't pay. Open its tracking page from **Orders**.
2. Wait 15 minutes with the tracking page open (or, to skip the wait, in phpMyAdmin set that checkout's `created_at` 16 minutes back).

**Expect:** within 5 seconds of the 15 minutes passing, the page says **Order cancelled** · "Payment was not completed within 15 minutes", without opening another page.

### D3c. Table reminder email

Book a table more than 30 minutes ahead. About 30 minutes before the table time, open the reservations page (or keep the store console's orders board open). **Expect:** a "Reminder: table … at …" email on the Integrations page → **Emails** (sent if Brevo is set up, otherwise logged). It's sent once, and not for tables booked less than 30 minutes ahead.

### D3d. Food that is never picked up

1. Counter or GCash order → store console: **Start**, **Mark ready**.
2. Wait until 30 minutes after its pickup time (or, to skip the wait, in phpMyAdmin move the order's `pickup_date`/`pickup_time` back by 31 minutes).

**Expect:** the API allows it (`can_mark_unclaimed: true` on `GET /seller/orders`; the **Not picked up** button comes with the board update for #88, until then use Swagger: `PATCH /seller/orders/{id}/status {"status":"unclaimed"}`). After it, the order leaves the board and shows in the student's **History** as "Not picked up", with no refund. A Ready order from an earlier day closes by itself the next time the board or the student's orders are opened.

### D4. Two students, one table

1. Browser 1 as `21-0942`, Browser 2 (or a private window) as `22-1188`.
2. Both open reservations for the same date, time and party size, and pick the same table.
3. The first to confirm gets it. **Expect for the second:** "T-… was just booked by someone else. Please pick another table." (409)

### D5. Access control

| Try | Expect |
|---|---|
| Open the store console's orders page while signed in as a student | Sent to the store console login |
| Sign in as `stall-02` and look for Lola's Silog orders | Not visible |
| Open `kantina/api/orders` in the browser with no login | `401` JSON error |
| Open `…/kantina/config.php` or `…/erp/config.php` in the browser | Forbidden (403): the settings files are never served |

### D6. Wrong-password lockout

Use `23-0571` so you don't lock the account you test with. Enter a wrong password 5 times. **Expect** on the next try: "too many attempts" (429). It unlocks after 10 minutes, or right away if you re-run the installer.

### D7. Forged webhook (Git Bash or Mac terminal)

Pretend to be the ERP without knowing the secret:
```bash
curl -i -X POST http://localhost:8000/api/integrations/erp/webhook \
  -H "Content-Type: application/json" \
  -H "X-Kantina-Signature: t=$(date +%s),v1=0000000000000000000000000000000000000000000000000000000000000000" \
  -d '{"id":"evt_fake","event":"product.updated","data":{}}'
```
(XAMPP: use `http://localhost/IP-Project-Kantina-Group5/kantina/api/integrations/erp/webhook`.)

**Expect:** `401` and `"code":"invalid_signature"`. Duplicate webhooks and real signed ones are covered by the automated test (Part B).

---

## Part E — Test the API directly

### E1. Swagger UI (easiest, works on Windows)

1. Open the API docs: `…/kantina/api/docs/`
2. **POST /auth/login** → *Try it out* → body `{"login": "21-0942", "password": "kantina123"}` → *Execute*.
3. Copy the `token` from the response. Press **Authorize** (top right), paste it, *Authorize*.
4. Now try **GET /orders**, **GET /me**, **GET /stalls**. For store console endpoints (`/seller/…`), log in with **POST /auth/staff/login** and `{"account": "stall-01", "password": "kantina123"}` instead.

### E2. curl (Git Bash or Mac terminal)

Replace `http://localhost:8000` with `http://localhost/IP-Project-Kantina-Group5/kantina` on XAMPP, and the ERP's `http://localhost:8001` with `http://localhost/IP-Project-Kantina-Group5/erp`.

```bash
# 1. Log in and keep the token
TOKEN=$(curl -s -X POST http://localhost:8000/api/auth/login \
  -H "Content-Type: application/json" \
  -d '{"login":"21-0942","password":"kantina123"}' | sed -E 's/.*"token":"([^"]+)".*/\1/')

# 2. Call the API as that student
curl -s http://localhost:8000/api/orders -H "Authorization: Bearer $TOKEN"

# 3. A student on the store console API → 403
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8000/api/seller/orders -H "Authorization: Bearer $TOKEN"

# 4. Call the ERP like Kantina does, with its API key (local development key)
curl -s http://localhost:8001/api/v1/products/LS-TAPSILOG -H "X-Api-Key: dev-erp-api-key"

# 5. Without the key → 401
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:8001/api/v1/products/LS-TAPSILOG
```

The full list of endpoints with example responses is in [API.md](API.md).

---

## Part F — Real emails (Brevo)

Kantina sends "order received", "order ready", "order cancelled", "table reserved", "table reminder" and "feedback replied" emails through Brevo. Without a Brevo key, every email is only **logged** (Integrations page → Emails), so nothing breaks. Demo accounts use `@example.com` addresses, which are always only logged.

To see a real email:

1. Create a free account at https://www.brevo.com and verify a sender email address.
2. In Brevo: **SMTP & API → API keys → Generate a new API key**.
3. Create `kantina/config.local.php` (or add to yours):
   ```php
   <?php
   return [
       'email' => [
           'brevo_api_key' => 'xkeysib-…',
           'from_email' => 'the-sender-you-verified@gmail.com',
       ],
   ];
   ```
4. Create a student with your real email: on the sign-in page click **Create account**, or use the API (Swagger **POST /auth/register**, or curl):
   ```bash
   curl -s -X POST http://localhost:8000/api/auth/register -H "Content-Type: application/json" \
     -d '{"student_id":"24123456","name":"Your Name","email":"you@gmail.com","password":"atleast8chars"}'
   ```
5. Sign in with that student ID and place an order. **Expect:** an email within a minute, and status *sent* on the Integrations page. *failed* shows Brevo's error message (wrong key, unverified sender, or Brevo's IP restriction, see [DEPLOYMENT.md](DEPLOYMENT.md#step-9--turn-on-real-emails-brevo)).

Never commit the key: `config.local.php` is ignored by Git.

---

## Part F2 — Sign in with Google

Needs a free **OAuth Client ID** from Google (about 10 minutes, once). Without it the Google button is hidden and everything else still works.

1. Go to https://console.cloud.google.com and sign in with any Google account. Create a project (e.g. *Kantina*).
2. **APIs & Services → OAuth consent screen** (or **Google Auth Platform → Branding**): app name *Kantina*, your email as support and developer contact. Audience **External**. While the app is in *Testing*, add the Google accounts that may sign in under **Test users**.
3. **APIs & Services → Credentials → Create credentials → OAuth client ID** → type **Web application**.
   Under **Authorized JavaScript origins** add every address the sign-in page is opened from, e.g. `http://localhost`, `http://localhost:8000` (dev.sh), and the live `https://kantina-g5.dcism.org`. No redirect URIs are needed.
4. Copy the **Client ID** (ends with `.apps.googleusercontent.com`). It isn't secret, but keep it in `kantina/config.local.php`:
   ```php
   <?php
   return [
       'google' => ['client_id' => 'paste-it-here.apps.googleusercontent.com', 'allowed_domain' => ''],
   ];
   ```
   `'allowed_domain' => 'usc.edu.ph'` accepts only school Google accounts.
5. Open the sign-in page. **Expect:** *Continue with Google* under the form.
   - Pick a Google account whose email matches a student → signed in.
   - A new **@usc.edu.ph** account (`<8-digit ID>@usc.edu.ph`) → signed in straight away; the student ID on the Profile page is the number from the email.
   - A new personal Gmail → "Almost done" → enter an 8-digit student ID → signed in.
   - With `allowed_domain` set, a personal Gmail → "Use your @usc.edu.ph Google account."

`config.local.php` is ignored by Git, so each person adds the Client ID on their own laptop and on the server.

---

## Part G — Reset the demo data

```bash
php database/install.php
```
This drops and recreates the Kantina, ERP and CRM tables with the demo data. The ERP's sales history is generated relative to the day you import it, so analytics always show the last 5 weeks. Do this before a demo.

---

## Troubleshooting

| Problem | Fix |
|---|---|
| `php` is not recognized (Windows) | Use `C:\xampp\php\php.exe` instead of `php` |
| `Could not connect to MySQL` | Start MySQL in XAMPP. Different port? `--port=3307` (Part A7) |
| MySQL won't start in XAMPP (port 3306 busy) | Another MySQL is running. Stop it, or change XAMPP's port and follow A7 |
| Health check says `"db": false` or a database error | Wrong DB settings for that app → `config.local.php` in that app's folder (A7) |
| `Table '…' doesn't exist` or `Unknown column '…'` (e.g. `refund_amount`, `reminded_at`) | Database is older than the code → re-run the installer, or import the matching file in `database/upgrades/` to keep your data |
| `Data truncated for column 'status'` (orders board or orders list) | Database is older than the "not picked up" change → re-run the installer, or import `database/upgrades/2026-12-01-unclaimed-orders.sql` |
| `/api/health` gives **404** on XAMPP | The project isn't in `htdocs`, the folder name in the URL is wrong, or `.htaccess` files are missing (they're hidden files; re-clone) |
| Integrations page shows the ERP or CRM **offline** | That app isn't reachable: check its health URL. A leftover `urls` line in `kantina/config.local.php` from Part D? Remove it |
| Signed out of the student app after using the store console | Expected: one Kantina login per browser. Use two browsers (A6) |
| Prices or stock look old | Integrations page → **Sync from ERP now** |
| No pickup times offered | All slots for today are taken or the stall is closed; try again or re-run the installer |
| Swagger page is blank | It loads Swagger UI from the internet; check your connection |

## Known issues

- **An unpaid counter order that is never picked up stays "open" in the ERP.** Kantina closes it as "not picked up", but the ERP has no "written off" state, so it keeps counting under open orders on the ERP dashboard (stock and revenue are still right).

- **Check-in is a button in the app.** It opens 15 minutes before the table time and can't prove the student is really at the table (no table code or QR scan).
- **Unpaid pay-at-counter orders never expire** ([#58](https://github.com/ShaneValerie/IP-Project-Kantina-Group5/issues/58)). Unpaid GCash orders are cancelled after 15 minutes.
- **Payment is a demo.** The GCash step is simulated; PayMongo test mode is a stretch goal ([#27](https://github.com/ShaneValerie/IP-Project-Kantina-Group5/issues/27)).
