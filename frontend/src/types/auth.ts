export type UserRole = 'ADMIN' | 'ACCOUNTING' | 'ADMIN_SALES' | 'EMPLOYEE';

export function formatRoleLabel(role?: string | null): string {
  const r = String(role || '').toUpperCase().trim();
  if (r === 'ADMIN_SALES') return 'ADMIN SALES';
  if (r === 'EMPLOYEE') return 'AGENT';
  return r || 'USER';
}

export function canVerifySalesOrder(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN' || r === 'ADMIN_SALES';
}

export function canManageQuotes(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN' || r === 'ADMIN_SALES' || r === 'ACCOUNTING' || r === 'EMPLOYEE';
}

export function canManageInvoices(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN' || r === 'ADMIN_SALES' || r === 'ACCOUNTING';
}

export function canManagePurchasing(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN' || r === 'ADMIN_SALES' || r === 'ACCOUNTING';
}

export function canManageAccounting(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN' || r === 'ACCOUNTING';
}

export function canVerifyInvoicePayment(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN' || r === 'ACCOUNTING';
}

export function canSubmitCreditMemo(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN' || r === 'ADMIN_SALES' || r === 'ACCOUNTING' || r === 'EMPLOYEE';
}

export function canApproveCreditMemo(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN';
}

export function canManageCreditMemos(role?: string | null): boolean {
  const r = String(role || '').toUpperCase().trim();
  return r === 'ADMIN' || r === 'ADMIN_SALES' || r === 'ACCOUNTING';
}

export function canDeleteCreditMemo(role?: string | null): boolean {
  return canManageCreditMemos(role);
}

export interface AuthUser {
  id: number;
  username: string;
  full_name: string;
  email: string;
  role: UserRole;
  photo: string;
  photo_url: string;
  portal_prefix: string;
}

export interface SessionResponse {
  success: boolean;
  authenticated: boolean;
  expired?: boolean;
  csrf_token: string;
  user: AuthUser | null;
}

export interface LoginResponse {
  status: string;
  message?: string;
  expiry?: string;
  redirect?: string;
  role?: UserRole;
  csrf_token?: string;
  user?: AuthUser | null;
}
