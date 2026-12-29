import { signedHeaders } from './security.js';

export async function callPhp(apiUrl, secret, payload, timeoutMs = 15_000) {
  const body = JSON.stringify(payload);
  const headers = signedHeaders(body, secret);
  const response = await fetch(apiUrl, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...headers },
    body,
    signal: AbortSignal.timeout(timeoutMs),
    redirect: 'error',
  });
  let result;
  try {
    result = await response.json();
  } catch {
    throw new Error(`PHP API returned an invalid response (HTTP ${response.status}).`);
  }
  if (!response.ok || !result?.ok) {
    throw new Error(result?.error || `PHP API returned HTTP ${response.status}.`);
  }
  return result;
}

export function safeError(error) {
  const text = error instanceof Error ? error.message : 'Unknown connector error';
  return text.replace(/[\r\n\t]+/g, ' ').replace(/(?:qr|token|secret|credential|auth(?:entication)?)[=: ]+\S+/gi, '[redacted]').slice(0, 800);
}
