import { SK } from './i18n.js';

function pad2(n) {
  return String(n).padStart(2, '0');
}

export function localDateIso(offsetDays = 0) {
  const now = new Date();
  const target = new Date(now.getFullYear(), now.getMonth(), now.getDate() + offsetDays);
  return `${target.getFullYear()}-${pad2(target.getMonth() + 1)}-${pad2(target.getDate())}`;
}

export function formatDueDate(isoDate) {
  if (!isoDate || typeof isoDate !== 'string') {
    return null;
  }

  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(isoDate);
  if (!match) {
    return null;
  }

  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);

  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  const target = new Date(year, month - 1, day);
  const diffDays = Math.round((target.getTime() - today.getTime()) / 86400000);

  if (diffDays === 0) {
    return { label: SK.dueToday, state: 'today' };
  }
  if (diffDays === 1) {
    return { label: SK.dueTomorrow, state: 'tomorrow' };
  }
  if (diffDays === -1) {
    return { label: SK.dueYesterday, state: 'overdue' };
  }

  const sameYear = year === now.getFullYear();
  const label = sameYear ? `${day}. ${month}.` : `${day}. ${month}. ${year}`;
  return {
    label,
    state: diffDays < 0 ? 'overdue' : 'future',
  };
}
