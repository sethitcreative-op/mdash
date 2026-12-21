import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
  Building2,
  Check,
  ChevronDown,
  Mail,
  MapPin,
  Phone,
  Plus,
  Search,
  Sparkles,
  User,
  X,
} from 'lucide-react';
import type { CustomerRow } from '../../types';
import { avatarToneClass, getInitials } from './erpHelpers';

type StageFilter = 'All' | 'CUSTOMER' | 'LEAD';

interface ErpCustomerComboboxProps {
  customers: CustomerRow[];
  value: number | '';
  disabled?: boolean;
  placeholder?: string;
  onSelect: (customer: CustomerRow) => void;
  onClear?: () => void;
  onCreateNew?: () => void;
}

function getStage(c: CustomerRow): 'LEAD' | 'CUSTOMER' {
  return String(c.customer_stage || 'CUSTOMER').toUpperCase() === 'LEAD' ? 'LEAD' : 'CUSTOMER';
}

function buildSearchHaystack(c: CustomerRow): string {
  return [
    c.customer_name,
    c.dba,
    c.customer_no,
    c.customer_contact,
    c.customer_email,
    c.customer_phone,
    c.direct_number,
    c.billing_city,
    c.billing_state,
    c.billing_zip,
    c.shipping_city,
    c.shipping_state,
    c.shipping_zip,
    c.shipping_address,
    c.billing_address,
    c.sales_rep,
  ]
    .filter(Boolean)
    .join(' ')
    .toLowerCase();
}

function scoreCustomer(c: CustomerRow, tokens: string[], rawQ: string): number {
  const name = (c.customer_name || '').toLowerCase();
  const no = (c.customer_no || '').toLowerCase();
  const dba = (c.dba || '').toLowerCase();
  const contact = (c.customer_contact || '').toLowerCase();
  const email = (c.customer_email || '').toLowerCase();
  const haystack = buildSearchHaystack(c);

  for (const t of tokens) {
    if (!haystack.includes(t)) return -1;
  }

  let score = 0;
  if (name === rawQ || no === rawQ) score += 200;
  else if (name.startsWith(rawQ)) score += 120;
  else if (no.startsWith(rawQ)) score += 110;
  else if (dba.startsWith(rawQ)) score += 95;
  else if (name.includes(` ${rawQ}`)) score += 80;
  else if (name.includes(rawQ)) score += 60;
  else if (no.includes(rawQ)) score += 55;
  else if (contact.includes(rawQ) || email.includes(rawQ)) score += 40;
  else score += 15;

  for (const t of tokens) {
    if (name.startsWith(t)) score += 20;
    else if (name.includes(t)) score += 10;
  }
  return score;
}

function highlightMatch(text: string, query: string): React.ReactNode {
  const cleanQ = query.trim();
  if (!cleanQ || !text) return text;
  const escaped = cleanQ.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const tokens = escaped.split(/\s+/).filter((t) => t.length > 0);
  if (!tokens.length) return text;
  const re = new RegExp(`(${tokens.join('|')})`, 'ig');
  const parts = text.split(re);
  return parts.map((part, idx) => {
    const isHit = tokens.some((tok) => new RegExp(`^${tok}$`, 'i').test(part));
    return isHit ? (
      <mark key={idx} className="erp-cust-mark">
        {part}
      </mark>
    ) : (
      <React.Fragment key={idx}>{part}</React.Fragment>
    );
  });
}

const MAX_VISIBLE = 50;

