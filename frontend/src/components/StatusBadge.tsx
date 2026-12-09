import React from 'react';

export const StatusBadge: React.FC<{ status?: string | null }> = ({ status }) => {
  const raw = String(status || 'N/A').trim();
  const s = raw.toUpperCase();

  let cls = 'bg-slate-100 text-slate-700 border-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:border-slate-700';
  if (['PAID', 'WEBSITE PAID', 'PAYLINK PAID', 'CONVERTED', 'BILLED', 'SUCCESS', 'AVAILABLE', 'ACTIVE', 'COMPLETED'].includes(s)) {
    cls = 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-300 dark:border-emerald-800/70';
  } else if (['OPEN', 'CONFIRMED', 'SENT', 'WEBSITE', 'WEBSITE ORDER', 'PAID IN ONE UP'].includes(s)) {
    cls = 'bg-blue-50 text-blue-700 border-blue-200 dark:bg-blue-950/60 dark:text-blue-300 dark:border-blue-800/70';
  } else if (['PENDING', 'TO BILL', 'RECEIVED', 'NOT RECEIVED', 'PARTIALLY RECEIVED', 'UNPAID', 'ON-HOLD', 'TEMPORARY', 'TO PROCESS'].includes(s)) {
    cls = 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-950/60 dark:text-amber-300 dark:border-amber-800/70';
  } else if (['DECLINE', 'DECLINED', 'CANCELLED', 'VOID', 'PAST DUE', 'CARD INVALID', 'FAILED', 'INACTIVE'].includes(s)) {
    cls = 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/60 dark:text-rose-300 dark:border-rose-800/70';
  }

  return (
    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border whitespace-nowrap ${cls}`}>
      {raw}
    </span>
  );
};
