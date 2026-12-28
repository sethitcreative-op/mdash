import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Check, ChevronDown, Search, X } from 'lucide-react';
import type { CustomerRow } from '../types';

interface CustomerSelectProps {
  id?: string;
  customers: CustomerRow[];
  value: string;
  onChange: (customerId: string) => void;
  required?: boolean;
  className?: string;
  placeholder?: string;
}

const MAX_VISIBLE_OPTIONS = 80;

/** Shared unified searchable customer combobox to keep large (~2,500-row) pickers sleek and snappy. */
export const CustomerSelect: React.FC<CustomerSelectProps> = ({
  id = 'customer-select',
  customers,
  value,
  onChange,
  required = false,
  className = '',
  placeholder = 'Search customer by name or #...',
}) => {
  const containerRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState('');

  const selectedCustomer = useMemo(
    () => customers.find((c) => String(c.customer_id) === String(value)) || null,
    [customers, value]
  );

  const selectedLabel = selectedCustomer
    ? selectedCustomer.customer_no
      ? `${selectedCustomer.customer_name} (${selectedCustomer.customer_no})`
      : selectedCustomer.customer_name
    : '';

  const filteredCustomers = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return customers;
    return customers.filter((c) => {
      const name = (c.customer_name || '').toLowerCase();
      const no = (c.customer_no || '').toLowerCase();
      return name.includes(q) || no.includes(q);
    });
  }, [customers, query]);

  const visibleCustomers = useMemo(
    () => filteredCustomers.slice(0, MAX_VISIBLE_OPTIONS),
    [filteredCustomers]
  );

  useEffect(() => {
    if (!open) return;
    const onMouseDown = (e: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
        setOpen(false);
        setQuery('');
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        setOpen(false);
        setQuery('');
      }
    };
    document.addEventListener('mousedown', onMouseDown);
    document.addEventListener('keydown', onKeyDown, true);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      document.removeEventListener('keydown', onKeyDown, true);
    };
  }, [open]);

  const handleSelect = (cid: string) => {
    onChange(cid);
    setOpen(false);
    setQuery('');
  };

  const handleClear = (e: React.MouseEvent) => {
    e.stopPropagation();
    onChange('');
    setQuery('');
    setOpen(true);
    window.setTimeout(() => inputRef.current?.focus(), 0);
  };

  const handleKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'Enter' && open && visibleCustomers.length > 0) {
      e.preventDefault();
      handleSelect(String(visibleCustomers[0].customer_id));
    }
  };

  return (
    <div ref={containerRef} className={`relative w-full ${className}`}>
      {/* Hidden required input so native form validation still enforces selection */}
      {required && (
        <input
          type="text"
          tabIndex={-1}
          aria-hidden="true"
          required
          value={value}
          onChange={() => {}}
          className="sr-only pointer-events-none"
        />
      )}

      <div className="relative flex items-center">
        <Search className="w-4 h-4 text-slate-400 dark:text-slate-500 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none z-10" />
        <input
          ref={inputRef}
          id={id}
          type="text"
          role="combobox"
          aria-expanded={open}
          aria-haspopup="listbox"
          autoComplete="off"
          value={open ? query : selectedLabel}
          placeholder={selectedCustomer && open ? selectedLabel : placeholder}
          onFocus={() => setOpen(true)}
          onClick={() => setOpen(true)}
          onChange={(e) => {
            setQuery(e.target.value);
            if (!open) setOpen(true);
          }}
          onKeyDown={handleKeyDown}
          className="cust-input w-full !pl-9 !pr-14 text-[13px] cursor-pointer focus:cursor-text"
        />
        <div className="absolute right-2.5 top-1/2 -translate-y-1/2 flex items-center gap-1 z-10">
          {value && (
            <button
              type="button"
              onClick={handleClear}
              aria-label="Clear selected customer"
              className="p-0.5 rounded-md text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 hover:bg-slate-200/60 dark:hover:bg-slate-700/60 transition-colors cursor-pointer"
            >
              <X className="w-3.5 h-3.5" />
            </button>
          )}
          <button
            type="button"
            tabIndex={-1}
            aria-label={open ? 'Close customer list' : 'Open customer list'}
            onClick={() => {
              if (open) {
                setOpen(false);
                setQuery('');
              } else {
                setOpen(true);
                inputRef.current?.focus();
              }
            }}
            className="p-0.5 rounded-md text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 transition-colors cursor-pointer"
          >
            <ChevronDown className={`w-4 h-4 transition-transform duration-150 ${open ? 'rotate-180' : ''}`} />
          </button>
        </div>
      </div>

      {open && (
        <div
          role="listbox"
          aria-label="Customers"
          className="absolute left-0 right-0 top-[calc(100%+6px)] z-50 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 shadow-xl shadow-slate-900/12 dark:shadow-black/40 overflow-hidden"
        >
          <div className="max-h-60 overflow-y-auto erp-scroll-thin p-1.5 space-y-0.5">
            {visibleCustomers.length === 0 ? (
              <div className="px-3 py-5 text-center text-xs text-slate-500 dark:text-slate-400">
                No customers match &ldquo;{query.trim()}&rdquo;
              </div>
            ) : (
              visibleCustomers.map((c) => {
                const isSelected = String(c.customer_id) === String(value);
                return (
                  <button
                    key={c.customer_id}
                    type="button"
                    role="option"
                    aria-selected={isSelected}
                    onClick={() => handleSelect(String(c.customer_id))}
                    className={`w-full flex items-center justify-between gap-2 px-3 py-2 rounded-lg text-left text-[13px] transition-colors cursor-pointer ${
                      isSelected
                        ? 'bg-indigo-50 text-indigo-700 dark:bg-indigo-950/60 dark:text-indigo-200 font-semibold'
                        : 'text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800/80'
                    }`}
                  >
                    <span className="truncate flex-1">{c.customer_name}</span>
                    <div className="flex items-center gap-1.5 shrink-0">
                      {c.customer_no && (
                        <span className="inline-flex items-center rounded-md bg-slate-100 dark:bg-slate-800 border border-slate-200/80 dark:border-slate-700 px-1.5 py-0.5 text-[10px] font-semibold cust-mono text-slate-500 dark:text-slate-400">
                          {c.customer_no}
                        </span>
                      )}
                      {isSelected && <Check className="w-3.5 h-3.5 text-indigo-600 dark:text-indigo-400" />}
                    </div>
                  </button>
                );
              })
            )}
          </div>
          {filteredCustomers.length > MAX_VISIBLE_OPTIONS && (
            <div className="px-3 py-1.5 border-t border-slate-100 dark:border-slate-800 bg-slate-50 dark:bg-slate-900/80 text-[11px] text-slate-500 dark:text-slate-400">
              Showing {MAX_VISIBLE_OPTIONS} of {filteredCustomers.length.toLocaleString()} customers — keep typing to narrow results.
            </div>
          )}
        </div>
      )}
    </div>
  );
};