export const ErpCustomerCombobox: React.FC<ErpCustomerComboboxProps> = ({
  customers,
  value,
  disabled = false,
  placeholder = 'Type name, customer #, contact, phone, email, or city...',
  onSelect,
  onClear,
  onCreateNew,
}) => {
  const containerRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const listRef = useRef<HTMLDivElement>(null);

  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState('');
  const [stage, setStage] = useState<StageFilter>('All');
  const [activeIdx, setActiveIdx] = useState(0);

  const selectedCustomer = useMemo(
    () => (value ? customers.find((c) => Number(c.customer_id) === Number(value)) || null : null),
    [customers, value]
  );

  const counts = useMemo(() => {
    let leadCount = 0;
    let custCount = 0;
    for (const c of customers) {
      if (getStage(c) === 'LEAD') leadCount += 1;
      else custCount += 1;
    }
    return { all: customers.length, customer: custCount, lead: leadCount };
  }, [customers]);

  const { visibleItems, totalMatches } = useMemo(() => {
    const rawQ = query.trim().toLowerCase();
    const tokens = rawQ ? rawQ.split(/\s+/).filter(Boolean) : [];
    const staged = stage === 'All' ? customers : customers.filter((c) => getStage(c) === stage);

    if (!tokens.length) {
      return { visibleItems: staged.slice(0, MAX_VISIBLE), totalMatches: staged.length };
    }

    const scored: Array<{ c: CustomerRow; score: number }> = [];
    for (const c of staged) {
      const s = scoreCustomer(c, tokens, rawQ);
      if (s >= 0) scored.push({ c, score: s });
    }
    scored.sort((a, b) => b.score - a.score || (a.c.customer_name || '').localeCompare(b.c.customer_name || ''));
    return {
      visibleItems: scored.slice(0, MAX_VISIBLE).map((x) => x.c),
      totalMatches: scored.length,
    };
  }, [customers, query, stage]);

  useEffect(() => {
    setActiveIdx(0);
  }, [query, stage, open]);

  useEffect(() => {
    if (!open) return;
    const handleOutside = (e: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
        setOpen(false);
        setQuery('');
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, [open]);

  useEffect(() => {
    if (!open || !listRef.current) return;
    const activeEl = listRef.current.querySelector<HTMLElement>(`[data-cust-idx="${activeIdx}"]`);
    if (activeEl) {
      activeEl.scrollIntoView({ block: 'nearest' });
    }
  }, [activeIdx, open]);

  const commitSelection = (c: CustomerRow) => {
    onSelect(c);
    setOpen(false);
    setQuery('');
  };

  const handleOpen = () => {
    if (disabled) return;
    setOpen(true);
    window.setTimeout(() => inputRef.current?.focus(), 0);
  };

  const handleKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (disabled) return;
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      if (!open) setOpen(true);
      setActiveIdx((prev) => (visibleItems.length ? Math.min(prev + 1, visibleItems.length - 1) : 0));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActiveIdx((prev) => Math.max(prev - 1, 0));
    } else if (e.key === 'Enter') {
      if (open && visibleItems[activeIdx]) {
        e.preventDefault();
        commitSelection(visibleItems[activeIdx]);
      }
    } else if (e.key === 'Escape') {
      setOpen(false);
      setQuery('');
    }
  };

  const selectedStage = selectedCustomer ? getStage(selectedCustomer) : null;
  const selectedAddr = selectedCustomer
    ? selectedCustomer.shipping_address || selectedCustomer.billing_address || ''
    : '';

  return (
    <div ref={containerRef} className={`erp-cust-combo ${open ? 'is-open' : ''} ${disabled ? 'is-disabled' : ''}`}>
      {/* Trigger / Search Input */}
      {selectedCustomer && !open ? (
        <div
          role="combobox"
          aria-expanded={open}
          aria-haspopup="listbox"
          tabIndex={disabled ? -1 : 0}
          onClick={handleOpen}
          onKeyDown={(e) => {
            if (!disabled && (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown')) {
              e.preventDefault();
              handleOpen();
            }
          }}
          className="erp-cust-combo__selected"
        >
          <span className={`cust-avatar erp-cust-combo__avatar ${avatarToneClass(selectedCustomer.customer_id)}`}>
            {getInitials(selectedCustomer.customer_name)}
          </span>
          <div className="erp-cust-combo__selected-body">
            <div className="erp-cust-combo__selected-top">
              <span className="erp-cust-combo__selected-name">{selectedCustomer.customer_name}</span>
              {selectedCustomer.customer_no && (
                <span className="cust-no-chip cust-mono erp-cust-combo__no">{selectedCustomer.customer_no}</span>
              )}
              <span
                className={`cust-status-pill erp-cust-combo__stage ${
                  selectedStage === 'LEAD' ? 'cust-status-pill--pending' : 'cust-status-pill--info'
                }`}
              >
                {selectedStage === 'LEAD' ? 'Lead' : 'Customer'}
              </span>
            </div>
            {(selectedCustomer.customer_contact || selectedCustomer.customer_email || selectedAddr) && (
              <div className="erp-cust-combo__selected-meta">
                {selectedCustomer.customer_contact && (
                  <span className="inline-flex items-center gap-1">
                    <User className="w-3 h-3 shrink-0" />
                    {selectedCustomer.customer_contact}
                  </span>
                )}
                {selectedCustomer.customer_email && (
                  <span className="inline-flex items-center gap-1 truncate">
                    <Mail className="w-3 h-3 shrink-0" />
                    {selectedCustomer.customer_email}
                  </span>
                )}
                {!selectedCustomer.customer_contact && !selectedCustomer.customer_email && selectedAddr && (
                  <span className="inline-flex items-center gap-1 truncate">
                    <MapPin className="w-3 h-3 shrink-0" />
                    {selectedAddr}
                  </span>
                )}
              </div>
            )}
          </div>
          {!disabled && (
            <div className="erp-cust-combo__selected-actions">
              {onClear && (
                <button
                  type="button"
                  onClick={(e) => {
                    e.stopPropagation();
                    onClear();
                  }}
                  className="erp-cust-combo__icon-btn"
                  title="Clear selection"
                  aria-label="Clear customer selection"
                >
                  <X className="w-3.5 h-3.5" />
                </button>
              )}
              <span className="erp-cust-combo__chevron" aria-hidden="true">
                <ChevronDown className="w-4 h-4" />
              </span>
            </div>
          )}
        </div>
      ) : (
        <div
          className={`erp-cust-combo__input-wrap ${open ? 'is-focused' : ''}`}
          onClick={() => !disabled && inputRef.current?.focus()}
        >
          <Search className="erp-cust-combo__search-icon" />
          <input
            ref={inputRef}
            type="text"
            role="combobox"
            aria-expanded={open}
            aria-autocomplete="list"
            aria-haspopup="listbox"
            disabled={disabled}
            value={query}
            onFocus={() => !disabled && setOpen(true)}
            onChange={(e) => {
              setQuery(e.target.value);
              if (!open) setOpen(true);
            }}
            onKeyDown={handleKeyDown}
            placeholder={
              selectedCustomer
                ? `Searching to replace "${selectedCustomer.customer_name}"...`
                : placeholder
            }
            className="erp-cust-combo__input"
          />
          {query && (
            <button
              type="button"
              onMouseDown={(e) => {
                e.preventDefault();
                setQuery('');
                inputRef.current?.focus();
              }}
              className="erp-cust-combo__icon-btn"
              title="Clear search"
              aria-label="Clear search"
            >
              <X className="w-3.5 h-3.5" />
            </button>
          )}
          <ChevronDown className={`erp-cust-combo__chevron ${open ? 'is-rotated' : ''}`} />
        </div>
      )}

      {/* Floating Smart Popover */}
      {open && !disabled && (
        <div className="erp-cust-combo__menu" role="listbox" aria-label="Leads and Customers">
          <div className="erp-cust-combo__menu-head">
            <div className="erp-cust-combo__stage-pills">
              {(
                [
                  { key: 'All', label: 'All', count: counts.all },
                  { key: 'CUSTOMER', label: 'Customers', count: counts.customer },
                  { key: 'LEAD', label: 'Leads', count: counts.lead },
                ] as Array<{ key: StageFilter; label: string; count: number }>
              ).map((tab) => (
                <button
                  key={tab.key}
                  type="button"
                  onMouseDown={(e) => e.preventDefault()}
                  onClick={() => {
                    setStage(tab.key);
                    inputRef.current?.focus();
                  }}
                  className={`erp-cust-combo__stage-btn ${stage === tab.key ? 'is-active' : ''}`}
                >
                  <span>{tab.label}</span>
                  <span className="erp-cust-combo__stage-count">{tab.count}</span>
                </button>
              ))}
            </div>
            <span className="erp-cust-combo__match-hint">
              {totalMatches === 0
                ? '0 matches'
                : totalMatches > MAX_VISIBLE
                  ? `Top ${MAX_VISIBLE} of ${totalMatches.toLocaleString()}`
                  : `${totalMatches.toLocaleString()} ${totalMatches === 1 ? 'result' : 'results'}`}
            </span>
          </div>

          <div ref={listRef} className="erp-cust-combo__list erp-scroll-thin">
            {!visibleItems.length ? (
              <div className="erp-cust-combo__empty">
                <div className="erp-cust-combo__empty-icon">
                  <Sparkles className="w-4 h-4" />
                </div>
                <div className="erp-cust-combo__empty-title">
                  No matching {stage === 'LEAD' ? 'leads' : stage === 'CUSTOMER' ? 'customers' : 'leads or customers'}
                </div>
                <div className="erp-cust-combo__empty-sub">
                  {query
                    ? `No records matched "${query}". Try searching by customer #, email, or city.`
                    : 'No records available yet.'}
                </div>
                {onCreateNew && (
                  <button
                    type="button"
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={() => {
                      setOpen(false);
                      onCreateNew();
                    }}
                    className="cust-btn cust-btn--primary cust-btn--sm mt-2"
                  >
                    <Plus className="w-3.5 h-3.5" />
                    <span>Create Customer / Lead</span>
                  </button>
                )}
              </div>
            ) : (
              visibleItems.map((c, idx) => {
                const isSelected = Number(value) > 0 && Number(value) === Number(c.customer_id);
                const isActive = idx === activeIdx;
                const isLead = getStage(c) === 'LEAD';
                const addr = c.shipping_address || c.billing_address || '';
                const phone = c.customer_phone || c.direct_number || '';
                return (
                  <button
                    key={c.customer_id}
                    type="button"
                    role="option"
                    aria-selected={isSelected}
                    data-cust-idx={idx}
                    onMouseEnter={() => setActiveIdx(idx)}
                    onMouseDown={(e) => {
                      e.preventDefault();
                      commitSelection(c);
                    }}
                    className={`erp-cust-combo__option ${isActive ? 'is-active' : ''} ${isSelected ? 'is-selected' : ''}`}
                  >
                    <span className={`cust-avatar erp-cust-combo__avatar ${avatarToneClass(c.customer_id ?? idx)}`}>
                      {getInitials(c.customer_name)}
                    </span>
                    <div className="erp-cust-combo__opt-body">
                      <div className="erp-cust-combo__opt-top">
                        <span className="erp-cust-combo__opt-name">
                          {highlightMatch(c.customer_name || 'Unnamed', query)}
                        </span>
                        <span
                          className={`cust-status-pill erp-cust-combo__stage ${
                            isLead ? 'cust-status-pill--pending' : 'cust-status-pill--info'
                          }`}
                        >
                          {isLead ? 'Lead' : 'Customer'}
                        </span>
                        {c.customer_no && (
                          <span className="cust-no-chip cust-mono erp-cust-combo__no">
                            {highlightMatch(c.customer_no, query)}
                          </span>
                        )}
                      </div>
                      <div className="erp-cust-combo__opt-meta">
                        {c.customer_contact && (
                          <span className="inline-flex items-center gap-1">
                            <Building2 className="w-3 h-3 shrink-0" />
                            <span>{highlightMatch(c.customer_contact, query)}</span>
                          </span>
                        )}
                        {phone && (
                          <span className="inline-flex items-center gap-1">
                            <Phone className="w-3 h-3 shrink-0" />
                            <span>{highlightMatch(phone, query)}</span>
                          </span>
                        )}
                        {c.customer_email && (
                          <span className="inline-flex items-center gap-1 truncate max-w-[180px]">
                            <Mail className="w-3 h-3 shrink-0" />
                            <span className="truncate">{highlightMatch(c.customer_email, query)}</span>
                          </span>
                        )}
                      </div>
                      {addr && (
                        <div className="erp-cust-combo__opt-addr">
                          <MapPin className="w-3 h-3 shrink-0 mt-0.5" />
                          <span className="truncate">{highlightMatch(addr, query)}</span>
                        </div>
                      )}
                    </div>
                    {isSelected && (
                      <span className="erp-cust-combo__check" aria-hidden="true">
                        <Check className="w-4 h-4" />
                      </span>
                    )}
                  </button>
                );
              })
            )}
          </div>

          <div className="erp-cust-combo__menu-foot">
            <span className="erp-cust-combo__kbd-guide">
              Use <kbd>↑</kbd> <kbd>↓</kbd> to navigate · <kbd>Enter</kbd> to select · <kbd>Esc</kbd> to close
            </span>
            {onCreateNew && visibleItems.length > 0 && (
              <button
                type="button"
                onMouseDown={(e) => e.preventDefault()}
                onClick={() => {
                  setOpen(false);
                  onCreateNew();
                }}
                className="erp-inline-link erp-inline-link--teal inline-flex items-center gap-1"
              >
                <Plus className="w-3.5 h-3.5" />
                <span>Create Customer / Lead</span>
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  );
};
