import { mkdir, rm, stat } from 'node:fs/promises';
import path from 'node:path';
import pino from 'pino';
import QRCode from 'qrcode';
import makeWASocket, {
  DisconnectReason,
  extractMessageContent,
  getBinaryNodeMessages,
  useSqliteAuthState,
} from '@whiskeysockets/baileys';
import { callPhp, safeError } from './php-api.js';
import { getChannelPost } from './channel-content.js';
import { ChannelMediaReader } from './channel-media-reader.js';

const isChannelJid = (value) => /^\d+@newsletter$/.test(String(value || ''));
const seconds = (value) => {
  if (typeof value === 'number') return Math.floor(value);
  if (typeof value === 'string' && /^\d+$/.test(value)) return Number(value);
  if (value && typeof value.toNumber === 'function') return value.toNumber();
  return 0;
};

async function downloadMediaWithinLimit(socket, message, maxBytes) {
  const stream = await socket.downloadMediaMessage(message, 'stream', {});
  const chunks = [];
  let total = 0;
  for await (const chunk of stream) {
    total += chunk.length;
    if (total > maxBytes) {
      stream.destroy();
      throw new Error('Media exceeds the configured size limit.');
    }
    chunks.push(Buffer.from(chunk));
  }
  return Buffer.concat(chunks, total);
}

function hasUsableMediaKey(mediaMessage) {
  const key = mediaMessage?.mediaKey;
  return (key instanceof Uint8Array && key.byteLength > 0) || (typeof key === 'string' && key.length > 0);
}

export function getEmbeddedImageThumbnail(mediaMessage, maxBytes) {
  const raw = mediaMessage?.jpegThumbnail;
  let bytes;
  if (raw instanceof Uint8Array) {
    bytes = Buffer.from(raw);
  } else if (typeof raw === 'string') {
    const match = raw.match(/^(?:data:image\/jpeg;base64,)?([A-Za-z0-9+/]+={0,2})$/i);
    if (!match) return null;
    const encoded = match[1];
    bytes = Buffer.from(encoded, 'base64');
    if (bytes.toString('base64').replace(/=+$/, '') !== encoded.replace(/=+$/, '')) return null;
  } else {
    return null;
  }
  if (bytes.length < 3 || bytes.length > maxBytes || bytes[0] !== 0xff || bytes[1] !== 0xd8 || bytes[2] !== 0xff) {
    return null;
  }
  return bytes;
}

function decodeFetchedMessages(node) {
  const found = [];
  const visit = (part) => {
    if (!part || typeof part !== 'object') return;
    if (part.tag === 'message' && (Buffer.isBuffer(part.content) || part.content instanceof Uint8Array)) {
      try {
        found.push(...getBinaryNodeMessages({ content: [part] }));
      } catch {
        return;
      }
    } else if (Array.isArray(part.content)) {
      for (const child of part.content) visit(child);
    }
  };
  visit(node);
  return found;
}

export async function recoverMediaMessage(socket, channelJid, messageId, timestamp) {
  const response = await socket.newsletterFetchMessages(channelJid, 5, Math.max(0, timestamp - 1), 0);
  const recovered = decodeFetchedMessages(response).find((candidate) => {
    const candidateId = String(candidate.key?.server_id || candidate.key?.id || '');
    if (candidateId !== messageId) return false;
    const content = extractMessageContent(candidate.message) || {};
    return hasUsableMediaKey(content.imageMessage || content.videoMessage);
  });
  if (!recovered) return null;
  return {
    ...recovered,
    key: { ...recovered.key, remoteJid: recovered.key?.remoteJid || channelJid },
  };
}

