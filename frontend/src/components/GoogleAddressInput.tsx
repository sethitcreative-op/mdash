import React, { useEffect, useRef, useState } from 'react';
import { Loader2, MapPin } from 'lucide-react';
import {
  createSessionToken,
  fetchAddressSuggestions,
  onGoogleMapsAuthError,
  resolveAddressSelection,
  type AddressSuggestion,
  type MapsProvider,
  type ParsedGoogleAddress,
} from '../lib/googleMaps';

interface GoogleAddressInputProps {
  value: string;
  onChange: (value: string) => void;
  onPlaceSelected: (parsed: ParsedGoogleAddress) => void;
  apiKey: string;
  provider?: MapsProvider;
  placeholder?: string;
  className?: string;
  ariaLabel?: string;
  disabled?: boolean;
  onApiStatusChange?: (status: { error?: string }) => void;
}

export const GoogleAddressInput: React.FC<GoogleAddressInputProps> = ({
  value,
  onChange,
  onPlaceSelected,
  apiKey,
  provider = 'geoapify',
  placeholder = 'Start typing street address...',
  className = 'cust-input',
  ariaLabel,
  disabled = false,
  onApiStatusChange,
}) => {
  const [suggestions, setSuggestions] = useState<AddressSuggestion[]>([]);
  const [open, setOpen] = useState(false);
  const [loading, setLoading] = useState(false);
  const [resolving, setResolving] = useState(false);
  const [activeIdx, setActiveIdx] = useState(-1);
  const [apiError, setApiError] = useState('');

  const wrapRef = useRef<HTMLDivElement | null>(null);
  const sessionTokenRef = useRef<any>(undefined);
  const userTypedRef = useRef(false);
  const reqSeqRef = useRef(0);

  useEffect(() => {
    if (provider !== 'google') return;
    return onGoogleMapsAuthError((msg) => {
      setApiError(msg);
      setOpen(false);
      onApiStatusChange?.({ error: msg });
    });
  }, [provider, onApiStatusChange]);

  useEffect(() => {
    setApiError('');
    sessionTokenRef.current = undefined;
  }, [apiKey, provider]);

  // Close dropdown on outside click
  useEffect(() => {
    if (!open) return;
    const onDocDown = (e: MouseEvent) => {
      if (wrapRef.current && !wrapRef.current.contains(e.target as Node)) {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', onDocDown);
    return () => document.removeEventListener('mousedown', onDocDown);
  }, [open]);

  // Intercept Escape before Modal's window Escape listener so only dropdown closes
  useEffect(() => {
    if (!open) return;
    const onWinKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        e.stopImmediatePropagation();
        setOpen(false);
      }
    };
    window.addEventListener('keydown', onWinKey, true);
    return () => window.removeEventListener('keydown', onWinKey, true);
  }, [open]);

  // Debounced address autocomplete lookup when user actively types
  useEffect(() => {
    if (!userTypedRef.current) return;
    const trimmed = value.trim();
    if (!apiKey.trim() || trimmed.length < 3 || disabled) {
      setSuggestions([]);
      setOpen(false);
      setLoading(false);
      return;
    }

    const seq = ++reqSeqRef.current;
    const controller = new AbortController();
    const timer = window.setTimeout(async () => {
      setLoading(true);
      try {
        if (provider === 'google' && !sessionTokenRef.current) {
          sessionTokenRef.current = await createSessionToken(apiKey, provider).catch(() => undefined);
        }
        const res = await fetchAddressSuggestions(
          apiKey,
          trimmed,
          sessionTokenRef.current,
          provider,
          controller.signal
        );
        if (seq !== reqSeqRef.current) return;
        sessionTokenRef.current = res.token;
        if (res.error) {
          setApiError(res.error);
          onApiStatusChange?.({ error: res.error });
          setSuggestions([]);
          setOpen(false);
        } else {
          setApiError('');
          onApiStatusChange?.({ error: undefined });
          setSuggestions(res.suggestions);
          setActiveIdx(res.suggestions.length > 0 ? 0 : -1);
          setOpen(res.suggestions.length > 0);
        }
      } catch (err: any) {
        if (err?.name === 'AbortError' || seq !== reqSeqRef.current) return;
        const msg = err?.message || 'Unable to fetch address suggestions.';
        setApiError(msg);
        onApiStatusChange?.({ error: msg });
        setSuggestions([]);
        setOpen(false);
      } finally {
        if (seq === reqSeqRef.current) {
          setLoading(false);
        }
      }
    }, 240);

    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
  }, [value, apiKey, provider, disabled, onApiStatusChange]);

  const handleSelect = async (item: AddressSuggestion) => {
    userTypedRef.current = false;
    setOpen(false);
    setSuggestions([]);
    setResolving(true);
    try {
      const parsed = await resolveAddressSelection(apiKey, item, sessionTokenRef.current);
      sessionTokenRef.current = undefined;
      onPlaceSelected(parsed);
    } catch (err: any) {
      const msg = err?.message || 'Unable to retrieve address details.';
      setApiError(msg);
      onApiStatusChange?.({ error: msg });
      onChange(item.mainText || item.fullText);
    } finally {
      setResolving(false);
    }
  };

  const handleKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (!open || suggestions.length === 0) return;
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setActiveIdx((prev) => (prev + 1) % suggestions.length);
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActiveIdx((prev) => (prev <= 0 ? suggestions.length - 1 : prev - 1));
    } else if (e.key === 'Enter' && activeIdx >= 0 && suggestions[activeIdx]) {
      e.preventDefault();
      handleSelect(suggestions[activeIdx]);
    }
  };

  return (
    <div ref={wrapRef} className="relative">
      <div className="relative flex items-center">
        <input
          type="text"
          value={value}
          disabled={disabled}
          autoComplete="off"
          placeholder={placeholder}
          aria-label={ariaLabel}
          onChange={(e) => {
            userTypedRef.current = true;
            onChange(e.target.value);
          }}
          onFocus={() => {
            if (suggestions.length > 0 && userTypedRef.current) {
              setOpen(true);
            }
          }}
          onKeyDown={handleKeyDown}
          className={`${className} ${(loading || resolving) ? 'pr-9' : ''}`}
        />
        {(loading || resolving) && (
          <Loader2
            className="w-4 h-4 text-indigo-500 animate-spin absolute right-3 pointer-events-none"
            aria-hidden="true"
          />
        )}
      </div>

      {open && suggestions.length > 0 && (
        <div
          role="listbox"
          className="absolute left-0 right-0 top-full mt-1.5 z-[70] rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 shadow-xl overflow-hidden"
        >
          <ul className="max-h-60 overflow-y-auto divide-y divide-slate-100 dark:divide-slate-800 m-0 p-0 list-none">
            {suggestions.map((s, idx) => (
              <li key={s.id}>
                <button
                  type="button"
                  role="option"
                  aria-selected={idx === activeIdx}
                  onMouseDown={(e) => {
                    e.preventDefault();
                    handleSelect(s);
                  }}
                  onMouseEnter={() => setActiveIdx(idx)}
                  className={`w-full text-left px-3 py-2.5 flex items-start gap-2.5 transition-colors border-0 cursor-pointer ${
                    idx === activeIdx
                      ? 'bg-indigo-50/90 dark:bg-indigo-950/60'
                      : 'bg-transparent hover:bg-slate-50 dark:hover:bg-slate-800/70'
                  }`}
                >
                  <MapPin className="w-4 h-4 text-indigo-500 dark:text-indigo-400 shrink-0 mt-0.5" />
                  <div className="min-w-0 flex-1">
                    <div className="text-xs font-semibold text-slate-800 dark:text-slate-100 truncate">
                      {s.mainText}
                    </div>
                    {s.secondaryText && (
                      <div className="text-[11px] text-slate-500 dark:text-slate-400 truncate">
                        {s.secondaryText}
                      </div>
                    )}
                  </div>
                </button>
              </li>
            ))}
          </ul>
          <div className="px-3 py-1.5 bg-slate-50 dark:bg-slate-950/80 border-t border-slate-100 dark:border-slate-800 flex items-center justify-between text-[10px] font-medium text-slate-400 dark:text-slate-500">
            <span>Select an address to auto-fill</span>
            <span>{provider === 'geoapify' ? 'Powered by Geoapify' : 'Powered by Google'}</span>
          </div>
        </div>
      )}

      {apiError && (
        <p className="mt-1 mb-0 text-[11px] text-amber-600 dark:text-amber-400">
          {apiError} (You can still enter the address manually.)
        </p>
      )}
    </div>
  );
};
