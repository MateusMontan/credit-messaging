#!/usr/bin/env node
// Teste de carga: cria e aprova N propostas pela API e confere se TODOS os efeitos
// aconteceram exatamente uma vez (contrato, e-mail, assinatura, auditoria), mesmo
// com o parceiro falhando e com mensagens reentregues de proposito.
//
// Pre-requisitos (a partir da raiz do repositorio):
//   docker compose up -d mysql redis rabbitmq mongo mailpit partner-mock audit-consumer proposals-api
//   docker compose run --rm proposals-api php artisan migrate
//   docker compose run --rm proposals-api php artisan rabbitmq:setup
//
// Para a fase 2, exporte MESSAGING_DRIVER=sns (e rode `php artisan sns:setup` antes).
// Uso: node scripts/load-test/run.mjs [--count=1000] [--concurrency=10] [--duplicates=100]
import { spawn, spawnSync } from 'node:child_process';
import { existsSync, readdirSync } from 'node:fs';
import { performance } from 'node:perf_hooks';

const args = Object.fromEntries(
  process.argv.slice(2).map((a) => a.replace(/^--/, '').split('=')).map(([k, v]) => [k, v ?? 'true']),
);
const COUNT = Number(args.count ?? 1000);
const CONCURRENCY = Number(args.concurrency ?? 10);
const DUPLICATES = Number(args.duplicates ?? 100);
const DRIVER = process.env.MESSAGING_DRIVER ?? 'rabbitmq'; // rabbitmq (fase 1) ou sns (fase 2)
const API = process.env.API_URL ?? 'http://localhost:8000';
const MAILPIT = process.env.MAILPIT_URL ?? 'http://localhost:8025';
const RABBIT = process.env.RABBITMQ_API ?? 'http://localhost:15672';
const MYSQL_ROOT_PASSWORD = process.env.MYSQL_ROOT_PASSWORD ?? 'root';
const CONTRACTS_DIR = 'services/proposals-api/storage/app/private/contracts';

