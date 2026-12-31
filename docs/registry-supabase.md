# Registro de tenants no Supabase (api-platform-multi-tenancy#61)

O registro (`tenancies`, `servers`, `cron_jobs`) mora hoje no MariaDB local `control2_mt`.
Destino: projeto Supabase `controleonline-multitenancy` (ref `hjcuqcjeagqmwereoeia`, sa-east-1).

## Flag (desligada por padrao)

`TENANCY_REGISTRY=mysql` (padrao) mantem tudo como esta. Com `TENANCY_REGISTRY=pgsql` toda leitura e
gravacao do registro usa `pdo_pgsql` (`src/Registry/`, conexao propria, fora do Doctrine) e o MySQL
central nao e consultado:

| Uso | Classe |
| --- | --- |
| Troca de banco por dominio, listas de dominios | `PgTenancyRegistry` via `DatabaseSwitchService` |
| Tela Tenancies (criar, editar, reinstalar, servidores) | `PgTenancyStore` |
| `tenant:install:pending` e colunas de monitoramento | `PgTenancyStore` (o schema ja tem as colunas, sem DDL) |
| `cron_jobs` e `ServerService` (modulo common, api-platform-common#212) | `PgCronJobStore`, `PgTenancyRegistry` |

Variaveis: `TENANCY_PG_HOST`, `TENANCY_PG_PORT` (5432 = pooler em modo sessao, 6543 = modo transacao),
`TENANCY_PG_NAME`, `TENANCY_PG_USER` (`postgres.<ref>`), `TENANCY_PG_PASSWORD` (TeamPass item 91),
`TENANCY_PG_SSLMODE` (require), `TENANCY_PG_SCHEMA` (public), `TENANCY_PG_KEY` (base64, 32 bytes, TeamPass item 92).
As senhas dos bancos dos clientes passam de `AES_ENCRYPT` (MySQL) para sodium secretbox (`nonce || cifra`).

## Requisitos
- Rede: o host da API precisa sair para 5432 ou 6543. Sem isso, com a flag ligada, nenhum tenant abre.
- Versoes: multi-tenancy e common com este suporte publicados juntos. Um common antigo continuaria lendo `cron_jobs` do MySQL.
- O C3PO (`api-monitor`, `ClientDatabase/ClientConnectionFactory`) le o registro direto no MySQL e precisa passar a aceitar Postgres.

## Carga (scripts/mysql-to-pgsql)
```
php convert.php --schema=mt_test > carga.sql                 # teste, senhas = PLACEHOLDER
php convert.php --schema=public --reencrypt > carga.sql      # virada: recifra as senhas (TENANCY_SECRET + TENANCY_PG_KEY)
php convert.php --checksum                                   # contagens + hash dos dados nao secretos no MySQL
php convert.php --checksum=pgsql                             # o mesmo no Postgres: as saidas tem de ser iguais
```
Somente leitura no MySQL. Aplique o SQL no Postgres (psql, ou a Management API do Supabase).

## Volta
Desligar `TENANCY_REGISTRY` (ou `=mysql`) e limpar o cache. O MySQL nao e tocado; o que tiver sido gravado
no Postgres depois da virada (tenancies, servidores, cron jobs) precisa ser repetido no MySQL.
