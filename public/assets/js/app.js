import { SK } from './i18n.js';
import { ApiError, authApi, clearCsrfToken, downloadExport, listsApi, onServerVersion, tasksApi } from './api.js';
import { formatDueDate, localDateIso } from './dates.js';

const root = document.getElementById('app');

let tempIdCounter = 0;
let toastTimer = null;
let appShell = null;
let pendingMutations = 0;
let syncGeneration = 0;
let lastSyncedAt = 0;
let activeRefreshPromise = null;
let swRegistration = null;
let lastSwCheckAt = 0;

const AUTO_REFRESH_MIN_INTERVAL_MS = 3000;
const SW_CHECK_MIN_INTERVAL_MS = 60000;

const state = {
  view: 'loading', // 'loading' | 'login' | 'error' | 'app'
  errorMessage: null,
  loginNotice: null,
  user: null,
  appVersion: null,
  latestAppVersion: null,
  updateAvailable: false,
  lists: [],
  activeListId: null,
  tasksByList: new Map(),
  loadingTasks: false,
  manualRefreshing: false,
  tasksError: null,
  showCompleted: true,
  editingTaskId: null,
  renamingList: false,
  sidebarOpen: false,
  isOffline: typeof navigator !== 'undefined' && navigator.onLine === false,
  toast: null, // { message, actionLabel, onAction, isError }
  dragState: null, // { type: 'list' | 'task', id: number }
};

function beginMutation() {
  pendingMutations += 1;
  syncGeneration += 1;
}

function endMutation() {
  pendingMutations = Math.max(0, pendingMutations - 1);
  syncGeneration += 1;
}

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

function clearNode(node) {
  while (node.firstChild) {
    node.removeChild(node.firstChild);
  }
}

function showToast(message, { actionLabel = null, onAction = null, isError = false, duration = 6000 } = {}) {
  if (toastTimer) {
    clearTimeout(toastTimer);
    toastTimer = null;
  }

  state.toast = { message, actionLabel, onAction, isError };
  renderToastOnly();

  if (duration > 0) {
    toastTimer = setTimeout(() => {
      dismissToast();
    }, duration);
  }
}

function dismissToast() {
  if (toastTimer) {
    clearTimeout(toastTimer);
    toastTimer = null;
  }
  if (state.toast !== null) {
    state.toast = null;
    renderToastOnly();
  }
}

function handleApiFailure(err, retryFn = null, fallbackMessage = SK.actionFailed) {
  if (err instanceof ApiError && err.status === 401) {
    clearCsrfToken();
    state.user = null;
    state.lists = [];
    state.tasksByList.clear();
    state.activeListId = null;
    state.view = 'login';
    state.loginNotice = err.message;
    render();
    return;
  }

  const msg = err instanceof ApiError ? err.message : fallbackMessage;
  showToast(msg, {
    isError: true,
    actionLabel: retryFn ? SK.retry : null,
    onAction: retryFn,
    duration: retryFn ? 10000 : 6000,
  });
}

function getActiveList() {
  return state.lists.find((item) => item.id === state.activeListId) || null;
}

function getActiveTasks() {
  if (state.activeListId === null) {
    return [];
  }
  return state.tasksByList.get(state.activeListId) || [];
}

function syncListCounts(listId) {
  const list = state.lists.find((item) => item.id === listId);
  const tasks = state.tasksByList.get(listId);
  if (!list || !tasks) {
    return;
  }
  list.open_count = tasks.filter((t) => !t.done).length;
  list.done_count = tasks.filter((t) => t.done).length;
}

function renderToastOnly() {
  const existing = document.getElementById('toast-region');
  if (!existing) {
    return;
  }
  clearNode(existing);

  if (!state.toast) {
    existing.className = 'toast-region hidden';
    return;
  }

  existing.className = 'toast-region';
  const box = el('div', {
    className: state.toast.isError ? 'toast toast-error' : 'toast',
    role: state.toast.isError ? 'alert' : 'status',
    'aria-live': 'polite',
  });
  box.append(el('span', { className: 'toast-message' }, state.toast.message));

  const actions = el('div', { className: 'toast-actions' });
  if (state.toast.actionLabel && state.toast.onAction) {
    const actionBtn = el('button', { type: 'button', className: 'btn btn-toast-action' }, state.toast.actionLabel);
    const callback = state.toast.onAction;
    actionBtn.addEventListener('click', () => {
      dismissToast();
      void callback();
    });
    actions.append(actionBtn);
  }

  const closeBtn = el('button', {
    type: 'button',
    className: 'btn btn-icon btn-toast-close',
    'aria-label': SK.dismiss,
  }, '×');
  closeBtn.addEventListener('click', dismissToast);
  actions.append(closeBtn);

  box.append(actions);
  existing.append(box);
}

async function fetchTasksForListSilently(listId) {
  if (state.isOffline || pendingMutations > 0) {
    return;
  }

  const startGen = syncGeneration;
  try {
    const data = await tasksApi.getForList(listId);
    if (syncGeneration !== startGen || pendingMutations > 0 || state.view !== 'app') {
      return;
    }
    if (!state.lists.some((item) => item.id === listId)) {
      return;
    }
    state.tasksByList.set(listId, Array.isArray(data.tasks) ? data.tasks : []);
    syncListCounts(listId);
    lastSyncedAt = Date.now();
    if (state.activeListId === listId) {
      state.tasksError = null;
      render();
    }
  } catch (err) {
    if (err instanceof ApiError && err.status === 401) {
      handleApiFailure(err);
    }
  }
}

function notifyUpdateAvailable() {
  const alreadyFlagged = state.updateAvailable;
  state.updateAvailable = true;
  if (state.view === 'app') {
    if (!alreadyFlagged) {
      render();
    }
    showToast(SK.updateAvailable, {
      actionLabel: SK.updateNow,
      onAction: () => applyAppUpdate(),
      duration: 0,
    });
  }
}

function checkForSwUpdate(force = false) {
  if (!swRegistration || state.isOffline) {
    return;
  }
  const now = Date.now();
  if (!force && now - lastSwCheckAt < SW_CHECK_MIN_INTERVAL_MS) {
    return;
  }
  lastSwCheckAt = now;
  swRegistration.update().catch(() => {
    // Non-fatal; retry on next resume
  });
}

