# E-Commerce Platform

A containerized e-commerce platform built with Laravel 12, Spring Boot, gRPC, PostgreSQL, Redis, RabbitMQ, Nginx, and Prometheus/Grafana.

## 1. Prerequisites

- Docker Desktop
- Git
- Java 17+ and Maven (for local inventory-service development)
- Apache JMeter (for load testing)

## 2. Clone and Start

```powershell
git clone https://github.com/Fatima-esm/ecommerce-platform.git
cd ecommerce-platform
```

Create the Laravel environment file if it does not exist:

```powershell
Copy-Item laravel-app/.env.example laravel-app/.env
```

Validate Docker Compose configuration:

```powershell
docker compose config -q
```

Build and start the services:

```powershell
docker compose up -d --build
```

Check running containers:

```powershell
docker compose ps
```

Check initialization logs:

```powershell
docker compose logs laravel-init
```

**Application:** http://localhost:8088

## 3. Services and Ports

| Service | Port |
|---|---:|
| Nginx / Laravel API | 8088 |
| PostgreSQL Primary | 5432 |
| Inventory PostgreSQL | 5433 |
| RabbitMQ Management | 15672 |
| Soketi WebSocket | 6001 |
| Soketi Metrics | 9601 |
| Adminer | 8089 |
| Prometheus | 9091 |
| Grafana | 3000 |
| Loki | 3100 |
| Grafana Alloy | 12345 |

## 4. PostgreSQL Replication

Start the read replica:

```powershell
docker compose up -d laravel-db-replica
```

Check replica logs:

```powershell
docker compose logs --tail=100 laravel-db-replica
```

### Check the primary

```powershell
docker compose exec laravel-db psql -U shop -d shop
```

Run:

```sql
SELECT pg_is_in_recovery();
SHOW wal_level;

SELECT application_name, state, sync_state
FROM pg_stat_replication;
```

Expected:
- `pg_is_in_recovery()` = `false`
- Replication state = `streaming`

### Check the replica

```powershell
docker compose exec laravel-db-replica psql -U shop -d shop
```

Run:

```sql
SELECT pg_is_in_recovery();
SHOW transaction_read_only;

SELECT status, sender_host
FROM pg_stat_wal_receiver;
```

Expected:
- `pg_is_in_recovery()` = `true`
- `transaction_read_only` = `on`
- WAL receiver status = `streaming`

### Test replication

On the primary:

```sql
CREATE TABLE replication_probe (
    id BIGSERIAL PRIMARY KEY,
    message TEXT
);

INSERT INTO replication_probe (message)
VALUES ('Replication test');
```

On the replica:

```sql
SELECT * FROM replication_probe;
```

The inserted record should appear on the replica.

Clean up on the primary:

```sql
DROP TABLE replication_probe;
```

### Test replica restart

```powershell
docker compose restart laravel-db-replica
docker compose logs --tail=100 laravel-db-replica
```

Repeat the replica checks and confirm that the WAL receiver returns to `streaming`.

## 5. Laravel Read/Write Database Routing

Open Tinker:

```powershell
docker compose exec laravel php artisan tinker
```

Check configured database hosts:

```php
config('database.connections.pgsql.read.host');
config('database.connections.pgsql.write.host');
config('database.connections.pgsql.sticky');
```

Check the read connection:

```php
DB::selectOne("SELECT pg_is_in_recovery() AS is_replica");
```

Expected when routed to the replica:

```text
is_replica = true
```

Check the write connection:

```php
DB::selectFromWriteConnection(
    "SELECT pg_is_in_recovery() AS is_replica"
);
```

Expected:

```text
is_replica = false
```

`sticky` keeps subsequent reads on the write connection after a write within the same request.

## 6. Database Indexes

Connect to the primary:

```powershell
docker compose exec laravel-db psql -U shop -d shop
```

List all indexes:

```sql
SELECT tablename, indexname, indexdef
FROM pg_indexes
WHERE schemaname = 'public'
ORDER BY tablename, indexname;
```

Inspect product indexes:

```sql
SELECT indexname, indexdef
FROM pg_indexes
WHERE tablename = 'products';
```

Check index usage:

```sql
SELECT
    relname AS table_name,
    indexrelname AS index_name,
    idx_scan,
    idx_tup_read,
    idx_tup_fetch
FROM pg_stat_user_indexes
ORDER BY idx_scan DESC;
```

Analyze product queries:

```sql
EXPLAIN (ANALYZE, BUFFERS)
SELECT *
FROM products
WHERE category = 'Electronics';
```

Analyze product name search:

```sql
EXPLAIN (ANALYZE, BUFFERS)
SELECT *
FROM products
WHERE name ILIKE '%phone%';
```

Refresh query planner statistics:

```sql
ANALYZE products;
```

Compare execution time and scan type before and after any index changes.

## 7. Redis Cache

Check Redis:

```powershell
docker compose exec redis redis-cli PING
```

Expected:

```text
PONG
```

Inspect Redis statistics:

```powershell
docker compose exec redis redis-cli INFO keyspace
```

Inspect product cache keys:

```powershell
docker compose exec redis redis-cli SCAN 0 MATCH "*products*" COUNT 100
```

Open Laravel Tinker:

```powershell
docker compose exec laravel php artisan tinker
```

Check cache configuration:

```php
config('cache.default');
```

Test shared cache:

