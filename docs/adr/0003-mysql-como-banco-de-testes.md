# 0003 - MySQL como banco de testes

**Status:** aceita

## Contexto

A suíte usa `RefreshDatabase`. SQLite em memória seria mais rápido, mas o projeto depende de comportamento transacional do MySQL: o rollback da outbox e o relay com `SELECT ... FOR UPDATE SKIP LOCKED`.

## Decisão

Os testes rodam num banco MySQL separado, `proposals_test`, criado no init do container (`infra/mysql/init/01-test-db.sql`). O `phpunit.xml` fixa o banco com `force="true"`, e um teste garante que a suíte nunca aponta para o banco de desenvolvimento.

## Consequências

- Os testes exercitam o mesmo motor de produção, sem surpresas de dialeto.
- A suíte exige o MySQL no ar, localmente e no CI (como service container).
- O script de init só roda na primeira criação do volume. Para recriar o banco de testes, é preciso recriar o volume do MySQL.