async function applyAppUpdate() {
  if (swRegistration) {
    try {
      await swRegistration.update();
      const pending = swRegistration.installing || swRegistration.waiting;
      if (pending) {
        await new Promise((resolve) => {
          const timer = setTimeout(resolve, 2500);
          pending.addEventListener('statechange', () => {
            if (pending.state === 'activated' || pending.state === 'redundant') {
              clearTimeout(timer);
              resolve();
            }
          });
        });
      }
    } catch {
      // Proceed with reload even if SW update check fails
    }
  }
  window.location.reload();
}

onServerVersion((version) => {
  if (!state.appVersion) {
    state.appVersion = version;
    state.latestAppVersion = version;
    return;
  }
  if (version !== state.appVersion) {
    state.latestAppVersion = version;
    checkForSwUpdate(true);
    notifyUpdateAvailable();
  }
});

async function refreshActiveData({ silent = true, minIntervalMs = AUTO_REFRESH_MIN_INTERVAL_MS } = {}) {
  if (state.view !== 'app' || state.isOffline) {
    return;
  }
  if (silent) {
    const typingListName = Boolean(document.activeElement?.closest?.('.add-list-form'));
    if (state.editingTaskId !== null || state.renamingList || typingListName || pendingMutations > 0) {
      return;
    }
    if (Date.now() - lastSyncedAt < minIntervalMs) {
      return;
    }
  }

  checkForSwUpdate(!silent);

  if (activeRefreshPromise) {
    return activeRefreshPromise;
  }

  const startGen = syncGeneration;
  if (!silent) {
    state.manualRefreshing = true;
    render();
  }

  activeRefreshPromise = (async () => {
    try {
      const listsData = await listsApi.getAll();
      const freshLists = Array.isArray(listsData.lists) ? listsData.lists : [];

      if (silent && (syncGeneration !== startGen || pendingMutations > 0 || state.view !== 'app')) {
        return;
      }

      const previousActiveId = state.activeListId;
      let targetListId = null;
      if (previousActiveId !== null && freshLists.some((l) => l.id === previousActiveId)) {
        targetListId = previousActiveId;
      } else if (freshLists.length > 0) {
        targetListId = freshLists[0].id;
      }

      let freshTasks = null;
      if (targetListId !== null) {
        const tasksData = await tasksApi.getForList(targetListId);
        freshTasks = Array.isArray(tasksData.tasks) ? tasksData.tasks : [];
      }

      if (silent && (syncGeneration !== startGen || pendingMutations > 0 || state.view !== 'app')) {
        return;
      }

      // Drop cached tasks for lists that no longer exist on the server
      const validIds = new Set(freshLists.map((l) => l.id));
      for (const cachedId of Array.from(state.tasksByList.keys())) {
        if (!validIds.has(cachedId)) {
          state.tasksByList.delete(cachedId);
        }
      }

      state.lists = freshLists;
      if (state.activeListId !== targetListId) {
        state.activeListId = targetListId;
        state.editingTaskId = null;
        state.renamingList = false;
      }
      if (targetListId !== null && freshTasks !== null) {
        state.tasksByList.set(targetListId, freshTasks);
        syncListCounts(targetListId);
      }

      state.tasksError = null;
      lastSyncedAt = Date.now();
    } catch (err) {
      if (err instanceof ApiError && err.status === 401) {
        handleApiFailure(err);
        return;
      }
      if (!silent) {
        handleApiFailure(err, () => refreshActiveData({ silent: false, minIntervalMs: 0 }));
      }
    } finally {
      activeRefreshPromise = null;
      state.manualRefreshing = false;
      if (state.view === 'app') {
        render();
      }
    }
  })();

  return activeRefreshPromise;
}

async function selectList(listId, { forceReload = false } = {}) {
  const listChanged = state.activeListId !== listId;
  state.activeListId = listId;
  state.editingTaskId = null;
  state.renamingList = false;
  state.sidebarOpen = false;
  state.tasksError = null;

  if (listChanged && appShell) {
    appShell.addInput.value = '';
  }

  if (listId === null) {
    render();
    return;
  }

  if (!forceReload && state.tasksByList.has(listId)) {
    render();
    // Stale-while-revalidate: immediately show cached items, then silently sync latest from server
    void fetchTasksForListSilently(listId);
    return;
  }

  state.loadingTasks = true;
  render();

  const startGen = syncGeneration;
  try {
    const data = await tasksApi.getForList(listId);
    if (syncGeneration === startGen || forceReload) {
      state.tasksByList.set(listId, Array.isArray(data.tasks) ? data.tasks : []);
      syncListCounts(listId);
      lastSyncedAt = Date.now();
    }
    state.loadingTasks = false;
    state.tasksError = null;
    render();
  } catch (err) {
    state.loadingTasks = false;
    if (err instanceof ApiError && err.status === 401) {
      handleApiFailure(err);
      return;
    }
    state.tasksError = err instanceof ApiError ? err.message : SK.unexpectedError;
    render();
  }
}

async function loadInitialAppData() {
  try {
    const data = await listsApi.getAll();
    state.lists = Array.isArray(data.lists) ? data.lists : [];
    state.tasksByList.clear();
    state.view = 'app';
    lastSyncedAt = Date.now();

    if (state.lists.length > 0) {
      await selectList(state.lists[0].id, { forceReload: true });
    } else {
      state.activeListId = null;
      render();
    }
  } catch (err) {
    if (err instanceof ApiError && err.status === 401) {
      handleApiFailure(err);
      return;
    }
    state.view = 'error';
    state.errorMessage = err instanceof ApiError ? err.message : SK.unexpectedError;
    render();
  }
}

async function createList(name) {
  const trimmed = name.trim();
  if (!trimmed) {
    return;
  }

  beginMutation();
  try {
    const data = await listsApi.create(trimmed);
    const created = data.list;
    state.lists.push(created);
    state.tasksByList.set(created.id, []);
    lastSyncedAt = Date.now();
    await selectList(created.id);
  } catch (err) {
    handleApiFailure(err, () => createList(trimmed));
  } finally {
    endMutation();
  }
}

