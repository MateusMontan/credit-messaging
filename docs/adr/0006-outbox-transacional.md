# 0006 - Outbox transacional

**Status:** aceita

## Contexto

Aprovar uma proposta precisa de duas coisas: mudar o status no MySQL e avisar o resto do sistema pelo broker. Fazer as duas em sequência cria uma janela de falha, porque banco e broker não participam da mesma transação:

- grava no banco e depois publica: se o processo cair no meio, a proposta fica aprovada e **ninguém é avisado** (sem contrato, sem e-mail);
- publica e depois grava: se o banco falhar, avisamos o mundo de uma aprovação que **não existe**.

## Decisão

A aprovação grava o status e uma linha na tabela `outbox` **na mesma transação** do MySQL (`ProposalController::approve`). Um processo separado, o `OutboxRelay`, lê as linhas pendentes e publica no broker.

Detalhes que importam e estão cobertos por teste:

- **Aprovar duas vezes:** a proposta é relida com `lockForUpdate` dentro da transação; a segunda tentativa recebe 409 e não cria um segundo evento.
- **Uma transação por evento no relay**, com `FOR UPDATE SKIP LOCKED`: o lock dura só o tempo de publicar uma mensagem, e vários relays podem rodar juntos sem pegar o mesmo evento.
- **Marcar `published_at` só depois de publicar com sucesso.** Se o publisher falha, o evento continua pendente e o erro sobe. No RabbitMQ isso exige *publisher confirms* e `mandatory`; sem eles o relay marcaria como publicado um evento que o broker descartou.
- O relay conhece só a interface `EventPublisher`, o que permitiu trocar RabbitMQ por SNS na Fase 2 sem tocar nele.

## Alternativas descartadas

- **Publicar direto na requisição:** reintroduz a janela de falha acima.
- **Transação distribuída (2PC):** o RabbitMQ e o SNS não participam de uma, e o custo de complexidade seria enorme.
- **Ler o log de replicação do MySQL (CDC):** resolve o mesmo problema sem polling, mas exige infraestrutura extra (Debezium ou similar) que foge do escopo de estudo.

## Consequências

- Entrega **pelo menos uma vez**: se o relay cair entre publicar e marcar `published_at`, o evento sai de novo. Por isso todo consumer é idempotente ([ADR 0007](0007-idempotencia-dos-consumers.md)).
- Há latência entre aprovar e o evento sair: é o intervalo de polling do relay.
- A tabela `outbox` cresce. O `outbox:prune` apaga em lotes as linhas publicadas há mais de N dias (7 por padrão) e nunca as pendentes. Ele é manual: em produção, precisaria ser agendado.
- O relay precisa estar rodando. Se ele parar, a API continua aprovando e os eventos se acumulam até ele voltar, o que é uma falha segura (nada se perde), mas silenciosa sem monitoramento.
- A ordem global dos eventos não é garantida entre relays concorrentes.
