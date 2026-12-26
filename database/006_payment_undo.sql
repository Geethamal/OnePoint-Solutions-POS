-- Lets an admin undo a payment recorded by mistake (e.g. "mark as unpaid").
-- The payment row is kept (financial records are never deleted); an undone payment no longer counts
-- in the invoice's paid amount or in the reports. Run after 005_old_documents.sql.
ALTER TABLE payments
  ADD COLUMN undone_at   DATETIME     NULL AFTER created_at,
  ADD COLUMN undone_by   INT UNSIGNED NULL AFTER undone_at,
  ADD COLUMN undo_reason VARCHAR(255) NULL AFTER undone_by;
