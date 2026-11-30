import { SK } from './i18n.js';
import { ApiError, authApi, clearCsrfToken } from './api.js';

const root = document.getElementById('app');

function el(tag, attrs = {}, text = null) {
  const node = document.createElement(tag);
  for (const [key, value] of Object.entries(attrs)) {
    if (value === null || value === undefined || value === false) {
      continue;
    }
    if (key === 'className') {
      node.className = value;
    } else if (value === true) {
      node.setAttribute(key, '');
    } else {
      node.setAttribute(key, String(value));
    }
  }
  if (text !== null) {
    node.textContent = text;
  }
  return node;
}

function clearRoot() {
  while (root.firstChild) {
    root.removeChild(root.firstChild);
  }
}

function renderLoading() {
  clearRoot();
  const card = el('section', { className: 'shell', 'aria-busy': 'true' });
  card.append(el('h1', {}, SK.appTitle), el('p', { className: 'status-text' }, SK.loading));
  root.append(card);
}

function renderConnectionError(message) {
  clearRoot();
  const card = el('section', { className: 'shell', role: 'alert' });
  const retryBtn = el('button', { type: 'button', className: 'btn btn-primary' }, SK.retry);
  retryBtn.addEventListener('click', () => {
    void bootstrap();
  });
  card.append(
    el('h1', {}, SK.appTitle),
    el('p', { className: 'alert alert-error' }, message),
    retryBtn
  );
  root.append(card);
}

function renderLogin(noticeMessage = null) {
  clearRoot();
  const card = el('section', { className: 'shell' });
  const heading = el('h1', {}, SK.loginHeading);
  const form = el('form', { className: 'stack', novalidate: true });

  const feedback = el('p', {
    className: noticeMessage ? 'alert alert-info' : 'alert hidden',
    role: 'status',
    'aria-live': 'polite',
  }, noticeMessage || '');

  const userGroup = el('div', { className: 'field' });
  const userLabel = el('label', { for: 'login-username' }, SK.usernameLabel);
  const userInput = el('input', {
    id: 'login-username',
    name: 'username',
    type: 'text',
    autocomplete: 'username',
    required: true,
    maxlength: '100',
  });
  userGroup.append(userLabel, userInput);

  const passGroup = el('div', { className: 'field' });
  const passLabel = el('label', { for: 'login-password' }, SK.passwordLabel);
  const passInput = el('input', {
    id: 'login-password',
    name: 'password',
    type: 'password',
    autocomplete: 'current-password',
    required: true,
    maxlength: '256',
  });
  passGroup.append(passLabel, passInput);

  const submitBtn = el('button', { type: 'submit', className: 'btn btn-primary' }, SK.loginSubmit);

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const username = userInput.value.trim();
    const password = passInput.value;

    if (!username || !password) {
      feedback.className = 'alert alert-error';
      feedback.setAttribute('role', 'alert');
      feedback.textContent = SK.missingCredentials;
      return;
    }

    submitBtn.disabled = true;
    submitBtn.textContent = SK.loggingIn;
    feedback.className = 'alert hidden';
    feedback.textContent = '';

    try {
      const data = await authApi.login(username, password);
      renderAuthenticated(data.user);
    } catch (err) {
      feedback.className = 'alert alert-error';
      feedback.setAttribute('role', 'alert');
      feedback.textContent = err instanceof ApiError ? err.message : SK.unexpectedError;
      passInput.value = '';
      passInput.focus();
    } finally {
      submitBtn.disabled = false;
      submitBtn.textContent = SK.loginSubmit;
    }
  });

  form.append(feedback, userGroup, passGroup, submitBtn);
  card.append(heading, form);
  root.append(card);
  userInput.focus();
}

function renderAuthenticated(user) {
  clearRoot();
  const card = el('section', { className: 'shell stack' });
  const header = el('header', { className: 'app-header' });
  const titleWrap = el('div');
  titleWrap.append(
    el('h1', {}, SK.appTitle),
    el('p', { className: 'status-text' }, `${SK.signedInAs}: ${user.username}`)
  );
  header.append(titleWrap);

  const feedback = el('p', { className: 'alert hidden', role: 'alert' });
  const note = el('p', {}, SK.stageReadyNote);

  const actions = el('div', { className: 'actions' });
  const logoutBtn = el('button', { type: 'button', className: 'btn btn-secondary' }, SK.logout);
  const logoutAllBtn = el('button', { type: 'button', className: 'btn btn-danger' }, SK.logoutAll);

  async function performLogout(allDevices) {
    logoutBtn.disabled = true;
    logoutAllBtn.disabled = true;
    feedback.className = 'alert hidden';
    feedback.textContent = '';

    try {
      if (allDevices) {
        await authApi.logoutAll();
      } else {
        await authApi.logout();
      }
      clearCsrfToken();
      renderLogin(allDevices ? SK.logoutAllSuccess : null);
    } catch (err) {
      logoutBtn.disabled = false;
      logoutAllBtn.disabled = false;
      feedback.className = 'alert alert-error';
      feedback.textContent = err instanceof ApiError ? err.message : SK.unexpectedError;
    }
  }

  logoutBtn.addEventListener('click', () => {
    void performLogout(false);
  });
  logoutAllBtn.addEventListener('click', () => {
    void performLogout(true);
  });

  actions.append(logoutBtn, logoutAllBtn);
  card.append(header, feedback, note, actions);
  root.append(card);
}

async function bootstrap() {
  renderLoading();
  try {
    const data = await authApi.me();
    renderAuthenticated(data.user);
  } catch (err) {
    if (err instanceof ApiError && err.status === 401) {
      clearCsrfToken();
      renderLogin();
      return;
    }
    renderConnectionError(err instanceof ApiError ? err.message : SK.unexpectedError);
  }
}

void bootstrap();
