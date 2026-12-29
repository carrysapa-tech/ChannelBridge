import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { EventEmitter } from 'node:events';
import os from 'node:os';
import path from 'node:path';
import { Readable } from 'node:stream';
import { proto, useSqliteAuthState } from '@whiskeysockets/baileys';
import { BaileysService, getEmbeddedImageThumbnail, recoverMediaMessage } from '../src/baileys-service.js';
import { ChannelMediaReader, downloadBoundedChannelImage, findMatchingChannelImage } from '../src/channel-media-reader.js';
import { getChannelPost } from '../src/channel-content.js';
import { signedHeaders, verifySignedRequest } from '../src/security.js';
import { getConnectorListenerConfig, validatePhpApiUrl } from '../src/deployment-config.js';

const secret = 'a'.repeat(64);

test('managed Node hosting uses its assigned port and explicit public listener', () => {
  assert.deepEqual(getConnectorListenerConfig({
    CONNECTOR_HOST: '0.0.0.0',
    CONNECTOR_PORT: '3080',
    PORT: '4567',
  }), { host: '0.0.0.0', port: 4567, publicListener: true });
  assert.throws(() => getConnectorListenerConfig({ CONNECTOR_HOST: '192.0.2.1' }), /CONNECTOR_HOST/);
  assert.throws(() => getConnectorListenerConfig({ PORT: '70000' }), /valid TCP port/);
});

test('PHP API URL requires HTTPS unless it is a local development endpoint', () => {
  assert.equal(
    validatePhpApiUrl('https://channelbridge.example/api/whatsapp/connector.php'),
    'https://channelbridge.example/api/whatsapp/connector.php',
  );
  assert.equal(
    validatePhpApiUrl('http://localhost/ChannelBridge/api/whatsapp/connector.php'),
    'http://localhost/ChannelBridge/api/whatsapp/connector.php',
  );
  assert.throws(() => validatePhpApiUrl('http://channelbridge.example/api/whatsapp/connector.php'), /must use HTTPS/);
});

test('signed connector requests verify once and reject replays', () => {
  const body = JSON.stringify({ action: 'status' });
  const now = Date.now();
  const headers = signedHeaders(body, secret, now);
  const replayCache = new Map();
  const request = {
    body,
    timestamp: headers['X-ChannelBridge-Timestamp'],
    nonce: headers['X-ChannelBridge-Nonce'],
    signature: headers['X-ChannelBridge-Signature'],
  };
  assert.equal(verifySignedRequest(request, secret, replayCache, now), true);
  assert.equal(verifySignedRequest(request, secret, replayCache, now), false);
});

test('signed connector requests reject tampering, wrong secrets and stale timestamps', () => {
  const body = JSON.stringify({ action: 'status' });
  const now = Date.now();
  const headers = signedHeaders(body, secret, now);
  const request = {
    body,
    timestamp: headers['X-ChannelBridge-Timestamp'],
    nonce: headers['X-ChannelBridge-Nonce'],
    signature: headers['X-ChannelBridge-Signature'],
  };
  assert.equal(verifySignedRequest({ ...request, body: body + ' ' }, secret, new Map(), now), false);
  assert.equal(verifySignedRequest(request, 'b'.repeat(64), new Map(), now), false);
  assert.equal(verifySignedRequest(request, secret, new Map(), now + 301_000), false);
});

test('channel text and captions are preserved without rewriting', () => {
  const caption = '  Original caption with https://example.test/a?b=c  ';
  const post = getChannelPost({
    key: { id: 'post-id', server_id: '12345' },
    messageTimestamp: 1_800_000_000,
    message: { imageMessage: { caption } },
  });
  assert.equal(post.contentType, 'image');
  assert.equal(post.text, caption);
  assert.equal(post.messageId, '12345');
  assert.equal(post.timestamp, 1_800_000_000);
});

test('links remain unchanged and unsupported payloads are not classified as text', () => {
  const link = 'Visit https://example.test/page';
  assert.equal(getChannelPost({ message: { extendedTextMessage: { text: link } } }).contentType, 'link');
  assert.equal(getChannelPost({ message: { pollCreationMessage: { name: 'Question?' } } }).contentType, 'unsupported');
});