export class BaileysService {
  constructor({ config, log }) {
    this.config = config;
    this.log = log;
    this.mediaReader = new ChannelMediaReader({
      authDir: config.authDir,
      chromePath: config.chromeExecutablePath,
      log,
    });
    this.socket = null;
    this.authStore = null;
    this.status = 'disconnected';
    this.qrDataUrl = null;
    this.accountName = null;
    this.accountJid = null;
    this.intentionalClose = false;
    this.reconnectTimer = null;
    this.reconnectAttempts = 0;
    this.sourceMap = new Map();
    this.subscribedSources = new Set();
    this.ackCache = new Map();
    this.ackWaiters = new Map();
    this.syncRunning = false;
    this.publishRunning = false;
  }

  async report(action, payload) {
    try {
      return await callPhp(this.config.phpApiUrl, this.config.secret, { action, ...payload });
    } catch (error) {
      this.log('error', `PHP callback failed: ${safeError(error)}`);
      return null;
    }
  }

  async setStatus(status, extra = {}) {
    this.status = status;
    if (status !== 'waiting_qr') this.qrDataUrl = null;
    await this.report('connection-status', {
      status,
      accountName: this.accountName,
      accountJid: this.accountJid,
    });
    if (extra.log) this.log(extra.level || 'info', extra.log);
  }

  snapshot() {
    return {
      status: this.status,
      qrDataUrl: this.qrDataUrl,
      accountName: this.accountName,
      accountJid: this.accountJid,
      connected: Boolean(this.socket?.user),
      library: '@whiskeysockets/baileys 7.2.4',
      channelCapabilities: 'Baileys documents metadata, live updates, fetch, media download and Channel posting; real-account testing is required.',
      mediaReader: this.mediaReader.snapshot(),
    };
  }

  async refreshRuntimeSettings() {
    const result = await this.report('connector-settings', {});
    if (!result?.settings) return;
    this.config.pollSeconds = Math.max(5, Math.min(300, Number(result.settings.pollSeconds) || 20));
    this.config.maxMediaBytes = Math.max(1024, Math.min(24 * 1024 * 1024, Number(result.settings.maxMediaBytes) || 16 * 1024 * 1024));
  }

  async start() {
    await mkdir(this.config.authDir, { recursive: true, mode: 0o700 });
    void this.mediaReader.start().catch((error) => {
      this.log('error', `Media reader could not reconnect: ${safeError(error)}`);
    });
    const dbPath = path.join(this.config.authDir, 'session.sqlite');
    let hasSavedSession = false;
    try {
      const file = await stat(dbPath);
      hasSavedSession = file.size > 0;
    } catch {
      hasSavedSession = false;
    }
    if (hasSavedSession) {
      this.log('info', 'Saved WhatsApp session found; reconnecting.');
      await this.openSocket();
    }
  }

  async connect() {
    this.intentionalClose = false;
    if (this.socket && this.status !== 'disconnected') return this.snapshot();
    await this.openSocket();
    return this.snapshot();
  }

  async closeAuthStore(removeFiles = false) {
    if (this.authStore) {
      this.authStore.close();
      this.authStore = null;
    }
    if (removeFiles) {
      const base = path.join(this.config.authDir, 'session.sqlite');
      await Promise.all(['', '-wal', '-shm'].map((suffix) => rm(base + suffix, { force: true })));
    }
  }

  async disconnect() {
    this.intentionalClose = true;
    clearTimeout(this.reconnectTimer);
    const socket = this.socket;
    this.socket = null;
    try {
      if (socket) await socket.logout();
    } catch (error) {
      this.log('warning', `WhatsApp logout returned an error: ${safeError(error)}`);
    } finally {
      await this.closeAuthStore(true);
      this.accountName = null;
      this.accountJid = null;
      this.subscribedSources.clear();
      this.sourceMap.clear();
      await this.setStatus('disconnected', { log: 'WhatsApp session disconnected and removed.' });
    }
    return this.snapshot();
  }

