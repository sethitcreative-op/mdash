import React from 'react';

export const StatusBadge: React.FC<{ status?: string | null }> = ({ status }) => {
  const raw = String(status || 'N/A').trim();
  const s = raw.toUpperCase();

  let cls = 'bg-slate-100 text-slate-700 border-slate-200';
  if (['PAID', 'WEBSITE PAID', 'PAYLINK PAID', 'CONVERTED', 'BILLED', 'SUCCESS', 'AVAILABLE', 'ACTIVE', 'COMPLETED'].includes(s)) {
    cls = 'bg-emerald-50 text-emerald-700 border-emerald-200';
  } else if (['OPEN', 'CONFIRMED', 'SENT', 'WEBSITE', 'WEBSITE ORDER', 'PAID IN ONE UP'].includes(s)) {
    cls = 'bg-blue-50 text-blue-700 border-blue-200';
  } else if (['PENDING', 'TO BILL', 'RECEIVED', 'NOT RECEIVED', 'PARTIALLY RECEIVED', 'UNPAID', 'ON-HOLD', 'TEMPORARY', 'TO PROCESS'].includes(s)) {
    cls = 'bg-amber-50 text-amber-800 border-amber-200';
  } else if (['DECLINE', 'DECLINED', 'CANCELLED', 'VOID', 'PAST DUE', 'CARD INVALID', 'FAILED', 'INACTIVE'].includes(s)) {
    cls = 'bg-rose-50 text-rose-700 border-rose-200';
  }

  return (
    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border whitespace-nowrap ${cls}`}>
      {raw}
    </span>
  );
};
