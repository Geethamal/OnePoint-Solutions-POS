-- Expenses (money the shop spends). Run after 001_schema.sql.
-- Amount is what was actually paid for the line (in cents). Unit price is optional, for reference.
-- Never deleted: a mistake is voided with a reason.

SET NAMES utf8mb4;

CREATE TABLE expenses (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  expense_date     DATE          NOT NULL,
  item             VARCHAR(150)  NOT NULL,
  category         VARCHAR(50)   NOT NULL,
  quantity         DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price_cents BIGINT        NULL,
  amount_cents     BIGINT        NOT NULL,
  description      VARCHAR(255)  NULL,
  payment_method   ENUM('cash','card','bank') NULL,
  status           ENUM('active','void') NOT NULL DEFAULT 'active',
  void_reason      VARCHAR(255)  NULL,
  voided_by        INT UNSIGNED  NULL,
  voided_at        DATETIME      NULL,
  created_by       INT UNSIGNED  NOT NULL,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_expense_date (expense_date),
  CONSTRAINT fk_expense_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