async function renameActiveList(newName) {
  const list = getActiveList();
  const trimmed = newName.trim();
  if (!list || !trimmed || trimmed === list.name) {
    state.renamingList = false;
    render();
    return;
  }

  const oldName = list.name;
  list.name = trimmed;
  state.renamingList = false;
  beginMutation();
  render();

  try {
    const data = await listsApi.update(list.id, { name: trimmed });
    Object.assign(list, data.list);
    lastSyncedAt = Date.now();
    render();
  } catch (err) {
    list.name = oldName;
    render();
    handleApiFailure(err, () => renameActiveList(trimmed));
  } finally {
    endMutation();
  }
}

async function deleteActiveList() {
  const list = getActiveList();
  if (!list) {
    return;
  }

  const deletedIndex = state.lists.findIndex((item) => item.id === list.id);
  const removedList = { ...list };
  const removedTasks = state.tasksByList.get(list.id);

  state.lists.splice(deletedIndex, 1);
  state.tasksByList.delete(list.id);
  state.editingTaskId = null;
  state.renamingList = false;

  const nextList = state.lists[deletedIndex] || state.lists[deletedIndex - 1] || null;
  state.activeListId = nextList ? nextList.id : null;
  beginMutation();
  render();

  if (nextList && !state.tasksByList.has(nextList.id)) {
    void selectList(nextList.id, { forceReload: true });
  }

  try {
    await listsApi.remove(removedList.id);
    lastSyncedAt = Date.now();
    showToast(SK.listDeleted, {
      actionLabel: SK.undo,
      onAction: async () => {
        beginMutation();
        try {
          const restored = await listsApi.restore(removedList.id);
          const refreshed = await listsApi.getAll();
          state.lists = Array.isArray(refreshed.lists) ? refreshed.lists : [];
          lastSyncedAt = Date.now();
          await selectList(restored.list.id, { forceReload: true });
        } catch (restoreErr) {
          handleApiFailure(restoreErr);
        } finally {
          endMutation();
        }
      },
    });
  } catch (err) {
    state.lists.splice(deletedIndex, 0, removedList);
    if (removedTasks) {
      state.tasksByList.set(removedList.id, removedTasks);
    }
    state.activeListId = removedList.id;
    render();
    handleApiFailure(err, () => deleteActiveList());
  } finally {
    endMutation();
  }
}

async function reorderList(listId, targetIndex) {
  const fromIndex = state.lists.findIndex((l) => l.id === listId);
  if (fromIndex === -1 || targetIndex < 0 || targetIndex >= state.lists.length || fromIndex === targetIndex) {
    return;
  }

  const previousOrder = state.lists.slice();
  const [moved] = state.lists.splice(fromIndex, 1);
  state.lists.splice(targetIndex, 0, moved);

  const payload = {};
  if (targetIndex < state.lists.length - 1) {
    payload.before_id = state.lists[targetIndex + 1].id;
  } else if (targetIndex > 0) {
    payload.after_id = state.lists[targetIndex - 1].id;
  }

  beginMutation();
  render();

  try {
    await listsApi.update(listId, payload);
    const refreshed = await listsApi.getAll();
    state.lists = Array.isArray(refreshed.lists) ? refreshed.lists : state.lists;
    lastSyncedAt = Date.now();
    render();
  } catch (err) {
    state.lists = previousOrder;
    render();
    handleApiFailure(err, () => reorderList(listId, targetIndex));
  } finally {
    endMutation();
  }
}

async function createTask(title) {
  const listId = state.activeListId;
  const trimmed = title.trim();
  if (listId === null || !trimmed) {
    return;
  }

  const tasks = state.tasksByList.get(listId) || [];
  const tempId = --tempIdCounter;
  const maxPos = tasks.reduce((acc, item) => Math.max(acc, item.position || 0), 0);
  const optimistic = {
    id: tempId,
    list_id: listId,
    title: trimmed,
    note: '',
    done: false,
    done_at: null,
    due_date: null,
    position: maxPos + 1000,
    _pending: true,
  };

  tasks.push(optimistic);
  state.tasksByList.set(listId, tasks);
  syncListCounts(listId);
  beginMutation();
  render();

  try {
    const data = await tasksApi.create(listId, { title: trimmed });
    const currentTasks = state.tasksByList.get(listId) || [];
    const idx = currentTasks.findIndex((t) => t.id === tempId);
    if (idx !== -1) {
      currentTasks[idx] = data.task;
    } else {
      currentTasks.push(data.task);
    }
    syncListCounts(listId);
    lastSyncedAt = Date.now();
    render();
  } catch (err) {
    const currentTasks = state.tasksByList.get(listId) || [];
    state.tasksByList.set(
      listId,
      currentTasks.filter((t) => t.id !== tempId)
    );
    syncListCounts(listId);
    render();
    handleApiFailure(err, () => createTask(trimmed));
  } finally {
    endMutation();
  }
}

async function toggleTaskDone(taskId, nextDone, { offerUndo = true } = {}) {
  const listId = state.activeListId;
  const tasks = state.tasksByList.get(listId) || [];
  const task = tasks.find((t) => t.id === taskId);
  if (!task || task._pending) {
    return;
  }

  const prevDone = task.done;
  const prevDoneAt = task.done_at;
  task.done = nextDone;
  task.done_at = nextDone ? new Date().toISOString() : null;
  syncListCounts(listId);
  beginMutation();
  render();

  try {
    const data = await tasksApi.update(taskId, { done: nextDone });
    Object.assign(task, data.task);
    syncListCounts(listId);
    lastSyncedAt = Date.now();
    render();

    if (offerUndo) {
      showToast(nextDone ? SK.taskCompleted : SK.taskReopened, {
        actionLabel: SK.undo,
        onAction: () => toggleTaskDone(taskId, prevDone, { offerUndo: false }),
      });
    }
  } catch (err) {
    task.done = prevDone;
    task.done_at = prevDoneAt;
    syncListCounts(listId);
    render();
    handleApiFailure(err, () => toggleTaskDone(taskId, nextDone, { offerUndo }));
  } finally {
    endMutation();
  }
}

