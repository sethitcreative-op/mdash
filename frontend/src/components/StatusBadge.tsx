import React from 'react';

const GREEN = ['PAID', 'WEBSITE PAID', 'PAYLINK PAID', 'CONVERTED', 'BILLED', 'SUCCESS', 'AVAILABLE', 'ACTIVE', 'COMPLETED', 'CLOSED'];
const BLUE = ['OPEN', 'CONFIRMED', 'SENT', 'WEBSITE', 'WEBSITE ORDER', 'PAID IN ONE UP'];
const AMBER = ['PENDING', 'TO BILL', 'RECEIVED', 'NOT RECEIVED', 'PARTIALLY RECEIVED', 'UNPAID', 'ON-HOLD', 'ON HOLD', 'TEMPORARY', 'TO PROCESS'];
const ROSE = ['DECLINE', 'DECLINED', 'CANCELLED', 'VOID', 'PAST DUE', 'CARD INVALID', 'FAILED', 'INACTIVE'];

/** Semantic status pill (backup `cust-status-pill` family). */
export const StatusBadge: React.FC<{ status?: string | null }> = ({ status }) => {
  const raw = String(status || 'N/A').trim();
  const s = raw.toUpperCase();

  let tone = 'unset';
  if (GREEN.includes(s)) tone = 'active';
  else if (BLUE.includes(s)) tone = 'info';
  else if (AMBER.includes(s)) tone = 'pending';
  else if (ROSE.includes(s)) tone = 'inactive';

  return <span className={`cust-status-pill cust-status-pill--${tone}`}>{raw}</span>;
};
