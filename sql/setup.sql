CREATE DATABASE IF NOT EXISTS sf_odata_sample CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sf_odata_sample.colors (
  id                  INT UNSIGNED NOT NULL PRIMARY KEY,
  material_profile_id INT UNSIGNED NOT NULL,
  name                VARCHAR(100) NOT NULL,
  hex                 CHAR(7) NULL,
  sku                 VARCHAR(100) NULL,
  product_url         VARCHAR(500) NULL,
  photo_url           VARCHAR(255) NULL,
  last_modified       TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
