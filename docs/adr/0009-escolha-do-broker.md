# 0009 - Quando escolher RabbitMQ, SQS ou Kafka

**Status:** aceita (a parte do Kafka foi revisada após a Fase 3, que o testou só na auditoria e em escala mínima; veja o [ADR 0010](0010-auditoria-em-kafka.md))

## Contexto

O projeto foi construído em RabbitMQ (Fase 1) e depois em SNS + SQS (Fase 2), com a Fase 3 (Kafka via Redpanda) planejada. Este ADR registra **quando cada um faz sentido**, separando o que foi vivido do que é conhecimento geral.

## O que foi vivido (RabbitMQ e SNS + SQS)

O mesmo problema, a mesma regra de negócio, dois brokers ([ADR 0005](0005-sns-sqs-no-lugar-do-rabbitmq.md)). Resumo do que a comparação mostrou:

- **RabbitMQ:** roteamento rico (exchange `topic`, wildcards `proposta.#`), controle fino de topologia, `mandatory` para detectar mensagem sem destino. Em troca, retry com backoff e contador de tentativas são **construídos à mão** (filas com TTL, header `x-attempt`), e é preciso operar o broker.
- **SNS + SQS:** retry (visibility timeout), contador de tentativas e DLQ (redrive) vêm prontos, e não há servidor para operar. Em troca, o roteamento é por *filter policy* (menos expressivo), um evento sem assinatura interessada **some sem erro**, e o comportamento só foi verificado no LocalStack, não na AWS.
- Nos dois, o consumo é uma fila: cada mensagem vai para **um** consumer da fila e **some** depois do ack. Isso serve para trabalho a executar (gerar PDF, enviar e-mail), mas não para reler o passado.

## Decisão

| Situação | Escolha | Motivo |
|---|---|---|
| Trabalho a executar, roteamento por tipo, equipe que opera o próprio broker | **RabbitMQ** | roteamento flexível e controle da topologia |
| Já está na AWS e não se quer operar broker | **SNS + SQS** | gerenciado; retry, DLQ e escala prontos |
| O fluxo de eventos é um **registro** a ser relido, reprocessado ou consumido por muitos times | **Kafka** | log retido, offsets por consumer group, reprocessamento do zero |

Para este projeto, o fluxo de aprovação (contrato, assinatura, e-mail) é **trabalho a executar**: RabbitMQ ou SQS atendem, e a escolha entre eles é operacional. Já a **auditoria** é um caso natural para Kafka, porque é um histórico que se quer reler e reprocessar, e é o que a Fase 3 vai explorar.

## O que vale para o Kafka (revisado na Fase 3)

- É um **log particionado e retido**: a mensagem não some ao ser lida; cada consumer group guarda o seu offset e pode voltar atrás para reprocessar.
- A ordem é garantida **por partição**, não global; a chave da mensagem decide a partição.
- Não há ack por mensagem nem DLQ nativos: retry, backoff e mensagens venenosas precisam ser desenhados (tópicos de retry, tópico de DLQ).
- Paralelismo é limitado pelo número de partições.

Na Fase 3, com o Redpanda local, foram **confirmados**: a mensagem continua no tópico depois de lida; um grupo novo relê tudo desde o início; o offset é por grupo; não há ack por mensagem nem DLQ prontos (retry em processo e tópico DLQ foram construídos à mão). **Não foram verificados:** ordem por partição sob carga, paralelismo com várias partições e consumidores, rebalanceamento e replicação. Detalhes e limites no [ADR 0010](0010-auditoria-em-kafka.md).

## Consequências

- O código mantém `EventPublisher`, `IdempotentExecutor` e os handlers independentes do broker, o que tornou as duas primeiras trocas viáveis; **o laço de consumo continua sendo específico de cada broker**.
- A idempotência e a outbox valem para qualquer um dos três: nenhum deles dispensa o consumer idempotente.
- Manter dois brokers no código tem custo de manutenção. Aqui isso é aceito porque o objetivo é estudo, e não seria a decisão numa aplicação real.
