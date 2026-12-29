import { access } from 'node:fs/promises';
import path from 'node:path';
import whatsappWeb from 'whatsapp-web.js';
import QRCode from 'qrcode';
import { safeError } from './php-api.js';

const { Client, LocalAuth } = whatsappWeb;
const clientId = 'channelbridge-reader';
const imageMimeTypes = new Set(['image/jpeg', 'image/png', 'image/webp', 'image/gif']);
const fetchLimit = 20;
const streamChunkBytes = 1024 * 1024;
const detachedFrameErrors = /detached Frame|Execution context was destroyed|Target closed|Session closed/i;

function isImageMessage(message) {
  return message?.type === 'image' && message.hasMedia === true;
}

function hasMatchingId(message, messageId) {
  const expected = String(messageId || '');
  if (!expected) return false;
  const id = String(message?.id?.id || '');
  if (id === expected) return true;
  const serialized = String(message?.id?._serialized || '');
  return serialized.endsWith(`_${expected}`);
}

export function findMatchingChannelImage(messages, { messageId, timestamp, caption }) {
  const exactMatches = messages.filter((message) => hasMatchingId(message, messageId));
  if (exactMatches.length) {
    return exactMatches.length === 1 && isImageMessage(exactMatches[0]) ? exactMatches[0] : null;
  }

  const expectedTimestamp = Number(timestamp);
  if (!Number.isSafeInteger(expectedTimestamp) || expectedTimestamp <= 0) return null;
  const expectedCaption = String(caption || '');
  const fallbackMatches = messages.filter((message) => (
    isImageMessage(message)
    && Number(message.timestamp) === expectedTimestamp
    && String(message.body || '') === expectedCaption
  ));
  return fallbackMatches.length === 1 ? fallbackMatches[0] : null;
}

export async function downloadBoundedChannelImage(message, maxBytes) {
  if (!isImageMessage(message)) return null;
  const media = await message.downloadMediaStream({ chunkSize: streamChunkBytes });
  if (!media?.stream) return null;
  const stream = media.stream;
  const mimetype = String(media.mimetype || '').split(';', 1)[0].trim().toLowerCase();
  if (!imageMimeTypes.has(mimetype)) {
    stream.destroy();
    throw new Error('Channel reader returned an unsupported image type.');
  }
  const declaredSize = Number(media.filesize);
  if (Number.isFinite(declaredSize) && declaredSize > maxBytes) {
    stream.destroy();
    throw new Error('Media exceeds the configured size limit.');
  }

  const chunks = [];
  let total = 0;
  for await (const chunk of stream) {
    const bytes = Buffer.from(chunk);
    total += bytes.length;
    if (total > maxBytes) {
      stream.destroy();
      throw new Error('Media exceeds the configured size limit.');
    }
    chunks.push(bytes);
  }
  if (!total) return null;
  return { bytes: Buffer.concat(chunks, total), mimetype };
}

async function waitForBrowserProcessExit(browserProcess, timeoutMs) {
  if (!browserProcess || browserProcess.exitCode != null || browserProcess.signalCode != null) return true;
  return new Promise((resolve) => {
    let timer;
    const finish = (exited) => {
      clearTimeout(timer);
      browserProcess.removeListener('exit', onExit);
      resolve(exited);
    };
    const onExit = () => finish(true);
    timer = setTimeout(() => finish(false), timeoutMs);
    browserProcess.once('exit', onExit);
    if (browserProcess.exitCode != null || browserProcess.signalCode != null) finish(true);
  });
}

export class ChannelMediaReader {
  constructor({
    authDir,
    chromePath,
    log,
    createClient,
    createAuthStrategy,
    encodeQr,
    reconnectBaseDelayMs = 5_000,
    reconnectMaxDelayMs = 300_000,
    browserShutdownTimeoutMs = 1_000,
    readyTimeoutMs = 15_000,
  }) {
    this.dataPath = path.join(authDir, 'web-reader');
    this.chromePath = chromePath;
    this.log = log;
    this.createClient = createClient || ((options) => new Client(options));
    this.createAuthStrategy = createAuthStrategy || ((options) => new LocalAuth(options));
    this.encodeQr = encodeQr || ((qr) => QRCode.toDataURL(qr));
    this.client = null;
    this.status = 'disconnected';
    this.qrDataUrl = null;
    this.error = null;
    this.generation = 0;
    this.connectPromise = null;
    this.reconnectEnabled = true;
    this.reconnectTimer = null;
    this.reconnectAttempt = 0;
    this.reconnectBaseDelayMs = reconnectBaseDelayMs;
    this.reconnectMaxDelayMs = reconnectMaxDelayMs;
    this.browserShutdownTimeoutMs = browserShutdownTimeoutMs;
    this.readyTimeoutMs = readyTimeoutMs;
    this.clientDestroyPromises = new WeakMap();
  }