async function saveTaskEdits(taskId, payload) {
  const sourceListId = state.activeListId;
  const tasks = state.tasksByList.get(sourceListId) || [];
  const idx = tasks.findIndex((t) => t.id === taskId);
  if (idx === -1) {
    return;
  }

  const snapshot = { ...tasks[idx] };
  const targetListId = payload.list_id ?? sourceListId;
  const movedBetweenLists = targetListId !== sourceListId;

  if (movedBetweenLists) {
    tasks.splice(idx, 1);
    syncListCounts(sourceListId);
  } else {
    Object.assign(tasks[idx], payload);
  }
  state.editingTaskId = null;
  beginMutation();
  render();

  try {
    const data = await tasksApi.update(taskId, payload);
    if (movedBetweenLists) {
      const targetTasks = state.tasksByList.get(targetListId);
      if (targetTasks) {
        targetTasks.push(data.task);
        syncListCounts(targetListId);
      } else {
        const targetList = state.lists.find((l) => l.id === targetListId);
        if (targetList) {
          if (data.task.done) {
            targetList.done_count += 1;
          } else {
            targetList.open_count += 1;
          }
        }
      }
    } else {
      Object.assign(tasks[idx], data.task);
    }
    lastSyncedAt = Date.now();
    render();
  } catch (err) {
    if (movedBetweenLists) {
      tasks.splice(idx, 0, snapshot);
      syncListCounts(sourceListId);
    } else {
      tasks[idx] = snapshot;
    }
    state.editingTaskId = taskId;
    render();
    handleApiFailure(err, () => saveTaskEdits(taskId, payload));
  } finally {
    endMutation();
  }
}

async function deleteTask(taskId) {
  const listId = state.activeListId;
  const tasks = state.tasksByList.get(listId) || [];
  const idx = tasks.findIndex((t) => t.id === taskId);
  if (idx === -1 || tasks[idx]._pending) {
    return;
  }

  const removed = { ...tasks[idx] };
  tasks.splice(idx, 1);
  if (state.editingTaskId === taskId) {
    state.editingTaskId = null;
  }
  syncListCounts(listId);
  beginMutation();
  render();

  try {
    await tasksApi.remove(taskId);
    lastSyncedAt = Date.now();
    showToast(SK.taskDeleted, {
      actionLabel: SK.undo,
      onAction: async () => {
        beginMutation();
        try {
          await tasksApi.restore(taskId);
          await selectList(listId, { forceReload: true });
        } catch (restoreErr) {
          handleApiFailure(restoreErr);
        } finally {
          endMutation();
        }
      },
    });
  } catch (err) {
    tasks.splice(idx, 0, removed);
    syncListCounts(listId);
    render();
    handleApiFailure(err, () => deleteTask(taskId));
  } finally {
    endMutation();
  }
}

async function reorderOpenTask(taskId, targetOpenIndex) {
  const listId = state.activeListId;
  const allTasks = state.tasksByList.get(listId) || [];
  const openTasks = allTasks.filter((t) => !t.done && !t._pending);
  const doneTasks = allTasks.filter((t) => t.done || t._pending);

  const fromIndex = openTasks.findIndex((t) => t.id === taskId);
  if (fromIndex === -1 || targetOpenIndex < 0 || targetOpenIndex >= openTasks.length || fromIndex === targetOpenIndex) {
    return;
  }

  const previousAll = allTasks.slice();
  const [moved] = openTasks.splice(fromIndex, 1);
  openTasks.splice(targetOpenIndex, 0, moved);

  const payload = {};
  if (targetOpenIndex < openTasks.length - 1) {
    payload.before_id = openTasks[targetOpenIndex + 1].id;
  } else if (targetOpenIndex > 0) {
    payload.after_id = openTasks[targetOpenIndex - 1].id;
  }

  state.tasksByList.set(listId, [...openTasks, ...doneTasks]);
  beginMutation();
  render();

  try {
    await tasksApi.update(taskId, payload);
    const refreshed = await tasksApi.getForList(listId);
    state.tasksByList.set(listId, Array.isArray(refreshed.tasks) ? refreshed.tasks : []);
    syncListCounts(listId);
    lastSyncedAt = Date.now();
    render();
  } catch (err) {
    state.tasksByList.set(listId, previousAll);
    render();
    handleApiFailure(err, () => reorderOpenTask(taskId, targetOpenIndex));
  } finally {
    endMutation();
  }
}

async function performLogout(allDevices) {
  try {
    if (allDevices) {
      await authApi.logoutAll();
    } else {
      await authApi.logout();
    }
    clearCsrfToken();
    state.user = null;
    state.lists = [];
    state.tasksByList.clear();
    state.activeListId = null;
    state.view = 'login';
    state.loginNotice = allDevices ? SK.logoutAllSuccess : null;
    render();
  } catch (err) {
    handleApiFailure(err, () => performLogout(allDevices));
  }
}

async function handleExport() {
  try {
    await downloadExport();
    showToast(SK.exportDone, { duration: 3500 });
  } catch (err) {
    handleApiFailure(err, handleExport, SK.exportFailed);
  }
}

function renderLoading() {
  const card = el('section', { className: 'auth-shell', 'aria-busy': 'true' });
  card.append(el('h1', {}, SK.appTitle), el('p', { className: 'status-text' }, SK.loading));
  root.append(card);
}

function renderConnectionError() {
  const card = el('section', { className: 'auth-shell stack', role: 'alert' });
  const retryBtn = el('button', { type: 'button', className: 'btn btn-primary' }, SK.retry);
  retryBtn.addEventListener('click', () => {
    void bootstrap();
  });
  card.append(
    el('h1', {}, SK.appTitle),
    el('p', { className: 'alert alert-error' }, state.errorMessage || SK.networkError),
    retryBtn
  );
  root.append(card);
}

function renderLogin() {
  const card = el('section', { className: 'auth-shell' });
  const heading = el('h1', {}, SK.loginHeading);
  const form = el('form', { className: 'stack', novalidate: true });

  const feedback = el('p', {
    className: state.loginNotice ? 'alert alert-info' : 'alert hidden',
    role: 'status',
    'aria-live': 'polite',
  }, state.loginNotice || '');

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
      state.user = data.user;
      state.loginNotice = null;
      await loadInitialAppData();
    } catch (err) {
      feedback.className = 'alert alert-error';
      feedback.setAttribute('role', 'alert');
      feedback.textContent = err instanceof ApiError ? err.message : SK.unexpectedError;
      passInput.value = '';
      passInput.focus();
      submitBtn.disabled = false;
      submitBtn.textContent = SK.loginSubmit;
    }
  });

  form.append(feedback, userGroup, passGroup, submitBtn);
  card.append(heading, form);
  root.append(card);
  userInput.focus();
}

