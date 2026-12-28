# Registro de tenants no Supabase (api-platform-multi-tenancy#61)

O registro (`tenancies`, `servers`, `cron_jobs`) mora hoje no MariaDB local `control2_mt`.
Destino: projeto Supabase `controleonline-multitenancy` (ref `hjcuqcjeagqmwereoeia`, sa-east-1).

## Flag (desligada por padrao)

`TENANCY_REGISTRY=mysql` (padrao) mantem tudo como esta. Com `TENANCY_REGISTRY=pgsql` o
`DatabaseSwitchService` le o registro por `pdo_pgsql` (conexao propria, fora do Doctrine):
`TENANCY_PG_HOST`, `TENANCY_PG_PORT` (5432, pooler em modo sessao), `TENANCY_PG_NAME`, `TENANCY_PG_USER`
(`postgres.<ref>`), `TENANCY_PG_PASSWORD` (TeamPass item 91), `TENANCY_PG_SSLMODE` (require),
`TENANCY_PG_SCHEMA` (public), `TENANCY_PG_KEY` (base64, 32 bytes, TeamPass item 92).
As senhas dos bancos dos clientes passam de `AES_ENCRYPT` (MySQL) para sodium secretbox (`nonce || cifra`).

## Requisitos de rede
A API de producao (GoInfinite) nao sai para 5432/6543. A flag so pode ligar onde essa porta abre.

## Carga (scripts/mysql-to-pgsql)
```
php convert.php --schema=mt_test > carga.sql                 # teste, senhas = PLACEHOLDER
php convert.php --checksum                                   # contagens + hash dos dados nao secretos
php convert.php --schema=public --reencrypt > carga.sql      # virada: recifra as senhas (TENANCY_SECRET + TENANCY_PG_KEY)
```
Somente leitura no MySQL. Aplique o SQL no Postgres (psql, ou a Management API do Supabase) e compare
o `--checksum` com o mesmo hash calculado no Postgres.

## Ainda fora desta flag (portar antes da virada)
- Escrita do registro: `TenancyRegistryService` (discover/update/markPending).
- `tenant:install:pending` e o monitoramento (`monitored`, `monitor_*`).
- `cron_jobs`: lido pela conexao Doctrine padrao (modulo common).
Enquanto isso nao for portado, a virada exige congelar escrita no registro, ou manter o MySQL como mestre.

## Volta
Desligar `TENANCY_REGISTRY` (ou `=mysql`) e limpar o cache. O MySQL nao e tocado.
