# audit-consumer

Consumer de **auditoria** em NestJS (TypeScript). Lê a fila `audit.q` do RabbitMQ e grava cada evento na coleção `audit_events` do MongoDB (banco `audit`). É a etapa 8 do roadmap.

## Fluxo por mensagem

1. Valida o JSON e a presença da propriedade AMQP `message_id`. Inválida → `nack(requeue=false)` e a mensagem vai para a DLQ (`audit.q.dlq`).
2. Idempotência no Redis: `SET idempotency:audit:<message_id> 1 EX 86400 NX` (mesmo prefixo e formato `consumer:message_id` do consumer PHP). Se a chave já existe → `ack` e ignora.
3. Grava em `audit_events` o documento `{message_id, routing_key, payload, received_at, correlation_id}` (`correlation_id` vem do header, ou `null`). Há índice **único** em `message_id`.
4. Sucesso → `ack`. Se a gravação falhar → libera a chave (`DEL`) e `nack(requeue=false)`.

Prefetch 1. Em `SIGTERM` fecha canal, conexão, Mongo e Redis. Se o RabbitMQ cair, reconecta a cada 5 s.

## Topologia

O serviço **não declara** a fila. Ela vem do `php artisan rabbitmq:setup` do Laravel (`audit.q` ligada a `proposta.#`, com DLX `proposals.dlx`); redeclarar com argumentos diferentes seria rejeitado pelo RabbitMQ. O serviço só faz `checkQueue` (passivo); se a fila não existir, tenta de novo depois de 5 s.

## Variáveis de ambiente

| Variável | Padrão |
|---|---|
| `RABBITMQ_URL` | `amqp://guest:guest@rabbitmq:5672` |
| `REDIS_URL` | `redis://redis:6379` |
| `MONGO_URL` | `mongodb://root:root@mongo:27017` |
| `MONGO_DB` | `audit` |
| `AUDIT_QUEUE` | `audit.q` |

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
npm test       # Jest, com fakes de Redis e Mongo (AuditMessageProcessor)
npm run build
```

A lógica de uma mensagem está em `AuditMessageProcessor`, que não conhece o broker; o `AuditConsumerService` só liga AMQP, Redis e Mongo a ela. Não há teste automatizado de integração com os serviços reais: isso foi verificado manualmente.

## Limitações

- Se o processo morrer entre gravar a chave no Redis e gravar no Mongo, a chave segura a mensagem até o TTL (24 h) expirar; a mensagem reentregue será tratada como duplicada e o evento não é auditado. O índice único cobre apenas o caso inverso.
- Mensagem sem `message_id` vai direto para a DLQ, sem reprocessamento.
- Não há healthcheck HTTP; o worker só loga no stdout.
- A espera de reconexão é fixa (5 s), sem backoff exponencial.
