const localHosts = new Set(['localhost', '127.0.0.1', '::1']);

function normalizeHost(host) {
  return String(host || '').replace(/^\[|\]$/g, '').toLowerCase();
}

export function getConnectorListenerConfig(environment = process.env) {
  const host = environment.CONNECTOR_HOST || '127.0.0.1';
  const port = Number(environment.PORT || environment.CONNECTOR_PORT || 3080);
  const normalizedHost = normalizeHost(host);
  const isLoopback = localHosts.has(normalizedHost);
  const isPublic = normalizedHost === '0.0.0.0' || normalizedHost === '::';

  if (!isLoopback && !isPublic) {
    throw new Error('CONNECTOR_HOST must be loopback or an explicit public bind address (0.0.0.0 or ::).');
  }
  if (!Number.isInteger(port) || port < 1 || port > 65_535) {
    throw new Error('PORT or CONNECTOR_PORT must be a valid TCP port.');
  }

  return { host, port, publicListener: isPublic };
}

export function validatePhpApiUrl(value) {
  let url;
  try {
    url = new URL(value);
  } catch {
    throw new Error('PHP_API_URL must be an absolute URL to the ChannelBridge connector API.');
  }

  const hostname = normalizeHost(url.hostname);
  const isLocal = localHosts.has(hostname);
  const endpoint = url.pathname.replace(/\/+$/, '');
  if (
    url.username
    || url.password
    || url.search
    || url.hash
    || !endpoint.endsWith('/api/whatsapp/connector.php')
  ) {
    throw new Error('PHP_API_URL must point directly to /api/whatsapp/connector.php.');
  }
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && isLocal)) {
    throw new Error('PHP_API_URL must use HTTPS except for a local development URL.');
  }

  return url.toString();
}

export function isLoopbackAddress(address) {
  return ['127.0.0.1', '::1', '::ffff:127.0.0.1'].includes(normalizeHost(address));
}
