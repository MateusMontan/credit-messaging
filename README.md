# credit-messaging

[![proposals-api](https://github.com/MateusMontan/credit-messaging/actions/workflows/proposals-api.yml/badge.svg)](https://github.com/MateusMontan/credit-messaging/actions/workflows/proposals-api.yml)
[![audit-consumer](https://github.com/MateusMontan/credit-messaging/actions/workflows/audit-consumer.yml/badge.svg)](https://github.com/MateusMontan/credit-messaging/actions/workflows/audit-consumer.yml)

Projeto de estudo para aprender **mensageria na prática**: uma plataforma de propostas de crédito em que a aprovação de uma proposta dispara vários processos assíncronos e resilientes (contrato em PDF, assinatura digital, e-mail, auditoria e webhook do parceiro).

> Status: **Fases 1 (RabbitMQ), 2 (SNS + SQS no LocalStack) e 3 (auditoria em Kafka/Redpanda) concluídas**. A mesma trilha de auditoria também recebe os eventos do [burnbox](#auditoria-de-segredos-burnbox) (integração opcional). Veja o [Roadmap](#roadmap).

## Visão geral

Quando uma proposta é aprovada, a API grava o evento na tabela `outbox` **na mesma transação** da aprovação. Um relay publica o evento no broker, e cada processo consome da sua própria fila, com retry, backoff exponencial, DLQ e idempotência.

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
| API e consumers principais | PHP 8.3, Laravel 12, `php-amqplib` |
| Consumer de auditoria | Node.js 22, NestJS, `amqplib` |
| Mock do parceiro | Node.js 22 (sem dependências) |
| Banco relacional | MySQL 8.4 |
| Broker (fase 1) | RabbitMQ 3.13 |
| Idempotência | Redis 7 |
| Auditoria | MongoDB 7 |
| PDF do contrato | dompdf |
| E-mail em desenvolvimento | Mailpit |
| Broker (fase 2) | SNS + SQS (LocalStack 3.8.1, `aws-sdk-php`) |
| Auditoria (fase 3) | Kafka via Redpanda, `kafkajs`, publicação pelo HTTP Proxy |

## Como rodar

Pré-requisito: Docker Desktop com o engine rodando.

```bash
cp .env.example .env
cp services/proposals-api/.env.example services/proposals-api/.env
```

No `services/proposals-api/.env`, troque os valores para os do Docker Compose: `DB_CONNECTION=mysql`, `DB_HOST=mysql`, `DB_PORT=3306`, `DB_DATABASE=proposals`, `DB_USERNAME=app`, `DB_PASSWORD=app`, `REDIS_HOST=redis`, `MAIL_MAILER=smtp`, `MAIL_HOST=mailpit`, `MAIL_PORT=1025`. Depois instale as dependências da API (o `vendor/` não vai no repositório), gere a chave da aplicação e suba tudo:

```bash
docker compose run --rm proposals-api composer install
docker compose run --rm proposals-api php artisan key:generate
docker compose up -d
docker compose run --rm proposals-api php artisan migrate
docker compose run --rm proposals-api php artisan rabbitmq:setup
```

> Testado a partir de um clone novo (volumes vazios): com esses passos a API sobe, as migrations rodam, uma proposta aprovada percorre o fluxo até o e-mail no Mailpit e o evento de auditoria no MongoDB, e a suíte padrão passa (86 testes na época). Foi uma execução só, no Windows com Docker Desktop.

| Serviço | Endereço |
|---|---|
| API Laravel | http://localhost:8000 |
| Painel do RabbitMQ | http://localhost:15672 (`guest` / `guest`) |
| Mailpit (e-mails) | http://localhost:8025 |
| Mock do parceiro | http://localhost:4000 |
| MySQL | `localhost:3306` (`app` / `app`, bancos `proposals` e `proposals_test`) |
| Redis | `localhost:6379` |
| MongoDB | `localhost:27017` |

As credenciais acima são de **desenvolvimento local**, definidas em `.env.example`. As portas ficam abertas em todas as interfaces da máquina; em redes que você não controla, prefira `docker compose stop` quando não estiver usando.

### Percorrendo o fluxo à mão

```bash
# 1. criar e aprovar uma proposta
curl -X POST localhost:8000/api/proposals -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"customer_name":"Maria Silva","customer_document":"12345678909","customer_email":"maria@example.com","amount_cents":500000,"term_months":24}'
curl -X POST localhost:8000/api/proposals/1/approve -H 'Accept: application/json'

# 2. publicar a outbox no RabbitMQ (loop; --once publica e encerra)
docker compose run --rm proposals-api php artisan outbox:relay --once

# 3. rodar os consumers (cada um em seu terminal, ou com --max=1 --idle=30 para encerrar sozinho)
docker compose run --rm proposals-api php artisan consumer:run contract       # PDF em storage/app/private/contracts
docker compose run --rm proposals-api php artisan consumer:run notification   # e-mail no Mailpit
docker compose run --rm proposals-api php artisan consumer:run signature      # chama o parceiro; o webhook volta pela API

# 4. mensagens que esgotaram as 5 tentativas ficam em <fila>.dlq; para devolvê-las:
curl -X POST localhost:8000/api/dlq/signature.q/reprocess
```

O consumer de auditoria (`audit-consumer`) já sobe com o `docker compose up -d` e grava no MongoDB.

## Por onde estudar o código

Siga o caminho de uma proposta aprovada, nesta ordem:

| Passo | Arquivo | O que observar |
|---|---|---|
| 1. Aprovar | [`ProposalController::approve`](services/proposals-api/app/Http/Controllers/ProposalController.php) | `DB::transaction` com `lockForUpdate`: status e evento na outbox, ou nada |
| 2. Publicar | [`OutboxRelay`](services/proposals-api/app/Messaging/OutboxRelay.php) | `FOR UPDATE SKIP LOCKED`, uma transação por evento |
| 3. Enviar ao broker | [`AmqpEventPublisher`](services/proposals-api/app/Messaging/RabbitMq/AmqpEventPublisher.php) e [`Topology`](services/proposals-api/app/Messaging/RabbitMq/Topology.php) | confirms, `mandatory`, exchange topic, DLX e filas de retry |
| 4. Consumir | [`ConsumerRunner`](services/proposals-api/app/Messaging/ConsumerRunner.php) | `ack` depois do efeito, retry em vez de `nack`, DLQ na 5ª falha |
| 5. Não repetir | [`IdempotentExecutor`](services/proposals-api/app/Messaging/IdempotentExecutor.php) | chave `consumer:message_id`: "fazendo" antes do efeito, "feito" depois, liberada se falhar |
| 6. Esperar entre tentativas | [`RetryPolicy`](services/proposals-api/app/Messaging/RetryPolicy.php) | backoff de até 2, 4, 8 e 16 s, com jitter, por filas com TTL |
| 7. Efeitos | [`app/Messaging/Handlers`](services/proposals-api/app/Messaging/Handlers) | contrato, e-mail e assinatura |
| 8. Retorno do parceiro | [`SignatureWebhookController`](services/proposals-api/app/Http/Controllers/SignatureWebhookController.php) | HMAC do corpo cru, webhook que chega antes do consumer |
| 9. Reprocessar | [`DeadLetterReprocessor`](services/proposals-api/app/Messaging/RabbitMq/DeadLetterReprocessor.php) | devolve a DLQ à fila original com o contador zerado |
| 10. Auditoria | [`services/audit-consumer`](services/audit-consumer) | o mesmo padrão de consumer, em NestJS e MongoDB |
| 11. Parceiro instável | [`services/partner-mock`](services/partner-mock) | falha, lentidão e webhook assinado configuráveis |

Os testes contam a mesma história e são a melhor documentação do comportamento esperado: comece por [`ApproveProposalTest`](services/proposals-api/tests/Feature/ApproveProposalTest.php) e [`ConsumerRunnerTest`](services/proposals-api/tests/Unit/ConsumerRunnerTest.php).

## Fase 2: trocando o broker

O mesmo fluxo roda sobre SNS + SQS, sem RabbitMQ no caminho. Os dois brokers convivem no código e a escolha é a variável `MESSAGING_DRIVER`:

```bash
export MESSAGING_DRIVER=sns            # PowerShell: $env:MESSAGING_DRIVER = "sns"
docker compose up -d --build           # sobe também o LocalStack
docker compose run --rm proposals-api php artisan sns:setup     # tópico, filas, DLQs e assinaturas
docker compose run --rm proposals-api php artisan outbox:relay --once
docker compose run --rm proposals-api php artisan consumer:run contract --idle=30
```

O comando `consumer:run`, o relay, o endpoint de reprocessar DLQ e o `audit-consumer` seguem o driver. Para voltar à Fase 1, basta remover a variável. O que mudou e o que foi reaproveitado está no [ADR 0005](docs/adr/0005-sns-sqs-no-lugar-do-rabbitmq.md); para ver o código novo em relação à Fase 1: `git diff fase-1-rabbitmq main -- services`.

## Limpeza da outbox

```bash
docker compose run --rm proposals-api php artisan outbox:prune            # apaga publicados há mais de 7 dias
docker compose run --rm proposals-api php artisan outbox:prune --days=30
```

Eventos pendentes nunca são apagados. O comando é manual: o projeto não tem um agendador rodando.

## Fase 3: auditoria em Kafka

A auditoria pode ler de um tópico Kafka (Redpanda) em vez da fila do broker. O fluxo de aprovação continua no RabbitMQ (ou SNS + SQS); o relay publica cada evento também no tópico `proposals.audit`.

```bash
export AUDIT_SINK=kafka                 # PowerShell: $env:AUDIT_SINK = "kafka"
docker compose up -d --build            # sobe o Redpanda e cria o tópico (redpanda-init)
docker compose run --rm proposals-api php artisan rabbitmq:setup   # ou sns:setup: tira a fila audit do fluxo
docker compose run --rm proposals-api php artisan outbox:relay --once

# releitura: um grupo novo lê o tópico desde o início, sem duplicar no MongoDB
docker compose run --rm -e KAFKA_AUDIT_GROUP=audit-replay audit-consumer
docker compose exec redpanda rpk group describe audit-replay
```

O que mudou, o que o Kafka não traz pronto (retry, DLQ) e o que **não** foi verificado está no [ADR 0010](docs/adr/0010-auditoria-em-kafka.md). Com `AUDIT_SINK=kafka`, o `rabbitmq:setup` (ou `sns:setup`) desliga a fila de auditoria do broker, para ela não acumular mensagens sem consumidor. Ao voltar para `broker`, rode o setup de novo; os eventos publicados enquanto a fila estava desligada ficam só no Kafka.

## Auditoria de segredos (burnbox)

O [burnbox](https://github.com/MateusMontan/burnbox) entrega segredos por link de uso único. Quando um segredo é criado, lido ou expira, ele chama `POST /api/webhooks/burnbox`; a API confere a assinatura e grava o evento na outbox, e dali ele segue o caminho de sempre até o MongoDB, com as routing keys `burnbox.segredo.*`. O aviso nunca traz o conteúdo, o id nem a chave do segredo ([ADR 0011](docs/adr/0011-auditoria-de-eventos-do-burnbox.md)).

É **opcional e vem desligado**: sem `BURNBOX_WEBHOOK_SECRET`, o endpoint responde 404 e o `burnboxd` não sobe.

### Ordem para ligar (importa)

As ligações de fila novas só existem depois de rodar o setup de novo. Se um evento do burnbox chegar à outbox antes disso, o RabbitMQ o recusa por não ter destino e **a outbox trava, inclusive as propostas que vêm atrás**.

1. Atualize o código e recrie os contêineres: `docker compose up -d --build`. Reinicie o `outbox:relay` se ele estiver rodando em segundo plano.
2. Declare as ligações: `docker compose run --rm proposals-api php artisan rabbitmq:setup` (ou `sns:setup` com `MESSAGING_DRIVER=sns`).
3. Só então ligue: defina `BURNBOX_WEBHOOK_SECRET` (32 caracteres ou mais) no `.env` da raiz e rode `docker compose --profile burnbox up -d --build`.

Para testar, com o [CLI do burnbox](https://github.com/MateusMontan/burnbox#readme) compilado da `main` (os webhooks e o `--correlation-id` ainda não saíram numa release; a `v0.3.0` é anterior a eles):

```bash
echo "segredo de teste" | burnbox create --server http://127.0.0.1:8080 --correlation-id proposta-1042
burnbox read "<link>"
docker compose run --rm proposals-api php artisan outbox:relay --once
```

O `burnboxd` é construído a partir da `main` do burnbox. Para usar uma cópia local, defina `BURNBOX_CONTEXT=../burnbox`.

## Decisões técnicas

As decisões ficam registradas como ADRs em [docs/adr](docs/adr):

- [0001 - Monorepo](docs/adr/0001-monorepo.md)
- [0002 - Consumers com php-amqplib em vez de Laravel Queues](docs/adr/0002-php-amqplib-em-vez-de-laravel-queues.md)
- [0003 - MySQL como banco de testes](docs/adr/0003-mysql-como-banco-de-testes.md)
- [0004 - Laravel 12 em vez de Laravel 11](docs/adr/0004-laravel-12-em-vez-de-11.md)
- [0005 - SNS + SQS como segundo broker](docs/adr/0005-sns-sqs-no-lugar-do-rabbitmq.md)
- [0006 - Outbox transacional](docs/adr/0006-outbox-transacional.md)
- [0007 - Idempotência dos consumers](docs/adr/0007-idempotencia-dos-consumers.md)
- [0008 - Retry com backoff exponencial e DLQ](docs/adr/0008-retry-com-backoff-e-dlq.md)
- [0009 - Quando escolher RabbitMQ, SQS ou Kafka](docs/adr/0009-escolha-do-broker.md)
- [0010 - Auditoria em Kafka (Redpanda)](docs/adr/0010-auditoria-em-kafka.md)
- [0011 - Auditoria de eventos do burnbox](docs/adr/0011-auditoria-de-eventos-do-burnbox.md)

Os ADRs 0006 a 0010 explicam o *porquê* dos padrões centrais do projeto; vale lê-los antes do código.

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
- [x] **Etapa 9** - Cobertura de código, script de carga (1.000 propostas) e README final
- [x] **Fase 2** - SNS + SQS (LocalStack) como segundo broker, escolhido por `MESSAGING_DRIVER` (a publicação troca só por configuração; o consumo foi reescrito, veja o [ADR 0005](docs/adr/0005-sns-sqs-no-lugar-do-rabbitmq.md))
- [x] **Fase 3** - Auditoria em Kafka (Redpanda): tópico com 3 partições, retry em processo, DLQ em tópico e releitura por grupo novo (veja o [ADR 0010](docs/adr/0010-auditoria-em-kafka.md))
- [x] **Integração** - Auditoria dos eventos do burnbox por webhook assinado, opcional (veja o [ADR 0011](docs/adr/0011-auditoria-de-eventos-do-burnbox.md))

## Testes

A estratégia: **TDD** (teste vermelho, código mínimo, refatoração), com os testes `Unit` sem banco nem broker (canal AMQP falso, store de idempotência em memória) e os `Feature` contra o MySQL de testes (ADR 0003). Para verificar que um teste protege de verdade, vários foram conferidos **quebrando o código de propósito** (por exemplo, remover a transação da aprovação ou trocar `nack` por `ack`) e vendo o teste falhar.

```bash
# suíte padrão (usa o banco proposals_test, com o MySQL no ar); é o que o CI roda
docker compose run --rm proposals-api php artisan test

# integração com RabbitMQ, Redis e LocalStack reais (grupo `integration`)
# antes, pare o consumer de auditoria, que consumiria a audit.q dos testes: docker compose stop audit-consumer
docker compose run --rm proposals-api php artisan test --group=integration

# cobertura (pcov); todos os testes, incluindo integração
docker compose run --rm proposals-api php artisan test --coverage --exclude-group=nenhum
```

Os testes de integração usam as mesmas filas do ambiente de desenvolvimento e as esvaziam ao terminar. Por isso, não os rode com o `audit-consumer` ligado: ele consumiria as mensagens antes do teste ler a `audit.q`. O consumer de auditoria tem seus próprios testes (`npm test` em `services/audit-consumer`, Jest) e o mock do parceiro também (`node --test` em `services/partner-mock`).

**Cobertura** (API Laravel): são 145 testes (111 na suíte padrão e 34 de integração, que o CI roda num job separado); o CI exige no mínimo 55% de cobertura na suíte padrão. Na última medição, com 125 testes e antes da integração com o burnbox, a suíte padrão cobria 69,3% e o total chegava a **94,8%**. O que ficou de fora é principalmente o laço em segundo plano do `outbox:relay` (37% desse comando) e ramos de erro de conexão.

## Teste de carga

```bash
docker compose up -d
node scripts/load-test/run.mjs --count=1000 --concurrency=10 --duplicates=100
```

O script cria e aprova as propostas pela API, publica a outbox, roda os consumers e **confere se cada efeito aconteceu exatamente uma vez**: contratos PDF, e-mails, eventos de auditoria no MongoDB e assinaturas, com o parceiro falhando de verdade. No fim, ele reentrega propositalmente eventos já processados para provar que a idempotência evita duplicar e-mails.

**Resultado de uma execução real** (1.000 propostas, 14:37 a 14:53, API com `php artisan serve` e parceiro com os padrões: falha 30%, lento 10%):

| Verificação | Resultado |
|---|---|
| Propostas aprovadas | 1.000 de 1.000 |
| Eventos da outbox ainda pendentes | 0 |
| Contratos PDF gerados | 1.000 (um por proposta) |
| E-mails enviados | 1.000, sem duplicar |
| Eventos de auditoria no MongoDB | 1.000 |
| Propostas assinadas pelo webhook | 995 |
| Mensagens na `signature.q.dlq` | 11 (esgotaram as 5 tentativas) |
| Reentrega de 100 eventos já processados | nenhum e-mail duplicado |

Nenhuma mensagem se perdeu: toda proposta ficou assinada ou com a mensagem na DLQ. O consumer de assinatura processou 1.641 mensagens para 1.000 propostas, ou seja, as 641 a mais foram tentativas de retry, o que bate com um parceiro que falha 30% das vezes. Tempos: 294 s criando e aprovando (3,4 propostas/s), 22 s publicando a outbox e 574 s nos consumers, a maior parte esperando o backoff.

Esses números vêm de uma máquina local com o Docker Desktop no Windows e de um servidor de desenvolvimento de uma requisição por vez; não servem como medida de capacidade, só como prova de que os efeitos acontecem exatamente uma vez sob carga.


**Mesma carga na Fase 2** (`MESSAGING_DRIVER=sns`, 300 propostas, 15:26 a 15:33): 300 aprovadas, 300 PDFs, 300 e-mails sem duplicar, 300 eventos de auditoria, 298 assinadas pelo webhook e 5 mensagens na DLQ de assinatura; a reentrega de 50 eventos não duplicou e-mails. Nenhuma mensagem se perdeu. O consumer de assinatura processou 523 mensagens para 300 propostas (retries pelo *visibility timeout*). É uma amostra menor que a da Fase 1 (300 contra 1.000), então as taxas de DLQ (1,7% e 1,1%) não permitem concluir que um broker é melhor que o outro.

## Limitações conhecidas

- **Um evento sem destino trava a outbox:** o `OutboxRelay` para no primeiro erro e sempre tenta de novo o evento mais antigo. Qualquer evento que o broker recuse (por exemplo, sem fila ligada) segura todos os que vêm depois, até alguém corrigir a topologia ou o registro.
- **Aviso do burnbox pode se perder:** ele tenta de novo por cerca de um minuto. Se a API ficar fora por mais que isso, o evento não chega à auditoria e não é reenviado sozinho.
- **Concorrência não testada de verdade:** o `lockForUpdate` da aprovação e o `SKIP LOCKED` do relay estão no código, mas nenhum teste roda duas requisições ao mesmo tempo.
- **Efeito pode repetir:** se o consumer morrer depois do efeito e antes de marcá-lo como feito, a próxima entrega o roda de novo ([ADR 0007](docs/adr/0007-idempotencia-dos-consumers.md)).
- **Assinatura e DLQ:** o timeout do cliente (3 s) é menor que a lentidão simulada do parceiro (5 s). Uma proposta pode ficar assinada pelo webhook e, mesmo assim, ter a mensagem na DLQ. Reprocessar é inofensivo por causa da idempotência.
- **Fase 2 só no LocalStack:** *filter policy*, redrive e visibility timeout foram verificados no LocalStack, não na AWS; os testes dessa camada são de integração e rodam no CI, também contra o LocalStack.
- **Fase 3 em escala mínima:** o Kafka foi verificado com poucas mensagens e um nó; não houve teste de carga, de rebalanceamento nem de replicação. Os testes de integração do publicador/consumidor contra o Redpanda não existem; só testes unitários rodam no CI.
- **CI:** roda a suíte padrão da API (com cobertura mínima), os testes de integração (RabbitMQ, Redis e LocalStack) e o consumer de auditoria. Não roda os testes do mock do parceiro nem nada contra o Redpanda.
- **Servidor de desenvolvimento:** a API usa `php artisan serve`, que atende uma requisição por vez; os números da carga refletem isso.

## Licença

[Apache-2.0](LICENSE).
