import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { useAuth } from './AuthContext';
import type { RevealedCredentials } from '../features/payments/components/VaultPasswordModal';

interface VaultRevealContextValue {
  getRevealed: (payId: number) => RevealedCredentials | null;
  setRevealed: (payId: number, creds: RevealedCredentials) => void;
  clearRevealed: (payId?: number) => void;
}

const VaultRevealContext = createContext<VaultRevealContextValue | null>(null);

export const VaultRevealProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { user } = useAuth();
  const [cache, setCache] = useState<Record<number, RevealedCredentials>>({});
  const cacheRef = useRef(cache);
  cacheRef.current = cache;

  const getRevealed = useCallback((payId: number): RevealedCredentials | null => {
    if (!payId) return null;
    return cacheRef.current[payId] || null;
  }, []);

  const setRevealed = useCallback((payId: number, creds: RevealedCredentials) => {
    if (!payId) return;
    setCache((prev) => ({ ...prev, [payId]: creds }));
  }, []);

  const clearRevealed = useCallback((payId?: number) => {
    if (typeof payId === 'number' && payId > 0) {
      setCache((prev) => {
        if (!(payId in prev)) return prev;
        const next = { ...prev };
        delete next[payId];
        return next;
      });
      return;
    }
    setCache({});
  }, []);

  // Wipe revealed vault credentials whenever session logs out or payment gate locks
  useEffect(() => {
    if (!user) {
      setCache({});
    }
  }, [user]);

  useEffect(() => {
    const onGateLocked = () => setCache({});
    window.addEventListener('mdash:payment-gate-locked', onGateLocked);
    return () => window.removeEventListener('mdash:payment-gate-locked', onGateLocked);
  }, []);

  return (
    <VaultRevealContext.Provider value={{ getRevealed, setRevealed, clearRevealed }}>
      {children}
    </VaultRevealContext.Provider>
  );
};

export function useVaultReveal(): VaultRevealContextValue {
  const ctx = useContext(VaultRevealContext);
  if (!ctx) {
    throw new Error('useVaultReveal must be used within VaultRevealProvider');
  }
  return ctx;
}
