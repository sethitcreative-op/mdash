export const MAIN_TRACKER_PAYMENT_STATUS_OPTIONS = [
  'PENDING',
  'TO PROCESS',
  'PAST DUE',
  'PARTIAL',
  'DECLINE',
  'PAID',
  'WEBSITE',
  'WEBSITE ORDER',
  'WEBSITE PAID',
  'PAYLINK',
  'PAYLINK PAID',
  'CANCELLED',
  'OTHER',
] as const;

export const PROCESS_TRACKER_STATUS_OPTIONS = [
  'Pending',
  'Unpaid',
  'PAID',
  'WEBSITE PAID',
  'PAYLINK PAID',
  'DECLINED',
  'PAST DUE',
  'Cancelled',
] as const;

export const DELIVERY_STATUS_OPTIONS = [
  'TO SHIP',
  'ON THE WAY',
  'OUT FOR DELIVERY',
  'RECEIVED ORDER',
  'DELIVERED',
  'COMPLETED',
  'DELAYED ORDER',
  'CANCELLED ORDER',
  'WITH ISSUE',
  'MISSING ITEM',
  'REACH THE PHARMACY TO CONFIRM',
  'NO RESPONSE YET',
  'EMAILED WAITING FOR THE REPLY',
  'WILL CALL IF THERE IS A PROBLEM',
] as const;

/**
 * Normalizes legacy equivalent paid aliases (e.g. PAID IN ONE UP -> PAID) for UI display.
 */
export function formatPaymentStatusLabel(value: unknown, fallback = ''): string {
  const clean = String(value ?? '').trim();
  if (!clean) return fallback;
  return clean.toUpperCase() === 'PAID IN ONE UP' ? 'PAID' : clean;
}

/**
 * Matches an incoming status string case-insensitively against canonical dropdown
 * options so legacy or mixed-case values stay preselected cleanly.
 */
export function normalizeSelectOption(value: unknown, options: readonly string[]): string {
  const clean = formatPaymentStatusLabel(value);
  if (!clean) return '';
  const upper = clean.toUpperCase();
  const matched = options.find((opt) => opt.toUpperCase() === upper);
  return matched || clean;
}

/**
 * Includes an unrecognized non-empty legacy value at the top of `<select>` options
 * so opening and saving an older record does not drop its existing value.
 */
export function withLegacySelectOption(currentValue: string, options: readonly string[]): string[] {
  const clean = String(currentValue ?? '').trim();
  if (!clean) return [...options];
  const existsExact = options.some((opt) => opt === clean);
  return existsExact ? [...options] : [clean, ...options];
}
