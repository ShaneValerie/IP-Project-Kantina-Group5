# Kantina API reference

Three REST APIs, all JSON over HTTP:

| System | Base URL (local XAMPP) | Auth |
|---|---|---|
| **Kantina API** (used by the student app and store console) | `http://localhost/IP-Project-Kantina-Group5/kantina/api` | Bearer token (JWT) from `/auth/login` |
| **Kantina ERP API** | `…/erp/api/v1` | `X-Api-Key` header |
| **Kantina CRM API** | `…/crm/api/v1` | `X-Api-Key` header |

With `./dev.sh` the bases are `http://localhost:8000/api`, `http://localhost:8001/api/v1` and `http://localhost:8002/api/v1`.

From the browser, always go through `js/api.js` (`Api.get('/stalls')`). It adds the base URL and token for you.

---

## Endpoint summary

### Kantina API

| Method | Endpoint | Description | Auth required? |
|---|---|---|---|
| GET | `/health` | Health check (API + database) | No |
| POST | `/auth/login` | Student sign-in with student ID or email; returns a JWT | No |
| POST | `/auth/register` | Create a student account | No |
| GET | `/auth/google` | Is "Sign in with Google" on? (public Client ID) | No |
| POST | `/auth/google` | Sign in (or sign up) with a Google ID token | No |
| POST | `/auth/staff/login` | Stall staff / admin sign-in | No |
| GET | `/auth/me` | The signed-in user | Yes |
| GET | `/stalls` | Stalls with open/closed status (filter `?category=`) | No |
| GET | `/stalls/{id}` | One stall | No |
| GET | `/stalls/{id}/menu` | A stall's menu grouped by section (Kantina content + ERP price/stock) | No |
| GET | `/menu-items` | Search dishes across every stall (`?q=`) | No |
| GET | `/menu-items/{sku}` | One menu item with its add-ons | No |
| GET | `/pickup-slots` | Pickup times for a date and the stalls in the tray | No |
| POST | `/orders` | Check out the tray (one order per stall, synced to the ERP) | Student |
| GET | `/orders` | My orders (`?status=active` or `history`) | Student |
| GET | `/orders/{ref}` | Order details + tracking timeline | Student |
| POST | `/orders/{ref}/cancel` | Cancel before the stall starts cooking | Student |
| GET | `/checkouts/{ref}` | A checkout (receipt) | Student |
| POST | `/payments/{ref}/confirm` | Demo GCash payment: authorize or cancel | Student |
| GET | `/tables/availability` | Tables free/taken for a date, time and party size | No |
| POST | `/reservations` | Reserve a table | Student |
| GET | `/reservations` | My upcoming and past reservations | Student |
| GET | `/reservations/{ref}` | One reservation | Student |
| POST | `/reservations/{ref}/check-in` | Check in at the table | Student |
| DELETE | `/reservations/{ref}` | Cancel a reservation | Student |
| GET | `/qr` | A real QR code for a reference (from the QR code API) | Yes |
| GET | `/me` | Profile and stats | Student |
| PATCH | `/me` | Update name, email or pickup alerts | Student |
| POST | `/feedback` | Send feedback to the canteen (becomes a Kantina CRM ticket) | Student |
| GET | `/feedback` | My feedback, with the canteen's status and reply | Student |
| GET | `/seller/orders` | Orders board for the staff member's stall | Staff |
| PATCH | `/seller/orders/{id}/status` | Move an order: (paid →) preparing → ready → completed, or cancelled / not picked up | Staff |
| GET | `/seller/menu` | The stall's menu with price and stock | Staff |
| POST | `/seller/menu` | Add an item (created in the ERP, described in Kantina) | Staff |
| PATCH | `/seller/menu/{sku}` | Edit price/stock/availability (ERP) or name/description/section (Kantina) | Staff |
| GET | `/seller/tables` | Floor map and schedule for a day | Staff |
| POST / DELETE | `/seller/tables/{code}/block` | Block / unblock a table slot | Staff |
| GET | `/seller/analytics` | Revenue, orders, top items, peak hours from the ERP (`?range=7` or `30`) | Staff |
| GET | `/seller/stall` | The stall's settings: hours, prep time, description, "Closed today" | Staff |
| PATCH | `/seller/stall` | Change those settings (name and photo stay with the canteen) | Staff |
| GET | `/seller/refunds` | Cancelled paid orders: refunds still owed, and the ones done in the last 30 days | Staff |
| POST | `/seller/refunds/{id}` | Mark an order's refund as done (optional note) | Staff |
| POST | `/integrations/erp/webhook` | Receives ERP events (HMAC-signed) | Signature |
| POST | `/integrations/crm/webhook` | Receives CRM events: `ticket.updated` (HMAC-signed) | Signature |
| POST | `/integrations/erp/sync` | Re-read every price and stock level from the ERP | Staff |
| POST | `/integrations/outbox/retry` | Retry ERP and CRM messages that are waiting | Staff |
| GET | `/integrations/status` | ERP and CRM health, outbox, webhook and email logs | Staff |

### Kantina ERP API (`/api/v1`, header `X-Api-Key`)

