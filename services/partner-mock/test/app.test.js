const { test, beforeEach, afterEach } = require('node:test');
const assert = require('node:assert/strict');
const http = require('node:http');
const crypto = require('node:crypto');
const { createApp } = require('../src/app');

const SECRET = 'segredo-de-teste';
let hook; // servidor destino do webhook
let hookCalls;
let hookStatuses; // fila de status a devolver
let app;
let base;

function listen(server) {
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(server.address().port)));
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function waitFor(cond, timeout = 3000) {
  const t0 = Date.now();
  while (!cond()) {
    if (Date.now() - t0 > timeout) throw new Error('timeout aguardando condicao');
    await sleep(10);
  }
}

beforeEach(async () => {
  hookCalls = [];
  hookStatuses = [];
  hook = http.createServer((req, res) => {
    let body = '';
    req.on('data', (c) => (body += c));
    req.on('end', () => {
      hookCalls.push({ headers: req.headers, body, url: req.url });
      res.statusCode = hookStatuses.shift() ?? 200;
      res.end('{}');
    });
  });
  const hookPort = await listen(hook);
  app = createApp({
    failureRate: 0,
    slowRate: 0,
    slowMs: 50,
    webhookUrl: `http://127.0.0.1:${hookPort}/api/webhooks/signature`,
    webhookSecret: SECRET,
    webhookDelayMs: 20,
    webhookRetryDelayMs: 20,
    log: () => {},
  });
  base = `http://127.0.0.1:${await listen(app)}`;
});

afterEach(async () => {
  app.close();
  hook.close();
  app.closeAllConnections?.();
  hook.closeAllConnections?.();
});

const post = (body, headers = {}) =>
  fetch(`${base}/signatures`, {
    method: 'POST',
    headers: { 'content-type': 'application/json', ...headers },
    body: typeof body === 'string' ? body : JSON.stringify(body),
  });

test('GET /health responde 200 ok', async () => {
  const r = await fetch(`${base}/health`);
  assert.equal(r.status, 200);
  assert.deepEqual(await r.json(), { status: 'ok' });
});

test('POST /signatures com sucesso responde 202 pending', async () => {
  const r = await post({ proposal_id: 1, idempotency_key: 'k1' });
  assert.equal(r.status, 202);
  const j = await r.json();
  assert.match(j.signature_id, /^[0-9a-f-]{36}$/);
  assert.equal(j.status, 'pending');
});

test('idempotente por chave: mesmo id e um unico webhook', async () => {
  const a = await (await post({ proposal_id: 7, idempotency_key: 'dup' })).json();
  const b = await (await post({ proposal_id: 7, idempotency_key: 'dup' })).json();
  assert.equal(a.signature_id, b.signature_id);
  await waitFor(() => hookCalls.length >= 1);
  await sleep(150);
  assert.equal(hookCalls.length, 1);
});

test('falha forcada devolve 500 e nao registra a chave', async () => {
  const f = await post({ proposal_id: 2, idempotency_key: 'kf' }, { 'X-Mock-Behavior': 'fail' });
  assert.equal(f.status, 500);
  assert.deepEqual(await f.json(), { error: 'parceiro indisponivel' });
  await sleep(100);
  assert.equal(hookCalls.length, 0);
  const ok = await post({ proposal_id: 2, idempotency_key: 'kf' }, { 'X-Mock-Behavior': 'ok' });
  assert.equal(ok.status, 202);
  await waitFor(() => hookCalls.length === 1);
});

test('comportamento slow demora SLOW_MS antes de responder', async () => {
  const t0 = Date.now();
  const r = await post({ proposal_id: 3, idempotency_key: 'ks' }, { 'X-Mock-Behavior': 'slow' });
  assert.equal(r.status, 202);
  assert.ok(Date.now() - t0 >= 45);
});

test('400 para JSON invalido e campos faltando', async () => {
  assert.equal((await post('{nao e json')).status, 400);
  assert.equal((await post({ proposal_id: 1 })).status, 400);
  assert.equal((await post({ idempotency_key: 'x' })).status, 400);
  assert.equal((await post({ proposal_id: 'abc', idempotency_key: 'x' })).status, 400);
});

test('webhook com assinatura HMAC valida e corpo correto', async () => {
  const r = await (await post({ proposal_id: 9, idempotency_key: 'kw' })).json();
  await waitFor(() => hookCalls.length === 1);
  const c = hookCalls[0];
  assert.equal(c.url, '/api/webhooks/signature');
  assert.equal(c.headers['content-type'], 'application/json');
  assert.deepEqual(JSON.parse(c.body), { signature_id: r.signature_id, proposal_id: 9, status: 'signed' });
  const hex = crypto.createHmac('sha256', SECRET).update(c.body).digest('hex');
  assert.equal(c.headers['x-signature'], `sha256=${hex}`);
});

test('webhook tenta de novo quando falha (500, 503, depois 200)', async () => {
  hookStatuses = [500, 503, 200];
  await post({ proposal_id: 10, idempotency_key: 'kr' });
  await waitFor(() => hookCalls.length === 3);
  await sleep(100);
  assert.equal(hookCalls.length, 3);
});

test('webhook desiste apos 1 tentativa + 3 retries sem derrubar o processo', async () => {
  hookStatuses = [500, 500, 500, 500, 500];
  await post({ proposal_id: 11, idempotency_key: 'kd' });
  await waitFor(() => hookCalls.length === 4);
  await sleep(150);
  assert.equal(hookCalls.length, 4);
  assert.equal((await fetch(`${base}/health`)).status, 200);
});