  get isReady() {
    return this.status === 'ready' && this.client !== null;
  }

  snapshot() {
    return {
      status: this.status,
      qrDataUrl: this.qrDataUrl,
      error: this.error,
      retryScheduled: Boolean(this.reconnectTimer),
    };
  }

  acceptQr(client, isCurrent, qr) {
    if (!isCurrent()) return;
    this.status = 'waiting_qr';
    this.qrDataUrl = null;
    void this.encodeQr(qr).then((dataUrl) => {
      if (isCurrent()) this.qrDataUrl = dataUrl;
    }).catch((error) => {
      if (!isCurrent()) return;
      this.status = 'error';
      this.error = safeError(error);
      this.client = null;
      void this.destroyClient(client).catch((destroyError) => {
        this.log('warning', `Could not close media reader after a QR error: ${safeError(destroyError)}`);
      });
      this.log('error', `Could not create media-reader QR code: ${this.error}`);
    });
  }

  async installPaintedQrObserver(client, isCurrent) {
    await client.pupPage.exposeFunction('onChannelBridgePaintedQr', (qr) => {
      this.acceptQr(client, isCurrent, qr);
    });
    return client.pupPage.evaluate(() => {
      window.__channelBridgeQrObserver?.disconnect();
      let previousCode = '';
      const publishCurrentCode = () => {
        const holder = document.querySelector('[data-ref]');
        const code = holder?.getAttribute('data-ref') || '';
        if (!code || !holder.querySelector('canvas') || code === previousCode) return false;
        if (typeof window.onChannelBridgePaintedQr !== 'function') return false;
        previousCode = code;
        window.onChannelBridgePaintedQr(code);
        return true;
      };
      const observer = new MutationObserver(publishCurrentCode);
      observer.observe(document.documentElement, {
        subtree: true,
        childList: true,
        attributes: true,
        attributeFilter: ['data-ref'],
      });
      window.__channelBridgeQrObserver = observer;
      return publishCurrentCode();
    });
  }

  async removePaintedQrObserver(client) {
    if (!client.pupPage) return;
    try {
      await client.pupPage.evaluate(() => {
        window.__channelBridgeQrObserver?.disconnect();
        delete window.__channelBridgeQrObserver;
        delete window.onChannelBridgePaintedQr;
      });
    } catch (error) {
      this.log('warning', `Could not remove the media-reader QR observer: ${safeError(error)}`);
    }
  }

  destroyClient(client) {
    const existing = this.clientDestroyPromises.get(client);
    if (existing) return existing;
    const cleanup = this.closeClient(client);
    this.clientDestroyPromises.set(client, cleanup);
    return cleanup;
  }

  async closeClient(client) {
    const browserProcess = client.pupBrowser?.process?.() || null;
    let destroyError = null;
    try {
      await client.destroy();
    } catch (error) {
      destroyError = error;
    }

    if (browserProcess && browserProcess.exitCode == null && browserProcess.signalCode == null) {
      const exited = await waitForBrowserProcessExit(browserProcess, this.browserShutdownTimeoutMs);
      if (!exited) {
        this.log('warning', 'Media reader browser remained open after client shutdown; terminating its owned Chrome process.');
        try {
          browserProcess.kill();
        } catch (error) {
          this.log('error', `Could not terminate media-reader Chrome process: ${safeError(error)}`);
        }
        if (!(await waitForBrowserProcessExit(browserProcess, this.browserShutdownTimeoutMs))) {
          throw new Error('Media reader Chrome process did not exit; its profile will not be reused.');
        }
      }
    }

    if (destroyError) {
      if (!browserProcess || (browserProcess.exitCode == null && browserProcess.signalCode == null)) throw destroyError;
      this.log('warning', `Media reader client shutdown completed with a cleanup warning: ${safeError(destroyError)}`);
    }
  }

