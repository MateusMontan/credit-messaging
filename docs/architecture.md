# Arquitetura

> As três fases descritas aqui estão implementadas; veja o [roadmap do README](../README.md#roadmap). O diagrama e a topologia abaixo são os da Fase 1 (RabbitMQ).

## Conceitos usados

- **Fila**: buffer entre quem produz e quem processa. Cada mensagem vai para um consumidor.
- **Pub/Sub**: o produtor publica numa *exchange*; os *bindings* copiam a mensagem para N filas conforme a routing key.
- **Ack**: confirmação do consumidor. Sem ack, o broker reentrega. Garante *at-least-once*, e por isso a entrega pode duplicar.
- **DLQ (dead letter queue)**: fila de destino das mensagens que esgotaram as tentativas, para inspeção e reprocessamento.

## Fluxo de aprovação

```mermaid
sequenceDiagram
    autonumber
    participant C as Cliente
    participant A as API Laravel
    participant DB as MySQL
    participant R as Outbox relay
    participant B as RabbitMQ
    participant W as Consumer

    C->>A: POST /proposals/{id}/approve
    A->>DB: BEGIN
    A->>DB: UPDATE proposta SET status = aprovada
    A->>DB: INSERT outbox (proposta.aprovada)
    A->>DB: COMMIT
    A-->>C: 200 OK
    loop a cada poucos segundos
        R->>DB: SELECT pendentes (FOR UPDATE SKIP LOCKED)
        R->>B: publish(proposta.aprovada, correlation_id)
        R->>DB: marca como publicado
    end
    B->>W: entrega mensagem
    W->>W: checa chave de idempotência (Redis)
    W-->>B: ack
```

## Topologia do RabbitMQ

- Exchange `proposals`, tipo `topic`.
- Uma fila por processo: `contract.q`, `signature.q`, `notification.q`, `audit.q`.
- Contrato, assinatura e e-mail escutam `proposta.aprovada`. A auditoria escuta `proposta.#` e `burnbox.#` (eventos de segredos, [ADR 0011](adr/0011-auditoria-de-eventos-do-burnbox.md)), exceto com `AUDIT_SINK=kafka`.
- Cada fila tem uma DLX e uma DLQ associadas.

## Retry com backoff exponencial

O RabbitMQ não tem *delay* nativo. O backoff é feito com **filas de retry com TTL**:

1. O consumer falha e rejeita a mensagem.
2. A mensagem vai para `<fila>.retry.<n>`, uma fila com TTL crescente (2, 4, 8 e 16 s) e sem consumidor. Para haver jitter, cada tentativa tem também as filas `.75` e `.50`, com 75% e 50% do atraso, e a mensagem sorteia uma ([ADR 0008](adr/0008-retry-com-backoff-e-dlq.md)).
3. Ao expirar o TTL, a mensagem volta para a fila original (dead-letter pela exchange padrão).
4. Após 5 falhas, vai para a `<fila>.dlq`.
5. Um endpoint da API reprocessa mensagens da DLQ.

## Idempotência

Cada mensagem carrega um `message_id`. O consumer reserva `consumer:message_id` no Redis (`SET NX`, 10 s) antes de aplicar o efeito e marca como feito (24 h) depois. Mensagem já feita é confirmada (ack) e ignorada; reservada e não concluída vai para o retry.

## Correlation id

Cada requisição gera um `correlation_id`, que viaja nos headers da mensagem e aparece em todos os logs estruturados, para rastrear um fluxo inteiro de ponta a ponta.

## Outros brokers

- **Fase 2 (SNS + SQS no LocalStack):** um tópico SNS `proposals` faz fan-out para uma fila SQS por processo, com *filter policy* e *redrive policy* para a DLQ. A troca é por configuração (`MESSAGING_DRIVER=sns`), através da interface `EventPublisher`. Detalhes no [ADR 0005](adr/0005-sns-sqs-no-lugar-do-rabbitmq.md).
- **Fase 3 (Kafka/Redpanda):** com `AUDIT_SINK=kafka`, os eventos também vão para o tópico `proposals.audit`, de onde a auditoria lê. Detalhes no [ADR 0010](adr/0010-auditoria-em-kafka.md).