function renderSidebarInto(sidebar) {
  sidebar.className = state.sidebarOpen ? 'sidebar sidebar-open' : 'sidebar';
  clearNode(sidebar);

  const top = el('div', { className: 'sidebar-header' });
  top.append(el('h1', { className: 'brand' }, SK.appTitle));
  const closeBtn = el('button', {
    type: 'button',
    className: 'btn btn-icon mobile-only',
    'aria-label': SK.closeListsMenu,
  }, '×');
  closeBtn.addEventListener('click', () => {
    state.sidebarOpen = false;
    render();
  });
  top.append(closeBtn);
  sidebar.append(top);

  const nav = el('nav', { className: 'lists-nav' });
  const ul = el('ul', { className: 'list-items' });

  state.lists.forEach((list, index) => {
    const isActive = list.id === state.activeListId;
    const li = el('li', {
      className: isActive ? 'list-row list-row-active' : 'list-row',
      draggable: 'true',
    });

    li.addEventListener('dragstart', (event) => {
      state.dragState = { type: 'list', id: list.id };
      li.classList.add('dragging');
      event.dataTransfer?.setData('text/plain', String(list.id));
    });
    li.addEventListener('dragend', () => {
      state.dragState = null;
      li.classList.remove('dragging');
    });
    li.addEventListener('dragover', (event) => {
      if (state.dragState?.type === 'list' && state.dragState.id !== list.id) {
        event.preventDefault();
        li.classList.add('drag-over');
      }
    });
    li.addEventListener('dragleave', () => {
      li.classList.remove('drag-over');
    });
    li.addEventListener('drop', (event) => {
      li.classList.remove('drag-over');
      if (state.dragState?.type === 'list' && state.dragState.id !== list.id) {
        event.preventDefault();
        const draggedId = state.dragState.id;
        state.dragState = null;
        void reorderList(draggedId, index);
      }
    });

    const selectBtn = el('button', {
      type: 'button',
      className: 'list-select-btn',
      'aria-current': isActive ? 'page' : null,
    });
    selectBtn.append(
      el('span', { className: 'list-name' }, list.name),
      el('span', { className: 'badge' }, String(list.open_count || 0))
    );
    selectBtn.addEventListener('click', () => {
      void selectList(list.id);
    });

    const controls = el('div', { className: 'reorder-controls' });
    const upBtn = el('button', {
      type: 'button',
      className: 'btn btn-icon-sm',
      'aria-label': SK.moveListUp,
      disabled: index === 0,
    }, '↑');
    upBtn.addEventListener('click', () => {
      void reorderList(list.id, index - 1);
    });

    const downBtn = el('button', {
      type: 'button',
      className: 'btn btn-icon-sm',
      'aria-label': SK.moveListDown,
      disabled: index === state.lists.length - 1,
    }, '↓');
    downBtn.addEventListener('click', () => {
      void reorderList(list.id, index + 1);
    });

    controls.append(upBtn, downBtn);
    li.append(selectBtn, controls);
    ul.append(li);
  });

  nav.append(ul);
  sidebar.append(nav);

  // Add list form
  const addListForm = el('form', { className: 'add-list-form' });
  const addListInput = el('input', {
    type: 'text',
    className: 'input-compact',
    placeholder: SK.newListPlaceholder,
    'aria-label': SK.addList,
    maxlength: '100',
  });
  const addListBtn = el('button', {
    type: 'submit',
    className: 'btn btn-secondary',
    'aria-label': SK.addList,
  }, '+');
  addListForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const val = addListInput.value.trim();
    if (!val) {
      return;
    }
    addListInput.value = '';
    await createList(val);
  });
  addListForm.append(addListInput, addListBtn);
  sidebar.append(addListForm);

  // Footer with account, export & logout
  const footer = el('footer', { className: 'sidebar-footer stack-sm' });
  footer.append(el('p', { className: 'account-label' }, `${SK.signedInAs}: ${state.user?.username || ''}`));

  const exportBtn = el('button', { type: 'button', className: 'btn btn-secondary btn-full' }, SK.exportJson);
  exportBtn.addEventListener('click', () => {
    void handleExport();
  });

  const logoutRow = el('div', { className: 'footer-logout-row' });
  const logoutBtn = el('button', { type: 'button', className: 'btn btn-secondary' }, SK.logout);
  logoutBtn.addEventListener('click', () => {
    void performLogout(false);
  });
  const logoutAllBtn = el('button', { type: 'button', className: 'btn btn-danger-outline' }, SK.logoutAll);
  logoutAllBtn.addEventListener('click', () => {
    void performLogout(true);
  });
  logoutRow.append(logoutBtn, logoutAllBtn);

  footer.append(exportBtn, logoutRow);

  if (state.updateAvailable) {
    const updateBtn = el('button', {
      type: 'button',
      className: 'btn btn-primary btn-full',
      title: state.latestAppVersion ? `${SK.versionLabel}: ${state.latestAppVersion}` : null,
    }, SK.updateNow);
    updateBtn.addEventListener('click', () => {
      void applyAppUpdate();
    });
    footer.append(updateBtn);
  }

  if (state.appVersion) {
    footer.append(el('p', {
      className: 'version-label',
      title: `${SK.versionLabel}: ${state.appVersion}`,
    }, `${SK.versionLabel}: ${state.appVersion}`));
  }

  sidebar.append(footer);
}