  async openSocket() {
    if (this.socket) return;
    this.intentionalClose = false;
    await mkdir(this.config.authDir, { recursive: true, mode: 0o700 });
    this.status = 'connecting';
    this.qrDataUrl = null;
    await this.report('connection-status', { status: 'connecting' });
    try {
      this.authStore = await useSqliteAuthState({
        dbPath: path.join(this.config.authDir, 'session.sqlite'),
        driver: 'node:sqlite',
      });
      const socket = makeWASocket({
        auth: this.authStore.state,
        logger: pino({ level: 'silent' }),
        printQRInTerminal: false,
        markOnlineOnConnect: false,
      });
      this.socket = socket;
      socket.ev.on('creds.update', () => {
        void this.authStore?.saveCreds().catch((error) => this.log('error', `Could not persist session updates: ${safeError(error)}`));
      });
      socket.ev.on('connection.update', (update) => void this.onConnectionUpdate(update));
      socket.ev.on('messages.upsert', ({ messages, type }) => {
        for (const message of messages || []) {
          this.captureAck(message.key, message.update);
          if (type !== 'notify') continue;
          void this.handleIncomingMessage(message);
        }
      });
      socket.ev.on('messages.update', (updates) => {
        for (const { key, update } of updates || []) this.captureAck(key, update);
      });
      if (socket.user) {
        this.accountName = socket.user.name || null;
        this.accountJid = socket.user.id || null;
      }
    } catch (error) {
      this.socket = null;
      await this.closeAuthStore();
      await this.setStatus('connection_lost', { level: 'error', log: `WhatsApp connection could not start: ${safeError(error)}` });
      throw new Error(`WhatsApp connection could not start: ${safeError(error)}`);
    }
  }

  async onConnectionUpdate({ connection, qr, lastDisconnect }) {
    if (qr) {
      try {
        this.qrDataUrl = await QRCode.toDataURL(qr, { errorCorrectionLevel: 'M', margin: 2, width: 280 });
        await this.setStatus('waiting_qr');
      } catch (error) {
        this.log('error', `QR display generation failed: ${safeError(error)}`);
        await this.setStatus('connection_lost');
      }
    }
    if (connection === 'connecting') await this.setStatus('connecting');
    if (connection === 'open') {
      this.reconnectAttempts = 0;
      this.subscribedSources.clear();
      this.accountName = this.socket?.user?.name || null;
      this.accountJid = this.socket?.user?.id || null;
      await this.setStatus('connected', { log: 'WhatsApp session connected.' });
      void this.syncSources().catch((error) => this.log('error', `Initial source sync failed: ${safeError(error)}`));
    }
    if (connection === 'close') {
      const code = lastDisconnect?.error?.output?.statusCode;
      this.socket = null;
      this.subscribedSources.clear();
      if (this.intentionalClose) return;
      if (code === DisconnectReason.loggedOut) {
        await this.closeAuthStore(true);
        await this.setStatus('authentication_expired', { level: 'warning', log: 'WhatsApp authentication expired; pair the account again.' });
        return;
      }
      await this.closeAuthStore();
      await this.setStatus('connection_lost', { level: 'warning', log: `WhatsApp connection closed${code ? ` (code ${code})` : ''}.` });
      if (code === DisconnectReason.connectionReplaced) return;
      const delay = code === DisconnectReason.restartRequired
        ? 0
        : Math.min(60_000, 2_000 * (2 ** Math.min(this.reconnectAttempts++, 5)));
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = setTimeout(() => {
        void this.openSocket().catch((error) => this.log('error', safeError(error)));
      }, delay);
    }
  }

  captureAck(key, update = {}) {
    if (update?.status !== 2 && !key?.server_id) return;
    const serverId = key?.server_id || update?.key?.server_id;
    const id = key?.id || update?.key?.id;
    if (!id || !serverId) return;
    const ack = { serverId: String(serverId), receivedAt: Date.now() };
    this.ackCache.set(String(id), ack);
    const waiter = this.ackWaiters.get(String(id));
    if (waiter) {
      clearTimeout(waiter.timer);
      this.ackWaiters.delete(String(id));
      waiter.resolve(ack);
    }
    for (const [cacheKey, value] of this.ackCache) {
      if (value.receivedAt < Date.now() - 120_000) this.ackCache.delete(cacheKey);
    }
  }

