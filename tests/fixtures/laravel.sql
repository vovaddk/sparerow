-- A small shop with every kind of link: CASCADE, SET NULL, RESTRICT, polymorphic, and one with no foreign key at all.
CREATE TABLE customers (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  parent_id bigint unsigned NULL,
  name varchar(100) NOT NULL,
  email varchar(100) NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  updated_at timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT customers_parent FOREIGN KEY (parent_id) REFERENCES customers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE orders (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id bigint unsigned NOT NULL,
  number varchar(20) NOT NULL UNIQUE,
  total decimal(10,2) NOT NULL,
  CONSTRAINT orders_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE order_items (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id bigint unsigned NOT NULL,
  title varchar(100) NOT NULL,
  CONSTRAINT items_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE tasks (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id bigint unsigned NULL,
  title varchar(100) NOT NULL,
  CONSTRAINT tasks_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE invoices (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id bigint unsigned NOT NULL,
  number varchar(20) NOT NULL,
  CONSTRAINT invoices_customer FOREIGN KEY (customer_id) REFERENCES customers (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE visits (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id bigint unsigned NOT NULL,
  page varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE notes (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  notable_type varchar(100) NOT NULL,
  notable_id bigint unsigned NOT NULL,
  body text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE posts (
  id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  locale varchar(5) NOT NULL,
  title varchar(100) NULL,
  body text NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE oddities (
  id binary(16) NOT NULL PRIMARY KEY,
  flags bit(12) NULL,
  ratio float NULL,
  exact double NULL,
  price decimal(12,4) NULL,
  day date NULL,
  moment timestamp(6) NULL,
  raw longblob NULL,
  settings json NULL,
  kind enum('a','b') NULL,
  latin varchar(50) CHARACTER SET latin1 NULL,
  words text NULL,
  size int GENERATED ALWAYS AS (length(words)) STORED,
  FULLTEXT KEY words (words)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE audit (id int NOT NULL AUTO_INCREMENT PRIMARY KEY, message varchar(100) NOT NULL) ENGINE=InnoDB;
CREATE TABLE old_log (id int NOT NULL AUTO_INCREMENT PRIMARY KEY, message varchar(100) NOT NULL) ENGINE=MyISAM;
CREATE TABLE no_key (message varchar(100) NOT NULL) ENGINE=InnoDB;

INSERT INTO customers (id, parent_id, name, email, status, updated_at) VALUES
  (1, NULL, 'Andrii', 'a@example.test', 'active', '2026-01-01 10:00:00'),
  (2, NULL, 'Bohdan', 'b@example.test', 'closed', '2026-01-01 10:00:00'),
  (3, 2, 'Bohdan branch', NULL, 'closed', '2026-01-01 10:00:00'),
  (4, 3, 'Bohdan sub-branch', NULL, 'closed', '2026-01-01 10:00:00'),
  (5, NULL, 'Daryna', 'd@example.test', 'closed', '2026-01-01 10:00:00');
INSERT INTO orders VALUES (1, 1, 'A-1', 10.00), (2, 2, 'A-2', 20.50), (3, 2, 'A-3', 30.00), (4, 3, 'A-4', 5.10);
INSERT INTO order_items VALUES (1, 1, 'Cup'), (2, 2, 'Plate'), (3, 3, 'Fork'), (4, 4, 'Spoon');
INSERT INTO tasks VALUES (1, 1, 'Call'), (2, 2, 'Write'), (3, NULL, 'Clean up');
INSERT INTO invoices VALUES (1, 5, 'I-1');
INSERT INTO visits VALUES (1, 1, '/'), (2, 2, '/shop'), (3, 2, '/cart');
INSERT INTO notes VALUES (1, 'App\\Models\\Customer', 2, 'Prefers mail'), (2, 'App\\Models\\Order', 2, 'Late');
INSERT INTO posts VALUES (1, 'en', 'Hosting', 'Text'), (2, 'uk', 'Hosting', 'Текст'), (3, 'en', 'Hosting', 'Text'),
  (4, 'uk', 'Мій кит', 'Same'), (5, 'uk', 'Мій кіт', 'Same'), (6, 'en', 'cafe', 'Same'), (7, 'en', 'Café', 'Same'), (8, 'en', NULL, 'One'), (9, 'en', NULL, 'One');
INSERT INTO oddities (id, flags, ratio, exact, price, day, moment, raw, settings, kind, latin, words) VALUES
  (UNHEX('00112233445566778899AABBCCDDEEFF'), b'100000000101', 0.1, 0.1, 12.3400, '2026-12-28', '2026-10-25 01:30:00.123456', UNHEX('00FF27225C0A'), '{"a": [1, 2.50, "é"]}', 'b', 'café', 'It''s "quoted" \\ 🚧'),
  (UNHEX('FF112233445566778899AABBCCDDEEFF'), NULL, 16777216, 1e300, NULL, NULL, NULL, '', NULL, NULL, '', ''),
  (UNHEX('27000000000000000000000000000000'), b'0', -1.5e-7, 123456789.123456789, -0.0001, '1000-01-01', '2026-03-29 03:30:00', NULL, '[]', 'a', NULL, NULL);
