import React, { useMemo, useState } from 'react';
import { Search } from 'lucide-react';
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

/** Shared searchable customer selector to keep large (~2,500-row) customer pickers snappy. */
export const CustomerSelect: React.FC<CustomerSelectProps> = ({
  id = 'customer-select',
  customers,
  value,
  onChange,
  required = false,
  className = 'cust-select pay-select-full',
  placeholder = 'Filter customers by name or #...',
}) => {
  const [filterText, setFilterText] = useState('');

  const filteredCustomers = useMemo(() => {
    const q = filterText.trim().toLowerCase();
    if (!q) return customers;
    return customers.filter((c) => {
      const name = (c.customer_name || '').toLowerCase();
      const no = (c.customer_no || '').toLowerCase();
      const selectedMatch = String(c.customer_id) === String(value);
      return selectedMatch || name.includes(q) || no.includes(q);
    });
  }, [customers, filterText, value]);

  return (
    <div className="space-y-1.5">
      {customers.length > 15 && (
        <div className="relative">
          <Search className="w-3.5 h-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
          <input
            type="search"
            value={filterText}
            onChange={(e) => setFilterText(e.target.value)}
            placeholder={placeholder}
            aria-label={placeholder}
            className="cust-input !pl-8 !py-1.5 !text-xs"
          />
        </div>
      )}
      <select
        id={id}
        required={required}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        className={className}
      >
        <option value="">-- Select Customer --</option>
        {filteredCustomers.map((c) => (
          <option key={c.customer_id} value={c.customer_id}>
            {c.customer_no ? `${c.customer_name} (${c.customer_no})` : c.customer_name}
          </option>
        ))}
      </select>
    </div>
  );
};
