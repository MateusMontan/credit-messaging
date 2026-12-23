# 0007 - Idempotência dos consumers

**Status:** aceita

## Contexto

Os dois brokers entregam **pelo menos uma vez**, e a outbox também ([ADR 0006](0006-outbox-transacional.md)). A mesma mensagem pode chegar duas vezes por vários motivos: o relay caiu depois de publicar, o consumer morreu antes do ack, o visibility timeout do SQS expirou durante um processamento lento, ou alguém reprocessou a DLQ. Sem proteção, o cliente receberia dois e-mails e o parceiro duas solicitações de assinatura.

## Decisão

Cada mensagem tem um `message_id` (UUID gerado ao gravar a outbox). O `IdempotentExecutor` mantém a chave `consumer:message_id` no Redis (prefixo `idempotency:`) em dois estados:

1. **fazendo:** reservada **antes** do efeito (`SET NX EX`), por 10 segundos;
2. **feito:** gravada **depois** do efeito, por 24 h.

- chave nova: roda o efeito;
- chave "feito": a mensagem é duplicada, o efeito não roda e ela é confirmada;
- chave "fazendo": outro consumer está rodando, ou morreu no meio. A mensagem **não é descartada**: vai para o retry;
- o efeito falhou: a chave é **liberada**, para a nova tentativa poder rodar.

A chave inclui o nome do consumer, porque o mesmo evento chega a vários consumers (contrato, e-mail, assinatura, auditoria) e cada um precisa fazer o seu efeito uma vez.

O mesmo padrão vale no consumer de auditoria em NestJS, que além disso tem índice único em `message_id` no MongoDB. O mock do parceiro também é idempotente pela `idempotency_key`, e o webhook de assinatura aceita chegar antes do consumer gravar o `signature_id`.

## Por que reservar antes e marcar "feito" depois

Marcar só depois deixaria uma janela em que duas entregas simultâneas rodam o efeito juntas. Só reservar antes (a primeira versão) fazia uma mensagem de um consumer morto ser tratada como duplicada: o efeito se perdia. Com os dois estados, a reserva expira sozinha e a entrega seguinte roda o efeito.

Os 10 segundos precisam ser menores que a soma das esperas de retry (15 s no pior caso), senão a mensagem cairia na DLQ antes de a reserva expirar.

## Alternativas descartadas

- **Unicidade só no banco** (índice único): serve para efeitos gravados no MySQL, mas não para enviar e-mail ou chamar um parceiro, que são os efeitos deste projeto.
- **Confiar no "exactly once" do broker:** não existe de ponta a ponta quando o efeito é externo.

## Consequências e limites conhecidos

- **Morte depois do efeito e antes do "feito":** o efeito **repete** na próxima entrega. Trocamos "pode perder" por "pode repetir". Não há como fechar essa janela só do nosso lado, porque enviar e marcar são duas ações.
- **Efeito mais lento que 10 s:** outro consumer pode iniciar o mesmo efeito. O timeout do parceiro é de 3 s; o do SMTP não é limitado pelo projeto.
- **Cada espera por uma reserva conta como tentativa** e gasta uma das 5.
- O TTL de 24 h também é um limite: uma reentrega depois disso rodaria o efeito de novo.
- O Redis vira peça crítica: sem ele os consumers não processam.
- A idempotência dos handlers é coberta por testes unitários e de integração; o consumer morto no meio é coberto nos testes unitários simulando o fim da reserva, e foi reproduzido à mão com `docker kill`.
- Na carga de 1.000 propostas, a reentrega proposital de 100 eventos já processados não duplicou nenhum e-mail.