  async waitForReady() {
    const deadline = Date.now() + this.readyTimeoutMs;
    while (!this.isReady) {
      if (['error', 'disconnected', 'waiting_qr', 'auth_failure'].includes(this.status)) return false;
      const remaining = deadline - Date.now();
      if (remaining <= 0) return false;
      await new Promise((resolve) => setTimeout(resolve, Math.min(100, remaining)));
    }
    return true;
  }

  async start() {
    try {
      await access(path.join(this.dataPath, `session-${clientId}`));
    } catch (error) {
      if (error?.code === 'ENOENT') return this.snapshot();
      throw error;
    }
    this.reconnectEnabled = true;
    return this.connect();
  }

  async connect() {
    this.reconnectEnabled = true;
    if (this.client && ['connecting', 'waiting_qr', 'authenticated', 'ready'].includes(this.status)) {
      return this.snapshot();
    }
    if (this.connectPromise) return this.snapshot();
    if (!this.chromePath) throw new Error('Set CHROME_PATH to an installed Google Chrome executable.');
    const generation = ++this.generation;
    this.status = 'connecting';
    this.qrDataUrl = null;
    this.error = null;
    this.clearReconnectTimer();

    let operation;
    operation = this.initializeClient(generation).finally(() => {
      if (this.connectPromise === operation) this.connectPromise = null;
    });
    this.connectPromise = operation;
    return this.snapshot();
  }

  async initializeClient(generation) {
    let client = null;
    try {
      try {
        await access(this.chromePath);
      } catch (error) {
        if (error?.code === 'ENOENT') {
          throw new Error(`Chrome executable was not found at ${this.chromePath}. Set CHROME_PATH in whatsapp-connector/.env.`);
        }
        throw error;
      }
      if (generation !== this.generation || !this.reconnectEnabled) return;

      const authStrategy = this.createAuthStrategy({ clientId, dataPath: this.dataPath });
      client = this.createClient({
        authStrategy,
        userAgent: false,
        authTimeoutMs: 60_000,
        puppeteer: {
          headless: true,
          executablePath: this.chromePath,
          protocolTimeout: 75_000,
          args: ['--disable-blink-features=AutomationControlled'],
        },
      });
      this.client = client;
      const isCurrent = () => this.generation === generation && this.client === client;
      client.on('qr', () => {
        if (!isCurrent()) return;
        this.status = 'waiting_qr';
        this.qrDataUrl = null;
        this.clearReconnectTimer();
      });
      client.on('authenticated', () => {
        if (!isCurrent()) return;
        this.status = 'authenticated';
        this.qrDataUrl = null;
        this.clearReconnectTimer();
        void this.removePaintedQrObserver(client);
      });
      client.on('ready', () => {
        if (!isCurrent()) return;
        this.status = 'ready';
        this.qrDataUrl = null;
        this.error = null;
        this.reconnectAttempt = 0;
        this.clearReconnectTimer();
        void this.removePaintedQrObserver(client);
        this.log('info', 'WhatsApp Web media reader is ready.');
      });
      client.on('auth_failure', (message) => {
        if (!isCurrent()) return;
        this.status = 'auth_failure';
        this.qrDataUrl = null;
        this.error = safeError(new Error(String(message || 'WhatsApp Web authentication failed.')));
        this.client = null;
        void this.destroyClient(client).catch((error) => {
          this.log('warning', `Could not close failed media reader: ${safeError(error)}`);
        });
        this.log('error', `WhatsApp Web media-reader authentication failed: ${this.error}`);
      });
      client.on('disconnected', (reason) => {
        if (!isCurrent()) return;
        this.status = 'disconnected';
        this.qrDataUrl = null;
        this.error = reason ? safeError(new Error(String(reason))) : null;
        this.client = null;
        void this.destroyClient(client).catch((error) => {
          this.log('warning', `Could not close disconnected media reader: ${safeError(error)}`);
        }).finally(() => this.scheduleReconnect());
      });

      await client.initialize();
      if (isCurrent() && this.status !== 'authenticated' && this.status !== 'ready') {
        await this.installPaintedQrObserver(client, isCurrent);
      }
    } catch (error) {
      if (generation === this.generation) {
        this.status = 'error';
        this.qrDataUrl = null;
        this.error = safeError(error);
        if (this.client === client) this.client = null;
        this.log('error', `Could not start WhatsApp Web media reader: ${this.error}`);
      }
      if (client) {
        await this.destroyClient(client).catch((destroyError) => {
          this.log('warning', `Could not close failed media reader: ${safeError(destroyError)}`);
        });
      }
      if (generation === this.generation) this.scheduleReconnect();
    }
  }