function buildTaskEditor(task) {
  const form = el('form', { className: 'task-editor stack-sm' });

  const titleField = el('div', { className: 'field' });
  titleField.append(el('label', { for: `edit-title-${task.id}` }, SK.taskTitleLabel));
  const titleInput = el('input', {
    id: `edit-title-${task.id}`,
    type: 'text',
    value: task.title,
    required: true,
    maxlength: '300',
  });
  titleField.append(titleInput);

  const noteField = el('div', { className: 'field' });
  noteField.append(el('label', { for: `edit-note-${task.id}` }, SK.taskNoteLabel));
  const noteInput = el('textarea', {
    id: `edit-note-${task.id}`,
    rows: '3',
    placeholder: SK.taskNotePlaceholder,
    maxlength: '10000',
  });
  noteInput.value = task.note || '';
  noteField.append(noteInput);

  const metaGrid = el('div', { className: 'editor-meta-grid' });

  const dueField = el('div', { className: 'field' });
  dueField.append(el('label', { for: `edit-due-${task.id}` }, SK.taskDueDateLabel));
  const dueInput = el('input', {
    id: `edit-due-${task.id}`,
    type: 'date',
    value: task.due_date || '',
  });
  const quickDates = el('div', { className: 'quick-dates' });
  const todayBtn = el('button', { type: 'button', className: 'btn btn-chip' }, SK.dueToday);
  todayBtn.addEventListener('click', () => {
    dueInput.value = localDateIso(0);
  });
  const tomorrowBtn = el('button', { type: 'button', className: 'btn btn-chip' }, SK.dueTomorrow);
  tomorrowBtn.addEventListener('click', () => {
    dueInput.value = localDateIso(1);
  });
  const clearDueBtn = el('button', { type: 'button', className: 'btn btn-chip' }, SK.clearDueDate);
  clearDueBtn.addEventListener('click', () => {
    dueInput.value = '';
  });
  quickDates.append(todayBtn, tomorrowBtn, clearDueBtn);
  dueField.append(dueInput, quickDates);
  metaGrid.append(dueField);

  let listSelect = null;
  if (state.lists.length > 1) {
    const listField = el('div', { className: 'field' });
    listField.append(el('label', { for: `edit-list-${task.id}` }, SK.taskListLabel));
    listSelect = el('select', { id: `edit-list-${task.id}` });
    for (const item of state.lists) {
      const option = el('option', { value: String(item.id), selected: item.id === task.list_id }, item.name);
      listSelect.append(option);
    }
    listField.append(listSelect);
    metaGrid.append(listField);
  }

  const actions = el('div', { className: 'actions' });
  const saveBtn = el('button', { type: 'submit', className: 'btn btn-primary' }, SK.save);
  const cancelBtn = el('button', { type: 'button', className: 'btn btn-secondary' }, SK.cancel);
  cancelBtn.addEventListener('click', () => {
    state.editingTaskId = null;
    render();
  });
  const deleteBtn = el('button', { type: 'button', className: 'btn btn-danger-outline' }, SK.deleteTask);
  deleteBtn.addEventListener('click', () => {
    void deleteTask(task.id);
  });
  actions.append(saveBtn, cancelBtn, deleteBtn);

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    const title = titleInput.value.trim();
    if (!title) {
      titleInput.focus();
      return;
    }
    const payload = {
      title,
      note: noteInput.value,
      due_date: dueInput.value ? dueInput.value : null,
    };
    if (listSelect) {
      payload.list_id = Number.parseInt(listSelect.value, 10);
    }
    void saveTaskEdits(task.id, payload);
  });

  form.append(titleField, noteField, metaGrid, actions);
  setTimeout(() => titleInput.focus(), 0);
  return form;
}

function buildTaskRow(task, openIndex, totalOpen) {
  const isEditing = state.editingTaskId === task.id;
  const canReorder = !task.done && !task._pending && openIndex !== null;

  const li = el('li', {
    className: task.done ? 'task-row task-done' : 'task-row',
    draggable: canReorder && !isEditing ? 'true' : null,
  });

  if (canReorder && !isEditing) {
    li.addEventListener('dragstart', (event) => {
      state.dragState = { type: 'task', id: task.id };
      li.classList.add('dragging');
      event.dataTransfer?.setData('text/plain', String(task.id));
    });
    li.addEventListener('dragend', () => {
      state.dragState = null;
      li.classList.remove('dragging');
    });
    li.addEventListener('dragover', (event) => {
      if (state.dragState?.type === 'task' && state.dragState.id !== task.id) {
        event.preventDefault();
        li.classList.add('drag-over');
      }
    });
    li.addEventListener('dragleave', () => {
      li.classList.remove('drag-over');
    });
    li.addEventListener('drop', (event) => {
      li.classList.remove('drag-over');
      if (state.dragState?.type === 'task' && state.dragState.id !== task.id) {
        event.preventDefault();
        const draggedId = state.dragState.id;
        state.dragState = null;
        void reorderOpenTask(draggedId, openIndex);
      }
    });
  }

  if (isEditing) {
    li.append(buildTaskEditor(task));
    return li;
  }

  const mainRow = el('div', { className: 'task-main' });

  const checkBtn = el('button', {
    type: 'button',
    className: task.done ? 'task-check task-check-done' : 'task-check',
    'aria-label': task.done ? SK.markUndone : SK.markDone,
    'aria-pressed': task.done ? 'true' : 'false',
    disabled: Boolean(task._pending),
  }, task.done ? '✓' : '');
  checkBtn.addEventListener('click', () => {
    void toggleTaskDone(task.id, !task.done);
  });

  const bodyBtn = el('button', {
    type: 'button',
    className: 'task-body-btn',
    disabled: Boolean(task._pending),
  });
  bodyBtn.append(el('span', { className: 'task-title' }, task.title));

  const metaParts = [];
  const formattedDue = formatDueDate(task.due_date);
  if (formattedDue) {
    const dueClass = !task.done && formattedDue.state === 'overdue'
      ? 'task-meta-pill due-overdue'
      : (!task.done && formattedDue.state === 'today' ? 'task-meta-pill due-today' : 'task-meta-pill');
    metaParts.push(el('span', { className: dueClass }, formattedDue.label));
  }
  if (task.note && task.note.trim() !== '') {
    const preview = task.note.trim().split('\n')[0];
    metaParts.push(el('span', { className: 'task-note-preview' }, preview));
  }

  if (metaParts.length > 0) {
    const meta = el('span', { className: 'task-meta' });
    meta.append(...metaParts);
    bodyBtn.append(meta);
  }

  bodyBtn.addEventListener('click', () => {
    state.editingTaskId = task.id;
    render();
  });

  const controls = el('div', { className: 'task-controls' });

  if (canReorder && totalOpen > 1) {
    const upBtn = el('button', {
      type: 'button',
      className: 'btn btn-icon-sm',
      'aria-label': SK.moveTaskUp,
      disabled: openIndex === 0,
    }, '↑');
    upBtn.addEventListener('click', () => {
      void reorderOpenTask(task.id, openIndex - 1);
    });

    const downBtn = el('button', {
      type: 'button',
      className: 'btn btn-icon-sm',
      'aria-label': SK.moveTaskDown,
      disabled: openIndex === totalOpen - 1,
    }, '↓');
    downBtn.addEventListener('click', () => {
      void reorderOpenTask(task.id, openIndex + 1);
    });
    controls.append(upBtn, downBtn);
  }

  const delBtn = el('button', {
    type: 'button',
    className: 'btn btn-icon-sm btn-icon-danger',
    'aria-label': SK.deleteTask,
    disabled: Boolean(task._pending),
  }, '×');
  delBtn.addEventListener('click', () => {
    void deleteTask(task.id);
  });
  controls.append(delBtn);

  mainRow.append(checkBtn, bodyBtn, controls);
  li.append(mainRow);
  return li;
}

