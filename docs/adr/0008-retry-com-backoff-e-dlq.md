# 0008 - Retry com backoff exponencial e DLQ

**Status:** aceita

## Contexto

Os consumers dependem de coisas que falham: o parceiro de assinatura (no mock, falha 30% das vezes e demora 5 s em 10%), o MongoDB, o SMTP. Uma falha costuma ser passageira, então desistir na primeira tentativa perde trabalho. Tentar de novo na hora, em laço, martela um serviço que já está com problema e prende o consumer numa mensagem. E uma mensagem que **nunca** vai funcionar (JSON inválido, por exemplo) não pode travar a fila nem ficar rodando para sempre.

## Decisão

- **5 tentativas no total**, com espera entre elas de até 2 s, 4 s, 8 s e 16 s (backoff exponencial com jitter). A quinta falha leva a mensagem para a **DLQ** (`<fila>.dlq`), onde ela fica guardada para análise.
- **Mensagem inválida** (corpo que não é JSON, sem `message_id`) vai **direto** para a DLQ: tentar de novo não conserta.
- **Reprocessar a DLQ** é uma ação deliberada, `POST /api/dlq/{fila}/reprocess`, depois que a causa foi corrigida. A mensagem volta à fila original com o contador zerado e ganha as 5 tentativas de novo; a `message_id` é a mesma, então a idempotência ([ADR 0007](0007-idempotencia-dos-consumers.md)) protege contra repetição.
- O consumer processa **uma mensagem por vez** (prefetch 1) e só confirma depois do efeito.

### Como é implementado em cada broker

| | RabbitMQ (Fase 1) | SQS (Fase 2) |
|---|---|---|
| Espera | filas `<fila>.retry.1..4` com TTL; ao expirar, voltam à fila original | `ChangeMessageVisibility` com o atraso da tentativa |
| Jitter | sorteio entre três filas por tentativa: 100%, 75% e 50% do atraso | sorteio por mensagem entre 50% e 100%, em segundos inteiros |
| Contador | header `x-attempt`, mantido pelo código | `ApproximateReceiveCount`, mantido pelo SQS |
| DLQ | DLX `proposals.dlx`; `nack` sem requeue na 5ª falha | *redrive policy* com `maxReceiveCount = 5` |

### Jitter

Sem ele, mensagens que falham juntas (o parceiro caiu, por exemplo) voltam todas no mesmo instante. No SQS e no Kafka o atraso é sorteado por mensagem. No RabbitMQ não dá para usar TTL por mensagem: só a mensagem na cabeça da fila expira, então numa rajada um atraso curto ficaria preso atrás de um longo, justamente quando o jitter importa. Por isso são três filas com TTL fixo por tentativa. O efeito é mais grosso (três instantes, não uma faixa contínua) e custa 8 filas de retry a mais por fila consumida.

O consumer PHP declara as filas de retry da sua fila ao iniciar: publicar numa fila inexistente pela exchange padrão descarta a mensagem sem erro.

Detalhes e a comparação completa estão no [ADR 0005](0005-sns-sqs-no-lugar-do-rabbitmq.md).

## Alternativas descartadas

- **`nack` com requeue:** a mensagem volta na hora para o início da fila, sem espera, e uma mensagem "venenosa" gira em laço.
- **Plugin de mensagens atrasadas do RabbitMQ:** resolveria sem as filas de retry, mas é uma dependência a mais; o TTL com dead-letter usa só recursos nativos e ensina melhor como o broker funciona.
- **Backoff dentro do processo** (`sleep` no consumer): bloqueia o consumer e perde a espera se ele reiniciar.
- **TTL por mensagem para o jitter no RabbitMQ:** descartado pelo bloqueio na cabeça da fila, explicado acima.

## Consequências

- **Latência:** uma mensagem que esgota as tentativas leva entre 15 e 30 s só em esperas. As cargas citadas abaixo foram medidas antes do jitter. Na carga de 1.000 propostas, os consumers levaram quase dez minutos, a maior parte esperando o backoff do parceiro instável.
- **A DLQ precisa de alguém olhando.** Sem alerta, mensagens ficam lá em silêncio. Na carga, 11 de 1.000 (RabbitMQ) e 5 de 300 (SQS) terminaram na DLQ de assinatura.
- **Uma proposta pode ficar assinada e ainda ter a mensagem na DLQ.** O timeout do cliente (3 s) é menor que a lentidão simulada do parceiro (5 s): a chamada estoura, o parceiro registra a assinatura e manda o webhook, e as 5 tentativas falham. Reprocessar é inofensivo, por causa da idempotência.
- **A estrutura de filas no RabbitMQ é imutável depois de criada:** mudar o TTL ou os argumentos de uma fila exige apagá-la e recriá-la.
- Os tempos de espera são constantes no código (`RetryPolicy`); não há configuração por consumer.
