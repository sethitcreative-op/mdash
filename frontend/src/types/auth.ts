export type UserRole = 'ADMIN' | 'ACCOUNTING' | 'EMPLOYEE';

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
