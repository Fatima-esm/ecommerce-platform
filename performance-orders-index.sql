\echo
\echo 'TEST 1: without index scans'

BEGIN;

SET LOCAL enable_indexscan = off;
SET LOCAL enable_indexonlyscan = off;
SET LOCAL enable_bitmapscan = off;

EXPLAIN (ANALYZE, BUFFERS)
SELECT *
FROM orders
WHERE user_id = 10
ORDER BY created_at DESC
LIMIT 10;

ROLLBACK;

\echo
\echo 'TEST 2: With normal index scans'

EXPLAIN (ANALYZE, BUFFERS)
SELECT *
FROM orders
WHERE user_id = 10
ORDER BY created_at DESC
LIMIT 10;

\echo
\echo 'end of tests'
