import { createHmac, randomBytes, timingSafeEqual } from 'node:crypto';

export function signedHeaders(body, secret, now = Date.now()) {
  const timestamp = String(Math.floor(now / 1000));
  const nonce = randomBytes(32).toString('hex');
  const signature = createHmac('sha256', secret).update(`${timestamp}.${nonce}.${body}`).digest('hex');
  return {
    'X-ChannelBridge-Timestamp': timestamp,
    'X-ChannelBridge-Nonce': nonce,
    'X-ChannelBridge-Signature': signature,
  };
}

export function verifySignedRequest({ body, timestamp, nonce, signature }, secret, replayCache, now = Date.now()) {
  if (!/^\d+$/.test(timestamp || '') || Math.abs(Math.floor(now / 1000) - Number(timestamp)) > 300) return false;
  if (!/^[a-f0-9]{64}$/.test(nonce || '') || !/^[a-f0-9]{64}$/.test(signature || '')) return false;
  const expected = createHmac('sha256', secret).update(`${timestamp}.${nonce}.${body}`).digest();
  const received = Buffer.from(signature, 'hex');
  if (received.length !== expected.length || !timingSafeEqual(expected, received)) return false;
  for (const [key, expiresAt] of replayCache) {
    if (expiresAt <= now) replayCache.delete(key);
  }
  if (replayCache.has(nonce)) return false;
  replayCache.set(nonce, now + 300_000);
  return true;
}