function renderListHeaderInto(header, activeList) {
  if (state.renamingList && document.activeElement?.id === 'rename-list-input') {
    return;
  }

  clearNode(header);
  const menuBtn = el('button', {
    type: 'button',
    className: 'btn btn-secondary mobile-only',
    'aria-label': SK.openListsMenu,
    'aria-expanded': state.sidebarOpen ? 'true' : 'false',
  }, '☰ ' + SK.listsHeading);
  menuBtn.addEventListener('click', () => {
    state.sidebarOpen = true;
    render();
  });
  header.append(menuBtn);

  const makeRefreshBtn = () => {
    const btn = el('button', {
      type: 'button',
      className: state.manualRefreshing ? 'btn btn-secondary btn-refresh btn-refresh-busy' : 'btn btn-secondary btn-refresh',
      'aria-label': state.manualRefreshing ? SK.refreshing : SK.refresh,
      title: SK.refresh,
      disabled: state.manualRefreshing,
    }, '↻');
    btn.addEventListener('click', () => {
      void refreshActiveData({ silent: false, minIntervalMs: 0 });
    });
    return btn;
  };

  if (!activeList) {
    header.append(makeRefreshBtn());
    return;
  }

  if (state.renamingList) {
    const renameForm = el('form', { className: 'rename-form' });
    const renameInput = el('input', {
      id: 'rename-list-input',
      type: 'text',
      value: activeList.name,
      maxlength: '100',
      required: true,
      'aria-label': SK.renameList,
    });
    const saveBtn = el('button', { type: 'submit', className: 'btn btn-primary' }, SK.save);
    const cancelBtn = el('button', { type: 'button', className: 'btn btn-secondary' }, SK.cancel);
    cancelBtn.addEventListener('click', () => {
      state.renamingList = false;
      render();
    });
    renameForm.addEventListener('submit', (event) => {
      event.preventDefault();
      void renameActiveList(renameInput.value);
    });
    renameForm.append(renameInput, saveBtn, cancelBtn);
    header.append(renameForm);
    setTimeout(() => renameInput.focus(), 0);
  } else {
    header.append(el('h2', { className: 'list-title' }, activeList.name));
    const listActions = el('div', { className: 'list-header-actions' });
    const refreshBtn = makeRefreshBtn();
    const renameBtn = el('button', { type: 'button', className: 'btn btn-secondary' }, SK.renameList);
    renameBtn.addEventListener('click', () => {
      state.renamingList = true;
      render();
    });
    const deleteBtn = el('button', { type: 'button', className: 'btn btn-danger-outline' }, SK.deleteList);
    deleteBtn.addEventListener('click', () => {
      void deleteActiveList();
    });
    listActions.append(refreshBtn, renameBtn, deleteBtn);
    header.append(listActions);
  }
}

function renderTasksInto(container, activeList) {
  clearNode(container);

  if (!activeList) {
    const empty = el('div', { className: 'empty-state stack-sm' });
    empty.append(el('h2', {}, SK.noListsTitle), el('p', { className: 'status-text' }, SK.noListsHint));
    container.append(empty);
    return;
  }

  if (state.loadingTasks) {
    container.append(el('p', { className: 'status-text loading-pad', 'aria-busy': 'true' }, SK.loadingTasks));
    return;
  }

  if (state.tasksError) {
    const errBox = el('div', { className: 'stack-sm', role: 'alert' });
    const retryBtn = el('button', { type: 'button', className: 'btn btn-primary' }, SK.retry);
    retryBtn.addEventListener('click', () => {
      void selectList(activeList.id, { forceReload: true });
    });
    errBox.append(el('p', { className: 'alert alert-error' }, state.tasksError), retryBtn);
    container.append(errBox);
    return;
  }

  const tasks = getActiveTasks();
  const openTasks = tasks.filter((t) => !t.done);
  const doneTasks = tasks.filter((t) => t.done);

  if (tasks.length === 0) {
    container.append(el('p', { className: 'empty-tasks status-text' }, SK.emptyTasks));
    return;
  }

  if (openTasks.length > 0) {
    const openUl = el('ul', { className: 'task-list' });
    openTasks.forEach((task, idx) => {
      openUl.append(buildTaskRow(task, idx, openTasks.length));
    });
    container.append(openUl);
  }

  if (doneTasks.length > 0) {
    const completedSection = el('section', { className: 'completed-section' });
    const toggleBtn = el('button', {
      type: 'button',
      className: 'btn btn-completed-toggle',
      'aria-expanded': state.showCompleted ? 'true' : 'false',
    }, `${state.showCompleted ? '▾' : '▸'} ${SK.completedToggle} (${doneTasks.length})`);
    toggleBtn.addEventListener('click', () => {
      state.showCompleted = !state.showCompleted;
      render();
    });
    completedSection.append(toggleBtn);

    if (state.showCompleted) {
      const doneUl = el('ul', { className: 'task-list task-list-done' });
      for (const task of doneTasks) {
        doneUl.append(buildTaskRow(task, null, 0));
      }
      completedSection.append(doneUl);
    }

    container.append(completedSection);
  }
}

