# 0011 - Auditoria dos eventos do burnbox

**Status:** aceita

## Contexto

O [burnbox](https://github.com/MateusMontan/burnbox) entrega segredos por link de uso único. Saber quando um segredo foi criado, lido ou expirou interessa à auditoria. O burnbox não fala com broker e não conhece este projeto: ele só sabe chamar um webhook assinado.

## Decisão

- `POST /api/webhooks/burnbox` valida o HMAC-SHA256 de `t + "." + corpo_cru` e recusa avisos com mais de 300 s de diferença.
- O evento é gravado na **outbox**, com o `event_id` do burnbox como `message_id`. A coluna é única, então a repetição é ignorada.
- A routing key é `burnbox.segredo.<criado|consumido|esgotado|expirado>`; a fila de auditoria passa a escutar `burnbox.#` (no SNS, o filtro por prefixo equivalente).
- Com `AUDIT_SINK=kafka`, esses eventos **não vão ao broker** (`SkipAuditOnlyEvents`): a fila de auditoria está desligada, nenhuma outra os quer, e o RabbitMQ os recusaria, travando o relay.
- O `audit-consumer` usa o `correlation_id` do conteúdo quando não há header.
- O `burnboxd` entra no `docker-compose.yml` num perfil opcional.
- A API passa a subir com `artisan serve --no-reload`: sem isso, o comando não repassa as variáveis do Docker ao processo que atende as requisições.

## Consequências

- Todo o caminho de confiabilidade (outbox, retry, DLQ, idempotência) é reaproveitado.
- Quem atualiza precisa rodar o `rabbitmq:setup` (ou `sns:setup`) **antes** de ligar o webhook.
- Alterações no `.env` da API pedem reinício do contêiner.
- O endpoint não tem limite de taxa; quem o protege é a assinatura.

## O que foi verificado

Testes de unidade, de integração (RabbitMQ e LocalStack) e o fluxo completo local até o MongoDB, com auditoria no broker (RabbitMQ) e no Kafka. O fluxo completo em SNS + SQS e um webhook com HTTPS não foram exercitados.
