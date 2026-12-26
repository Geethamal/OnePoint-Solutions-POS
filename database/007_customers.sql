-- Customers: one row per phone number, so a customer's bills can be looked up and their details filled in.
-- phone_key = the first phone number with spaces/+94 removed, last 9 digits (0771234567, 077 123 4567 and
-- +94 77 123 4567 all give 771234567). Each bill still keeps its own copy of the name, phone and address it was
-- printed with; customer_id only links it to the customer.
-- Only adds a table and two empty columns: existing bills are not changed. Run after 006_payment_undo.sql.
CREATE TABLE customers (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  phone_key  VARCHAR(9)   NOT NULL,
  phone      VARCHAR(100) NOT NULL,
  name       VARCHAR(100) NULL,
  address    VARCHAR(250) NULL,
  notes      VARCHAR(500) NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NULL,
  UNIQUE KEY uq_customer_phone (phone_key),
  INDEX idx_customer_name (name),
  CONSTRAINT fk_customer_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE documents
  ADD COLUMN customer_address VARCHAR(250) NULL AFTER customer_phone,
  ADD COLUMN customer_id INT UNSIGNED NULL AFTER customer_address,
  ADD INDEX idx_doc_customer (customer_id),
  ADD CONSTRAINT fk_doc_customer FOREIGN KEY (customer_id) REFERENCES customers(id);