  clearReconnectTimer() {
    if (!this.reconnectTimer) return;
    clearTimeout(this.reconnectTimer);
    this.reconnectTimer = null;
  }

  scheduleReconnect() {
    if (!this.reconnectEnabled || this.reconnectTimer) return;
    if (['connecting', 'authenticated', 'ready', 'waiting_qr', 'auth_failure'].includes(this.status)) return;
    const delay = Math.min(
      this.reconnectBaseDelayMs * (2 ** this.reconnectAttempt),
      this.reconnectMaxDelayMs,
    );
    this.reconnectAttempt += 1;
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null;
      if (!this.reconnectEnabled) return;
      if (this.connectPromise || this.client) {
        this.scheduleReconnect();
        return;
      }
      void this.connect().catch((error) => {
        this.log('error', `Could not retry WhatsApp Web media reader: ${safeError(error)}`);
        this.scheduleReconnect();
      });
    }, delay);
    this.reconnectTimer.unref?.();
    this.log('warning', `WhatsApp Web media reader will retry in ${Math.ceil(delay / 1000)} seconds.`);
  }

  async disconnect() {
    this.reconnectEnabled = false;
    this.clearReconnectTimer();
    ++this.generation;
    const client = this.client;
    this.client = null;
    this.connectPromise = null;
    this.qrDataUrl = null;
    this.error = null;
    this.status = 'disconnected';
    if (client) await this.destroyClient(client);
    return this.snapshot();
  }

  async reconnectAfterFrameDetach() {
    const client = this.client;
    if (!client) throw new Error('WhatsApp Web media reader has no active client to reconnect.');
    this.clearReconnectTimer();
    ++this.generation;
    const generation = this.generation;
    this.client = null;
    this.connectPromise = null;
    this.status = 'disconnected';
    this.qrDataUrl = null;
    this.error = null;
    try {
      await this.destroyClient(client);
    } catch (error) {
      this.scheduleReconnect();
      throw error;
    }
    if (generation !== this.generation || !this.reconnectEnabled) return;
    await this.connect();
    const connecting = this.connectPromise;
    if (connecting) await connecting;
    if (!(await this.waitForReady())) {
      throw new Error(`WhatsApp Web media reader did not become ready after reconnect (status: ${this.status}).`);
    }
  }

  async downloadImageFromClient(client, { channelJid, messageId, timestamp, caption, maxBytes }) {
    const channels = await client.getChannels();
    let channel = channels.find((candidate) => candidate.id?._serialized === channelJid);
    if (!channel) {
      const candidate = await client.getChatById(channelJid);
      if (candidate?.id?._serialized === channelJid) channel = candidate;
    }
    if (!channel || typeof channel.fetchMessages !== 'function') return null;

    const messages = await channel.fetchMessages({ limit: fetchLimit });
    const message = findMatchingChannelImage(messages, { messageId, timestamp, caption });
    if (!message) return null;
    return downloadBoundedChannelImage(message, maxBytes);
  }

  async downloadImage(options) {
    if (!this.isReady) return null;
    try {
      return await this.downloadImageFromClient(this.client, options);
    } catch (error) {
      if (!detachedFrameErrors.test(String(error?.message || error))) throw error;
      this.log('warning', 'WhatsApp Web media reader page detached; reconnecting once before using the preview fallback.');
      await this.reconnectAfterFrameDetach();
      return this.downloadImageFromClient(this.client, options);
    }
  }

  async shutdown() {
    return this.disconnect();
  }
}
