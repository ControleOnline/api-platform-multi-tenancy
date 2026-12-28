# Migração de usuários para o login central (#56)

Comando: `bin/console sso:users:migrate` (**dry-run por padrão**; só imprime contagens, sem e-mail, nome ou telefone).

## Regras (dono, 28/12/2026)
- **Ninguém fica de fora.** Todo `users` migra, inclusive quem não tem nenhum `people_link` (entra como usuário pessoa física, vinculado ao tenant e à pessoa, sem empresa).
- **Usuário = pessoa física** (`people_id`). A empresa é opcional. Usuários ligados a uma pessoa jurídica (`people_type = J`) migram também e são só contados (`users_on_juridica_people`) para revisão.
- **Fail-closed nas empresas:** o vínculo guarda o papel operável (owner, director, manager, admin, employee, salesman, franchisee, courier, professor) ou `user`. Só papel operável dá `company_access`; `user` entra no tenant e não alcança empresa.
- **Todo login é e-mail:** o `username` se for e-mail; senão o e-mail da pessoa; senão um **e-mail técnico** `<login>.<idDoTenant>@usuarios.controleonline.com` (domínio sem caixa de correio; `idDoTenant` = `tenancies.server_id`). Login normalizado (sem acento, `[a-z0-9._-]`); colisão de normalização ganha o id do usuário (`<login>-<id>.<tenant>@...`). Os bancos de origem não mudam; o login antigo continua valendo no tenant (`POST /sso/login` com `tenant` resolve o e-mail técnico pelo `legacy_login`).
- **Um e-mail = uma identidade, com vários vínculos** (um por usuário legado e host). O mesmo e-mail em vários tenants vira uma identidade com vínculos em cada um.
- **Duplicados no mesmo tenant:** mesma pessoa = vínculos ativos; pessoas diferentes com o mesmo login = só o primeiro (menor id) fica ativo, os demais viram `review` (sem acesso) e entram no relatório só como contagem (`same_login_other_person_review`) e ids internos.
- Usuário inativo (`people.enable = 0`) entra como vínculo `revoked`.
- Cada banco de tenant gera os vínculos de **todos** os hosts que apontam para ele (`tenancies.app_host`).
- Senha: nada de senha migrada. O usuário nasce no Supabase Auth sem senha. Quem tem e-mail real usa "definir senha"; quem tem e-mail técnico não recebe e-mail: o admin do tenant define a senha (ou o primeiro acesso é feito pela API de recuperação do tenant).
- Origem nunca é alterada nem apagada.

## Execução real (só com o coordenador, com backup)
1. Backup: dump de cada banco de origem (`users`, `people`, `email`, `people_link`) e dump do Supabase (`pg_dump` do schema `public` e `auth`).
2. `sso:schema:install` no Supabase (cria tabelas, função/CHECK/trigger de e-mail e `UNIQUE lower(email)`); depois, com backup, `sso:schema:install --with-auth-trigger`.
3. `php bin/console sso:users:migrate` (dry-run) e conferir os números.
4. `php bin/console sso:users:migrate --execute --backup-file=/caminho/do/dump.sql --batch=sso-AAAAMMDD`
   (variáveis: `SSO_DB_HOST`, `SSO_DB_USER`, `SSO_DB_PASSWORD`, `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`; sem `--backup-file` existente o comando se recusa.)
5. Idempotente: rodar de novo não duplica (por e-mail e por (identidade, host, usuário legado)).

## Caminho de volta
- `php bin/console sso:users:migrate --rollback-batch=sso-AAAAMMDD` apaga os vínculos do lote, as identidades que o lote criou e ficaram sem vínculo (identidades que ganharam vínculo de outra origem ficam) e os usuários do Supabase Auth criados nele.
- Trigger de `auth.users`: `sso:schema:install --drop-auth-trigger`.
- Restauração total: os dumps do passo 1. O login antigo continua valendo durante todo o processo; ele só é desligado depois da prova real (app-community#2332).
