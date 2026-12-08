\echo 'WITHOUT INDEX SCANS: '
BEGIN;

SET LOCAL enable_indexscan = off;
SET LOCAL enable_indexonlyscan = off;
SET LOCAL enable_bitmapscan = off;

EXPLAIN (ANALYZE, BUFFERS)
SELECT *
FROM products
ORDER BY created_at DESC, id DESC
LIMIT 20;

ROLLBACK;

\echo 'WITH NORMAL INDEX SCANS: '

EXPLAIN (ANALYZE, BUFFERS)
SELECT *
FROM products
ORDER BY created_at DESC, id DESC
LIMIT 20;

\echo 'END OF TESTS'