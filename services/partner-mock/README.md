# partner-mock

Mock de um parceiro de assinatura digital **instável de propósito**, usado para exercitar retry, backoff e DLQ no consumer de propostas aprovadas.

Node 22, sem dependências externas (módulo `http` nativo; testes com `node:test`).

## Endpoints

### `GET /health`
`200 {"status":"ok"}`

### `POST /signatures`
Corpo JSON: `{"proposal_id": <int>, "idempotency_key": "<string>"}`

| Resposta | Quando |
|---|---|
| `202 {"signature_id":"<uuid>","status":"pending"}` | sucesso |
| `500 {"error":"parceiro indisponivel"}` | falha sorteada ou forçada |
| `400` | JSON inválido ou campos faltando/com tipo errado |

- **Idempotente por `idempotency_key`**: a mesma chave devolve o mesmo `signature_id` e **não** agenda um segundo webhook.
- Falhas (500) **não** registram a chave, então o retry com a mesma chave funciona.
- Comportamento sorteado por requisição: `FAILURE_RATE` de chance de 500; `SLOW_RATE` de chance de esperar `SLOW_MS` antes de responder; senão responde na hora.

### Forçar comportamento (testes determinísticos)
Header opcional `X-Mock-Behavior: ok|fail|slow` — vence o sorteio.

```bash
curl -X POST localhost:4000/signatures \
  -H 'Content-Type: application/json' -H 'X-Mock-Behavior: ok' \
  -d '{"proposal_id":1,"idempotency_key":"abc"}'
```

## Webhook

Depois de um sucesso, após `WEBHOOK_DELAY_MS`, o mock faz:

```
POST ${WEBHOOK_URL}
Content-Type: application/json
X-Signature: sha256=<hex>

{"signature_id":"<uuid>","proposal_id":<int>,"status":"signed"}
```

`<hex>` = HMAC-SHA256 do **corpo cru** (a string exata enviada) usando `WEBHOOK_SECRET`.

Se falhar (erro de rede ou status >= 500), tenta de novo até 3 vezes (1 tentativa + 3 retries, no máximo 4 envios), com espera de 1 s entre elas, e loga o resultado. Nunca derruba o processo.

## Variáveis de ambiente

| Variável | Default | Descrição |
|---|---|---|
| `PORT` | `4000` | porta HTTP |
| `FAILURE_RATE` | `0.3` | probabilidade de 500 |
| `SLOW_RATE` | `0.1` | probabilidade de resposta lenta |
| `SLOW_MS` | `5000` | duração da resposta lenta (ms) |
| `WEBHOOK_URL` | `http://proposals-api:8000/api/webhooks/signature` | destino do webhook |
| `WEBHOOK_SECRET` | `dev-webhook-secret` | segredo do HMAC |
| `WEBHOOK_DELAY_MS` | `2000` | atraso até enviar o webhook (ms) |

## Rodando

```bash
# testes
cd services/partner-mock && node --test test/

# via Docker Compose (a partir da raiz)
docker compose up -d --build partner-mock
```

Logs: uma linha por requisição e por tentativa de webhook, no stdout.