test('text polls preserve the question, options, and selection count', () => {
  const post = getChannelPost({
    key: { id: 'poll-id', server_id: '12346' },
    message: {
      pollCreationMessageV3: {
        name: 'Which option?',
        selectableOptionsCount: 1,
        pollType: 0,
        options: [{ optionName: 'First' }, { optionName: 'Second' }],
      },
    },
  });
  assert.equal(post.contentType, 'poll');
  assert.equal(post.text, 'Which option?');
  assert.deepEqual(post.poll, { name: 'Which option?', values: ['First', 'Second'], selectableCount: 1 });
});

test('quiz and image polls are not recreated as ordinary text polls', () => {
  const quiz = getChannelPost({
    message: {
      pollCreationMessageV6: {
        name: 'Quiz?',
        pollType: 1,
        correctAnswer: { optionName: 'Correct' },
        options: [{ optionName: 'Correct' }, { optionName: 'Other' }],
      },
    },
  });
  const imagePoll = getChannelPost({
    message: {
      pollCreationMessage: {
        name: 'Choose a photo?',
        pollContentType: 2,
        options: [{ optionName: 'First' }, { optionName: 'Second' }],
      },
    },
  });
  assert.equal(quiz.contentType, 'quiz');
  assert.equal(imagePoll.contentType, 'unsupported');
});

test('quiz type inside the future-proof poll wrapper is identified', () => {
  const post = getChannelPost({
    message: {
      pollCreationMessageV4: {
        message: {
          pollCreationMessageV6: {
            name: 'Wrapped quiz?',
            pollType: 1,
            options: [{ optionName: 'First' }, { optionName: 'Second' }],
          },
        },
      },
    },
  });
  assert.equal(post.contentType, 'quiz');
});

test('media recovery refetches only the matching post with a usable media key', async () => {
  const mediaMessage = proto.WebMessageInfo.encode({
    key: { remoteJid: '123@newsletter', id: 'media-post' },
    messageTimestamp: 1_800_000_000,
    message: { imageMessage: { mediaKey: Buffer.from([1, 2, 3]), mimetype: 'image/jpeg' } },
  }).finish();
  const missingKeyMessage = proto.WebMessageInfo.encode({
    key: { remoteJid: '123@newsletter', id: 'media-post' },
    messageTimestamp: 1_800_000_000,
    message: { imageMessage: { mimetype: 'image/jpeg' } },
  }).finish();
  let fetchArgs;
  const socket = {
    newsletterFetchMessages: async (...args) => {
      fetchArgs = args;
      return {
        tag: 'iq',
        content: [
          { tag: 'message', attrs: {}, content: missingKeyMessage },
          { tag: 'message', attrs: {}, content: mediaMessage },
        ],
      };
    },
  };
  const recovered = await recoverMediaMessage(socket, '123@newsletter', 'media-post', 1_800_000_000);
  assert.deepEqual(fetchArgs, ['123@newsletter', 5, 1_799_999_999, 0]);
  assert.equal(recovered.key.remoteJid, '123@newsletter');
  assert.deepEqual(Buffer.from(recovered.message.imageMessage.mediaKey, 'base64'), Buffer.from([1, 2, 3]));
});

test('embedded JPEG thumbnails are accepted as bounded image fallbacks', () => {
  const jpeg = Buffer.from('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAAA/2gAIAQMBAT8BP//EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQIBAT8BP//EABQQAQAAAAAAAAAAAAAAAAAAABD/2gAIAQEABj8CP//EABQQAQAAAAAAAAAAAAAAAAAAABD/2gAIAQEAAT8h/9oADAMBAAIAAwAAABAf/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPxB//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPxB//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxB//9k=', 'base64');
  assert.deepEqual(getEmbeddedImageThumbnail({ jpegThumbnail: jpeg.toString('base64') }, jpeg.length), jpeg);
  assert.deepEqual(getEmbeddedImageThumbnail({ jpegThumbnail: jpeg }, jpeg.length), jpeg);
  assert.equal(getEmbeddedImageThumbnail({ jpegThumbnail: jpeg }, jpeg.length - 1), null);
  assert.equal(getEmbeddedImageThumbnail({ jpegThumbnail: Buffer.from([1, 2, 3]) }, 100), null);
});

