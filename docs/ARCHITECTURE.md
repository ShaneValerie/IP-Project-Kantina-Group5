# Kantina — architecture and technology

Kantina is a campus canteen system for the Lawrence Bunzel Canteen, University of San Carlos.
Students pre-order from several stalls in one tray, choose a pickup time, pay (demo GCash or at the counter),
track their order live and reserve tables. Stall staff run orders, menus, tables and sales from a store console.
The canteen admin manages stock, sales, customers and feedback on the admin pages.

It is **one PHP application with one MySQL database**, deployed on one subdomain. Inside it:

- the **student app** and the **store console** (HTML, CSS, JavaScript) call the **Kantina REST API**
- two **internal modules** handle the back office:
  - **ERP module** (Enterprise Resource Planning): item master, stock, sales ledger, sales reports
  - **CRM module** (Customer Relationship Management): customers and their history, feedback tickets
- the **admin pages** are the canteen admin's screens for those two modules

Kantina calls three **external APIs** (third-party cloud services): **Brevo** (email),
**Google Identity Services** (Sign in with Google) and **goQR.me** (QR codes).

Diagram: [`architecture.png`](architecture.png) (source: [`architecture.svg`](architecture.svg)).

---

## 1. System map

```mermaid
flowchart LR
  subgraph Users
    S[Students<br/>phone / laptop browser]
    T[Stall staff<br/>store console]
    A[Canteen admin<br/>admin pages]
  end

  subgraph SRV[School server: Apache + PHP 8 + MySQL · kantina.dcism.org]
    FE[Student app + store console<br/>HTML · CSS · JavaScript<br/>js/api.js]
    ADM[Admin pages · PHP<br/>sessions · CSRF]
    API[Kantina REST API · PHP<br/>router · JWT auth · validation]
    ERP[ERP module<br/>stock · sales ledger · reports]
    CRM[CRM module<br/>customers · feedback tickets]
    DB[(MySQL<br/>kantina)]
  end

  BREVO[Brevo<br/>transactional email API]
  GOOGLE[Google Identity Services<br/>Sign in with Google]
  QRAPI[goQR.me<br/>QR code API]

  S --> FE
  T --> FE
  A --> ADM
  FE -- "REST / JSON + Bearer JWT" --> API
  API --> ERP
  API --> CRM
  ADM --> ERP
  ADM --> CRM
  API --- DB
  ERP --- DB
  CRM --- DB
  API -- "HTTPS + api-key<br/>order, table and feedback emails" --> BREVO
  FE -- "Google button<br/>ID token" --> GOOGLE
  API -- "HTTPS<br/>check the ID token (tokeninfo)" --> GOOGLE
  API -- "HTTPS<br/>QR picture for a reference, cached" --> QRAPI
```

### Who owns which data

| Data | Part | Tables |
|---|---|---|
| Users, accounts, roles (student, staff, admin) | Kantina | `users` |
| Stalls and menu content (names, descriptions, photos, sections, add-ons) | Kantina (store console) | `stalls`, `menu_items` |
| Orders, order status, pickup slots, payments, refunds | Kantina | `checkouts`, `orders`, `order_items` |
| Tables, reservations, blocks | Kantina | `dining_tables`, `reservations`, `table_blocks` |
| Price, stock, availability, reorder level (the item master) | **ERP module** | `menu_items` |
| Stock movements (sale, cancelled sale, restock, count) | **ERP module** | `erp_stock_movements` |
| Sales ledger (app orders + walk-in sales), sales reports | **ERP module** | `erp_sales_orders`, `erp_sales_order_lines` |
| Customers and their purchase history | **CRM module** | computed from `users` and completed `orders` |
| Feedback tickets and replies | **CRM module** | `feedback` |
| Emails sent | Kantina (Notifier) | `notifications` |

The **SKU** (e.g. `LS-TAPSILOG`) identifies an item in the menu, the stock movements and the sales ledger.
The **order ref** (e.g. `KTN-90214`) links an order to its sale in the ledger.

---

## 2. How the parts work together

### 2.1 Placing an order (one database transaction)

```mermaid
sequenceDiagram
  participant B as Student browser
  participant K as Kantina API
  participant E as ERP module
  participant D as Database
  B->>K: POST /orders (tray, pickup time, payment method)
  K->>K: validate items, add-ons, stock, pickup slot (prices recomputed on the server)
  K->>D: BEGIN — lock the stalls and the tray's items
  K->>D: checkout + one order per stall
  K->>E: recordSale(order, lines)
  E->>D: sales order (open) + lines, stock − qty, stock movements
  alt enough stock
    K->>D: COMMIT
    K-->>B: 201 checkout (go to payment / receipt)
  else sold out meanwhile
    E-->>K: 409 sold_out
    K->>D: ROLLBACK — nothing is saved
    K-->>B: 409 "Only 2 Pork sinigang left" — tray not charged
  end
```

