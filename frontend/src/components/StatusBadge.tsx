import React from 'react';
import { formatPaymentStatusLabel } from '../lib/trackerOptions';

const GREEN = ['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID', 'CONVERTED', 'BILLED', 'SUCCESS', 'AVAILABLE', 'ACTIVE', 'COMPLETED', 'CLOSED', 'VERIFIED', 'ACCEPTED', 'FULLY APPLIED', 'APPLIED'];
const BLUE = ['OPEN', 'CONFIRMED', 'SENT', 'WEBSITE', 'WEBSITE ORDER', 'CUSTOMER'];
const AMBER = ['PENDING', 'PENDING VERIFICATION', 'PENDING APPROVAL', 'DRAFT', 'LEAD', 'TO BILL', 'RECEIVED', 'NOT RECEIVED', 'PARTIALLY RECEIVED', 'UNPAID', 'PARTIAL', 'PARTIALLY APPLIED', 'ON-HOLD', 'ON HOLD', 'TEMPORARY', 'TO PROCESS'];
const ROSE = ['DECLINE', 'DECLINED', 'CANCELLED', 'VOID', 'PAST DUE', 'CARD INVALID', 'FAILED', 'INACTIVE', 'EXPIRED', 'ARCHIVED', 'CHANGES REQUESTED', 'REJECTED'];

/** Semantic status pill (backup `cust-status-pill` family). */
export const StatusBadge: React.FC<{ status?: string | null }> = ({ status }) => {
  const raw = formatPaymentStatusLabel(status, 'N/A');
  const s = raw.toUpperCase();

  let tone = 'unset';
  if (GREEN.includes(s)) tone = 'active';
  else if (BLUE.includes(s)) tone = 'info';
  else if (AMBER.includes(s)) tone = 'pending';
  else if (ROSE.includes(s)) tone = 'inactive';

  return <span className={`cust-status-pill cust-status-pill--${tone}`}>{raw}</span>;
};