test('Channel Web reader matches exact image IDs and only falls back to unique timestamp and caption', () => {
  const exact = { id: { id: 'target-id' }, type: 'image', hasMedia: true, timestamp: 100, body: 'caption' };
  const fallback = { id: { id: 'other-id' }, type: 'image', hasMedia: true, timestamp: 100, body: 'caption' };
  assert.equal(findMatchingChannelImage([fallback, exact], {
    messageId: 'target-id',
    timestamp: 100,
    caption: 'caption',
  }), exact);
  assert.equal(findMatchingChannelImage([fallback], {
    messageId: 'missing-id',
    timestamp: 100,
    caption: 'caption',
  }), fallback);
  assert.equal(findMatchingChannelImage([fallback, { ...fallback, id: { id: 'another-id' } }], {
    messageId: 'missing-id',
    timestamp: 100,
    caption: 'caption',
  }), null);
});

test('Channel Web reader validates image MIME and enforces the streamed media size limit', async () => {
  const message = (bytes, mimetype = 'image/jpeg') => ({
    type: 'image',
    hasMedia: true,
    downloadMediaStream: async () => ({
      mimetype,
      filesize: bytes.length,
      stream: Readable.from([bytes]),
    }),
  });
  const bytes = Buffer.from([0xff, 0xd8, 0xff, 1, 2]);
  assert.deepEqual(await downloadBoundedChannelImage(message(bytes), 10), {
    bytes,
    mimetype: 'image/jpeg',
  });
  await assert.rejects(downloadBoundedChannelImage(message(bytes), 4), /size limit/);
  await assert.rejects(downloadBoundedChannelImage(message(bytes, 'image/svg+xml'), 10), /unsupported image type/);
});

