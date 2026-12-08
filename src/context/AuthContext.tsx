import React, { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { apiGet, apiPostJson, setCsrfToken, setUnauthorizedHandler } from '../lib/api';
import type { AuthUser, SessionResponse } from '../types';

interface AuthContextValue {
  user: AuthUser | null;
  authenticated: boolean;
  loading: boolean;
  expired: boolean;
  refreshSession: () => Promise<AuthUser | null>;
  logout: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [authenticated, setAuthenticated] = useState(false);
  const [loading, setLoading] = useState(true);
  const [expired, setExpired] = useState(false);

  const refreshSession = useCallback(async () => {
    try {
      const res = await apiGet<SessionResponse>('/api/session.php');
      if (res.csrf_token) {
        setCsrfToken(res.csrf_token);
      }
      setAuthenticated(Boolean(res.authenticated && res.user));
      setUser(res.authenticated ? res.user : null);
      setExpired(Boolean(res.expired));
      return res.authenticated ? res.user : null;
    } catch {
      setAuthenticated(false);
      setUser(null);
      return null;
    } finally {
      setLoading(false);
    }
  }, []);

  const logout = useCallback(async () => {
    try {
      const res = await apiPostJson<{ csrf_token?: string }>('/api/session.php?action=logout', { action: 'logout' });
      if (res?.csrf_token) {
        setCsrfToken(res.csrf_token);
      }
    } finally {
      setAuthenticated(false);
      setUser(null);
    }
  }, []);

  useEffect(() => {
    setUnauthorizedHandler(() => {
      setAuthenticated(false);
      setUser(null);
      setExpired(true);
    });
    refreshSession();
    return () => setUnauthorizedHandler(null);
  }, [refreshSession]);

  return (
    <AuthContext.Provider value={{ user, authenticated, loading, expired, refreshSession, logout }}>
      {children}
    </AuthContext.Provider>
  );
};

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext);
  if (!ctx) {
    throw new Error('useAuth must be used inside AuthProvider');
  }
  return ctx;
}
