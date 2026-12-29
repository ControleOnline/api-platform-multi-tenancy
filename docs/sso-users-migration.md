# Migração de usuários para o login central (#56)

Comando: `bin/console sso:users:migrate` (**dry-run por padrão**; só imprime contagens, sem e-mail, nome ou telefone).

## Regras (dono, 28/12/2026)
- **Ninguém fica de fora.** Todo `users` migra, inclusive quem não tem nenhum `people_link` (entra como usuário pessoa física, vinculado ao tenant e à pessoa, sem empresa).
- **Usuário = pessoa física** (`people_id`). A empresa é opcional. Usuários ligados a uma pessoa jurídica (`people_type = J`) migram também e são só contados (`users_on_juridica_people`) para revisão.
- **Fail-closed nas empresas:** o vínculo guarda o papel operável (owner, director, manager, admin, employee, salesman, franchisee, courier, professor) ou `user`. Só papel operável dá `company_access`; `user` entra no tenant e não alcança empresa.
- **Todo login é e-mail:** o `username` se for e-mail; senão o e-mail da pessoa; senão um **e-mail técnico** `<login>.<idDoTenant>@usuarios.controleonline.com` (domínio sem caixa de correio; `idDoTenant` = `tenancies.server_id`). Login normalizado (sem acento, `[a-z0-9._-]`); colisão de normalização ganha o id do usuário (`<login>-<id>.<tenant>@...`). Os bancos de origem não mudam; o login antigo continua valendo no tenant (`POST /sso/login` com `tenant` resolve o e-mail técnico pelo `legacy_login`).
- **Uma pessoa = um ID com vários e-mails** (Luiz, 28/12 23:53). O login de cada usuário se junta aos e-mails **confirmados** (`email.confirmed = 1`) da própria pessoa no tenant. Assim, quem tem luiz.kim@controleonline.com, luiz.kim@jaguncos.com.br e luizkim@gmail.com vira uma identidade com os 3 e-mails e com os vínculos de todos os tenants. O mesmo e-mail em vários tenants cai na mesma identidade. E-mail não confirmado nunca junta duas pessoas.
- **Nada de junção às cegas (status `review`, sem acesso central; o login antigo continua):**
  - pessoas diferentes do mesmo tenant na mesma identidade (mesmo login, ou um e-mail confirmado de uma é o login da outra): só a primeira fica ativa (`mesmo_login_pessoas_diferentes`);
  - identidade em vários tenants cujo login **não foi confirmado** neste tenant (`email_nao_verificado_em_varios_tenants`). O coordenador pode ativar esses vínculos com `--merge-unverified` depois de ler as contagens (`unverified_multi_tenant_review`);
  - e-mails do plano que já pertencem a **mais de uma** identidade central: nada é juntado. Os vínculos entram como `review` e abre-se um pedido `migration_review` em `sso_identity_merge`, decidido por pessoa em `POST /sso/merges/decide` (api-auth).
- **Empresas:** cada `people_link` ativo com papel operável vira `sso_company_link` (empresa = `company_id`). Cliente/fornecedor nunca vira empresa.
- **E-mails centrais:** cada e-mail da identidade vira uma linha em `sso_identity_email`, com um principal (o primeiro confirmado, senão o primeiro real, senão o técnico). Só o principal guarda a credencial Supabase.
- Usuário inativo (`people.enable = 0`) entra como vínculo `revoked`.
- Cada banco de tenant gera os vínculos de **todos** os hosts que apontam para ele (`tenancies.app_host`).
- Senha: nada de senha migrada. O usuário nasce no Supabase Auth sem senha. Quem tem e-mail real usa "definir senha"; quem tem e-mail técnico não recebe e-mail: o admin do tenant define a senha (ou o primeiro acesso é feito pela API de recuperação do tenant).
- Origem nunca é alterada nem apagada.

## Execução real (só com o coordenador, com backup)
1. Backup: dump de cada banco de origem (`users`, `people`, `email`, `people_link`) e dump do Supabase (`pg_dump` do schema `public` e `auth`).
2. `sso:schema:install` no Supabase (cria tabelas, função/CHECK/trigger de e-mail e `UNIQUE lower(email)`); depois, com backup, `sso:schema:install --with-auth-trigger`.
3. `php bin/console sso:users:migrate --report-file=rel.json --exceptions-file=exc.json` (dry-run) e conferir os números. `exc.json` traz só tenant, id do usuário legado, motivo, dono e próximo passo (sem e-mail). `--execute` é recusado se algum tenant não pôde ser lido (`read_failures`).
4. `php bin/console sso:users:migrate --execute --backup-file=/caminho/do/dump.sql --batch=sso-AAAAMMDD`
   (variáveis: `SSO_DB_HOST`, `SSO_DB_USER`, `SSO_DB_PASSWORD`, `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`; sem `--backup-file` existente o comando se recusa.)
5. Idempotente: rodar de novo não duplica (e-mail é único global; vínculo é único por identidade, host e usuário legado). Vínculo que já existe (de um lote anterior ou de `/sso/register`) nunca tem status nem empresas sobrescritos.
6. Se uma identidade falhar no meio, a transação dela volta e o usuário Supabase criado para ela é apagado, então rodar de novo funciona.

## Caminho de volta
- `php bin/console sso:users:migrate --rollback-batch=sso-AAAAMMDD` apaga os pedidos de junção pendentes do lote, os vínculos do lote (com as empresas), os e-mails secundários que o lote adicionou, as identidades que o lote criou e ficaram sem vínculo (identidades que ganharam vínculo de outra origem ficam) e os usuários do Supabase Auth criados nele.
- Trigger de `auth.users`: `sso:schema:install --drop-auth-trigger`.
- Restauração total: os dumps do passo 1. O login antigo continua valendo durante todo o processo; ele só é desligado depois da prova real (app-community#2332).
