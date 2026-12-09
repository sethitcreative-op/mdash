import React, { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { setCsrfToken, setUnauthorizedHandler } from '../lib/api';
import { authService } from '../services';
import type { AuthUser } from '../types';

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
      const res = await authService.getSession();
      if (res.csrf_token) {
        setCsrfToken(res.csrf_token);
      }
      const isAuthed = Boolean(res.authenticated && res.user);
      setAuthenticated(isAuthed);
      setUser(isAuthed ? res.user : null);
      setExpired(Boolean(!isAuthed && res.expired));
      return isAuthed ? res.user : null;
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
      const res = await authService.logout();
      if (res?.csrf_token) {
        setCsrfToken(res.csrf_token);
      }
    } finally {
      setAuthenticated(false);
      setUser(null);
      setExpired(false);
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
