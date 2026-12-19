# credit-messaging

[![proposals-api](https://github.com/MateusMontan/credit-messaging/actions/workflows/proposals-api.yml/badge.svg)](https://github.com/MateusMontan/credit-messaging/actions/workflows/proposals-api.yml)

Projeto de estudo para aprender **mensageria na prática**: uma plataforma de propostas de crédito em que a aprovação de uma proposta dispara vários processos assíncronos e resilientes (contrato em PDF, assinatura digital, e-mail, auditoria e webhook do parceiro).

> Status: **em construção**, etapa a etapa. A seção [Roadmap](#roadmap) mostra o que já existe e o que ainda é plano.

## Visão geral

Quando uma proposta é aprovada, a API grava o evento na tabela `outbox` **na mesma transação** da aprovação. Um worker publica o evento no broker, e cada processo consome da sua própria fila, com retry, backoff exponencial, DLQ e idempotência.

```mermaid
flowchart LR
    client([Cliente]) -->|POST /proposals/:id/approve| api[API Laravel 12]
    api -->|1 transação| mysql[(MySQL<br/>propostas + outbox)]
    relay[Outbox relay] -->|lê pendentes| mysql
    relay -->|publica proposta.aprovada| ex{{Exchange topic<br/>proposals}}
    ex --> q1[contract.q]
    ex --> q2[signature.q]
    ex --> q3[notification.q]
    ex --> q4[audit.q]
    q1 --> c1[Consumer contrato PDF]
    q2 --> c2[Consumer assinatura]
    q3 --> c3[Consumer e-mail]
    q4 --> c4[Consumer auditoria NestJS]
    c2 <-->|HTTP| partner[Mock do parceiro<br/>falha 30%, lento às vezes]
    partner -->|webhook assinado| api
    c3 --> mailpit[Mailpit]
    c4 --> mongo[(MongoDB)]
    c1 & c2 & c3 & c4 -.->|chave de idempotência| redis[(Redis)]
    q1 & q2 & q3 & q4 -.->|após 5 falhas| dlq[[DLQ]]
```

Mais detalhes do fluxo em [docs/architecture.md](docs/architecture.md).

## Stack

| Peça | Tecnologia |
|---|---|
| API e consumers principais | PHP 8.3, Laravel 12 |
| Consumer de auditoria | Node.js, NestJS |
| Banco relacional | MySQL 8.4 |
| Broker (fase 1) | RabbitMQ 3.13 |
| Idempotência | Redis 7 |
| Auditoria | MongoDB 7 |
| E-mail em desenvolvimento | Mailpit |
| Fase 2 | SNS + SQS (LocalStack) |
| Fase 3 (opcional) | Kafka (Redpanda) |

## Como rodar

Pré-requisito: Docker Desktop com o engine rodando.

```bash
cp .env.example .env
docker compose up -d
docker compose ps
```

| Serviço | Endereço |
|---|---|
| Painel do RabbitMQ | http://localhost:15672 (`guest` / `guest`) |
| Mailpit (e-mails) | http://localhost:8025 |
| MySQL | `localhost:3306` (`app` / `app`, bancos `proposals` e `proposals_test`) |
| Redis | `localhost:6379` |
| MongoDB | `localhost:27017` |
| API Laravel | http://localhost:8000 |

As credenciais acima são de **desenvolvimento local**, definidas em `.env.example`.

## Decisões técnicas

As decisões ficam registradas como ADRs em [docs/adr](docs/adr):

- [0001 - Monorepo](docs/adr/0001-monorepo.md)
- [0002 - Consumers com php-amqplib em vez de Laravel Queues](docs/adr/0002-php-amqplib-em-vez-de-laravel-queues.md)
- [0003 - MySQL como banco de testes](docs/adr/0003-mysql-como-banco-de-testes.md)
- [0004 - Laravel 12 em vez de Laravel 11](docs/adr/0004-laravel-12-em-vez-de-11.md)

Ainda serão registradas: por que Outbox, por que DLQ, por que idempotência, e quando escolher Kafka em vez de RabbitMQ ou SQS.

## Roadmap

- [x] **Etapa 1** - Infraestrutura no Docker Compose (MySQL, Redis, RabbitMQ, MongoDB, Mailpit) e banco de testes separado
- [x] **Etapa 2A** - Laravel 12 no Docker e suíte de testes rodando no banco `proposals_test`
- [x] **Etapa 2B** - Model, migration, factory e endpoint de criar proposta (primeiro TDD)
- [x] **Etapa 2C** - CI no GitHub Actions com badge de status
- [x] **Etapa 3** - Aprovar proposta grava na outbox na mesma transação (TDD)
- [x] **Etapa 4** - Interface de publisher, relay da outbox e RabbitMQ
- [x] **Etapa 5** - Consumers e idempotência (TDD)
- [x] **Etapa 6** - Mock do parceiro, retry com backoff e DLQ
- [x] **Etapa 7** - Webhook de assinatura
- [x] **Etapa 8** - Consumer de auditoria em NestJS com MongoDB
- [ ] **Etapa 9** - Cobertura de código, script de carga (1.000 propostas) e README final
- [ ] **Fase 2** - Trocar RabbitMQ por SNS + SQS (LocalStack), só por configuração
- [ ] **Fase 3** - Auditoria em Kafka (Redpanda)

## Testes

Para rodar a suíte da API (usa o banco `proposals_test`, com o MySQL no ar):

```bash
docker compose run --rm proposals-api php artisan test
```

Os testes de integração, que usam o RabbitMQ real, ficam no grupo `integration` e **não** rodam na suíte padrão nem no CI (por enquanto). Com o RabbitMQ no ar:

```bash
docker compose run --rm proposals-api php artisan test --group=integration
```

Eles usam as mesmas filas do ambiente de desenvolvimento e as esvaziam ao terminar.

Para ver o fluxo completo (API → outbox → RabbitMQ):

```bash
docker compose run --rm proposals-api php artisan migrate
docker compose run --rm proposals-api php artisan rabbitmq:setup
docker compose run --rm proposals-api php artisan outbox:relay        # loop; --once publica e encerra
docker compose run --rm proposals-api php artisan consumer:run contract       # PDF em storage/app/private/contracts
docker compose run --rm proposals-api php artisan consumer:run notification   # e-mail no Mailpit (localhost:8025)
docker compose run --rm proposals-api php artisan consumer:run signature      # chama o mock do parceiro; o webhook volta pela API
curl -X POST localhost:8000/api/dlq/signature.q/reprocess                      # devolve a DLQ para a fila original
```

A estratégia de testes (PHPUnit, TDD, `Unit` contra `Feature`, fakes do Laravel, grupo `integration` com RabbitMQ real e cobertura) será documentada aqui conforme as etapas avançarem.
