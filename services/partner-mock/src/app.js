const http = require('node:http');
const crypto = require('node:crypto');

const MAX_WEBHOOK_RETRIES = 3;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function sendJson(res, status, obj) {
  const body = JSON.stringify(obj);
  res.writeHead(status, { 'Content-Type': 'application/json' });
  res.end(body);
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    let data = '';
    req.on('data', (c) => (data += c));
    req.on('end', () => resolve(data));
    req.on('error', reject);
  });
}

function pickBehavior(forced, cfg) {
  if (['ok', 'fail', 'slow'].includes(forced)) return forced;
  const r = Math.random();
  if (r < cfg.failureRate) return 'fail';
  if (r < cfg.failureRate + cfg.slowRate) return 'slow';
  return 'ok';
}

function createApp(config = {}) {
  const cfg = {
    failureRate: 0.3,
    slowRate: 0.1,
    slowMs: 5000,
    webhookUrl: 'http://proposals-api:8000/api/webhooks/signature',
    webhookSecret: 'dev-webhook-secret',
    webhookDelayMs: 2000,
    webhookRetryDelayMs: 1000,
    log: (msg) => console.log(`${new Date().toISOString()} ${msg}`),
    ...config,
  };
  const log = cfg.log;
  const signatures = new Map(); // idempotency_key -> signature_id

  async function deliverWebhook(signatureId, proposalId) {
    const body = JSON.stringify({ signature_id: signatureId, proposal_id: proposalId, status: 'signed' });
    const hex = crypto.createHmac('sha256', cfg.webhookSecret).update(body).digest('hex');
    for (let attempt = 1; attempt <= MAX_WEBHOOK_RETRIES + 1; attempt++) {
      let outcome;
      let ok = false;
      try {
        const r = await fetch(cfg.webhookUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Signature': `sha256=${hex}` },
          body,
        });
        outcome = `status ${r.status}`;
        ok = r.status < 500;
      } catch (e) {
        outcome = `erro de rede: ${e.cause?.code || e.message}`;
      }
      log(`webhook signature_id=${signatureId} tentativa=${attempt} ${outcome}`);
      if (ok) return;
      if (attempt <= MAX_WEBHOOK_RETRIES) await sleep(cfg.webhookRetryDelayMs);
    }
    log(`webhook signature_id=${signatureId} desistiu apos ${MAX_WEBHOOK_RETRIES + 1} tentativas`);
  }

  async function handleSignature(req, res) {
    const raw = await readBody(req);
    let data;
    try {
      data = JSON.parse(raw);
    } catch {
      return sendJson(res, 400, { error: 'JSON invalido' });
    }
    const proposalId = data?.proposal_id;
    const key = data?.idempotency_key;
    if (!Number.isInteger(proposalId) || typeof key !== 'string' || key === '') {
      return sendJson(res, 400, { error: 'proposal_id (int) e idempotency_key (string) sao obrigatorios' });
    }

    const behavior = pickBehavior(req.headers['x-mock-behavior'], cfg);
    log(`POST /signatures proposal_id=${proposalId} key=${key} comportamento=${behavior}`);
    if (behavior === 'fail') return sendJson(res, 500, { error: 'parceiro indisponivel' });
    if (behavior === 'slow') await sleep(cfg.slowMs);

    let id = signatures.get(key);
    if (!id) {
      id = crypto.randomUUID();
      signatures.set(key, id);
      setTimeout(() => {
        deliverWebhook(id, proposalId).catch((e) => log(`webhook erro inesperado: ${e.message}`));
      }, cfg.webhookDelayMs).unref?.();
    }
    return sendJson(res, 202, { signature_id: id, status: 'pending' });
  }

  return http.createServer((req, res) => {
    const path = (req.url || '').split('?')[0];
    if (req.method === 'GET' && path === '/health') return sendJson(res, 200, { status: 'ok' });
    if (req.method === 'POST' && path === '/signatures') {
      return handleSignature(req, res).catch((e) => {
        log(`erro: ${e.message}`);
        if (!res.headersSent) sendJson(res, 500, { error: 'erro interno' });
      });
    }
    return sendJson(res, 404, { error: 'nao encontrado' });
  });
}

module.exports = { createApp };
