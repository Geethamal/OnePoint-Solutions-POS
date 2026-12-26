-- Lets an admin enter old (paper / PDF) invoices and quotations with their original number and date.
-- entered_at = when it was typed into the system; NULL for bills made in the system as normal.
-- created_at holds the bill's own date for these. Run after 004_total_price.sql.
ALTER TABLE documents
  ADD COLUMN entered_at DATETIME NULL AFTER created_at;