- **Payment**: `POST /payments/{ref}/confirm` → orders become *paid* and their sales are marked *paid* (they now count as revenue), in the same transaction.
- **Counter payment**: paid when the student picks the food up (the stall completes the order) → the sale is marked paid then. No service fee on counter orders.
- **Cancel** (student, stall or expired payment): the order is cancelled, its sale is cancelled and the **stock goes back**, in one transaction.
- **Not picked up**: a ready order nobody collects becomes *unclaimed* (by the stall, 30 minutes after pickup, or automatically at the end of the day). The stock is not returned (the food was made); a GCash sale stays *paid*, an unpaid counter one stays *open*.
- **Locks**: every transaction locks rows in the same order (checkout → order → items by SKU), so two requests can't deadlock or sell the last item twice.

### 2.2 Prices and stock (ERP module)

- Staff change price, stock and availability in the store console (`PATCH /seller/menu/{sku}`); the canteen admin does it on **Products & stock**, where they can also restock (+10) or remove stock (−3), set the reorder level and add items.
- Every stock change is a row in `erp_stock_movements` with the balance after it; the admin sees the history per item.
- Students see the new price or "Sold out today" on the next page load: there is only one copy of the data.
- The admin **Dashboard** lists items at or below their reorder level ("Needs restocking").

### 2.3 Sales reports (ERP module)

`GET /seller/analytics?range=7` (store console) and the admin **Reports** page read the sales ledger:
revenue by day, orders by hour, top items and revenue by channel. Only paid sales count.
The ledger holds app orders and walk-in counter sales (the demo data includes five weeks of walk-in history).

### 2.4 Customers and feedback (CRM module)

- **Customers**: every student account is a customer. Their order count, money spent, last order and timeline (completed orders and feedback) are computed from the database, so they are always current. The admin can search by name, student ID or email.
- **Feedback tickets**: `POST /feedback` saves the student's message; it is ticket `TCK-0007` (feedback #7). The admin replies on **Feedback tickets** and moves it *open → in progress → resolved* (resolving needs a reply). The student sees the reply in the app (`GET /feedback`) and gets it by email.

### 2.5 Email (external API: Brevo)

Order received, order ready, order cancelled, table reserved, table reminder and feedback replied emails are sent through Brevo's transactional email REST API (HTTPS + `api-key`).
Every email is stored in the `notifications` table and listed on the admin dashboard (**Recent emails**). Without an API key, or for a demo `@example.com` address, the email is only logged.

### 2.6 Sign in with Google (external API: Google Identity Services)

1. The sign-in page asks `GET /auth/google` whether Google sign-in is on, and gets the public **OAuth Client ID**.
2. Google's button (Google Identity Services script) lets the student pick their Google account and gives the page an **ID token** (a JWT signed by Google).
3. The page sends it to `POST /auth/google`. Kantina checks it with Google's **tokeninfo** API: real, made for our Client ID (`aud`), from Google (`iss`), not expired, email verified, and (optionally) from the school domain (`hd`).
4. The verified email is matched to a student. For a first-time `@usc.edu.ph` account, the student ID is taken from the email (`22800098@usc.edu.ph` → `22800098`) and the account is created. Other accounts (e.g. Gmail) are asked for their student ID once.
5. Kantina answers with its own JWT, exactly like a password sign-in.

Without a Client ID in the config, the Google button is simply hidden.

### 2.7 QR codes (external API: goQR.me)

The receipt, tracking, reservation and student ID pages show a real QR code for their reference (`CHK-…`, `KTN-…`, `RSV-…`, the student ID). The page calls `GET /qr?data=…`; Kantina asks the QR code API (`api.qrserver.com`) for an SVG **once**, stores it in `kv_store`, and serves later requests from that copy. If the API is down, the pages show the reference as text.

