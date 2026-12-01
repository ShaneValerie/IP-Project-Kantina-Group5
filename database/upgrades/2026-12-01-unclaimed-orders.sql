-- Upgrade an existing `kantina` database for "not picked up" orders (#88)
-- without wiping its data. Only needed if you installed before this change;
-- a fresh `php database/install.php` already has it.
--
--   phpMyAdmin: select the `kantina` database → Import → this file
--   terminal:   mysql -u root kantina < database/upgrades/2026-12-01-unclaimed-orders.sql

ALTER TABLE orders
  MODIFY status ENUM('pending','paid','preparing','ready','completed','cancelled','unclaimed') NOT NULL DEFAULT 'pending';

-- Finding uncollected orders quickly (Orders::closeUnclaimed).
ALTER TABLE orders ADD KEY idx_orders_status_date (status, pickup_date);

-- Counter orders no longer have a service fee: unpaid ones placed before this change drop it.
UPDATE checkouts SET service_fee = 0, total = subtotal
 WHERE payment_method = 'counter' AND payment_status = 'unpaid';
