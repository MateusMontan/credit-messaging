# 0005 - SNS + SQS como segundo broker (fase 2)

**Status:** aceita

## Contexto

A fase 1 construiu o fluxo inteiro sobre o RabbitMQ. A fase 2 existe para aprender como a mesma arquitetura (outbox, fan-out por tipo de evento, retry com backoff, DLQ, idempotência) se escreve em SNS + SQS, rodando no LocalStack. O plano original dizia que a troca seria "só por configuração". Isso se mostrou verdade só para o **lado da publicação**.

## Decisão

Manter os dois brokers no código e escolher por `MESSAGING_DRIVER` (`rabbitmq` ou `sns`):

- **Publicação:** `EventPublisher` já isolava o broker. `SnsEventPublisher` publica no tópico com os atributos `event_type` e `message_id`. A mudança é uma linha de configuração.
- **Consumo:** o laço de recebimento é específico do broker e **teve de ser reescrito** (`SqsConsumerRunner` ao lado do `ConsumerRunner`, e `SqsAuditConsumer` ao lado do consumer AMQP em NestJS). O que se reaproveitou foi o miolo: `IdempotentExecutor`, os handlers e o `AuditMessageProcessor`.
- **Reprocessar a DLQ:** `DeadLetterRedriver` virou interface, com uma implementação por broker.

### Como cada conceito mudou

| Conceito | RabbitMQ (fase 1) | SNS + SQS (fase 2) |
|---|---|---|
| Fan-out | exchange `topic` + bindings por routing key | tópico SNS + assinaturas com *filter policy* em `event_type` |
| `proposta.#` da auditoria | wildcard do binding | filtro `{"prefix": "proposta."}` |
| Ack | `basic_ack` | `DeleteMessage` |
| Retry com backoff | filas `<fila>.retry.N` com TTL + DLX | `ChangeMessageVisibility` com o atraso da tentativa |
| Contador de tentativas | header `x-attempt`, mantido por nós | `ApproximateReceiveCount`, mantido pelo SQS |
| DLQ | DLX + `<fila>.dlq`, nack na 5ª falha | *redrive policy* (`maxReceiveCount = 5`), o SQS move sozinho |
| Mensagem sem destino | `mandatory` faz o publish falhar | **não existe**: o SNS aceita e o evento some |
| Mensagem inválida | nack direto para a DLQ | copiada para a DLQ à mão e apagada |
| Reprocessar a DLQ | republica na fila original | idem, lendo da DLQ e enviando à fila |
| Corpo da mensagem | `message_id` é propriedade AMQP | `message_id` e `event_type` são atributos; `RawMessageDelivery` entrega o corpo como foi publicado |

## Consequências

- O SQS elimina as filas de retry e o contador manual: menos topologia para declarar e menos código de borda.
- O backoff é um *visibility timeout* por mensagem. A mensagem não sai da fila, só fica invisível, e por isso continua contando como "em voo" no `ApproximateNumberOfMessagesNotVisible`.
- Perde-se a proteção do `mandatory`: se um filtro de assinatura estiver errado, o evento é descartado sem erro. A topologia é coberta por teste (`SnsTopologyIntegrationTest`) justamente por isso.
- O SQS entrega **pelo menos uma vez** e sem ordem garantida (fila padrão), como o RabbitMQ no nosso uso; a idempotência continua obrigatória.
- Os testes dessa camada são de integração contra o LocalStack (grupo `integration`) e rodam no CI num job separado. O LocalStack foi fixado na versão 3.8.1, a única testada aqui e que sobe sem conta nem token; versões mais novas podem exigir token (não verificado).
- Comportamento do LocalStack não é o da AWS: *filter policy*, redrive e visibility timeout foram verificados só nele.
