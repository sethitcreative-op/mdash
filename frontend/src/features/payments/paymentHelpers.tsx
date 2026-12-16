import React from 'react';
import { CreditCard, Landmark, Wallet } from 'lucide-react';

export const BULK_STEPS: ReadonlyArray<{ step: 1 | 2 | 3 | 4; label: string }> = [
  { step: 1, label: 'Send OTP' },
  { step: 2, label: 'Verify OTP' },
  { step: 3, label: 'Account' },
  { step: 4, label: 'Reset' },
];

export const PAYMENT_MOP_OPTIONS = [
  'CREDIT CARD',
  'ACH',
  'CHEQUE',
  'ACH CHEQUE',
  'COD',
] as const;

export const PAYMENT_TERMS_OPTIONS = [
  'NET 30',
  'NET 15',
  'NET 10',
  'NET 7',
  'NET 60',
  'AUTOPAY ON DUE',
  'AUTOPAY COD',
  'CC',
  'ACH',
  'COD',
  'PREPAID',
] as const;

export const PAYMENT_STATUS_OPTIONS = [
  'AVAILABLE',
  'ON-HOLD',
  'TEMPORARY',
  'ONE-TIME PAYMENT',
  'CANCELLED',
  'EXPIRED',
  'DECLINED',
  'INACTIVE',
] as const;

/** Build two-letter uppercase initials for avatar chips. */
export function getInitials(name?: string, fallback = '?'): string {
  const parts = String(name || '')
    .trim()
    .split(/\s+/)
    .filter(Boolean);
  if (!parts.length) return fallback;
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[1][0]).toUpperCase();
}

/** Resolve badge styling and icon for a payment method label. */
export function getMopMeta(mopRaw?: string): { variant: 'ach' | 'cc' | 'neutral'; icon: React.ReactNode } {
  const upper = String(mopRaw || '').trim().toUpperCase();
  if (upper === 'ACH' || upper.includes('ACH')) {
    return { variant: 'ach', icon: <Landmark aria-hidden="true" /> };
  }
  if (upper === 'CREDIT CARD') {
    return { variant: 'cc', icon: <CreditCard aria-hidden="true" /> };
  }
  return { variant: 'neutral', icon: <Wallet aria-hidden="true" /> };
}
