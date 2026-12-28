import { currentMonthYm } from '../../lib/format';

export type QuickFilter = 'all' | 'nonzero_due' | 'nonzero_balance' | 'multi_bucket' | 'with_cm';
export type DetailTab = 'invoices' | 'future' | 'payments' | 'credit_memos';
export type ReviewTab = 'invoices' | 'unapplied' | 'terms';
export type UnappliedFilter = 'all' | 'unmatched' | 'future';

export interface CustomerOption {
  customer_id: number;
  customer_name: string;
}

export interface OverrideModalState {
  open: boolean;
  trackerId: number;
  invNo: string;
  due: string;
}

export const REVIEW_PAGE_SIZE = 25;

export const PAYMENT_STATUS_OPTIONS = [
  'PAID',
  'COMPLETED',
  'WEBSITE PAID',
  'PAYLINK PAID',
  'Pending',
  'Unpaid',
  'DECLINED',
  'CANCELLED',
];

export const MONTH_OPTIONS = [
  { value: '01', label: 'January', short: 'JAN' },
  { value: '02', label: 'February', short: 'FEB' },
  { value: '03', label: 'March', short: 'MAR' },
  { value: '04', label: 'April', short: 'APR' },
  { value: '05', label: 'May', short: 'MAY' },
  { value: '06', label: 'June', short: 'JUN' },
  { value: '07', label: 'July', short: 'JUL' },
  { value: '08', label: 'August', short: 'AUG' },
  { value: '09', label: 'September', short: 'SEP' },
  { value: '10', label: 'October', short: 'OCT' },
  { value: '11', label: 'November', short: 'NOV' },
  { value: '12', label: 'December', short: 'DEC' },
];

export const BUCKET_KEYS = ['current', '1_10', '11_30', '31_60', '61_90', '90_plus'] as const;

export function shiftMonth(ym: string, delta: number): string {
  const parts = String(ym || currentMonthYm()).split('-');
  let y = parseInt(parts[0], 10) || new Date().getFullYear();
  let m = (parseInt(parts[1], 10) || 1) + delta;
  while (m > 12) {
    m -= 12;
    y += 1;
  }
  while (m < 1) {
    m += 12;
    y -= 1;
  }
  return `${y}-${String(m).padStart(2, '0')}`;
}

export function isMultiBucketRow(r: any): boolean {
  if (typeof r?.has_multi_buckets === 'boolean') return r.has_multi_buckets;
  let nonZero = 0;
  for (const key of BUCKET_KEYS) {
    if (Math.abs(Number(r?.[key] || 0)) >= 0.005) nonZero += 1;
  }
  return nonZero > 1;
}

export function getRowStatus(r: any): string {
  const bal = Number(r?.balance || 0);
  const due = Number(r?.total_due || 0);
  const overdue =
    Number(r?.['1_10'] || 0) +
    Number(r?.['11_30'] || 0) +
    Number(r?.['31_60'] || 0) +
    Number(r?.['61_90'] || 0) +
    Number(r?.['90_plus'] || 0);
  if (bal < -0.004) return 'CREDIT';
  if (due > 0.004 && bal <= 0.004) return 'PAID';
  if (bal > 0.004 && overdue > 0.004) return 'PAST DUE';
  if (bal > 0.004) return 'OPEN';
  return 'N/A';
}

export function sanitizeDateInput(raw?: string | null): string {
  const clean = String(raw || '').trim();
  if (!/^\d{4}-\d{2}-\d{2}$/.test(clean) || clean === '0000-00-00') return '';
  return clean;
}

export function normalizePharmacyClient(name?: string | null): string {
  return String(name || '')
    .trim()
    .toUpperCase()
    .replace(/\s*[-–—]\s*/g, ' - ')
    .replace(/\s+/g, ' ');
}
