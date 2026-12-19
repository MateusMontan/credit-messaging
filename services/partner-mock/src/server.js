const { createApp } = require('./app');

const num = (v, d) => (v === undefined || v === '' || Number.isNaN(Number(v)) ? d : Number(v));
const e = process.env;

const config = {
  failureRate: num(e.FAILURE_RATE, 0.3),
  slowRate: num(e.SLOW_RATE, 0.1),
  slowMs: num(e.SLOW_MS, 5000),
  webhookUrl: e.WEBHOOK_URL || 'http://proposals-api:8000/api/webhooks/signature',
  webhookSecret: e.WEBHOOK_SECRET || 'dev-webhook-secret',
  webhookDelayMs: num(e.WEBHOOK_DELAY_MS, 2000),
};
const port = num(e.PORT, 4000);

process.on('uncaughtException', (err) => console.error('uncaughtException:', err));
process.on('unhandledRejection', (err) => console.error('unhandledRejection:', err));

createApp(config).listen(port, '0.0.0.0', () => {
  console.log(`partner-mock ouvindo na porta ${port} (falha=${config.failureRate}, lento=${config.slowRate}/${config.slowMs}ms)`);
});
