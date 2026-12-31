#!/usr/bin/env bash
# CI only: loads a sample MariaDB registry into Postgres with convert.php and compares both checksums.
# Run from the module root with the services of .github/workflows/module-checks.yml.
set -euo pipefail
export MT_MYSQL_HOST=127.0.0.1 MT_MYSQL_PORT=3306 MT_MYSQL_NAME=mt MT_MYSQL_USER=root MT_MYSQL_PASSWORD=ci TENANCY_SECRET=ci-secret
export TENANCY_PG_HOST=127.0.0.1 TENANCY_PG_USER=postgres TENANCY_PG_PASSWORD=ci TENANCY_PG_SSLMODE=disable TENANCY_PG_SCHEMA=load
export TENANCY_PG_KEY="$(head -c 32 /dev/urandom | base64)" PGPASSWORD=ci

mysql -h127.0.0.1 -uroot -pci mt <<'SQL'
CREATE TABLE servers (id INT PRIMARY KEY, driver VARCHAR(20), port INT, host VARCHAR(255), db_name VARCHAR(255), db_instance VARCHAR(255), `user` VARCHAR(255), password VARBINARY(255), connection_hash CHAR(64), health_uri VARCHAR(2048), monitor_frequency INT, monitor_type VARCHAR(32));
CREATE TABLE tenancies (id INT PRIMARY KEY, server_id INT, app_host VARCHAR(255), installation_status VARCHAR(20), monitored TINYINT(1), monitor_frequency INT, monitor_type VARCHAR(32));
CREATE TABLE cron_jobs (id INT PRIMARY KEY, scope VARCHAR(10), title VARCHAR(255), description TEXT, enabled TINYINT(1), cron_expression VARCHAR(100), command VARCHAR(255), arguments JSON, last_execution_at DATETIME, last_status VARCHAR(20), created_at DATETIME, updated_at DATETIME);
INSERT INTO servers VALUES (3,'pdo_mysql',3306,'localhost','erp',NULL,'app',AES_ENCRYPT('sênha\'1','ci-secret'),REPEAT('a',64),NULL,1,NULL);
INSERT INTO tenancies VALUES (46,3,'act.example.com','installed',1,1,NULL),(47,3,'mcp.example.com','installed',0,5,'api');
INSERT INTO cron_jobs VALUES (1,'master','Instalação','Instala tenants',1,'* * * * *','tenant:install:pending','["--limit=3"]','2026-12-30 19:44:00',NULL,'2026-07-17 10:00:00',NULL),(2,'tenant','B','B',0,'0 3 * * *','x','[]',NULL,'success','2026-07-17 10:00:00','2026-08-01 00:00:00');
SQL

php scripts/mysql-to-pgsql/convert.php --schema=load --reencrypt | psql -q -v ON_ERROR_STOP=1 -h127.0.0.1 -Upostgres postgres >/dev/null
diff <(php scripts/mysql-to-pgsql/convert.php --checksum) <(php scripts/mysql-to-pgsql/convert.php --schema=load --checksum=pgsql)

php -r '
foreach (["PgBinary", "PgRegistryConnection", "PgTenancyRegistry", "PgTenancyStore"] as $class) { require "src/Registry/$class.php"; }
$registry = new ControleOnline\Registry\PgTenancyRegistry();
if ($registry->getDbData("act.example.com")["db_password"] !== "sênha\u{27}1") { fwrite(STDERR, "password mismatch\n"); exit(1); }
$store = new ControleOnline\Registry\PgTenancyStore();
if ($store->create("next.example.com", 3, "pending") !== 48) { fwrite(STDERR, "identity not advanced\n"); exit(1); }
'
echo "registry load ok"
