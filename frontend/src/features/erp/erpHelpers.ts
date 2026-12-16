import type { ErpLineItem } from '../../types';

export const ERP_PAGE_SIZE = 20;

export function isUploadedLegacyUrl(url?: string | null): boolean {
  return Boolean(url && String(url).includes('download_invoice.php'));
}

export function getInitials(label?: string | null): string {
  const clean = String(label || '').trim();
  if (!clean) return '?';
  const parts = clean.split(/\s+/).filter(Boolean);
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0] || ''}${parts[1][0] || ''}`.toUpperCase();
}

export function avatarToneClass(seed: number | string): string {
  const n =
    typeof seed === 'number'
      ? Math.abs(seed)
      : Array.from(String(seed)).reduce((acc, ch) => acc + ch.charCodeAt(0), 0);
  return `cust-avatar--${n % 7}`;
}

export function paginateItems<T>(
  items: T[],
  page: number,
  limit = ERP_PAGE_SIZE
): { pageItems: T[]; safePage: number } {
  const totalPages = Math.max(1, Math.ceil(items.length / limit));
  const safePage = Math.min(Math.max(1, page), totalPages);
  const start = (safePage - 1) * limit;
  return {
    pageItems: items.slice(start, start + limit),
    safePage,
  };
}

export function computeTotals(
  items: ErpLineItem[],
  discRate: number
): { subtotal: number; discAmt: number; total: number } {
  const subtotal = items.reduce((acc, it) => {
    const qty = Math.max(0, Number(it.qty) || 0);
    const price = Math.max(0, Number(it.unit_price) || 0);
    const disc = Math.min(100, Math.max(0, Number(it.discount_pct) || 0));
    return acc + Math.round(qty * price * (1 - disc / 100) * 100) / 100;
  }, 0);
  const cleanSub = Math.round(subtotal * 100) / 100;
  const rate = Math.min(100, Math.max(0, Number(discRate) || 0));
  const discAmt = Math.round(cleanSub * (rate / 100) * 100) / 100;
  const total = Math.max(0, Math.round((cleanSub - discAmt) * 100) / 100);
  return { subtotal: cleanSub, discAmt, total };
}
