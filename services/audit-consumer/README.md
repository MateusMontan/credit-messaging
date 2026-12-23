# audit-consumer

Consumer de **auditoria** em NestJS (TypeScript). Grava cada evento (de propostas e do [burnbox](../../docs/adr/0011-auditoria-de-eventos-do-burnbox.md)) na coleção `audit_events` do MongoDB (banco `audit`). Nasceu na etapa 8 do roadmap, lendo do RabbitMQ; hoje também lê do SQS e do Kafka.

## De onde ele lê

| Configuração | Origem | Quando falha |
|---|---|---|
| padrão (`MESSAGING_DRIVER=rabbitmq`) | fila `audit.q` | `nack(requeue=false)`: vai para `audit.q.dlq` |
| `MESSAGING_DRIVER=sns` | fila SQS `audit-q` | muda o *visibility timeout* (backoff); depois de 5 recepções o SQS leva para a DLQ |
| `AUDIT_SINK=kafka` (vale sobre o driver) | tópico `proposals.audit` | tenta 5 vezes no próprio processo e publica em `proposals.audit.dlq` |

## Fluxo por mensagem

1. Valida o JSON e a presença do `message_id`. Mensagem inválida é tratada como falha (tabela acima; no Kafka, envelope inválido vai direto para a DLQ).
2. Idempotência no Redis, na chave `idempotency:audit:<message_id>` (mesmo formato do consumer PHP): "processando" por 10 s antes de gravar, "feito" por 24 h depois. Só é descartada como duplicada a mensagem já marcada como feita.
3. Grava em `audit_events` o documento `{message_id, routing_key, payload, received_at, correlation_id}` (`correlation_id` vem do header ou do conteúdo, ou é `null`). Há índice **único** em `message_id`, e repetir a gravação conta como sucesso.
4. Se a gravação falhar, libera a chave e a mensagem segue o tratamento de falha.

A lógica de uma mensagem está em `AuditMessageProcessor`, que não conhece o broker. No RabbitMQ o prefetch é 1 e, se a conexão cair, o serviço reconecta a cada 5 s.

## Topologia

Com RabbitMQ ou SQS, o serviço **não declara** as filas. Elas vêm do `php artisan rabbitmq:setup` (`audit.q` ligada a `proposta.#` e `burnbox.#`, com DLX `proposals.dlx`) ou do `sns:setup`. Se a fila não existir, o serviço tenta de novo depois de 5 s. No Kafka, ele cria o tópico e a DLQ se preciso.

## Variáveis de ambiente

| Variável | Padrão |
|---|---|
| `MESSAGING_DRIVER` | `rabbitmq` |
| `AUDIT_SINK` | `broker` |
| `RABBITMQ_URL` | `amqp://guest:guest@rabbitmq:5672` |
| `AUDIT_QUEUE` | `audit.q` |
| `AWS_ENDPOINT` | sem padrão |
| `AWS_DEFAULT_REGION` | `us-east-1` |
| `SQS_AUDIT_QUEUE` | `audit-q` |
| `KAFKA_BROKERS` | `redpanda:9092` |
| `KAFKA_AUDIT_TOPIC` | `proposals.audit` |
| `KAFKA_AUDIT_GROUP` | `audit-consumer` |
| `REDIS_URL` | `redis://redis:6379` |
| `MONGO_URL` | `mongodb://root:root@mongo:27017` |
| `MONGO_DB` | `audit` |

## Como rodar

```bash
docker compose up -d mysql redis rabbitmq mongo
docker compose run --rm proposals-api php artisan rabbitmq:setup
docker compose up -d --build audit-consumer
docker compose exec mongo mongosh -u root -p root --authenticationDatabase admin \
  --eval 'db.getSiblingDB("audit").audit_events.find().toArray()'
```

## Testes

```bash
cd services/audit-consumer
npm ci
npm test       # Jest, com fakes (processador, consumers SQS e Kafka, chave e jitter)
npm run build
```

Não há teste automatizado de integração do consumer com os serviços reais.

## Limitações

- Mensagem sem `message_id` nunca é gravada: termina na DLQ.
- Não há healthcheck HTTP; o worker só loga no stdout.
- A espera de reconexão é fixa (5 s), sem backoff exponencial.