test('media reader exposes a QR, becomes ready, and disconnects without deleting its session', async () => {
  const client = new EventEmitter();
  client.initialize = async () => client.emit('qr', 'test-qr');
  client.destroy = async () => {};
  let exposedQrSent = false;
  client.pupPage = {
    exposeFunction: async (name, handler) => { client.pupPage[name] = handler; },
    evaluate: async () => {
      if (!exposedQrSent) client.pupPage.onChannelBridgePaintedQr('painted-qr');
      exposedQrSent = true;
      return true;
    },
  };
  let clientOptions;
  let encodedQr;
  const reader = new ChannelMediaReader({
    authDir: os.tmpdir(),
    chromePath: process.execPath,
    log: () => {},
    createClient: (options) => {
      clientOptions = options;
      return client;
    },
    createAuthStrategy: () => ({}),
    encodeQr: async (qr) => {
      encodedQr = qr;
      return 'data:image/png;base64,dGVzdA==';
    },
  });
  const status = await reader.connect();
  for (let attempt = 0; attempt < 100 && !encodedQr; attempt++) {
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
  assert.equal(clientOptions.userAgent, false);
  assert.equal(clientOptions.puppeteer.executablePath, process.execPath);
  assert.equal(status.status, 'connecting');
  assert.equal(reader.snapshot().status, 'waiting_qr');
  assert.equal(encodedQr, 'painted-qr');
  assert.equal(reader.snapshot().qrDataUrl, 'data:image/png;base64,dGVzdA==');
  client.emit('ready');
  assert.equal(reader.isReady, true);
  assert.equal((await reader.disconnect()).status, 'disconnected');
});

test('media reader reconnects once when WhatsApp Web detaches its page frame', async () => {
  let createdClients = 0;
  let destroyedClients = 0;
  const image = {
    type: 'image',
    hasMedia: true,
    timestamp: 100,
    body: 'caption',
    id: { id: 'target-id' },
    downloadMediaStream: async () => ({
      mimetype: 'image/jpeg',
      filesize: 4,
      stream: Readable.from([Buffer.from([0xff, 0xd8, 0xff, 0xd9])]),
    }),
  };
  const reader = new ChannelMediaReader({
    authDir: os.tmpdir(),
    chromePath: process.execPath,
    log: () => {},
    createAuthStrategy: () => ({}),
    readyTimeoutMs: 100,
    createClient: () => {
      const client = new EventEmitter();
      const id = ++createdClients;
      client.initialize = async () => {
        if (id === 1) client.emit('ready');
        else setTimeout(() => client.emit('ready'), 20);
      };
      client.destroy = async () => { destroyedClients++; };
      client.pupPage = {
        exposeFunction: async () => {},
        evaluate: async () => false,
      };
      client.getChannels = async () => {
        if (id === 1) throw new Error("Attempted to use detached Frame 'reader-frame'.");
        return [{
          id: { _serialized: '123@newsletter' },
          fetchMessages: async () => [image],
        }];
      };
      return client;
    },
  });
  await reader.connect();
  for (let attempt = 0; attempt < 100 && !reader.isReady; attempt++) {
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
  assert.equal(reader.isReady, true);
  const result = await reader.downloadImage({
    channelJid: '123@newsletter',
    messageId: 'target-id',
    timestamp: 100,
    caption: 'caption',
    maxBytes: 16,
  });
  assert.deepEqual(result.bytes, Buffer.from([0xff, 0xd8, 0xff, 0xd9]));
  assert.equal(createdClients, 2);
  assert.equal(destroyedClients, 1);
  assert.equal(reader.isReady, true);
  await reader.disconnect();
});

test('media reader stops its owned Chrome process when client destroy leaves it running', async () => {
  const browserProcess = new EventEmitter();
  browserProcess.exitCode = null;
  browserProcess.signalCode = null;
  let killCount = 0;
  browserProcess.kill = () => {
    killCount++;
    browserProcess.signalCode = 'SIGTERM';
    browserProcess.emit('exit', null, 'SIGTERM');
    return true;
  };
  const client = new EventEmitter();
  client.pupBrowser = { process: () => browserProcess };
  client.initialize = async () => client.emit('ready');
  client.destroy = async () => {};
  const reader = new ChannelMediaReader({
    authDir: os.tmpdir(),
    chromePath: process.execPath,
    log: () => {},
    createClient: () => client,
    createAuthStrategy: () => ({}),
    browserShutdownTimeoutMs: 1,
  });

  await reader.connect();
  for (let attempt = 0; attempt < 100 && !reader.isReady; attempt++) {
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
  assert.equal(reader.isReady, true);
  await reader.disconnect();
  assert.equal(killCount, 1);
  assert.equal(browserProcess.signalCode, 'SIGTERM');
});

test('media reader serializes concurrent starts and retries transient startup failures', async () => {
  let createdClients = 0;
  let releaseFirstInitialize;
  const firstInitialize = new Promise((resolve) => {
    releaseFirstInitialize = resolve;
  });
  const reader = new ChannelMediaReader({
    authDir: os.tmpdir(),
    chromePath: process.execPath,
    log: () => {},
    reconnectBaseDelayMs: 1,
    reconnectMaxDelayMs: 2,
    createAuthStrategy: () => ({}),
    createClient: () => {
      const client = new EventEmitter();
      const id = ++createdClients;
      client.initialize = async () => {
        if (id === 1) {
          await firstInitialize;
          throw new Error('Temporary browser startup failure.');
        }
        client.emit('ready');
      };
      client.destroy = async () => {};
      return client;
    },
  });

  const starts = [reader.connect(), reader.connect()];
  for (let attempt = 0; attempt < 100 && createdClients === 0; attempt++) {
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
  assert.equal(createdClients, 1);
  releaseFirstInitialize();
  await Promise.all(starts);

  for (let attempt = 0; attempt < 100 && !reader.isReady; attempt++) {
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
  assert.equal(createdClients, 2);
  assert.equal(reader.isReady, true);
  await reader.disconnect();
});

test('manual media-reader disconnect cancels scheduled reconnects', async () => {
  let createdClients = 0;
  const reader = new ChannelMediaReader({
    authDir: os.tmpdir(),
    chromePath: process.execPath,
    log: () => {},
    reconnectBaseDelayMs: 50,
    reconnectMaxDelayMs: 50,
    createAuthStrategy: () => ({}),
    createClient: () => {
      createdClients++;
      const client = new EventEmitter();
      client.initialize = async () => {
        throw new Error('Temporary browser startup failure.');
      };
      client.destroy = async () => {};
      return client;
    },
  });

  await reader.connect();
  for (let attempt = 0; attempt < 100 && reader.snapshot().status !== 'error'; attempt++) {
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
  assert.equal(reader.snapshot().status, 'error');
  assert.equal(reader.snapshot().retryScheduled, true);
  await reader.disconnect();
  await new Promise((resolve) => setTimeout(resolve, 75));
  assert.equal(createdClients, 1);
  assert.equal(reader.snapshot().status, 'disconnected');
  assert.equal(reader.snapshot().retryScheduled, false);
});

test('full-resolution reader media is imported before a thumbnail and creates one import', async () => {
  const originalFetch = globalThis.fetch;
  const calls = [];
  globalThis.fetch = async (_url, options) => {
    const payload = JSON.parse(options.body);
    calls.push(payload);
    return { ok: true, status: 200, json: async () => ({ ok: true, duplicate: false }) };
  };
  try {
    const service = new BaileysService({
      config: { authDir: os.tmpdir(), phpApiUrl: 'http://localhost/api', secret, maxMediaBytes: 1024 },
      log: () => {},
    });
    const fullImage = Buffer.from([0xff, 0xd8, 0xff, 1, 2, 3]);
    service.mediaReader = {
      isReady: true,
      downloadImage: async () => ({ bytes: fullImage, mimetype: 'image/jpeg' }),
    };
    const thumbnail = Buffer.from([0xff, 0xd8, 0xff, 4, 5]);
    await service.importMessage({ id: 1 }, {
      key: { remoteJid: '123@newsletter', server_id: 'image-1' },
      messageTimestamp: 1_800_000_000,
      message: { imageMessage: { caption: 'caption', jpegThumbnail: thumbnail } },
    });
    const imports = calls.filter((call) => call.action === 'import');
    assert.equal(imports.length, 1);
    assert.equal(imports[0].mediaBase64, fullImage.toString('base64'));
    assert.equal(imports[0].contentType, 'image');
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('thumbnail is used when the full-resolution reader has no matching image', async () => {
  const originalFetch = globalThis.fetch;
  const calls = [];
  globalThis.fetch = async (_url, options) => {
    const payload = JSON.parse(options.body);
    calls.push(payload);
    return { ok: true, status: 200, json: async () => ({ ok: true, duplicate: false }) };
  };
  try {
    const service = new BaileysService({
      config: { authDir: os.tmpdir(), phpApiUrl: 'http://localhost/api', secret, maxMediaBytes: 1024 },
      log: () => {},
    });
    service.mediaReader = {
      isReady: true,
      downloadImage: async () => null,
    };
    const thumbnail = Buffer.from([0xff, 0xd8, 0xff, 4, 5]);
    await service.importMessage({ id: 1 }, {
      key: { remoteJid: '123@newsletter', server_id: 'image-2' },
      messageTimestamp: 1_800_000_001,
      message: { imageMessage: { caption: 'caption', jpegThumbnail: thumbnail } },
    });
    const imports = calls.filter((call) => call.action === 'import');
    assert.equal(imports.length, 1);
    assert.equal(imports[0].mediaBase64, thumbnail.toString('base64'));
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('SQLite authentication keys and credentials persist when reopened', async () => {
  const directory = await mkdtemp(path.join(os.tmpdir(), 'channelbridge-auth-test-'));
  const dbPath = path.join(directory, 'session.sqlite');
  let first;
  let second;
  try {
    first = await useSqliteAuthState({ dbPath, driver: 'node:sqlite' });
    await first.state.keys.set({ session: { 'test-session-key': { key: Buffer.from([1, 2, 3]) } } });
    first.state.creds.registered = true;
    await first.saveCreds();
    first.close();
    first = null;

    second = await useSqliteAuthState({ dbPath, driver: 'node:sqlite' });
    assert.deepEqual(await second.state.keys.get('session', ['test-session-key']), {
      'test-session-key': { key: Buffer.from([1, 2, 3]) },
    });
    assert.equal(second.state.creds.registered, true);
  } finally {
    second?.close();
    first?.close();
    await rm(directory, { recursive: true, force: true });
  }
});