**Scan to claim (#112):** order and checkout QR codes contain a link to `seller/scan.html?ref=…`. The stall scans the student's code with a phone, signs in to the store console if needed (it returns to the scan page), and sees **only its own part** of the order with the next button (e.g. "Paid ₱80 and picked up"). A phone can't open `localhost`, so real phone scans work on the live site.

### 2.8 Background job

`api/cron.php` (optional, every minute) cancels GCash checkouts left unpaid for 15 minutes (their stock comes back), closes ready orders nobody picked up, releases no-show tables and sends table reminders. The same clean-up also runs whenever students and staff use the app, so Kantina works without cron.

---

## 3. Middleware and cross-cutting concerns

| Concern | How |
|---|---|
| Routing | Apache `.htaccess` rewrites `/api/*` to a front controller (`api/index.php`) → `Router` matches method + path |
| Authentication | Students and staff sign in → **JWT** (HS256, 7 days) → `Authorization: Bearer` header |
| Authorization | Role middleware: `Auth::student()`, `Auth::staff()`, `Auth::admin()`; staff see only their own stall |
| Admin pages | PHP sessions for the `admin` role, CSRF tokens on every form, output escaping |
| Validation | `Validator` checks every input; errors return `422` with per-field messages |
| Errors | One JSON error format `{error: {code, message, fields}}` with proper HTTP status codes |
| Logging | Every API request is logged (`request_log`: method, path, status, user, time taken) |
| Brute force | 5 wrong passwords lock that sign-in name for 10 minutes from that address (`429`); also on the admin sign-in |
| Consistency | Database transactions: an order, its sale and its stock change are saved together or not at all; row locks for stock and table bookings |
| Passwords | `password_hash` / `password_verify` (bcrypt) |
| Secrets | `config.local.php` (ignored by Git) holds the database password, JWT secret and API keys; `.htaccess` refuses to serve config, SQL and `_*.php` files |

---

## 4. Technology stack

| Layer | Technology | Why we used it |
|---|---|---|
| Frontend | **HTML5, CSS3, vanilla JavaScript** (`fetch`, `localStorage`) | Lightweight pages that load fast on phones; no build step, so every member can edit them |
| Frontend ↔ API | **REST + JSON**, `js/api.js` helper | One place for the base URL, tokens, errors and the cart |
| Backend / API | **PHP 8.1+** (no framework): front controller, router, middleware | Runs on XAMPP and on the school's PHP hosting with nothing to install |
| ERP and CRM | **Internal PHP modules** (`Erp.php`, `Crm.php`) + server-rendered **admin pages** | Back-office features in the same app and database, so every change is consistent |
| Database | **MySQL / MariaDB** (one database, `kantina`) | Relational data (orders, stock, ledger) with transactions and row locking |
| Data access | **PDO** with prepared statements | Protects against SQL injection |
| Authentication | **JWT** (HS256), bcrypt passwords; PHP sessions for the admin pages | Stateless API sessions for the app and console |
| Email (external API) | **Brevo transactional email API** | Order and reservation emails over HTTPS; free tier |
| Sign-in (external API) | **Google Identity Services** ("Sign in with Google") + Google's tokeninfo API | Students sign in with their Google account; free |
| QR codes (external API) | **goQR.me QR code API** (`api.qrserver.com`) | Real pickup, check-in and student ID QR codes; free, no key; cached in `kv_store` |
| Payments | Simulated GCash step and pay at the counter | Shows the payment flow without real money |
| API documentation | **OpenAPI 3** + Swagger UI (`kantina/api/docs/`) | Interactive docs to try every endpoint |
| Hosting | **School server** PHP subdomain + MySQL; Apache `.htaccess` | One subdomain, one database |
| Dev tools | XAMPP, PHP built-in server (`dev.sh`), Git + GitHub (issues, pull requests, milestones), VS Code | Team workflow and local testing |

---

## 5. Database (`kantina`)

| Area | Tables |
|---|---|
| Accounts | `users` |
| Catalog / item master | `stalls`, `menu_items` |
| Ordering | `checkouts`, `orders`, `order_items` |
| Tables | `dining_tables`, `reservations`, `table_blocks` |
| ERP module | `erp_stock_movements`, `erp_sales_orders`, `erp_sales_order_lines` |
| CRM module | `feedback` (customers come from `users` + `orders`) |
| Support | `notifications`, `request_log`, `kv_store` (QR cache, login lockout) |

Schema and demo data: `database/kantina.sql`. The demo sales history is generated by `database/tools/build_history.php`.

---

## 6. Deployment layout

```
kantina.<school-domain>   → contents of kantina/   (student app, seller/, admin/, api/, api/docs/)
MySQL: one database (kantina)
```
See [DEPLOYMENT.md](DEPLOYMENT.md).