| Method | Endpoint | Description |
|---|---|---|
| GET | `/health` | Health check (no key needed) |
| GET | `/products` | Item master: price, stock, availability (`?stall=`, `?low_stock=1`) |
| GET | `/products/{sku}` | One product |
| POST | `/products` | Create a product (SKU generated from the stall and name) |
| PATCH | `/products/{sku}` | Update price, name, availability or set the stock count |
| GET | `/products/{sku}/movements` | Stock movement history |
| POST | `/stock-adjustments` | Restock or correct stock |
| POST | `/sales-orders` | Record a sale and deduct stock (idempotent by `external_ref`; 409 if sold out) |
| GET | `/sales-orders` | Sales ledger (filters: stall, status, channel, from, to) |
| GET | `/sales-orders/{ref}` | One sales order with lines |
| POST | `/sales-orders/{ref}/pay` | Mark paid (counts as revenue) |
| POST | `/sales-orders/{ref}/cancel` | Cancel and return the stock |
| GET | `/reports/sales` | Revenue/orders totals, by day, by hour, by channel |
| GET | `/reports/top-items` | Best sellers |

Webhooks sent to Kantina: `product.updated`, `stock.low`, `stock.depleted`.

### Kantina CRM API (`/api/v1`, header `X-Api-Key`)

| Method | Endpoint | Description |
|---|---|---|
| GET | `/health` | Health check (no key needed) |
| GET | `/whoami` | Checks the API key and returns the calling client |
| POST | `/orders` | A Kantina order was completed: add it to the customer's history (idempotent by `order_ref`) |
| POST | `/tickets` | Create a feedback ticket from a student's feedback (idempotent by `external_ref`) |
| GET | `/customers` | Customers, highest total spent first (`?q=` searches name, student ID and email) |
| GET | `/customers/{kantina_user_id}` | One customer with their timeline and tickets |
| GET | `/tickets` | Tickets, open first (`?status=open\|in_progress\|resolved`) |
| GET | `/tickets/{ticket_no or external_ref}` | One ticket |
| GET | `/reports/summary` | Customers, orders, tickets per status, average rating |

Every route except `/health` needs the `X-Api-Key` header (`401 invalid_api_key` without it).

#### The `customer` object
Kantina sends it with every `POST`. The CRM creates the customer the first time and refreshes the name, student ID and email after that.
```json
"customer": { "kantina_user_id": 1, "student_id": "21-0942", "name": "Ana Reyes", "email": "ana.reyes@example.com" }
```

#### `POST /orders`
```json
// request
{ "customer": { … }, "order_ref": "KTN-90214", "stall_id": "lolas-silog", "stall_name": "Lola's Silog",
  "amount": 90, "completed_at": "2026-11-28T12:05:00+08:00" }
// 200
{ "customer": { "kantina_user_id": 1, "orders_count": 14, "total_spent": 1290 },
  "duplicate": false }
```
Sending the same `order_ref` again returns `200` with the same customer and `"duplicate": true`. The order is not counted again. This holds even when two copies arrive at the same moment, because the CRM database has a unique key on the order.
Errors: `422 validation_error` (e.g. missing `order_ref`, negative `amount`).

#### `POST /tickets`
```json
// request
{ "customer": { … }, "external_ref": "FB-12", "order_ref": "KTN-90214", "stall_id": "lolas-silog",
  "category": "order_issue", "rating": 2, "message": "My rice was cold." }
// 201 (new) or 200 (this external_ref was already sent)
{ "ticket": { "ticket_no": "TCK-0007", "external_ref": "FB-12", "order_ref": "KTN-90214", "stall_id": "lolas-silog",
              "category": "order_issue", "rating": 2, "message": "My rice was cold.", "status": "open", "reply": null,
              "created_at": "…", "updated_at": "…", "resolved_at": null,
              "customer": { "kantina_user_id": 1, "student_id": "21-0942", "name": "Ana Reyes" } } }
```
`category`: `order_issue`, `complaint`, `suggestion` or `praise`. `rating` (optional): 1–5. `message`: 3–2000 characters. `status`: `open` → `in_progress` → `resolved` (changed by an admin in the CRM).

#### `GET /customers/{kantina_user_id}`
```json
{ "customer": { "kantina_user_id": 1, "student_id": "21-0942", "name": "Ana Reyes", "email": "…", "orders_count": 2,
                "total_spent": 210, "first_order_at": "…", "last_order_at": "…", "created_at": "…" },
  "interactions": [ { "type": "order_completed", "ref": "KTN-90180", "amount": 150, "note": "Lola's Silog", "created_at": "…" },
                    { "type": "ticket", "ref": "TCK-0001", "amount": null, "note": "Order issue · KTN-90180", "created_at": "…" } ],
  "tickets": [ { …Ticket without "customer"… } ] }
```
`404 customer_not_found` if Kantina never sent an order or feedback for that user.

#### `GET /reports/summary`
```json
{ "customers": 3, "orders": 2, "revenue": 210,
  "tickets": { "open": 1, "in_progress": 1, "resolved": 1 }, "average_rating": 3.5, "rated_tickets": 2 }
```

#### Webhooks the CRM sends to Kantina
`POST <kantina>/api/integrations/crm/webhook`, signed like the ERP's (`X-Kantina-Signature`, HMAC-SHA256 with `crm.webhook_secret`). Kantina verifies the signature, ignores duplicate event ids, and logs every webhook on the integrations status page.

