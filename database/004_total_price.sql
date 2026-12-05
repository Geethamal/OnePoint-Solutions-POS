-- Lets staff type the total for a line instead of the price each, and hide the unit price on the printed bill.
-- Run after 003_leaflets.sql.
ALTER TABLE document_lines
  ADD COLUMN price_by ENUM('unit','total') NOT NULL DEFAULT 'unit' AFTER unit_price_cents,
  ADD COLUMN show_unit_price TINYINT(1) NOT NULL DEFAULT 1 AFTER price_by;
