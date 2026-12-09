import React, { createContext, useCallback, useContext, useState } from 'react';
import { CheckCircle2, AlertTriangle, Info, X } from 'lucide-react';

export type ToastKind = 'success' | 'error' | 'info' | 'warning';

interface ToastItem {
  id: number;
  message: string;
  kind: ToastKind;
}

interface ToastContextValue {
  notify: (message: string, kind?: ToastKind) => void;
}

const ToastContext = createContext<ToastContextValue | null>(null);

export const ToastProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [items, setItems] = useState<ToastItem[]>([]);

  const dismiss = useCallback((id: number) => {
    setItems((prev) => prev.filter((it) => it.id !== id));
  }, []);

  const notify = useCallback(
    (message: string, kind: ToastKind = 'success') => {
      const id = Date.now() + Math.floor(Math.random() * 1000);
      setItems((prev) => [...prev, { id, message, kind }]);
      window.setTimeout(() => dismiss(id), 4200);
    },
    [dismiss]
  );

  return (
    <ToastContext.Provider value={{ notify }}>
      {children}
      <div className="fixed bottom-4 right-4 z-[90] flex flex-col gap-2 max-w-sm w-full px-4 sm:px-0 pointer-events-none">
        {items.map((it) => {
          const colors =
            it.kind === 'error'
              ? 'bg-red-600 text-white'
              : it.kind === 'warning'
              ? 'bg-amber-600 text-white'
              : it.kind === 'info'
              ? 'bg-slate-800 dark:bg-slate-800 dark:border dark:border-slate-700 text-white'
              : 'bg-emerald-600 text-white';
          const Icon =
            it.kind === 'error' || it.kind === 'warning'
              ? AlertTriangle
              : it.kind === 'info'
              ? Info
              : CheckCircle2;
          return (
            <div
              key={it.id}
              className={`pointer-events-auto flex items-start gap-2.5 rounded-xl px-4 py-3 shadow-xl text-sm font-medium ${colors}`}
            >
              <Icon className="w-4 h-4 mt-0.5 shrink-0" />
              <span className="flex-1 break-words">{it.message}</span>
              <button type="button" onClick={() => dismiss(it.id)} className="opacity-80 hover:opacity-100">
                <X className="w-4 h-4" />
              </button>
            </div>
          );
        })}
      </div>
    </ToastContext.Provider>
  );
};

export function useToast(): ToastContextValue {
  const ctx = useContext(ToastContext);
  if (!ctx) throw new Error('useToast must be used within ToastProvider');
  return ctx;
}
