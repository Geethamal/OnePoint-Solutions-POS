-- Adds the "leaflet" line type to invoices and quotations. Run after 002_expenses.sql.
ALTER TABLE document_lines
  MODIFY kind ENUM('print','card','lamination','leaflet','item','custom') NOT NULL;