function ensureAppShell() {
  if (appShell && appShell.layout.isConnected) {
    return appShell;
  }

  clearNode(root);
  const skipLink = el('a', { href: '#main-content', className: 'skip-link' }, SK.skipToContent);
  const layout = el('div', { className: 'app-layout' });
  const backdrop = el('div', { className: 'sidebar-backdrop hidden' });
  backdrop.addEventListener('click', () => {
    state.sidebarOpen = false;
    render();
  });

  const sidebar = el('aside', {
    className: 'sidebar',
    'aria-label': SK.listsHeading,
  });

  const mainPanel = el('section', { id: 'main-content', className: 'main-panel', tabindex: '-1' });
  const offlineBanner = el('p', {
    className: state.isOffline ? 'offline-banner' : 'offline-banner hidden',
    role: 'status',
    'aria-live': 'polite',
  }, SK.offlineBanner);
  const listHeader = el('header', { className: 'list-header' });

  // Mounted once so adding tasks never detaches #new-task-input or dismisses the mobile keyboard
  const addForm = el('form', { className: 'add-task-form' });
  const addInput = el('input', {
    id: 'new-task-input',
    type: 'text',
    placeholder: SK.newTaskPlaceholder,
    'aria-label': SK.addTask,
    enterkeyhint: 'done',
    maxlength: '300',
  });
  const addBtn = el('button', { type: 'submit', className: 'btn btn-primary' }, SK.addTask);
  addForm.addEventListener('submit', (event) => {
    event.preventDefault();
    const title = addInput.value.trim();
    if (!title) {
      addInput.focus({ preventScroll: true });
      return;
    }
    addInput.value = '';
    addInput.focus({ preventScroll: true });
    void createTask(title);
  });
  addForm.append(addInput, addBtn);

  const tasksSlot = el('div', { className: 'stack' });

  mainPanel.append(offlineBanner, listHeader, addForm, tasksSlot);
  layout.append(backdrop, sidebar, mainPanel);

  const toastRegion = el('div', { id: 'toast-region', className: 'toast-region hidden' });
  root.append(skipLink, layout, toastRegion);

  appShell = { layout, backdrop, sidebar, offlineBanner, listHeader, addForm, addInput, tasksSlot };
  return appShell;
}

function renderApp() {
  const shell = ensureAppShell();
  const activeList = getActiveList();

  shell.backdrop.className = state.sidebarOpen ? 'sidebar-backdrop' : 'sidebar-backdrop hidden';
  shell.offlineBanner.className = state.isOffline ? 'offline-banner' : 'offline-banner hidden';
  renderSidebarInto(shell.sidebar);
  renderListHeaderInto(shell.listHeader, activeList);
  shell.addForm.className = activeList ? 'add-task-form' : 'add-task-form hidden';
  renderTasksInto(shell.tasksSlot, activeList);
  renderToastOnly();
}

function render() {
  if (state.view === 'app') {
    renderApp();
    return;
  }

  appShell = null;
  clearNode(root);
  if (state.view === 'loading') {
    renderLoading();
  } else if (state.view === 'error') {
    renderConnectionError();
  } else {
    renderLogin();
  }
}

document.addEventListener('keydown', (event) => {
  if (state.view !== 'app') {
    return;
  }

  if (event.key === 'Escape') {
    if (state.editingTaskId !== null || state.renamingList || state.sidebarOpen) {
      state.editingTaskId = null;
      state.renamingList = false;
      state.sidebarOpen = false;
      render();
    }
    return;
  }

  const tag = (document.activeElement?.tagName || '').toLowerCase();
  const inField = tag === 'input' || tag === 'textarea' || tag === 'select';
  if (!inField && !event.ctrlKey && !event.metaKey && !event.altKey && event.key === 'n') {
    const input = document.getElementById('new-task-input');
    if (input) {
      event.preventDefault();
      input.focus();
    }
  }
});

async function bootstrap() {
  state.view = 'loading';
  render();
  try {
    const data = await authApi.me();
    state.user = data.user;
    await loadInitialAppData();
  } catch (err) {
    if (err instanceof ApiError && err.status === 401) {
      clearCsrfToken();
      state.view = 'login';
      render();
      return;
    }
    state.view = 'error';
    state.errorMessage = err instanceof ApiError ? err.message : SK.unexpectedError;
    render();
  }
}

window.addEventListener('offline', () => {
  state.isOffline = true;
  if (state.view === 'app' && appShell) {
    appShell.offlineBanner.className = 'offline-banner';
  }
});

window.addEventListener('online', () => {
  const wasOffline = state.isOffline;
  state.isOffline = false;
  if (state.view === 'app' && appShell) {
    appShell.offlineBanner.className = 'offline-banner hidden';
    if (wasOffline) {
      showToast(SK.backOnline, { duration: 3500 });
    }
    void refreshActiveData({ silent: true, minIntervalMs: 0 });
  }
});

// Automatically sync latest lists & tasks when returning to the app (essential for iOS standalone PWA)
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible') {
    void refreshActiveData({ silent: true });
  }
});

window.addEventListener('focus', () => {
  void refreshActiveData({ silent: true });
});

window.addEventListener('pageshow', (event) => {
  if (event.persisted) {
    void refreshActiveData({ silent: true, minIntervalMs: 0 });
  }
});

function registerServiceWorker() {
  if (!('serviceWorker' in navigator)) {
    return;
  }
  const isSecureContext = window.location.protocol === 'https:'
    || window.location.hostname === 'localhost'
    || window.location.hostname === '127.0.0.1';
  if (!isSecureContext) {
    return;
  }

  const hadInitialController = Boolean(navigator.serviceWorker.controller);
  navigator.serviceWorker.addEventListener('controllerchange', () => {
    if (hadInitialController) {
      notifyUpdateAvailable();
    }
  });

  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js', { scope: '/' })
      .then((registration) => {
        swRegistration = registration;
        lastSwCheckAt = Date.now();
      })
      .catch(() => {
        // SW registration failure must never block core app functionality
      });
  });
}

registerServiceWorker();
void bootstrap();
