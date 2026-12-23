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
 * Matches an incoming status string case-insensitively against canonical dropdown
 * options so legacy or mixed-case values stay preselected cleanly.
 */
export function normalizeSelectOption(value: unknown, options: readonly string[]): string {
  const clean = String(value ?? '').trim();
  if (!clean) return '';
  const upper = clean.toUpperCase();
  if (upper === 'PAID IN ONE UP') {
    const paidOpt = options.find((opt) => opt.toUpperCase() === 'PAID');
    if (paidOpt) return paidOpt;
  }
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