const log = (m) => console.log(`[${new Date().toLocaleTimeString('pt-BR')}] ${m}`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function compose(...a) {
  const r = spawnSync('docker', ['compose', ...a], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  if (r.status !== 0) throw new Error(`docker compose ${a.join(' ')} falhou: ${r.stderr || r.stdout}`);
  return r.stdout.trim();
}
const mysql = (sql) =>
  compose('exec', '-T', 'mysql', 'mysql', '-uroot', `-p${MYSQL_ROOT_PASSWORD}`, '-N', '-B', '-e', sql);
const artisan = (...a) => compose('run', '--rm', '-T', 'proposals-api', 'php', 'artisan', ...a);
const mongoCount = () =>
  Number(compose('exec', '-T', 'mongo', 'mongosh', '-u', 'root', '-p', 'root', '--authenticationDatabase', 'admin',
    '--quiet', '--eval', 'db.getSiblingDB("audit").audit_events.countDocuments()'));
const mailCount = async () => (await (await fetch(`${MAILPIT}/api/v1/messages?limit=1`)).json()).total;
async function queueDepths() {
  if (DRIVER === 'sns') {
    // fase 2: profundidade das DLQs do SQS, lida de dentro do LocalStack
    const depths = {};
    for (const name of ['contract', 'signature', 'notification', 'audit']) {
      depths[`${name}.q.dlq`] = Number(
        compose('exec', '-T', 'localstack', 'awslocal', 'sqs', 'get-queue-attributes',
          '--queue-url', `http://localhost:4566/000000000000/${name}-q-dlq`,
          '--attribute-names', 'ApproximateNumberOfMessages',
          '--query', 'Attributes.ApproximateNumberOfMessages', '--output', 'text'),
      );
    }
    return depths;
  }
  const auth = 'Basic ' + Buffer.from('guest:guest').toString('base64');
  const qs = await (await fetch(`${RABBIT}/api/queues`, { headers: { Authorization: auth } })).json();
  return Object.fromEntries(qs.map((q) => [q.name, q.messages]));
}
const pdfCount = (from, to) =>
  existsSync(CONTRACTS_DIR)
    ? readdirSync(CONTRACTS_DIR).filter((f) => {
        const id = Number((f.match(/proposal-(\d+)\.pdf/) ?? [])[1]);
        return id >= from && id <= to;
      }).length
    : 0;

function runConsumer(name, idle) {
  return new Promise((resolve) => {
    const p = spawn('docker', ['compose', 'run', '--rm', '-T', 'proposals-api', 'php', 'artisan', 'consumer:run', name, `--idle=${idle}`]);
    let out = '';
    p.stdout.on('data', (d) => (out += d));
    p.on('close', () => resolve(out.trim().split('\n').pop()));
  });
}
const runAllConsumers = (idleSignature = 60) =>
  Promise.all([runConsumer('contract', 30), runConsumer('notification', 30), runConsumer('signature', idleSignature)]);

async function post(path) {
  const res = await fetch(`${API}${path.url}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: path.body ? JSON.stringify(path.body) : undefined,
  });
  if (!res.ok) throw new Error(`${path.url} -> ${res.status}`);
  return res.json();
}

async function main() {
  if (!(await fetch(`${API}/up`).then((r) => r.ok).catch(() => false))) {
    throw new Error(`API fora do ar em ${API}. Suba: docker compose up -d proposals-api`);
  }

  const before = { mails: await mailCount(), audit: mongoCount(), dlq: (await queueDepths())['signature.q.dlq'] ?? 0 };
  const t0 = performance.now();

  // 1) cria e aprova N propostas, com concorrencia limitada
  log(`criando e aprovando ${COUNT} propostas (concorrencia ${CONCURRENCY})...`);
  const ids = [];
  let failed = 0;
  let next = 0;
  await Promise.all(Array.from({ length: CONCURRENCY }, async () => {
    while (next < COUNT) {
      const n = next++;
      try {
        const { data } = await post({
          url: '/api/proposals',
          body: {
            customer_name: `Cliente de carga ${n}`,
            customer_document: String(10000000000 + n),
            customer_email: `carga${n}@example.com`,
            amount_cents: 100000 + n,
            term_months: 12,
          },
        });
        await post({ url: `/api/proposals/${data.id}/approve` });
        ids.push(data.id);
      } catch (e) {
        failed++;
        log(`falha: ${e.message}`);
      }
    }
  }));
  const tApi = performance.now();
  const from = Math.min(...ids);
  const to = Math.max(...ids);
  log(`API: ${ids.length} aprovadas, ${failed} falhas, ${((tApi - t0) / 1000).toFixed(1)} s (${(ids.length / ((tApi - t0) / 1000)).toFixed(1)}/s)`);

  // 2) relay: da outbox para o RabbitMQ
  log('publicando a outbox no broker...');
  log(artisan('outbox:relay', '--once', `--batch=${COUNT * 2}`).split('\n').pop());
  const tRelay = performance.now();

  // 3) consumers em paralelo, ate as filas esvaziarem (a assinatura espera os retries)
  log('rodando consumers (contrato, notificacao, assinatura)...');
  (await runAllConsumers()).forEach((l) => log(`  ${l}`));
  await sleep(5000); // ultimos webhooks do parceiro
  const tDone = performance.now();

  // 4) reentrega proposital: marca eventos como nao publicados e publica de novo
  let duplicatesOk = null;
  if (DUPLICATES > 0) {
    const mailsBefore = await mailCount();
    log(`reentregando ${DUPLICATES} eventos de proposito (idempotencia)...`);
    mysql(`UPDATE proposals.outbox SET published_at = NULL WHERE id IN (SELECT id FROM (SELECT id FROM proposals.outbox ORDER BY id DESC LIMIT ${DUPLICATES}) t)`);
    artisan('outbox:relay', '--once');
    await runAllConsumers(30);
    await sleep(3000);
    duplicatesOk = (await mailCount()) === mailsBefore;
  }

  // 5) confere os efeitos
  const idList = `${from} AND ${to}`;
  const approved = Number(mysql(`SELECT COUNT(*) FROM proposals.proposals WHERE id BETWEEN ${idList} AND status='approved'`));
  const signed = Number(mysql(`SELECT COUNT(*) FROM proposals.proposals WHERE id BETWEEN ${idList} AND signature_status='signed'`));
  const unpublished = Number(mysql('SELECT COUNT(*) FROM proposals.outbox WHERE published_at IS NULL'));
  const depths = await queueDepths();
  const dlq = Object.entries(depths).filter(([q]) => q.endsWith('.dlq'));
  const signatureDlq = depths['signature.q.dlq'] ?? 0;
  const dlqTotal = dlq.reduce((s, [, n]) => s + n, 0);
  const emails = (await mailCount()) - before.mails;
  const pdfs = pdfCount(from, to);
  const audit = mongoCount() - (await before.audit);

  const expected = ids.length;
  const rows = [
    ['propostas aprovadas', approved, expected],
    ['eventos da outbox pendentes', unpublished, 0],
    ['contratos PDF gerados', pdfs, expected],
    ['e-mails enviados (sem duplicar)', emails, expected],
    ['eventos de auditoria no MongoDB', audit, expected],
    // Uma proposta pode estar assinada E na DLQ: o parceiro registrou a assinatura numa chamada
    // lenta (timeout do cliente) e mandou o webhook, mas as 5 tentativas do consumer falharam.
    // O que nao pode acontecer e uma proposta sem assinatura e fora da DLQ (mensagem perdida).
    ['assinadas ou na DLQ (nenhuma perdida)', Math.min(expected, signed + signatureDlq), expected],
  ];
  console.log('\n=== RESULTADO ===');
  let ok = failed === 0;
  for (const [name, got, want] of rows) {
    const pass = got === want;
    ok &&= pass;
    console.log(`${pass ? 'OK  ' : 'FALHA'} ${name}: ${got} (esperado ${want})`);
  }
  console.log(`DLQs: ${dlqTotal} mensagem(ns) ${JSON.stringify(Object.fromEntries(dlq.filter(([, n]) => n > 0)))}`);
  console.log(`assinadas pelo webhook: ${signed} de ${expected}`);
  console.log('  (com o parceiro falhando 30% e lento 10%, algumas assinaturas esgotam as 5 tentativas;');
  console.log('   reprocesse com POST /api/dlq/signature.q/reprocess)');
  if (duplicatesOk !== null) {
    ok &&= duplicatesOk;
    console.log(`${duplicatesOk ? 'OK  ' : 'FALHA'} reentrega de ${DUPLICATES} eventos nao duplicou e-mails`);
  }
  console.log(`tempo: API ${((tApi - t0) / 1000).toFixed(1)} s | relay ${((tRelay - tApi) / 1000).toFixed(1)} s | consumers ${((tDone - tRelay) / 1000).toFixed(1)} s | total ${((performance.now() - t0) / 1000).toFixed(1)} s`);
  process.exit(ok ? 0 : 1);
}

main().catch((e) => {
  console.error(e.message);
  process.exit(2);
});
