import { SK } from './i18n.js';

let csrfToken = null;

export function setCsrfToken(token) {
  csrfToken = typeof token === 'string' && token.length > 0 ? token : null;
}

export function clearCsrfToken() {
  csrfToken = null;
}

export class ApiError extends Error {
  constructor(status, code, message, retryAfter = null) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.retryAfter = retryAfter;
  }
}

export async function apiRequest(path, { method = 'GET', body = undefined } = {}) {
  const upperMethod = method.toUpperCase();
  const headers = {
    Accept: 'application/json',
  };

  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
  }

  if (upperMethod !== 'GET' && upperMethod !== 'HEAD' && csrfToken) {
    headers['X-CSRF-Token'] = csrfToken;
  }

  let response;
  try {
    response = await fetch(path, {
      method: upperMethod,
      credentials: 'same-origin',
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
    });
  } catch {
    throw new ApiError(0, 'network_error', SK.networkError);
  }

  let data = null;
  const contentType = response.headers.get('content-type') || '';
  if (contentType.includes('application/json')) {
    try {
      data = await response.json();
    } catch {
      data = null;
    }
  }

  if (!response.ok) {
    const code = data?.error?.code || 'http_error';
    const message = data?.error?.message || SK.unexpectedError;
    const retryAfterHeader = response.headers.get('retry-after');
    const retryAfter = retryAfterHeader ? Number.parseInt(retryAfterHeader, 10) : null;
    throw new ApiError(response.status, code, message, Number.isNaN(retryAfter) ? null : retryAfter);
  }

  if (data && typeof data.csrf_token === 'string') {
    setCsrfToken(data.csrf_token);
  }

  return data;
}

export const authApi = {
  me: () => apiRequest('/api/me'),
  login: (username, password) => apiRequest('/api/login', { method: 'POST', body: { username, password } }),
  logout: () => apiRequest('/api/logout', { method: 'POST', body: {} }),
  logoutAll: () => apiRequest('/api/logout-all', { method: 'POST', body: {} }),
};
