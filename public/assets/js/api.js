import { SK } from './i18n.js';

let csrfToken = null;
let serverVersionHandler = null;

export function setCsrfToken(token) {
  csrfToken = typeof token === 'string' && token.length > 0 ? token : null;
}

export function clearCsrfToken() {
  csrfToken = null;
}

export function onServerVersion(handler) {
  serverVersionHandler = typeof handler === 'function' ? handler : null;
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

  const headerVersion = response.headers.get('x-app-version');
  const reportedVersion = headerVersion || (data && typeof data.app_version === 'string' ? data.app_version : null);
  if (reportedVersion && serverVersionHandler) {
    serverVersionHandler(reportedVersion);
  }

  return data;
}

export const authApi = {
  me: () => apiRequest('/api/me'),
  login: (username, password) => apiRequest('/api/login', { method: 'POST', body: { username, password } }),
  logout: () => apiRequest('/api/logout', { method: 'POST', body: {} }),
  logoutAll: () => apiRequest('/api/logout-all', { method: 'POST', body: {} }),
};

export const listsApi = {
  getAll: () => apiRequest('/api/lists'),
  create: (name) => apiRequest('/api/lists', { method: 'POST', body: { name } }),
  update: (id, payload) => apiRequest(`/api/lists/${id}`, { method: 'PATCH', body: payload }),
  remove: (id) => apiRequest(`/api/lists/${id}`, { method: 'DELETE' }),
  restore: (id) => apiRequest(`/api/lists/${id}/restore`, { method: 'POST', body: {} }),
};

export const tasksApi = {
  getForList: (listId) => apiRequest(`/api/lists/${listId}/tasks`),
  create: (listId, payload) => apiRequest(`/api/lists/${listId}/tasks`, { method: 'POST', body: payload }),
  update: (id, payload) => apiRequest(`/api/tasks/${id}`, { method: 'PATCH', body: payload }),
  remove: (id) => apiRequest(`/api/tasks/${id}`, { method: 'DELETE' }),
  restore: (id) => apiRequest(`/api/tasks/${id}/restore`, { method: 'POST', body: {} }),
};

export async function downloadExport() {
  let response;
  try {
    response = await fetch('/api/export', {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    });
  } catch {
    throw new ApiError(0, 'network_error', SK.networkError);
  }

  if (!response.ok) {
    let data = null;
    try {
      data = await response.json();
    } catch {
      data = null;
    }
    throw new ApiError(response.status, data?.error?.code || 'http_error', data?.error?.message || SK.exportFailed);
  }

  const blob = await response.blob();
  const disposition = response.headers.get('content-disposition') || '';
  const nameMatch = /filename="([^"]+)"/.exec(disposition);
  const filename = nameMatch ? nameMatch[1] : `todo-export-${new Date().toISOString().slice(0, 10)}.json`;

  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.append(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}
