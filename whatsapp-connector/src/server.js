import { createServer } from 'node:http';
import { appendFile, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BaileysService } from './baileys-service.js';
import { safeError } from './php-api.js';
import { verifySignedRequest } from './security.js';
import { getConnectorListenerConfig, isLoopbackAddress, validatePhpApiUrl } from './deployment-config.js';

const directory = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(directory, '..');

async function loadEnvironment() {
  try {
    const text = await readFile(path.join(root, '.env'), 'utf8');
    for (const line of text.split(/\r?\n/)) {
      const match = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/);
      if (!match || process.env[match[1]]) continue;
      process.env[match[1]] = match[2].replace(/^(['"])(.*)\1$/, '$2');
    }
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
    if (process.env.CONNECTOR_SECRET) return;
    throw new Error('Missing whatsapp-connector/.env. Configure the connector environment in the host or copy .env.example.');
  }
}

await loadEnvironment();
const secret = process.env.CONNECTOR_SECRET || '';
if (secret.length < 32 || secret.startsWith('CHANGE-THIS')) throw new Error('CONNECTOR_SECRET must be a random value of at least 32 characters.');
const { host, port, publicListener } = getConnectorListenerConfig();
const logDirectory = path.resolve(root, process.env.CONNECTOR_LOG_DIR || 'logs');
const authDir = path.resolve(root, process.env.WHATSAPP_AUTH_DIR || '../storage/whatsapp-auth');
const config = {
  secret,
  phpApiUrl: validatePhpApiUrl(process.env.PHP_API_URL || 'http://localhost/ChannelBridge/api/whatsapp/connector.php'),
  authDir,
  chromeExecutablePath: process.env.CHROME_PATH || (
    process.platform === 'win32'
      ? path.join(process.env.PROGRAMFILES || 'C:\\Program Files', 'Google', 'Chrome', 'Application', 'chrome.exe')
      : ''
  ),
  maxMediaBytes: Math.max(1024, Math.min(25_165_824, Number(process.env.MEDIA_MAX_BYTES || 16_777_216))),
  pollSeconds: Math.max(5, Math.min(300, Number(process.env.CONNECTOR_POLL_SECONDS || 20))),
};
await mkdir(logDirectory, { recursive: true, mode: 0o700 });
const log = (level, message) => {
  const line = `${new Date().toISOString()} ${level.toUpperCase()} ${safeError(new Error(String(message)))}\n`;
  void appendFile(path.join(logDirectory, 'connector.log'), line, { mode: 0o600 }).catch(() => {});
  if (level === 'error') console.error(line.trim());
};
const service = new BaileysService({ config, log });
const replayCache = new Map();
const adminRate = { windowStart: Date.now(), count: 0 };

async function readJson(request, maxBytes = 32_768) {
  let body = '';
  for await (const chunk of request) {
    body += chunk;
    if (Buffer.byteLength(body) > maxBytes) throw new Error('Request body is too large.');
  }
  return { body, data: JSON.parse(body) };
}

function respond(response, status, payload) {
  const body = JSON.stringify(payload);
  response.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Cache-Control': 'no-store',
    'Content-Length': Buffer.byteLength(body),
    'X-Content-Type-Options': 'nosniff',
  });
  response.end(body);
}

const server = createServer(async (request, response) => {
  const remoteAddress = request.socket.remoteAddress;
  if (!publicListener && !isLoopbackAddress(remoteAddress)) {
    respond(response, 403, { ok: false, error: 'Loopback requests only.' });
    return;
  }
  if (request.method === 'GET' && request.url === '/health') {
    const health = { ok: true, service: 'ChannelBridge WhatsApp connector' };
    if (isLoopbackAddress(remoteAddress)) health.status = service.status;
    respond(response, 200, health);
    return;
  }
  if (request.method !== 'POST' || request.url !== '/admin/command') {
    respond(response, 404, { ok: false, error: 'Not found.' });
    return;
  }
  if (Date.now() - adminRate.windowStart >= 60_000) {
    adminRate.windowStart = Date.now();
    adminRate.count = 0;
  }
  if (++adminRate.count > 120) {
    respond(response, 429, { ok: false, error: 'Connector command rate limit exceeded.' });
    return;
  }
  try {
    const { body, data } = await readJson(request);
    const valid = verifySignedRequest({
      body,
      timestamp: request.headers['x-channelbridge-timestamp'],
      nonce: request.headers['x-channelbridge-nonce'],
      signature: request.headers['x-channelbridge-signature'],
    }, secret, replayCache);
    if (!valid) {
      respond(response, 401, { ok: false, error: 'Invalid connector authentication.' });
      return;
    }
    if (data.action === 'shutdown') {
      respond(response, 200, { ok: true, stopping: true });
      setTimeout(() => process.emit('SIGTERM'), 100);
      return;
    }
    const result = await service.command(data.action, data);
    respond(response, 200, { ok: true, ...result });
  } catch (error) {
    const message = safeError(error);
    log('warning', `Admin command failed: ${message}`);
    respond(response, 400, { ok: false, error: message });
  }
});

server.listen(port, host, async () => {
  await writeFile(path.join(root, 'connector.pid'), String(process.pid), { mode: 0o600 });
  log('info', `Connector listening on ${host}:${port}.`);
  try {
    await service.start();
  } catch (error) {
    log('error', `Initial WhatsApp reconnect failed: ${safeError(error)}`);
  }
});

let cycleTimer = null;
let shuttingDown = false;
async function runCycle() {
  if (shuttingDown) return;
  await service.refreshRuntimeSettings();
  if (shuttingDown) return;
  void service.syncSources().catch((error) => log('error', `Source sync cycle failed: ${safeError(error)}`));
  void service.publishOnce().catch((error) => log('error', `Queue cycle failed: ${safeError(error)}`));
  cycleTimer = setTimeout(runCycle, service.config.pollSeconds * 1000);
}
const cleanupTimer = setInterval(() => void service.report('cleanup-media', {}), 24 * 60 * 60 * 1000);
const initialCleanupTimer = setTimeout(() => void service.report('cleanup-media', {}), 5_000);
const stop = async () => {
  shuttingDown = true;
  clearTimeout(cycleTimer);
  clearInterval(cleanupTimer);
  clearTimeout(initialCleanupTimer);
  server.close();
  await service.shutdown();
  await rm(path.join(root, 'connector.pid'), { force: true });
  process.exit(0);
};
process.once('SIGINT', stop);
process.once('SIGTERM', stop);
void runCycle();
