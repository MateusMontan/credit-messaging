# 0007 - Idempotência dos consumers

**Status:** aceita

## Contexto

Os dois brokers entregam **pelo menos uma vez**, e a outbox também ([ADR 0006](0006-outbox-transacional.md)). A mesma mensagem pode chegar duas vezes por vários motivos: o relay caiu depois de publicar, o consumer morreu antes do ack, o visibility timeout do SQS expirou durante um processamento lento, ou alguém reprocessou a DLQ. Sem proteção, o cliente receberia dois e-mails e o parceiro duas solicitações de assinatura.

## Decisão

Cada mensagem tem um `message_id` (UUID gerado ao gravar a outbox). O `IdempotentExecutor` reserva a chave `consumer:message_id` no Redis (`SET NX EX`, prefixo `idempotency:`, TTL de 24 h) **antes** de rodar o efeito:

- chave nova: roda o efeito;
- chave já existe: a mensagem é duplicada, o efeito não roda e a mensagem é confirmada;
- o efeito falhou: a chave é **liberada**, para a nova tentativa poder rodar.

A chave inclui o nome do consumer, porque o mesmo evento chega a vários consumers (contrato, e-mail, assinatura, auditoria) e cada um precisa fazer o seu efeito uma vez.

O mesmo padrão vale no consumer de auditoria em NestJS, que além disso tem índice único em `message_id` no MongoDB. O mock do parceiro também é idempotente pela `idempotency_key`, e o webhook de assinatura aceita chegar antes do consumer gravar o `signature_id`.

## Por que reservar antes e não depois

Reservar depois do efeito deixaria uma janela em que duas entregas simultâneas rodam o efeito juntas. Reservar antes fecha a janela, ao custo do limite abaixo.

## Alternativas descartadas

- **Unicidade só no banco** (índice único): serve para efeitos gravados no MySQL, mas não para enviar e-mail ou chamar um parceiro, que são os efeitos deste projeto.
- **Confiar no "exactly once" do broker:** não existe de ponta a ponta quando o efeito é externo.

## Consequências e limites conhecidos

- **Falha no meio do efeito:** se o processo morrer (por exemplo `kill -9`) depois de reservar e antes de liberar, a chave fica até o TTL. A mensagem reentregue é tratada como duplicada e o efeito **não roda**. Evitar isso exigiria gravar o resultado do efeito na mesma transação de um banco, o que não dá para e-mail ou HTTP.
- O TTL de 24 h também é um limite: uma reentrega depois disso rodaria o efeito de novo.
- O Redis vira peça crítica: sem ele os consumers não processam.
- A idempotência dos handlers é coberta por testes unitários e de integração; o cenário de morte do processo no meio do efeito **não** é testado.
- Na carga de 1.000 propostas, a reentrega proposital de 100 eventos já processados não duplicou nenhum e-mail.
