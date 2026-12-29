-- The WordPress core tables that matter here, as WordPress creates them, plus the WPML table.
CREATE TABLE wp_posts (
  ID bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_author bigint(20) unsigned NOT NULL DEFAULT 0,
  post_date datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  post_date_gmt datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  post_content longtext NOT NULL,
  post_title text NOT NULL,
  post_excerpt text NOT NULL,
  post_status varchar(20) NOT NULL DEFAULT 'publish',
  post_name varchar(200) NOT NULL DEFAULT '',
  post_modified datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  post_parent bigint(20) unsigned NOT NULL DEFAULT 0,
  guid varchar(255) NOT NULL DEFAULT '',
  post_type varchar(20) NOT NULL DEFAULT 'post',
  PRIMARY KEY (ID), KEY post_name (post_name(191)), KEY type_status_date (post_type, post_status, post_date, ID), KEY post_parent (post_parent)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_postmeta (
  meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  meta_key varchar(255) DEFAULT NULL,
  meta_value longtext,
  PRIMARY KEY (meta_id), KEY post_id (post_id), KEY meta_key (meta_key(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_comments (
  comment_ID bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  comment_post_ID bigint(20) unsigned NOT NULL DEFAULT 0,
  comment_author tinytext NOT NULL,
  comment_author_email varchar(100) NOT NULL DEFAULT '',
  comment_content text NOT NULL,
  comment_approved varchar(20) NOT NULL DEFAULT '1',
  comment_type varchar(20) NOT NULL DEFAULT 'comment',
  comment_parent bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (comment_ID), KEY comment_post_ID (comment_post_ID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_commentmeta (
  meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  comment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  meta_key varchar(255) DEFAULT NULL,
  meta_value longtext,
  PRIMARY KEY (meta_id), KEY comment_id (comment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_terms (
  term_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(200) NOT NULL DEFAULT '',
  slug varchar(200) NOT NULL DEFAULT '',
  PRIMARY KEY (term_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_term_taxonomy (
  term_taxonomy_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  term_id bigint(20) unsigned NOT NULL DEFAULT 0,
  taxonomy varchar(32) NOT NULL DEFAULT '',
  description longtext NOT NULL,
  parent bigint(20) unsigned NOT NULL DEFAULT 0,
  count bigint(20) NOT NULL DEFAULT 0,
  PRIMARY KEY (term_taxonomy_id), UNIQUE KEY term_id_taxonomy (term_id, taxonomy)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_term_relationships (
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  term_taxonomy_id bigint(20) unsigned NOT NULL DEFAULT 0,
  term_order int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (object_id, term_taxonomy_id), KEY term_taxonomy_id (term_taxonomy_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_options (
  option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  option_name varchar(191) NOT NULL DEFAULT '',
  option_value longtext NOT NULL,
  PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE wp_icl_translations (
  translation_id bigint(20) NOT NULL AUTO_INCREMENT,
  element_type varchar(60) NOT NULL DEFAULT 'post_post',
  element_id bigint(20) DEFAULT NULL,
  trid bigint(20) NOT NULL,
  language_code varchar(7) NOT NULL,
  source_language_code varchar(7) DEFAULT NULL,
  PRIMARY KEY (translation_id), UNIQUE KEY el_type_id (element_type, element_id), UNIQUE KEY trid_lang (trid, language_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;

INSERT INTO wp_options (option_name, option_value) VALUES
  ('siteurl', 'http://old.example'),
  ('widget_links', 'a:1:{s:3:"url";s:23:"http://old.example/shop";}');
INSERT INTO wp_terms VALUES (1, 'News', 'news');
INSERT INTO wp_term_taxonomy VALUES (1, 1, 'category', '', 0, 12);

-- 1 to 6 in English and 11 to 16 in Ukrainian: three titles are the same in both languages.
-- 21 to 23 are real duplicates of 1 to 3, made by a second import.
INSERT INTO wp_posts (ID, post_date, post_title, post_content, post_excerpt, post_name, guid, post_type) VALUES
  (1, '2026-01-01 10:00:00', 'WooCommerce', 'Shop text', '', 'woocommerce', 'http://old.example/?p=1', 'post'),
  (2, '2026-01-02 10:00:00', 'Laravel', 'Framework text', '', 'laravel', 'http://old.example/?p=2', 'post'),
  (3, '2026-01-03 10:00:00', 'Docker', 'Container text', '', 'docker', 'http://old.example/?p=3', 'post'),
  (4, '2026-01-04 10:00:00', 'Prices', 'Price text', '', 'prices', 'http://old.example/?p=4', 'post'),
  (5, '2026-01-05 10:00:00', 'Contacts', 'Contact text', '', 'contacts', 'http://old.example/?p=5', 'post'),
  (6, '2026-01-06 10:00:00', 'About', 'About text', '', 'about', 'http://old.example/?p=6', 'post'),
  (11, '2026-01-01 10:00:00', 'WooCommerce', 'Текст про магазин', '', 'woocommerce-uk', 'http://old.example/?p=11', 'post'),
  (12, '2026-01-02 10:00:00', 'Laravel', 'Текст про фреймворк', '', 'laravel-uk', 'http://old.example/?p=12', 'post'),
  (13, '2026-01-03 10:00:00', 'Docker', 'Текст про контейнери', '', 'docker-uk', 'http://old.example/?p=13', 'post'),
  (14, '2026-01-04 10:00:00', 'Ціни', 'Текст про ціни', '', 'prices-uk', 'http://old.example/?p=14', 'post'),
  (15, '2026-01-05 10:00:00', 'Контакти', 'Текст контактів', '', 'contacts-uk', 'http://old.example/?p=15', 'post'),
  (16, '2026-01-06 10:00:00', 'Про нас', 'Текст про нас', '', 'about-uk', 'http://old.example/?p=16', 'post'),
  (21, '2026-02-01 10:00:00', 'WooCommerce', 'Shop text', '', 'woocommerce-2', 'http://old.example/?p=21', 'post'),
  (22, '2026-02-01 10:00:00', 'Laravel', 'Framework text', '', 'laravel-2', 'http://old.example/?p=22', 'post'),
  (23, '2026-02-01 10:00:00', 'Docker', 'Container text', '', 'docker-2', 'http://old.example/?p=23', 'post');
-- An image attached to duplicate 21, still used by the post that stays, and a draft without dates.
INSERT INTO wp_posts (ID, post_title, post_content, post_excerpt, post_name, post_parent, post_type, post_status) VALUES
  (31, 'shop.png', '', '', 'shop-png', 21, 'attachment', 'inherit'),
  (32, 'Draft', 'Not ready 🚧', '', '', 0, 'post', 'draft');
INSERT INTO wp_icl_translations (element_type, element_id, trid, language_code, source_language_code)
  SELECT 'post_post', ID, ID, 'en', NULL FROM wp_posts WHERE ID BETWEEN 1 AND 6 OR ID BETWEEN 21 AND 23;
INSERT INTO wp_icl_translations (element_type, element_id, trid, language_code, source_language_code)
  SELECT 'post_post', ID, ID - 10, 'uk', 'en' FROM wp_posts WHERE ID BETWEEN 11 AND 16;
INSERT INTO wp_postmeta (post_id, meta_key, meta_value)
  SELECT ID, '_edit_last', '1' FROM wp_posts WHERE post_type = 'post';
INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES
  (1, '_thumbnail_id', '31'),
  (1, 'gallery', 'a:1:{i:0;s:26:"http://old.example/one.png";}'),
  (2, 'note', 'See http://old.example/docs');
INSERT INTO wp_term_relationships SELECT ID, 1, 0 FROM wp_posts WHERE post_type = 'post' AND ID <> 32;
INSERT INTO wp_comments (comment_ID, comment_post_ID, comment_author, comment_author_email, comment_content) VALUES
  (1, 1, 'Olena', 'olena@example.test', 'Thanks'), (2, 21, 'Ivan', 'ivan@example.test', 'A comment on the duplicate');
INSERT INTO wp_commentmeta (comment_id, meta_key, meta_value) VALUES (2, 'rating', '5');
