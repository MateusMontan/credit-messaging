# 0010 - Auditoria em Kafka (Redpanda)

**Status:** aceita

## Contexto

Nas fases 1 e 2 a auditoria era uma fila (`audit.q` / `audit-q`): cada evento é lido uma vez e **some** depois do ack. Auditoria é um histórico, e o que se quer dele é poder **relê-lo**, por exemplo para reconstruir o MongoDB ou alimentar um novo consumidor. O [ADR 0009](0009-escolha-do-broker.md) apontou o Kafka como candidato natural; a Fase 3 testa isso com o Redpanda (compatível com o protocolo Kafka, um binário só, sem ZooKeeper).

## Decisão

- O Kafka cuida **só da auditoria**. O fluxo de aprovação (contrato, assinatura, e-mail) continua no RabbitMQ ou no SNS + SQS, porque é trabalho a executar.
- Com `AUDIT_SINK=kafka`, o relay publica cada evento **nos dois lugares** (`CompositeEventPublisher`): no broker de sempre e no tópico `proposals.audit` (3 partições). O `audit-consumer` lê o tópico em vez da fila.
- A PHP publica pelo **HTTP Proxy do Redpanda** (`KafkaEventPublisher`), sem a extensão `rdkafka`. Em troca, o formato `json.v2` do proxy não tem lugar para headers, então `message_id` e `event_type` viajam num **envelope** dentro do valor: `{message_id, event_type, payload}`.
- A **chave** da mensagem é o id da proposta, porque o Kafka só garante ordem dentro de uma partição e a chave decide a partição.
- O `AuditMessageProcessor` (idempotência + gravação no MongoDB) é o mesmo das outras fases; só a fonte mudou (`KafkaAuditConsumer`).

## O que o Kafka não traz pronto, e como ficou

| Necessidade | RabbitMQ / SQS | Kafka (aqui) |
|---|---|---|
| Ack por mensagem | `ack` / `DeleteMessage` | não existe; o *offset* é confirmado quando o handler termina sem erro |
| Retry com backoff | filas de retry com TTL / visibility timeout | **em processo**: até 2, 4, 8 e 16 s (com jitter), segurando a partição |
| DLQ | filas `.dlq` / redrive | **construída à mão**: tópico `proposals.audit.dlq` |
| Mensagem venenosa | vai para a DLQ após 5 tentativas | idem, e o consumer **segue**, senão travaria a partição; envelope inválido vai direto, sem retry |
| Releitura do passado | impossível, a mensagem some | grupo novo lê o tópico desde o início |

## O que foi verificado (Redpanda local)

- Três propostas aprovadas chegaram ao tópico e ao MongoDB; o grupo `audit-consumer` ficou com lag 0.
- Um grupo novo (`audit-replay`) releu as 3 mensagens do início (offset 3, lag 0) **sem duplicar** nada no MongoDB: o replay passa pela idempotência. As mensagens continuaram no tópico depois de lidas.
- Um valor sem envelope foi para `proposals.audit.dlq`, e o consumer seguiu.
- As 3 mensagens caíram na mesma partição; com 3 registros isso não diz nada sobre a distribuição das chaves.

## Não verificado

- Carga (nada parecido com o teste de 1.000 propostas foi feito no Kafka).
- Ordem por partição sob concorrência, rebalanceamento com mais de um consumidor e perda de broker (o Redpanda aqui tem 1 nó e nada é replicado).
- Retenção: o tópico usa os padrões do Redpanda; não definimos quanto tempo guardar.
- O caminho de DLQ por falha do MongoDB (5 tentativas) só foi exercitado em teste unitário, não contra o Redpanda.

## Consequências

- **Dual-write:** não há transação entre o RabbitMQ e o Kafka. Se o Kafka falhar depois do broker aceitar, o relay repete o evento inteiro e o broker recebe outra cópia (mesmo `message_id`); os consumers idempotentes absorvem. Se o broker falhar primeiro, nada vai ao Kafka.
- Com `AUDIT_SINK=kafka`, a fila `audit.q` (ou `audit-q`) **não escuta evento nenhum**: o setup remove o binding no RabbitMQ e a assinatura no SNS. A fila e a DLQ continuam declaradas. A primeira versão deixava a fila ligada e ela crescia sem consumidor.
- Trocar o `AUDIT_SINK` exige rodar o `rabbitmq:setup` ou `sns:setup` de novo. Mensagens que já estavam na fila antes da troca continuam lá (`rabbitmqctl purge_queue audit.q` as descarta).
- Voltar para `broker` não traz para a fila os eventos publicados no período em Kafka.
- Retry em processo bloqueia a partição inteira durante o backoff (até 30 s por mensagem). Aceitável para auditoria; num fluxo de trabalho pesaria.
- O replay só reaplica o que a idempotência deixa: para reconstruir um MongoDB vazio, as chaves do Redis também precisam ser limpas (TTL de 24 h).