| Event | When | `data` |
|---|---|---|
| `ticket.updated` | An admin replies to a ticket or changes its status | `{ "ticket": { "external_ref": "FB-12", "ticket_no": "TCK-0007", "status": "resolved", "reply": "Sorry about that! …" } }` → Kantina updates feedback `FB-12` and emails the reply |

**What Kantina sends to the CRM** (through the outbox, retried with backoff if the CRM is offline):

| Outbox event | When | CRM call |
|---|---|---|
| `crm.order.completed` (ref `CRM-KTN-…`) | the stall presses **Complete** | `POST /orders` with the order's subtotal as `amount` |
| `crm.ticket.create` (ref `CRM-FB-…`) | a student sends feedback | `POST /tickets` with `external_ref` = `FB-<feedback id>`; the answer's `ticket_no` is saved on the feedback |

Every webhook is saved first (`crm_webhook_deliveries`), so one that Kantina didn't accept can be resent from **CRM admin → Webhooks to Kantina**.

---

## Conventions

**Errors** always look like this (HTTP status 4xx/5xx):
```json
{ "error": { "code": "sold_out", "message": "Bangsilog is sold out today.", "fields": { "sku": "LS-BANGSILOG" } } }
```
`message` is written for the user, so show it in a toast. Common statuses: `401` not signed in, `403` wrong role, `404` not found, `409` conflict (sold out, slot full, table taken, wrong order step), `422` invalid input (`fields` says which), `502` the ERP is not responding.

**Money** is a number in pesos (`85`, `99.5`). **Times** are `"HH:MM"` 24-hour (`"13:00"`); `label` fields hold display text. **Dates** are `"YYYY-MM-DD"` and timestamps are ISO-8601 with `+08:00`.

**Webhook signatures**: header `X-Kantina-Signature: t=<unix time>,v1=<HMAC-SHA256 hex of "<t>.<raw body>">` using the shared secret. Requests older than 5 minutes or with a wrong signature get `401`.

---

## Auth

### `POST /auth/login`
```json
// request
{ "login": "21-0942", "password": "kantina123" }
// 200
{ "token": "eyJhbGciOi…",
  "user": { "id": 1, "role": "student", "name": "Ana Reyes", "first_name": "Ana", "initials": "AR",
            "student_id": "21-0942", "email": "ana.reyes@example.com", "notify_ready": true } }
```
Wrong password → `401 invalid_credentials`. Five wrong tries → `429 too_many_attempts` for 10 minutes.

### `POST /auth/staff/login`
```json
{ "account": "stall-01", "password": "kantina123" }
// 200
{ "token": "…", "user": { "id": 4, "role": "staff", "name": "Lola's Silog staff", "account": "stall-01",
                           "stall": { "id": "lolas-silog", "name": "Lola's Silog" } } }
```

### `POST /auth/register`
`{ "student_id": "24101234", "name": "Juan Dela Cruz", "email": "juan@example.com", "password": "at-least-8" }` → `201` with `token` + `user`.
Used by the **Create account** page (`signup.html`). The answer is the same as a sign-in, so the student is signed in straight away.
- `student_id` must be **8 digits**, e.g. `24101234`. `password` is 8–72 characters.
- Student ID or email already used → `409 account_exists`, with `fields` saying which one:
  `{ "student_id": "This student ID already has an account. Sign in instead." }`
- Anything else wrong → `422 validation_error` with `fields`.

### `GET /auth/google`
`{ "enabled": true, "client_id": "1234-abc.apps.googleusercontent.com", "allowed_domain": "usc.edu.ph" }`
`enabled: false` (no Client ID in the config) → the pages hide the Google button.

### `POST /auth/google`
Body: `{ "credential": "<Google ID token>" }`. Kantina checks the token with Google (`https://oauth2.googleapis.com/tokeninfo`): it must be made for our Client ID, by Google, not expired, with a verified email, and from `allowed_domain` when one is set.
- The email belongs to a student → `200 { "token": "…", "user": {…}, "created": false }` (same as `/auth/login`)
- A **`<8-digit ID>@usc.edu.ph`** account with no Kantina account yet → created straight away, with the student ID taken from the email (`22800098@usc.edu.ph` → `22800098`): `201 { "token", "user", "created": true }`. If that student ID already has a (password) account, it signs in to it, because Google proved the person owns the school email.
- Any other account (e.g. Gmail) with no Kantina account yet → `200 { "needs_student_id": true, "profile": { "name": "Maria Santos", "email": "maria@gmail.com" } }`
- Send again with `{ "credential": "…", "student_id": "24101234" }` → `201 { "token", "user", "created": true }`. The account has no password: it signs in with Google.

| Error | When |
|---|---|
| `401 invalid_google_token` | Fake, changed or expired token, or made for another app |
| `403 email_not_verified` / `403 wrong_domain` | Google email not verified / not a school account |
| `409 account_exists` | Student ID taken (with `fields.student_id`), or the email belongs to a store account |
| `422 validation_error` | Missing credential, bad student ID format |
| `502 google_unavailable` | Google didn't answer |
| `503 google_not_configured` | No Client ID on this server |

---

## Catalog