```php
Cache::tags(['products'])->put(
    'diagnostic:products-cache-test',
    'redis-works',
    60
);

Cache::tags(['products'])->get(
    'diagnostic:products-cache-test'
);
```

Expected:

```text
redis-works
```

### Test cache across Laravel replicas

Write from one replica:

```php
Cache::put('replica-test', 'shared-value', 120);
```

Read from another replica:

```php
Cache::get('replica-test');
```

Expected:

```text
shared-value
```

Repeat with the third replica to verify shared Redis storage.

## 8. Inventory gRPC Service

Build locally:

```powershell
cd inventory-service
mvn clean compile
```

Expected:

```text
BUILD SUCCESS
```

Generated source directories:

```text
target/generated-sources/protobuf/java
target/generated-sources/protobuf/grpc-java
```

Return to the project root and rebuild the service:

```powershell
cd ..
docker compose up -d --build inventory
```

Inspect logs:

```powershell
docker compose logs -f inventory
```

The inventory service listens on internal gRPC port `9090`.

## 9. RabbitMQ and Workers

Open RabbitMQ Management:

http://localhost:15672

Check worker containers:

```powershell
docker compose ps worker
```

Inspect worker logs:

```powershell
docker compose logs --tail=100 worker
```

Follow worker activity:

```powershell
docker compose logs -f worker
```

Trigger an operation that dispatches an email or broadcast job, then verify that the workers process the queued jobs.

## 10. Soketi and Real-Time Events

WebSocket endpoint:

http://localhost:6001

Metrics endpoint:

http://localhost:9601

Inspect logs:

```powershell
docker compose logs -f soketi
```

Test:
1. Open a customer session.
2. Open an administrator session separately.
3. Subscribe to the relevant private channels.
4. Create or update an order.
5. Verify that authorized clients receive the event.

## 11. Prometheus and Grafana

Open Prometheus:

http://localhost:9091

Check scrape targets:

http://localhost:9091/targets

All configured healthy targets should show `UP`.

Open Grafana:

http://localhost:3000

Prometheus data source:

```text
http://prometheus:9090
```

Loki data source:

```text
http://loki:3100
```

Check monitoring logs:

```powershell
docker compose logs --tail=100 prometheus
docker compose logs --tail=100 grafana
docker compose logs --tail=100 loki
docker compose logs --tail=100 alloy
```

Check Loki readiness:

```powershell
docker compose exec loki wget -qO- http://localhost:3100/ready
```

Alloy interface:

http://localhost:12345

## 12. Laravel Metrics Endpoint

The application exposes `/api/metrics` for Prometheus scraping.

Check the endpoint through the public Nginx entry point:

```powershell
curl.exe -i http://localhost:8088/api/metrics
```

The public route should be blocked by the Nginx configuration. Prometheus scrapes the Laravel containers directly through the internal Docker network.

## 13. ETag Conditional Requests

First request:

```powershell
curl.exe -i http://localhost:8088/api/v1/products
```

Copy the returned `ETag` value.

Create a header file:

```powershell
$hash = 'YOUR_ETAG_VALUE'

Set-Content -Path .\etag-header.txt `
    -Value "If-None-Match: `"$hash`"" `
    -NoNewline
```

Send the conditional request:

```powershell
curl.exe -i -H "@etag-header.txt" `
    http://localhost:8088/api/v1/products
```

Expected:
- Matching ETag: `304 Not Modified`
- Different ETag: `200 OK`

## 14. Load Testing with Apache JMeter

Test endpoint:

```text
GET http://localhost:8088/api/v1/products
```

Suggested test configuration:

- Thread Group: configure virtual users.
- Ramp-up: configure gradual user arrival.
- Loop Count or Duration: define the test period.
- HTTP Request: `GET /api/v1/products`.
- Listener: Summary Report or Aggregate Report.

Record:

- Average response time.
- Median response time.
- 90th, 95th, and 99th percentiles.
- Throughput.
- Error percentage.

Monitor container resources during the test:

```powershell
docker stats
```

Compare results before and after performance optimizations using the same workload.

## 15. Useful Docker Commands

Check services:

```powershell
docker compose ps
```

Start services:

```powershell
docker compose up -d
```

Rebuild services:

```powershell
docker compose up -d --build
```

Restart a service:

```powershell
docker compose restart laravel
```

Follow logs:

```powershell
docker compose logs -f laravel
```

Clear Laravel configuration cache:

```powershell
docker compose exec laravel php artisan config:clear
```

Rebuild Laravel configuration cache:

```powershell
docker compose exec laravel php artisan config:cache
```

Check resource usage:

```powershell
docker stats
```

Stop containers without deleting persistent volumes:

```powershell
docker compose stop
```

**Important:** Do not use `docker compose down -v` or remove database volumes unless you intentionally want to delete persistent database data.

## 16. Main Features

- Laravel REST API with authorization.
- Spring Boot inventory microservice using gRPC.
- PostgreSQL primary/replica streaming replication.
- Laravel read/write database routing.
- Redis shared caching.
- Database index inspection and query-plan analysis.
- RabbitMQ background jobs.
- Soketi real-time broadcasting.
- Nginx load balancing across Laravel replicas.
- HTTP ETag conditional requests.
- Prometheus metrics collection.
- Grafana dashboards.
- Loki centralized logs and Grafana Alloy collection.
- Apache JMeter load testing.