  async waitForAck(messageId, timeoutMs = 30_000) {
    const cached = this.ackCache.get(String(messageId));
    if (cached) return cached;
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        this.ackWaiters.delete(String(messageId));
        reject(new Error('WhatsApp did not confirm the post. Delivery is uncertain; check the channel before retrying.'));
      }, timeoutMs);
      this.ackWaiters.set(String(messageId), { resolve, reject, timer });
    });
  }

  async resolveChannel(input) {
    const value = String(input || '').trim();
    if (isChannelJid(value)) return { type: 'jid', key: value };
    const invite = value.match(/whatsapp\.com\/channel\/([a-zA-Z0-9_-]+)/i)?.[1] || value;
    if (!/^[a-zA-Z0-9_-]{8,100}$/.test(invite)) throw new Error('Enter a WhatsApp Channel link or channel JID.');
    return { type: 'invite', key: invite };
  }

  async sourceInfo(sourceId) {
    const result = await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'source-info', sourceId });
    if (!result?.source) throw new Error('Source was not found.');
    return result.source;
  }

  async testSource(sourceId) {
    if (!this.socket?.user) throw new Error('Connect a WhatsApp account before checking a source.');
    const source = await this.sourceInfo(sourceId);
    const input = source.external_id || source.source_url;
    const lookup = await this.resolveChannel(input);
    const metadata = await this.socket.newsletterMetadata(lookup.type, lookup.key);
    if (!metadata?.id || !isChannelJid(metadata.id)) throw new Error('WhatsApp did not return valid channel metadata.');
    await callPhp(this.config.phpApiUrl, this.config.secret, {
      sourceId,
      status: 'verified',
      channelJid: metadata.id,
      channelName: metadata.name,
      message: `Channel metadata verified: ${metadata.name || metadata.id}. This does not confirm post access.`,
      action: 'source-status',
    });
    return { id: metadata.id, name: metadata.name, description: metadata.description || null };
  }

  async verifyDestination(destinationId) {
    if (!this.socket?.user) throw new Error('Connect a WhatsApp account before checking a destination.');
    const result = await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'destination-info', destinationId });
    const destination = result?.destination;
    if (!destination) throw new Error('Destination was not found.');
    const lookup = await this.resolveChannel(destination.channel_jid || destination.channel_url);
    const metadata = await this.socket.newsletterMetadata(lookup.type, lookup.key);
    if (!metadata?.id || !isChannelJid(metadata.id)) throw new Error('WhatsApp did not return valid channel metadata.');
    await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'destination-metadata', destinationId, channelJid: metadata.id });
    return { id: metadata.id, name: metadata.name, note: 'Metadata is verified; publishing rights require an acknowledged test post.' };
  }

  async sendAndConfirm(jid, content, options = {}) {
    if (!this.socket?.user) throw new Error('WhatsApp is not connected.');
    const sent = await this.socket.sendMessage(jid, content, options);
    if (!sent?.key?.id) throw new Error('WhatsApp did not return a message identifier; delivery is uncertain.');
    if (sent.key.server_id) return { serverId: String(sent.key.server_id), key: sent.key };
    const ack = await this.waitForAck(sent.key.id);
    return { serverId: String(ack.serverId), key: sent.key };
  }

  async testPublish(destinationId, text) {
    if (typeof text !== 'string' || !text.trim() || text.length > 500) throw new Error('Enter a test post of 1–500 characters.');
    const result = await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'destination-info', destinationId });
    const destination = result?.destination;
    if (!destination?.channel_jid || !destination.metadata_verified_at) throw new Error('Verify destination metadata before posting a test.');
    const ack = await this.sendAndConfirm(destination.channel_jid, { text: text.trim() });
    try {
      await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'test-publish-result', destinationId, serverId: ack.serverId });
    } catch (error) {
      throw new Error(`WhatsApp acknowledged test post ${ack.serverId}, but ChannelBridge could not record permission. Check the Channel before trying another test. ${safeError(error)}`);
    }
    return { serverId: ack.serverId, confirmed: true };
  }

  async syncSources(sourceId = null) {
    if (this.syncRunning || !this.socket?.user) return { synced: false, reason: 'busy-or-disconnected' };
    this.syncRunning = true;
    let imported = 0;
    try {
      const result = await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'list-sources' });
      const sources = (result?.sources || []).filter((source) => !sourceId || Number(source.id) === Number(sourceId));
      this.sourceMap = new Map(sources.map((source) => [source.external_id, source]));
      const failures = [];
      for (const source of sources) {
        try {
          imported += await this.syncOneSource(source);
        } catch (error) {
          const message = safeError(error);
          failures.push(`source ${source.id}: ${message}`);
          await this.report('sync-log', { sourceId: source.id, eventType: 'sync', status: 'error', message });
        }
      }
      if (failures.length) throw new Error(`Source sync incomplete. ${failures.join('; ')}`);
      return { synced: true, sources: sources.length, imported };
    } finally {
      this.syncRunning = false;
    }
  }

  parseCursor(value) {
    const match = String(value || '').match(/^v1:(\d+):(\d+)$/);
    return match ? { since: Number(match[1]), after: Number(match[2]) } : null;
  }

  async syncOneSource(source) {
    const jid = source.external_id;
    if (!isChannelJid(jid)) throw new Error('Source has no verified channel identifier.');
    if (!this.subscribedSources.has(jid)) {
      const metadata = await this.socket.newsletterMetadata('jid', jid);
      if (!metadata?.id) throw new Error('Channel metadata is unavailable.');
      try {
        await this.socket.newsletterFollow(jid);
      } catch (error) {
        await this.report('sync-log', { sourceId: source.id, eventType: 'follow', status: 'warning', message: `Channel follow was not confirmed; periodic access will still be tested: ${safeError(error)}` });
      }
      try {
        const subscription = await this.socket.subscribeNewsletterUpdates(jid);
        if (!subscription) {
          await this.report('sync-log', { sourceId: source.id, eventType: 'subscription', status: 'warning', message: 'WhatsApp did not grant a live update subscription; periodic channel sync will be used.' });
        }
      } catch (error) {
        await this.report('sync-log', { sourceId: source.id, eventType: 'subscription', status: 'warning', message: `Live update subscription failed; periodic channel sync will be used: ${safeError(error)}` });
      }
      this.subscribedSources.add(jid);
    }
    let cursor = this.parseCursor(source.last_cursor);
    if (!cursor) {
      const baseline = Math.floor(Date.now() / 1000);
      await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'source-checkpoint', sourceId: source.id, cursor: `v1:${baseline}:0` });
      await this.report('sync-log', { sourceId: source.id, eventType: 'baseline', status: 'info', message: 'Monitoring baseline set; existing channel history was not imported.' });
      return 0;
    }
    let imported = 0;
    for (let page = 0; page < 5; page++) {
      const response = await this.socket.newsletterFetchMessages(jid, 50, cursor.since, cursor.after);
      const messages = decodeFetchedMessages(response)
        .map((message) => ({ ...message, key: { ...message.key, remoteJid: message.key?.remoteJid || jid } }))
        .sort((a, b) => seconds(a.messageTimestamp) - seconds(b.messageTimestamp));
      if (!messages.length) break;
      for (const message of messages) {
        const timestamp = seconds(message.messageTimestamp);
        if (timestamp && timestamp < cursor.since) continue;
        const serverId = String(message.key?.server_id || message.key?.id || '');
        if (!serverId) continue;
        const result = await this.importMessage(source, message);
        if (!result) continue;
        imported += result.duplicate ? 0 : 1;
        const nextSince = Math.max(cursor.since, timestamp || cursor.since);
        const serverNumber = /^\d+$/.test(serverId) ? Number(serverId) : cursor.after;
        cursor = { since: nextSince, after: Math.max(cursor.after, serverNumber) };
        await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'source-checkpoint', sourceId: source.id, cursor: `v1:${cursor.since}:${cursor.after}` });
      }
      if (messages.length < 50) break;
    }
    await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'source-sync-complete', sourceId: source.id });
    return imported;
  }

  async handleIncomingMessage(message) {
    const jid = message?.key?.remoteJid;
    if (!isChannelJid(jid) || !this.socket?.user) return;
    const source = this.sourceMap.get(jid);
    if (!source) return;
    try {
      const result = await this.importMessage(source, message);
      if (result) {
        const timestamp = seconds(message.messageTimestamp) || Math.floor(Date.now() / 1000);
        const old = this.parseCursor(source.last_cursor) || { since: 0, after: 0 };
        const serverId = String(message.key?.server_id || message.key?.id || '');
        const after = /^\d+$/.test(serverId) ? Number(serverId) : old.after;
        source.last_cursor = `v1:${Math.max(old.since, timestamp)}:${Math.max(old.after, after)}`;
        await callPhp(this.config.phpApiUrl, this.config.secret, { action: 'source-checkpoint', sourceId: source.id, cursor: source.last_cursor });
      }
    } catch (error) {
      await this.report('sync-log', { sourceId: source.id, eventType: 'import', status: 'error', message: safeError(error) });
    }
  }

  async importMessage(source, message) {
    const content = extractMessageContent(message.message) || {};
    const post = getChannelPost({ ...message, message: content });
    if (!post.messageId) return null;
    const detected = await callPhp(this.config.phpApiUrl, this.config.secret, {
      action: 'detect-post',
      sourceId: Number(source.id),
      messageId: post.messageId,
      timestamp: post.timestamp,
      contentType: post.contentType,
      text: post.text,
    });
    if (detected.duplicate) return detected;
    let contentType = post.contentType;
    let mediaBase64 = null;
    let skipReason = null;
    if (post.mediaType) {
      await callPhp(this.config.phpApiUrl, this.config.secret, {
        action: 'post-status',
        sourceId: Number(source.id),
        messageId: post.messageId,
        status: 'downloading',
      });
      const fileLength = seconds(post.mediaMessage.fileLength);
      const thumbnail = post.mediaType === 'imageMessage'
        ? getEmbeddedImageThumbnail(post.mediaMessage, this.config.maxMediaBytes)
        : null;
      const useThumbnail = async () => {
        if (!thumbnail) return false;
        mediaBase64 = thumbnail.toString('base64');
        await this.report('sync-log', {
          sourceId: source.id,
          eventType: 'media_thumbnail',
          status: 'warning',
          message: 'Using the embedded low-resolution image preview because the full image was unavailable.',
        });
        this.log('warning', `Using embedded JPEG preview for source post ${post.messageId}.`);
        return true;
      };
      const readImageFromWeb = async () => {
        if (post.mediaType !== 'imageMessage' || !this.mediaReader.isReady) return null;
        try {
          const result = await this.mediaReader.downloadImage({
            channelJid: message.key?.remoteJid,
            messageId: post.messageId,
            timestamp: post.timestamp,
            caption: post.text,
            maxBytes: this.config.maxMediaBytes,
          });
          if (!result?.bytes?.length) {
            this.log('warning', `The Web media reader could not find a matching full image for source post ${post.messageId}.`);
            return null;
          }
          this.log('info', `Downloaded full image for source post ${post.messageId} with the Web media reader (${result.bytes.length} bytes).`);
          return result.bytes;
        } catch (error) {
          await this.report('sync-log', {
            sourceId: source.id,
            eventType: 'media_reader',
            status: 'warning',
            message: `The Web media reader could not download the full image: ${safeError(error)}`,
          });
          this.log('warning', `Web media-reader download failed for source post ${post.messageId}: ${safeError(error)}`);
          return null;
        }
      };
      if (fileLength && fileLength > this.config.maxMediaBytes && !thumbnail) {
        contentType = 'unsupported';
        skipReason = 'Media exceeds the configured size limit.';
      } else if (fileLength && fileLength > this.config.maxMediaBytes) {
        await useThumbnail();
      } else {
        let readerAttempted = false;
        let downloaded = null;
        if (post.mediaType === 'imageMessage' && !hasUsableMediaKey(post.mediaMessage)) {
          readerAttempted = true;
          downloaded = await readImageFromWeb();
        }
        if (downloaded) {
          mediaBase64 = downloaded.toString('base64');
        } else if (!hasUsableMediaKey(post.mediaMessage) && thumbnail) {
          await useThumbnail();
        } else {
          try {
            let mediaMessage = message;
            if (!hasUsableMediaKey(post.mediaMessage) && isChannelJid(message.key?.remoteJid)) {
              try {
                const recovered = await recoverMediaMessage(this.socket, message.key.remoteJid, post.messageId, post.timestamp);
                if (recovered) {
                  mediaMessage = recovered;
                  this.log('info', `Recovered media key for source post ${post.messageId} from channel history.`);
                }
              } catch (error) {
                await this.report('sync-log', { sourceId: source.id, eventType: 'media_recovery', status: 'warning', message: `Could not refetch source media metadata: ${safeError(error)}` });
              }
            }
            const bytes = await downloadMediaWithinLimit(this.socket, mediaMessage, this.config.maxMediaBytes);
            mediaBase64 = bytes.toString('base64');
          } catch (error) {
            if (!readerAttempted) {
              downloaded = await readImageFromWeb();
              if (downloaded) mediaBase64 = downloaded.toString('base64');
            }
            if (!mediaBase64 && !await useThumbnail()) {
              contentType = 'unsupported';
              skipReason = `Channel media download failed: ${safeError(error)}`;
              await this.report('sync-log', { sourceId: source.id, eventType: 'media', status: 'warning', message: `Channel media was not imported: ${safeError(error)}` });
            }
          }
        }
      }
    }
    return callPhp(this.config.phpApiUrl, this.config.secret, {
      action: 'import',
      sourceId: Number(source.id),
      messageId: post.messageId,
      timestamp: post.timestamp,
      contentType,
      text: post.text,
      mediaBase64,
      poll: post.poll,
      skipReason,
    });
  }

  async publishOnce() {
    if (this.publishRunning || !this.socket?.user) return;
    this.publishRunning = true;
    try {
      const result = await this.report('claim-publications', {});
      for (const item of result?.items || []) await this.publishOne(item);
    } finally {
      this.publishRunning = false;
    }
  }

  async publishOne(item) {
    let didAttemptSend = false;
    try {
      const content = {};
      if (item.content_type === 'image' && item.mediaBase64) {
        content.image = Buffer.from(item.mediaBase64, 'base64');
        if (item.content_text) content.caption = item.content_text;
      } else if (item.content_type === 'video' && item.mediaBase64) {
        content.video = Buffer.from(item.mediaBase64, 'base64');
        if (item.content_text) content.caption = item.content_text;
      } else if (item.content_type === 'poll' && item.poll && Array.isArray(item.poll.values)) {
        content.poll = {
          name: item.poll.name,
          values: item.poll.values,
          selectableCount: Number(item.poll.selectableCount) || 0,
        };
      } else if (item.content_type === 'album' && Array.isArray(item.albumMediaBase64) && item.albumMediaBase64.length >= 2) {
        const images = item.albumMediaBase64.map((base64) => Buffer.from(base64, 'base64'));
        const album = await this.sendAndConfirm(item.channel_jid, {
          album: {
            expectedImageCount: images.length,
            expectedVideoCount: 0,
          },
        });
        const parent = album.key;
        for (let i = 0; i < images.length; i += 1) {
          const child = {
            image: images[i],
            association: {
              type: 'MEDIA_ALBUM',
              parent,
            },
          };
          if (i === 0 && item.content_text) child.caption = item.content_text;
          const childSent = await this.socket.sendMessage(item.channel_jid, child);
          if (!childSent?.key?.id) {
            throw new Error('WhatsApp did not accept an album image; the album is incomplete.');
          }
        }
        try {
          await callPhp(this.config.phpApiUrl, this.config.secret, {
            action: 'publish-result',
            queueId: Number(item.queue_id),
            lockToken: item.lockToken,
            success: true,
            serverId: album.serverId,
          });
        } catch (error) {
          this.log('error', `WhatsApp acknowledged album queue item ${item.queue_id} as ${album.serverId}, but ChannelBridge could not record it: ${safeError(error)}`);
        }
        return;
      } else if (item.content_type === 'text' || item.content_type === 'link') {
        content.text = item.content_text || '';
      } else {
        throw new Error('This post type or its media is unavailable for safe channel publishing.');
      }
      didAttemptSend = true;
      const ack = await this.sendAndConfirm(item.channel_jid, content);
      try {
        await callPhp(this.config.phpApiUrl, this.config.secret, {
          action: 'publish-result',
          queueId: Number(item.queue_id),
          lockToken: item.lockToken,
          success: true,
          serverId: ack.serverId,
        });
      } catch (error) {
        this.log('error', `WhatsApp acknowledged queue item ${item.queue_id} as ${ack.serverId}, but ChannelBridge could not record it: ${safeError(error)}`);
      }
    } catch (error) {
      const status = Number(error?.output?.statusCode || error?.statusCode || 0);
      const definitelyRejected = status === 429;
      const retryable = didAttemptSend && definitelyRejected;
      try {
        await callPhp(this.config.phpApiUrl, this.config.secret, {
          action: 'publish-result',
          queueId: Number(item.queue_id),
          lockToken: item.lockToken,
          success: false,
          retryable,
          error: safeError(error),
        });
      } catch (resultError) {
        this.log('error', `Could not record queue item ${item.queue_id} failure: ${safeError(resultError)}`);
      }
      this.log('warning', `Queue item ${item.queue_id} failed: ${safeError(error)}`);
    }
  }

  async command(action, input = {}) {
    if (action === 'status') return this.snapshot();
    if (action === 'connect') return this.connect();
    if (action === 'disconnect') return this.disconnect();
    if (action === 'media-reader-connect') return this.mediaReader.connect();
    if (action === 'media-reader-disconnect') return this.mediaReader.disconnect();
    if (action === 'source-test') return this.testSource(input.sourceId);
    if (action === 'sync') return this.syncSources(input.sourceId ? Number(input.sourceId) : null);
    if (action === 'verify-destination') return this.verifyDestination(input.destinationId);
    if (action === 'test-publish') return this.testPublish(input.destinationId, input.text);
    throw new Error('Unsupported connector command.');
  }

  async shutdown() {
    this.intentionalClose = true;
    clearTimeout(this.reconnectTimer);
    try {
      await this.mediaReader.shutdown();
    } catch (error) {
      this.log('warning', `Media reader shutdown reported an error: ${safeError(error)}`);
    }
    const socket = this.socket;
    this.socket = null;
    try {
      socket?.end(new Error('Connector process is stopping.'));
    } catch (error) {
      this.log('warning', `Socket shutdown reported an error: ${safeError(error)}`);
    }
    await this.closeAuthStore();
    this.log('info', 'Connector stopped; saved session retained.');
    await this.setStatus('disconnected');
  }
}
