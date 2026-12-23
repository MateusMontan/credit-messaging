# Progresso do desenvolvimento

> Arquivo de retomada. Se a sessao de desenvolvimento acabar no meio do caminho,
> o que esta marcado como feito ja esta na `main` ou em PR aberto; o resto segue o roadmap do README.

Ultima atualizacao: 2026-12-23 (as tres fases estao na `main`).

## Estado por etapa

| Etapa | Estado | Onde |
|---|---|---|
| 1 a 5 | feitas e na `main` | PRs 1, 2 e 3 |
| 6a - mock do parceiro | feita e na `main` | PR 4 |
| 8 - auditoria NestJS + MongoDB | feita e na `main` | PR 5 (CI verde) |
| 6b - retry, backoff, DLQ, consumer de assinatura | feita e na `main` | PR 6 |
| 7 - webhook de assinatura | feita e na `main` | PR 6 |
| 9 - cobertura, carga, README final | feita e na `main` | PR 7 |
| Fase 2 - SNS + SQS (LocalStack) | feita e na `main` | PR 8 |
| ADRs 0006 a 0009 | feitos e na `main` | PR 9 |
| Fase 3 - Kafka (Redpanda) | feita e na `main` | PR 10 |
| README testado a partir de um clone novo | feito e na `main` | PR 11 |

## Melhorias em aberto

- Testes de integracao no CI.
- Limpeza dos eventos ja publicados na tabela `outbox`.
- Jitter no backoff (ADR 0008).

## Como retomar

1. `git fetch && git branch -r` para ver as branches `feat/*` abertas e `gh pr list` para os PRs.
2. O roteiro original esta completo; o que sobra esta em "Melhorias em aberto".
3. Subir a infra: `docker compose up -d mysql redis rabbitmq mongo mailpit`.
4. Rodar as suites: `docker compose run --rm proposals-api php artisan test` e, com broker no ar, `--group=integration`.
5. Trabalhar em TDD (teste vermelho, verde, commit, push).

## Convencoes do projeto

- Commits em portugues, uma etapa por branch `feat/etapa-N-...`, um PR por etapa, merge so com CI verde.
- Testes de integracao (RabbitMQ/Redis reais) ficam no grupo `integration` e nao rodam no CI.
- Os testes de integracao esvaziam as filas de desenvolvimento ao terminar.