### `GET /stalls?category=Drinks`
```json
{ "stalls": [
    { "id": "lolas-silog", "name": "Lola's Silog", "category": "Rice meals", "description": "…",
      "photo_url": "http://…/kantina/assets/img/stalls/lolas-silog.jpg", "counter": "Counter 2", "prep_minutes": 10,
      "opens_at": "07:00", "closes_at": "18:00",
      "is_open": true, "accepts_orders": true, "temporarily_closed": false, "status_text": "Open" } ],
  "open_count": 2,
  "categories": ["Rice meals", "Drinks", "Noodles", "Snacks"] }
```
- `is_open`: open right now.
- `accepts_orders`: students can order or pre-order, which also works outside opening hours for a later pickup slot. Only a stall marked *temporarily closed* has `accepts_orders: false`, so that's the one card to grey out.
- `status_text`: `"Open"`, `"Closed until 2 PM"`, `"Opens tomorrow 7 AM"`, or the stall's closed note.

### `GET /stalls/{id}/menu`
```json
{ "stall": { …Stall… },
  "sections": [
    { "name": "Silog", "items": [
        { "sku": "LS-TAPSILOG", "name": "Tapsilog", "description": "Marinated beef tapa, …", "type": "menu", "section": "Silog",
          "price": 85, "photo_url": "http://…/kantina/assets/img/food/tapsilog.jpg",
          "available": true, "sold_out": false, "stock": 23, "low_stock": false },
        { "sku": "LS-BANGSILOG", "name": "Bangsilog", "price": 90, "available": false, "sold_out": true, … } ] },
    { "name": "Ulam", "items": [ … ] },
    { "name": "Add-ons", "items": [ { "sku": "LS-ADD-RICE", "name": "Extra rice", "price": 15, "stock": null, … } ] } ] }
```
`photo_url` can be `null`, so show a placeholder. `stock` is `null` for made-to-order items.

### `GET /menu-items?q=tapsilog`
Searches the **name and description** of every published dish, in every published stall. Used by the home page search bar.
```json
{ "query": "tapsilog",
  "items": [ { …MenuItem…, "stall": { "id": "lolas-silog", "name": "Lola's Silog" } } ] }
```
Fewer than 2 characters returns an empty list rather than an error. Add-ons are never returned, and at most 20 dishes come back, sorted by name.

### `GET /menu-items/{sku}`
```json
{ "item": { …MenuItem…, "stall": { "id": "lolas-silog", "name": "Lola's Silog", "accepts_orders": true, "is_open": true } },
  "addons": [ { "sku": "LS-ADD-RICE", "name": "Extra rice", "price": 15, "available": true },
              { "sku": "LS-ADD-EGG",  "name": "Fried egg",  "price": 12, "available": true } ] }
```

---

## Ordering

### `GET /pickup-slots?date=2026-11-28&stalls=lolas-silog,kape-kanto&qty=3,1`
`date` is optional: without it you get today, or tomorrow if today is over. `stalls` = the stalls in the tray (from `Cart.stallIds()`), so slots outside their hours or already full come back unavailable.
`qty` is optional: how many items the tray has for each stall, in the same order as `stalls` (default 1 each). The kitchen capacity is counted in **food items**: each stall cooks up to **20 items per 15-minute slot** (`pickup.capacity_items_per_stall`). A slot is unavailable when the items already ordered for it plus this tray's would go over that. A bigger order still fits in an empty slot, so it gets that slot to itself. Send `qty` so a big tray only sees the times that can take it; otherwise `POST /orders` may answer `409 slot_full`.
```json
{ "date": "2026-11-28", "date_label": "Today",
  "days": [ { "date": "2026-11-28", "label": "Today" }, { "date": "2026-11-29", "label": "Tomorrow" }, { "date": "2026-11-30", "label": "Mon 30" } ],
  "periods": [
    { "name": "Morning",   "slots": [ { "time": "07:00", "label": "7:00", "available": false }, … ] },
    { "name": "Lunch",     "slots": [ { "time": "12:00", "label": "12:00", "available": true }, … ] },
    { "name": "Afternoon", "slots": [ { "time": "13:00", "label": "1:00", "available": true }, … ] } ] }
```

### `POST /orders`
```json
// request (Cart.orderItems() builds "items")
{ "items": [ { "sku": "LS-TAPSILOG", "qty": 1, "addons": ["LS-ADD-RICE"], "note": "no onions" },
             { "sku": "KK-ICED-COFFEE", "qty": 1 } ],
  "pickup_date": "2026-11-28", "pickup_time": "12:00",
  "payment_method": "gcash",                 // or "counter"
  "reservation_ref": "RSV-1042" }            // optional, dine-in table
// 201
{ "checkout": Checkout }
```
The server recalculates every price and checks stock in the ERP before saying yes. Errors:
- `409 sold_out`: `fields.sku` is the item. The tray was not charged, so remove the item or lower the quantity.
- `409 slot_unavailable` / `slot_full`: pick another pickup time.
- `409 stall_closed`, `409 not_available`, `422 invalid_addon`.
- `409 reservation_mismatch`: the table reservation isn't active, is for another day, or the pickup time doesn't fit it. Food for a table is picked up from **30 minutes before to 15 minutes after** the table time; once the student has checked in, until 15 minutes before the table time ends (`pickup_window` on the Reservation). The message says which times work, e.g. "Your table T-12 is at 12 PM, so pick up your food between 11:30 AM and 12:15 PM, or remove the table to order for takeout."

