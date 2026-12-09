-- 1,200 made-up filament colors, so the tests can check paging (500 per page) and filters.
-- Roughly half have no hex code and two thirds have no SKU, like real catalog data.
USE sf_odata_sample;

CREATE TEMPORARY TABLE digits (d TINYINT NOT NULL);
INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9);

INSERT IGNORE INTO sf_odata_sample.colors (id, material_profile_id, name, hex, sku)
SELECT i,
       1 + (i % 12),
       CONCAT(ELT(1 + (i % 8), 'Blue', 'Red', 'Green', 'Black', 'White', 'Yellow', 'Orange', 'Grey'), ' ', i),
       IF(i % 2 = 0, CONCAT('#', LPAD(HEX((i * 2654435) % 16777216), 6, '0')), NULL),
       IF(i % 3 = 0, CONCAT('SKU-', LPAD(i, 5, '0')), NULL)
FROM (
  SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 1 AS i
  FROM digits a, digits b, digits c, digits e
) nums
WHERE i <= 1200;

DROP TEMPORARY TABLE digits;
