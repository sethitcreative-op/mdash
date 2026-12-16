import React, { useEffect, useMemo, useRef, useState } from 'react';
import { type CustomerOption, normalizePharmacyClient } from '../agingHelpers';

interface CustomerPickerProps {
  customers: CustomerOption[];
  customerId: number;
  accountName: string;
  onChange: (next: { customerId: number; accountName: string }) => void;
  placeholder?: string;
}

/** Searchable customer selector that binds both canonical customer_id and pharmacy name. */
export const CustomerPickerField: React.FC<CustomerPickerProps> = ({
  customers,
  customerId,
  accountName,
  onChange,
  placeholder = 'Search or select pharmacy...',
}) => {
  const [open, setOpen] = useState(false);
  const wrapRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const onMouseDown = (e: MouseEvent) => {
      if (wrapRef.current && !wrapRef.current.contains(e.target as Node)) {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', onMouseDown);
    return () => document.removeEventListener('mousedown', onMouseDown);
  }, [open]);

  const matches = useMemo(() => {
    const q = accountName.trim().toLowerCase();
    if (!q) return customers.slice(0, 30);
    return customers
      .filter((c) => c.customer_name.toLowerCase().includes(q))
      .slice(0, 30);
  }, [customers, accountName]);

  const handleTextChange = (val: string) => {
    const norm = normalizePharmacyClient(val);
    const exact = customers.find((c) => normalizePharmacyClient(c.customer_name) === norm);
    onChange({
      customerId: exact ? exact.customer_id : 0,
      accountName: val,
    });
    setOpen(true);
  };

  return (
    <div ref={wrapRef} className="relative">
      <div className="flex items-center gap-1.5">
        <input
          type="text"
          required
          value={accountName}
          placeholder={placeholder}
          onFocus={() => setOpen(true)}
          onChange={(e) => handleTextChange(e.target.value)}
          className="cust-input"
          autoComplete="off"
        />
        {customerId > 0 && (
          <span
            className="cust-no-chip shrink-0"
            title={`Linked to customer #${customerId}`}
          >
            #{customerId}
          </span>
        )}
      </div>
      {open && matches.length > 0 && (
        <div
          className="absolute left-0 right-0 z-30 mt-1 max-h-48 overflow-y-auto rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 shadow-xl erp-scroll-thin"
          role="listbox"
        >
          {matches.map((c) => {
            const active = c.customer_id === customerId;
            return (
              <button
                key={c.customer_id}
                type="button"
                onClick={() => {
                  onChange({ customerId: c.customer_id, accountName: c.customer_name });
                  setOpen(false);
                }}
                className={`w-full px-3 py-2 text-left text-xs flex items-center justify-between gap-2 hover:bg-indigo-50 dark:hover:bg-indigo-950/60 ${
                  active
                    ? 'bg-indigo-50/90 dark:bg-indigo-950/70 font-semibold text-indigo-700 dark:text-indigo-300'
                    : 'text-slate-700 dark:text-slate-200'
                }`}
              >
                <span className="truncate">{c.customer_name}</span>
                <span className="text-[11px] text-slate-400 shrink-0">#{c.customer_id}</span>
              </button>
            );
          })}
        </div>
      )}
    </div>
  );
};