GCash orders stay `pending` until `POST /payments/{ref}/confirm`. **Counter orders are paid when picked up** (like cash on delivery): the stall can start cooking right away, and the order is marked paid (also in the ERP) when the stall completes it. Counter orders have **no service fee** (`service_fee: 0`). Unpaid GCash checkouts are cancelled automatically after 15 minutes (checked whenever orders are read, including the tracking page).

**Checkout** (also returned by `GET /checkouts/{ref}`):
```json
{ "ref": "CHK-10023", "payment_method": "gcash", "payment_status": "unpaid",      // unpaid | paid | cancelled
  "subtotal": 160, "service_fee": 5, "total": 165,
  "pickup_date": "2026-11-28", "pickup_time": "12:00", "pickup_label": "Today · 12:00",
  "table": { "code": "T-12", "ref": "RSV-1042", "window": "12:00 – 12:45" },     // or null
  "orders": [ { "ref": "KTN-90214", "id": 90214, "stall": { "id": "lolas-silog", "name": "Lola's Silog" },
                "counter": "Counter 2", "status": "pending", "status_label": "Awaiting payment", "subtotal": 100, "cancel_reason": null,
                "refund_due": false, "refund": null },
              { "ref": "KTN-90215", "stall": { "id": "kape-kanto", "name": "Kape Kanto" }, … } ],
  "items": [ { "sku": "LS-TAPSILOG", "name": "Tapsilog", "qty": 1, "unit_price": 85,
               "addons": [ { "name": "Extra rice", "price": 15 } ], "note": "no onions", "line_total": 100, "stall_name": "Lola's Silog" }, … ] }
```

### `POST /payments/{checkoutRef}/confirm`
`{ "result": "authorized" }` → `{ "checkout": Checkout }` with `payment_status: "paid"` and orders `paid`.
`{ "result": "cancelled" }` → the orders are cancelled and the stock goes back. The cart in the browser is kept.

Only orders that are still going ahead are charged: if one order of the checkout was cancelled first, the checkout `total` already excludes it.
Errors:
- `409 payment_expired`: more than 15 minutes have passed. The order was cancelled and nothing was charged.
- `409 checkout_cancelled`: every order in it was cancelled.
- `409 already_paid`: sent `cancelled` for a paid checkout.

### `GET /orders?status=active` (or `history`)
```json
{ "orders": [
  { "ref": "KTN-90214", "id": 90214, "checkout_ref": "CHK-10023", "stall": { "id": "lolas-silog", "name": "Lola's Silog" },
    "status": "preparing", "status_label": "Preparing", "progress": { "step": 3, "total": 5 },
    "pickup_date": "2026-11-28", "pickup_day": "Today", "pickup_time": "12:00", "table": "T-12",
    "total": 100, "items_count": 1, "items_text": "1× Tapsilog", "payment_method": "gcash",
    "placed_at": "2026-11-28T11:04:00+08:00", "pay_at_pickup": false,
    "refund_due": false, "refund": null } ] }
```
`status`:
- GCash: `pending` → `paid` → `preparing` → `ready` → `completed`
- Counter: `pending` → `preparing` → `ready` → `completed` (paid at that moment)
- `cancelled` (by the stall from `pending`, `paid` or `preparing`; by the student from `pending` or `paid`; or at any point before pickup if the ERP refuses the order later), or `unclaimed`: the food was ready but never picked up. A stall can close it 30 minutes after the pickup time, and anything still ready at the end of the pickup day closes by itself. No refund (the food was made), no loyalty points. If the student turns up later that day, the stall can still complete it (`unclaimed → completed`, pickup day only).

Counter orders have `pay_at_pickup: true` until they are paid, and their `progress.total` is 4 (placed, preparing, ready, paid and picked up) instead of 5. When the stall cancels an order, the 15-minute GCash payment window runs out, or the ERP refuses the order after it was placed (it was offline at the time), the student gets an email with the reason and the refund if one is owed. No email when they cancel it themselves, or when the order is refused while they are placing it (they see the error right away).

