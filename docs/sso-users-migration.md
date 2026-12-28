# Migração de usuários para o login central (#56)

Comando: `bin/console sso:users:migrate` (**dry-run por padrão**; só imprime contagens, sem e-mail, nome ou telefone).

## Regras
- Chave de login: e-mail (o `username` se for e-mail, senão o e-mail da pessoa); sem e-mail, o telefone. Sem nenhum dos dois = exceção `sem_email_nem_telefone_validos`.
- Mesmo e-mail em vários tenants = 1 identidade com vários vínculos. Dois usuários com a mesma chave no mesmo tenant = exceção `duplicado_no_mesmo_tenant` (fica o de menor id).
- Só vira vínculo quem tem `people_link` ativo com papel operável (owner, director, manager, admin, employee, salesman, franchisee, courier, professor). Cliente, fornecedor etc. não. Usuário sem vínculo operável = exceção `sem_vinculo_operavel`.
- Usuário inativo (`people.enable = 0`) entra como vínculo `revoked`.
- Cada banco de tenant gera os vínculos de **todos** os hosts que apontam para ele (`tenancies.app_host`).
- Senha: nada de senha migrada. O usuário nasce no Supabase Auth sem senha e faz o primeiro acesso pelo fluxo "definir senha".
- Origem nunca é alterada nem apagada.

## Execução real (só com o dono liberar)
1. Backup antes: dump de cada banco de origem (users, people, email, phone, people_link) e dump do Supabase (projeto `controleonline-auth-logins`, schema `public` + `auth`).
2. `php bin/console sso:users:migrate --execute --backup-file=/caminho/do/dump.sql --batch=sso-AAAAMMDD`
   (variáveis: `SSO_DB_HOST`, `SSO_DB_USER`, `SSO_DB_PASSWORD`, `SUPABASE_URL`, `SUPABASE_SERVICE_KEY`; sem `--backup-file` existente o comando se recusa.)
3. Idempotente: rodar de novo não duplica (upsert por chave e por tenant).

## Caminho de volta
`php bin/console sso:users:migrate --rollback-batch=sso-AAAAMMDD` apaga só o que o lote criou (vínculos, identidades e os usuários do Supabase Auth criados nele). O login antigo continua valendo durante todo o processo; ele só é desligado depois da prova real (app-community#2332).
