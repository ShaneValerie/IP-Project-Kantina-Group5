-- Upgrade an existing `kantina` database for "not picked up" orders (#88)
-- without wiping its data. Only needed if you installed before this change;
-- a fresh `php database/install.php` already has it.
--
--   phpMyAdmin: select the `kantina` database → Import → this file
--   terminal:   mysql -u root kantina < database/upgrades/2026-12-01-unclaimed-orders.sql

ALTER TABLE orders
  MODIFY status ENUM('pending','paid','preparing','ready','completed','cancelled','unclaimed') NOT NULL DEFAULT 'pending';