**Refunds.** When an order is cancelled after it was paid (by the student, the stall, or because the ERP ran out of stock), it gets a `refund`:
```json
"refund_due": true,
"refund": { "status": "due", "amount": 105, "refunded_at": null, "note": null,
            "text": "₱105 to be refunded by Lola's Silog" }
// after the stall marks it (POST /seller/refunds/{id}):
"refund": { "status": "refunded", "amount": 105, "refunded_at": "2026-11-28T13:10:00+08:00", "note": "GCash ref 1234",
            "text": "₱105 refunded on Nov 28, 1:10 PM" }
```
`refund` is `null` when nothing is owed (the order wasn't paid). The amount is the order's price, plus the ₱5 service fee when it is the **last** order of a paid GCash checkout to be cancelled, so a student whose whole checkout is cancelled gets back everything they paid. Counter orders never include the fee (the stall only collected the food price). `refund_due` is `true` only while the refund is still owed.
`status_label`: `Awaiting payment` / `Pay at pickup` / `Paid` / `Preparing` / `Ready` / `Done` / `Cancelled` / `Not picked up`.

### `GET /orders/{ref}` (tracking page, poll every 5 s)
An unpaid GCash order whose 15 minutes have passed is cancelled first, so the tracking page shows it as cancelled on its next refresh (`GET /checkouts/{ref}` does the same).
Counter orders not paid yet: placed → preparing → ready → **Paid and picked up** (`progress.total` 4). If the stall took the cash first (old Accept), the timeline has a separate "Paid at the counter" step and `progress.total` is 5. A not-picked-up order ends with an `unclaimed` step ("Not picked up").
Order summary plus:
```json
{ "headline": "Your food is cooking", "eta_text": "Ready in about 6 minutes", "counter": "Counter 2",
  "payment_status": "paid", "cancel_reason": null, "can_cancel": false,
  "items": [ … ],
  "timeline": [
    { "key": "placed",    "title": "Order placed",      "at": "11:04 AM", "sub": "11:04 AM",                 "done": true,  "current": false },
    { "key": "paid",      "title": "Payment confirmed", "at": "11:04 AM", "sub": "11:04 AM · GCash",         "done": true,  "current": false },
    { "key": "preparing", "title": "Preparing",         "at": "11:06 AM", "sub": "11:06 AM · Lola's Silog",  "done": true,  "current": true },
    { "key": "ready",     "title": "Ready for pickup",  "at": null,       "sub": null,                       "done": false, "current": false },
    { "key": "completed", "title": "Completed",         "at": null,       "sub": null,                       "done": false, "current": false } ] }
```
For a cancelled order, `eta_text` is the reason plus the refund text, and the timeline ends with `cancelled` and, if money is owed, a `refund` step ("Refund of ₱105 due", or "Refunded" once the stall marks it).

### `POST /orders/{ref}/cancel`
Allowed while `pending` or `paid` → `{ "order": OrderDetail }`. Later → `409 cannot_cancel`.

---

## Reservations

### `GET /tables/availability?date=2026-11-28&time=12:00&party=2`
All parameters are optional (default: today, the next slot, 2 people).
```json
{ "date": "2026-11-28", "time": "12:00", "end_time": "12:45", "party": 2,
  "days": [ { "date": "2026-11-28", "label": "Today" }, { "date": "2026-11-29", "label": "Tomorrow" }, … ],
  "slots": ["11:00", "11:30", "12:00", "12:30", "13:00", "13:30", "14:00", "14:30"],
  "slot_states": [ { "time": "11:00", "past": true }, … ],
  "tables": [ { "code": "T-12", "seats": 2, "row": 3, "col": 4, "status": "free", "fits": true,   // status: free | taken | blocked
                "fit_issue": null, "min_party": 1 } ],     // fit_issue: "too_small" | "too_big" | null
  "free_count": 31 }
```
A table **fits** when the party is between half its seats (rounded up) and all of them: a 2-seat table is for 1–2, 4 seats for 2–4, 6 seats for 3–6. So one person can't take a 6-seat table.

### `POST /reservations`
`{ "table": "T-12", "date": "2026-11-28", "time": "12:00", "party_size": 2 }` → `201 { "reservation": Reservation }`.
Errors: `409 table_taken`, `table_blocked`, `table_too_small`, `table_too_big` (party under half the seats), `already_booked` (you already have a table then), `daily_limit` (a student can hold **2 tables a day**; cancelled ones don't count, no-shows do), `slot_passed`.

**Reminder email** 30 minutes before the table time ("Your table is coming up", with the time it is held until). Bookings made less than 30 minutes ahead don't get one. It is sent when reservations are next read or the store console board refreshes (and by `api/cron.php` if cron is set up), so no extra job is needed.

**Reservation**
```json
{ "ref": "RSV-1042", "table": "T-12", "seats": 2, "date": "2026-11-28", "day_label": "Today",
  "time": "12:00", "end_time": "12:45", "window": "12:00 – 12:45", "party_size": 2,
  "status": "booked", "status_label": "Upcoming",                // booked | checked_in | completed | cancelled | released
  "detail": "2 people · Lawrence Bunzel Canteen",                // past ones: "Checked in · 45 min", "No-show · auto released"
  "hold_until": "12:10", "can_check_in": false, "can_cancel": true,
  "pickup_window": { "from": "11:30", "to": "12:15" },          // when food for this table can be picked up
  "orders": ["KTN-90214"] }                                      // active food orders for this table
```

### `GET /reservations` → `{ "upcoming": [Reservation], "past": [Reservation] }`
### `GET /reservations/{ref}` → `{ "reservation": Reservation }`
### `POST /reservations/{ref}/check-in`
Opens 15 minutes before the start time → `{ "reservation": … }`. Too early → `409 too_early`.
Known limitation: check-in is a button in the app, so it doesn't prove the student is at the table.
### `DELETE /reservations/{ref}` → `{ "reservation": …, "orders_now_takeout": ["KTN-90214"] }`
The reservation becomes `cancelled`. Food already ordered for the table is **not** cancelled: it becomes takeout with the same pickup time (`table` is `null` from then on), and its refs are in `orders_now_takeout`. The reservations page and the reservation details page warn the student before cancelling. A table can only be cancelled before its start time (`409 cannot_cancel` after). A table released as a no-show also stops showing on its food orders (they become takeout).

---

## Profile

### `GET /me`
```json
{ "user": { …User… },
  "stats": { "orders_this_term": 12, "active_orders": 1, "upcoming_reservations": 1 } }
```
### `PATCH /me`
Send any of `{ "name": "…", "email": "…", "notify_ready": false }` → `{ "user": … }`. Used by the **Pickup alerts** toggle on the Profile page.

## QR codes (external QR code API)

### `GET /qr?data=KTN-90214`
For any signed-in user. Returns a real QR code for a reference: order (`KTN-…`), checkout (`CHK-…`), reservation (`RSV-…`) or student ID.
```json
{ "data": "KTN-90214", "content": "https://kantina-g5.dcism.org/seller/scan.html?ref=KTN-90214",
  "image": "data:image/svg+xml;base64,PD94bWwg…", "cached": false }
```
- The first time, Kantina asks the **goQR.me QR code API** (`https://api.qrserver.com/v1/create-qr-code/?data=…&format=svg`) and keeps the picture in `kv_store`. After that it answers from its own copy (`"cached": true`).
- `content` is what's **inside** the QR. Order and checkout refs (`KTN-…`, `CHK-…`) become a **link to the store console's scan page** (`seller/scan.html?ref=…`, #112): the stall scans the student's QR and can hand the order over. Reservation refs and student IDs stay plain text.
- `data`: letters, digits and `-` only, max 40 → otherwise `422`.
- The QR API not answering (and no copy yet) → `502 qr_unavailable`; the pages then show the reference as text.
- Used on the receipt, tracking, reservation-confirmed and Profile → Show ID pages (`js/qr.js`).

## Feedback (Kantina CRM tickets)

### `POST /feedback`
```json
// request ("rating" and "order_ref" are optional; the order must be one of mine)
{ "category": "order_issue", "rating": 2, "message": "My rice was cold.", "order_ref": "KTN-90214" }
// 201
{ "feedback": Feedback }
```
`category`: `order_issue`, `complaint`, `suggestion` or `praise`. `message`: 3–2000 characters.
Saved together with an outbox message (`crm.ticket.create`) in one transaction, then sent to the CRM right away. If the CRM is offline, `ticket_no` is `null` and `status_label` is `"Sending…"` until the outbox delivers it.
Errors: `422 validation_error` (e.g. someone else's `order_ref`).

### `GET /feedback` → `{ "feedback": [Feedback] }` (newest first)

**Feedback**
```json
{ "id": 12, "ref": "FB-12", "order_ref": "KTN-90214", "stall": { "id": "lolas-silog", "name": "Lola's Silog" },
  "category": "order_issue", "category_label": "Problem with an order", "rating": 2, "message": "My rice was cold.",
  "status": "resolved", "status_label": "Answered",          // open = "Sent", in_progress = "Being looked at"
  "reply": "Sorry about that! …", "ticket_no": "TCK-0007", "created_at": "…", "updated_at": "…" }
```
The CRM's reply and status arrive with the `ticket.updated` webhook. A new reply also emails the student (`feedback_reply`).

---

## Store console (staff)

### `GET /seller/orders`
```json
{ "stall": { "id": "lolas-silog", "name": "Lola's Silog", "counter": "Counter 2" },
  "active_count": 6, "completed_today": 14,
  "orders": [
    { "id": 90214, "ref": "KTN-90214", "checkout_ref": "CHK-10016", "status": "preparing", "customer": "Ana R.",
      "items_text": "1× Tapsilog", "items": [ { "name": "Tapsilog", "qty": 1, "addons": ["Extra rice"], "note": "no onions" } ],
      "total": 100, "payment_method": "gcash", "paid": true,
      "pay_at_pickup": false, "collect": 0,                 // counter order not paid yet: true, and the amount to collect
      "can_accept": false, "can_start": false, "can_cancel": true,
      "can_mark_unclaimed": false, "unclaimed_from": null,  // ready orders: when "Not picked up" becomes allowed
      "is_today": true,
      "pickup_date": "2026-11-28", "pickup_day": "Today", "pickup_time": "11:30", "table": "T-12",
      "placed_at": "…", "status_changed_at": "…", "minutes_in_status": 3, "minutes_until_pickup": 12 } ] }
```
Includes orders completed today (`status: "completed"`) so the board can show them. Hide them if you don't need them.

### `PATCH /seller/orders/{id}/status`
| `status` | Button | Allowed from |
|---|---|---|
| `"preparing"` | **Start** | `paid`, or `pending` for a counter order (`can_start`) |
| `"ready"` | **Mark ready** (emails the student) | `preparing`: any order, in any order |
| `"completed"` | **Complete** / for an unpaid counter order **Paid and picked up**: also records the payment in Kantina and the ERP | `ready` |
| `"cancelled"` | **Cancel** (emails the student; a paid order gets a refund) | `pending`, `paid`, `preparing` (`can_cancel`) |
| `"unclaimed"` | **Not picked up** | `ready`, from 30 minutes after the pickup time (`can_mark_unclaimed`) |
| `"paid"` | **Accept** (old flow: take the cash first) | `pending` counter order (`can_accept`) |

Errors: wrong order of steps → `409 invalid_transition`; starting or accepting an unpaid GCash order → `409 awaiting_online_payment`; "Not picked up" too early → `409 too_early` (the message says from what time).

### `GET /seller/menu`
```json
{ "stall": { … }, "items": [
  { "sku": "LS-TAPSILOG", "name": "Tapsilog", "description": "…", "section": "Silog", "type": "menu",
    "price": 85, "stock": 23, "track_stock": true, "available": true, "sold_out": false, "published": true, "photo_url": "…" } ] }
```
### `POST /seller/menu`
`{ "name": "Bistek with rice", "price": 95, "stock": 10, "available": true, "description": "…", "section": "Ulam" }` → `201 { "item": … }`.
The SKU is generated by the ERP (e.g. `LS-BISTEK-WITH-RICE`).
### `PATCH /seller/menu/{sku}`
Any of `{ "price": 99, "stock": 12, "available": false, "name": "…", "description": "…", "section": "…" }` → `{ "item": … }`.
If the ERP is offline and the edit includes a price, stock, availability or name → `502`, and nothing is saved.

### `GET /seller/tables?date=2026-11-28`
```json
{ "date": "2026-11-28", "date_label": "Today", "days": [ … ], "slots": ["11:00", …, "14:30"],
  "tables": [ { "code": "T-12", "seats": 2, "row": 3, "col": 4,
                "slots": [ { "time": "12:00", "status": "booked", "label": "Ana R.", "reservation_ref": "RSV-1042", "reason": null },
                           { "time": "13:00", "status": "blocked", "label": null, "reservation_ref": null, "reason": "Cleaning" } ] } ],
  "no_shows": [ { "ref": "RSV-1031", "table": "T-03", "time": "11:00", "name": "Leo M." } ],
  "summary": { "free": 300, "booked": 12, "held": 1, "seated": 2, "blocked": 4 } }
```
Slot `status`:
- `free`
- `booked`: a future reservation
- `held`: its start time has passed and it's waiting for check-in (up to 10 minutes)
- `seated`: checked in
- `blocked`

### `POST /seller/tables/{code}/block`
`{ "date": "2026-11-28", "time": "12:00", "reason": "Cleaning" }` → `201`. If the slot is reserved → `409 slot_reserved`.
### `DELETE /seller/tables/{code}/block?date=2026-11-28&time=12:00` → `{ "unblocked": true }`

### `GET /seller/analytics?range=7`
```json
{ "stall": { … }, "range": 7, "from": "2026-11-22", "to": "2026-11-28", "source": "erp",
  "revenue": 20982, "orders": 172, "avg_ticket": 122,
  "by_day": [ { "date": "2026-11-22", "label": "Sat", "revenue": 3804, "orders": 31 }, … ],
  "by_channel": { "kantina": { "orders": 3, "revenue": 350 }, "walk_in": { "orders": 169, "revenue": 20632 } },
  "top_items": [ { "name": "Tapsilog", "qty": 67, "revenue": 5695 }, … ],
  "peak_hours": [ { "label": "12:00–13:00", "hour": 12, "orders": 44, "share": 26 }, … ] }
```
Numbers come from the ERP sales ledger (paid sales only), covering both Kantina app orders and walk-in counter sales.

### `GET /seller/stall`
Always the signed-in staff member's **own** stall: there is no stall id in the URL, so one stall can't read or change another.
```json
{ "stall": { "id": "lolas-silog", "name": "Lola's Silog", "description": "Classic Filipino silog plates…",
             "opens_at": "07:00", "closes_at": "18:00", "prep_minutes": 10,
             "temporarily_closed": false, "closed_note": null,
             "is_open": true, "status_text": "Open", "updated_at": "2026-12-01T17:45:00+08:00" } }
```
`is_open` and `status_text` are what students see right now (the same text as `GET /stalls/{id}`).

### `PATCH /seller/stall`
Any of these → `{ "stall": … }` (same shape as `GET`):

| Field | Rule |
|---|---|
| `description` | text, max 2000 (`""` or `null` clears it) |
| `opens_at`, `closes_at` | `HH:MM`; opening must be before closing |
| `prep_minutes` | whole number 1–120 |
| `temporarily_closed` | `true` / `false` |
| `closed_note` | text, max 80, e.g. `"Back tomorrow"` (`""` or `null` clears it) |

```json
{ "temporarily_closed": true, "closed_note": "Back tomorrow" }
```
- Closing before opening, prep time 0 or a note over 80 characters → `422 validation_error` with `fields`, e.g. `{ "closes_at": "Must be after the opening time (7 AM)." }`
- Reopening (`"temporarily_closed": false`) also clears the old note, unless a new one is sent.
- While the stall is closed, ordering from it gives `409 stall_closed`. New hours change which pickup times `GET /pickup-slots` offers.

### `GET /seller/refunds`
Cancelled paid orders of the signed-in stall: refunds still owed (oldest first) and the ones done in the last 30 days.
```json
{ "stall": { … }, "due_count": 1, "due_total": 105,
  "due": [ { "id": 90214, "ref": "KTN-90214", "checkout_ref": "CHK-10023", "customer": "Ana R.", "items_text": "1× Tapsilog",
             "payment_method": "gcash", "order_total": 100, "amount": 105, "includes_service_fee": true,
             "cancel_reason": "Cancelled by the student", "cancelled_at": "2026-11-28T11:20:00+08:00",
             "status": "due", "refunded_at": null, "note": null } ],
  "refunded": [ … same shape, "status": "refunded" … ] }
```

### `POST /seller/refunds/{id}`
The stall gave the money back (GCash or cash). `{ "note": "GCash ref 1234" }` (optional, max 120) → `{ "refund": … }` with `status: "refunded"`. The student then sees "Refunded" with the date.
- Another stall's order → `404 order_not_found`
- Nothing owed (not cancelled, or never paid) → `409 no_refund_due`; already marked → `409 already_refunded`
