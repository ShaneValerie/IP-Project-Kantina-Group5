-- Upgrade an existing `kantina` database for refunds (#87) and table reminders (#90)
-- without wiping its data. Only needed if you installed before this change;
-- a fresh `php database/install.php` already has these columns.
--
--   phpMyAdmin: select the `kantina` database → Import → this file
--   terminal:   mysql -u root kantina < database/upgrades/2026-12-01-refunds-reminders.sql

ALTER TABLE orders
  ADD COLUMN refund_amount DECIMAL(10,2) NULL AFTER cancelled_at,
  ADD COLUMN refunded_at   DATETIME      NULL AFTER refund_amount,
  ADD COLUMN refunded_by   INT UNSIGNED  NULL AFTER refunded_at,
  ADD COLUMN refund_note   VARCHAR(120)  NULL AFTER refunded_by;

ALTER TABLE reservations
  ADD COLUMN reminded_at DATETIME NULL AFTER released_at;

-- Paid orders cancelled before this change: they are owed their order price
-- (their old reason text ended with "· ₱… to be refunded"; that part is removed).
UPDATE orders
   SET refund_amount = subtotal,
       cancel_reason = TRIM(SUBSTRING_INDEX(cancel_reason, ' · ₱', 1))
 WHERE status = 'cancelled' AND paid_at IS NOT NULL AND refund_amount IS NULL;
