-- Print Shop POS: database schema (version 1)
-- Works on MySQL 8 and MariaDB 10.6+.
-- Money is always stored as whole cents (LKR x 100) in BIGINT columns.

SET NAMES utf8mb4;

CREATE TABLE users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(50)  NOT NULL UNIQUE,
  full_name     VARCHAR(100) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('admin','cashier') NOT NULL DEFAULT 'cashier',
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Used to slow down password guessing.
CREATE TABLE login_attempts (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username     VARCHAR(50) NOT NULL,
  ip           VARCHAR(45) NOT NULL,
  success      TINYINT(1)  NOT NULL,
  attempted_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_attempt_user (username, attempted_at),
  INDEX idx_attempt_ip (ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Admin-editable settings (price list, shop details), stored as JSON.
CREATE TABLE settings (
  name       VARCHAR(50) PRIMARY KEY,
  value      JSON        NOT NULL,
  updated_at DATETIME    NULL,
  updated_by INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Gap-free running numbers for invoices and quotations.
CREATE TABLE sequences (
  name       VARCHAR(20) PRIMARY KEY,
  next_value INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_items (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sku             VARCHAR(50)  NULL UNIQUE,
  name            VARCHAR(150) NOT NULL,
  category        VARCHAR(50)  NOT NULL,
  unit            VARCHAR(20)  NOT NULL DEFAULT 'pcs',
  cost_cents      BIGINT       NOT NULL DEFAULT 0,
  price_cents     BIGINT       NOT NULL DEFAULT 0,
  quantity        INT          NOT NULL DEFAULT 0,
  low_stock_level INT          NOT NULL DEFAULT 0,
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every change to stock quantity is recorded here (never edited or deleted).
CREATE TABLE stock_movements (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  stock_item_id  INT UNSIGNED NOT NULL,
  change_qty     INT          NOT NULL,
  quantity_after INT          NOT NULL,
  reason         ENUM('purchase','sale','void','adjustment') NOT NULL,
  note           VARCHAR(255) NULL,
  document_id    INT UNSIGNED NULL,
  user_id        INT UNSIGNED NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_move_item (stock_item_id, created_at),
  CONSTRAINT fk_move_item FOREIGN KEY (stock_item_id) REFERENCES stock_items(id),
  CONSTRAINT fk_move_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Invoices and quotations share one table (type tells them apart).
-- Status: invoice = paid | unpaid | void ; quotation = open | converted
CREATE TABLE documents (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type           ENUM('invoice','quotation') NOT NULL,
  number         VARCHAR(20)  NOT NULL,
  status         ENUM('paid','unpaid','void','open','converted') NOT NULL,
  customer_name  VARCHAR(100) NULL,
  customer_phone VARCHAR(100) NULL,
  notes          VARCHAR(500) NULL,
  subtotal_cents BIGINT       NOT NULL,
  discount_cents BIGINT       NOT NULL DEFAULT 0,
  total_cents    BIGINT       NOT NULL,
  paid_cents     BIGINT       NOT NULL DEFAULT 0,
  tendered_cents BIGINT       NOT NULL DEFAULT 0,
  change_cents   BIGINT       NOT NULL DEFAULT 0,
  valid_until    DATE         NULL,
  quotation_id   INT UNSIGNED NULL,
  invoice_id     INT UNSIGNED NULL,
  void_reason    VARCHAR(255) NULL,
  voided_by      INT UNSIGNED NULL,
  voided_at      DATETIME     NULL,
  created_by     INT UNSIGNED NOT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_doc_number (type, number),
  INDEX idx_doc_type_date (type, created_at),
  CONSTRAINT fk_doc_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE document_lines (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id      INT UNSIGNED NOT NULL,
  line_no          SMALLINT UNSIGNED NOT NULL,
  kind             ENUM('print','card','lamination','item','custom') NOT NULL,
  category         VARCHAR(50)  NOT NULL,
  description      VARCHAR(255) NOT NULL,
  options          JSON         NULL,
  quantity         INT          NOT NULL,
  unit_price_cents BIGINT       NOT NULL,
  line_total_cents BIGINT       NOT NULL,
  stock_item_id    INT UNSIGNED NULL,
  INDEX idx_line_doc (document_id),
  CONSTRAINT fk_line_doc FOREIGN KEY (document_id) REFERENCES documents(id),
  CONSTRAINT fk_line_item FOREIGN KEY (stock_item_id) REFERENCES stock_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Money actually received against an invoice (never more than what is owed).
CREATE TABLE payments (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id  INT UNSIGNED NOT NULL,
  amount_cents BIGINT       NOT NULL,
  method       ENUM('cash','card','bank') NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_pay_date (created_at),
  CONSTRAINT fk_pay_doc FOREIGN KEY (document_id) REFERENCES documents(id),
  CONSTRAINT fk_pay_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who did what, when. Never edited or deleted by the app.
CREATE TABLE audit_log (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NULL,
  action     VARCHAR(50)  NOT NULL,
  entity     VARCHAR(30)  NULL,
  entity_id  INT UNSIGNED NULL,
  details    JSON         NULL,
  ip         VARCHAR(45)  NULL,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO sequences (name, next_value) VALUES ('invoice', 1), ('quotation', 1);
