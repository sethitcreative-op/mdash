import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import {
  Building2,
  Clock,
  CreditCard,
  DollarSign,
  Eye,
  FileDown,
  History,
  Info,
  KeyRound,
  Lock,
  MessageSquare,
  MoreHorizontal,
  Pencil,
  Plus,
  Search,
  Send,
  ShieldAlert,
  Trash2,
  Upload,
  Wallet,
  XCircle,
} from 'lucide-react';
import { erpService, paymentService } from '../../services';
import { fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import { AppHeaderSlot } from '../../components/AppShell';
import type { CustomerRow, PaymentRow } from '../../types';
import { PaymentSecurityGate, triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { ChargeHistoryModal } from './ChargeHistoryPanel';
import { ManualAuthModal } from './ManualAuthModal';
import { ImportPaymentModal } from './ImportPaymentModal';
import { getInitials, getMopMeta } from './paymentHelpers';
import { PaymentBulkResetModal } from './components/PaymentBulkResetModal';
import { PaymentMethodFormModal } from './components/PaymentMethodFormModal';
import { PaymentNotesModal } from './components/PaymentNotesModal';
import { VaultPasswordModal } from './components/VaultPasswordModal';
import './payment.css';

interface ColumnFilters {
  customer: string;
  id: string;
  mop: string;
  bank: string;
  account: string;
  address: string;
  processedBy: string;
  status: string;
}

const EMPTY_COL_FILTERS: ColumnFilters = {
  customer: '',
  id: '',
  mop: '',
  bank: '',
  account: '',
  address: '',
  processedBy: '',
  status: '',
};

function PaymentsPageInner({
  lockVault,
  openChangeCode,
}: {
  lockVault: () => Promise<void>;
  openChangeCode: () => void;
}) {
  const { user } = useAuth();
  const { notify } = useToast();
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const canModify = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const [q, setQ] = useState(() => searchParams.get('q') || '');

  useEffect(() => {
    const qp = searchParams.get('q') || '';
    if (qp) {
      setPage(1);
      setQ(qp);
    }
  }, [searchParams]);
  const [status, setStatus] = useState('All');
  const [mop, setMop] = useState('All');
  const [page, setPage] = useState(1);
  const limit = 25;

  const [colFilters, setColFilters] = useState<ColumnFilters>(EMPTY_COL_FILTERS);

  const [summary, setSummary] = useState<any>({});
  const [rows, setRows] = useState<PaymentRow[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);

  // Notes, Vault Password, Add/Edit, and Bulk Reset modals
  const [notesPay, setNotesPay] = useState<PaymentRow | null>(null);
  const [vaultPromptPay, setVaultPromptPay] = useState<PaymentRow | null>(null);
  const [methodModalOpen, setMethodModalOpen] = useState(false);
  const [editPay, setEditPay] = useState<PaymentRow | null>(null);
  const [bulkOpen, setBulkOpen] = useState(false);

  // Enhanced modals & triggers
  const [importOpen, setImportOpen] = useState(false);
  const [manualAuthTarget, setManualAuthTarget] = useState<{ customerId: number; payId: number } | null>(null);
  const [historyTarget, setHistoryTarget] = useState<{
    customerId: number;
    customerName: string;
    customerEmail: string;
    payId: number;
    last4: string;
  } | null>(null);
  const [openMenuId, setOpenMenuId] = useState<number | null>(null);

  useEffect(() => {
    if (openMenuId === null) return;
    const onDocClick = (e: MouseEvent) => {
      const target = e.target as HTMLElement | null;
      if (target && !target.closest('[data-pay-menu]')) {
        setOpenMenuId(null);
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setOpenMenuId(null);
    };
    document.addEventListener('mousedown', onDocClick);
    window.addEventListener('keydown', onKeyDown);
    return () => {
      document.removeEventListener('mousedown', onDocClick);
      window.removeEventListener('keydown', onKeyDown);
    };
  }, [openMenuId]);

  const loadPayments = useCallback(async () => {
    setLoading(true);
    try {
      const res = await paymentService.list({ q, status, mop, page, limit });
      if (res?.success && res.data) {
        setSummary(res.data.summary || {});
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Unable to load payment records.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, status, mop, page, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadPayments, 180);
    return () => window.clearTimeout(t);
  }, [loadPayments]);

  useEffect(() => {
    ensureCustomersList();
  }, []);

  const ensureCustomersList = async (force = false) => {
    if (!force && customers.length) return;
    const res = await erpService.listCustomers('').catch(() => ({ data: [] }));
    setCustomers(res?.data || []);
  };

  const handleDeletePayment = async (p: PaymentRow) => {
    if (!window.confirm(`Delete payment method for ${p.customer_name}?`)) return;
    try {
      const res = await paymentService.deletePayment(p.pay_id);
      if (res?.success || res?.status === 'success') {
        notify('Payment method deleted.', 'success');
        loadPayments();
      } else {
        notify(res?.message || 'Unable to delete payment method.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    }
  };

  // Client-side derived counts from loaded page rows (never invents API fields)
  const pageStats = useMemo(() => {
    let cards = 0;
    let ach = 0;
    let active = 0;
    let held = 0;

    for (const r of rows) {
      const m = String(r.customer_mop || '').toUpperCase();
      if (m.includes('CARD')) cards += 1;
      else if (m.includes('ACH')) ach += 1;

      const s = String(r.customer_status || '').toUpperCase();
      if (s === 'AVAILABLE' || s === 'ACTIVE') active += 1;
      else if (s === 'ON-HOLD' || s === 'ON HOLD' || s === 'TEMPORARY' || s === 'CANCELLED') held += 1;
    }

    return { cards, ach, active, held };
  }, [rows]);

  const hasColFilters = Boolean(
    colFilters.customer.trim() ||
    colFilters.id.trim() ||
    colFilters.mop.trim() ||
    colFilters.bank.trim() ||
    colFilters.account.trim() ||
    colFilters.address.trim() ||
    colFilters.processedBy.trim() ||
    colFilters.status.trim()
  );

  const hasAnyFilter = Boolean(q.trim() || status !== 'All' || mop !== 'All' || hasColFilters);

  // Purely client-side per-column filtering on the currently loaded page
  const visibleRows = useMemo(() => {
    if (!hasColFilters) return rows;
    const fCust = colFilters.customer.trim().toLowerCase();
    const fId = colFilters.id.trim().toLowerCase();
    const fMop = colFilters.mop.trim().toLowerCase();
    const fBank = colFilters.bank.trim().toLowerCase();
    const fAcc = colFilters.account.trim().toLowerCase();
    const fAddr = colFilters.address.trim().toLowerCase();
    const fProc = colFilters.processedBy.trim().toLowerCase();
    const fStat = colFilters.status.trim().toLowerCase();

    return rows.filter((p) => {
      if (fCust) {
        const hay = `${p.customer_name || ''} ${p.customer_email || ''}`.toLowerCase();
        if (!hay.includes(fCust)) return false;
      }
      if (fId) {
        const hay = `${p.customer_no || ''} ${p.customer_id || ''}`.toLowerCase();
        if (!hay.includes(fId)) return false;
      }
      if (fMop) {
        const hay = `${p.customer_mop || ''} ${p.payment_terms || ''}`.toLowerCase();
        if (!hay.includes(fMop)) return false;
      }
      if (fBank) {
        const hay = `${p.card_name || ''} ${p.bank_name || ''} ${p.routing_number || ''}`.toLowerCase();
        if (!hay.includes(fBank)) return false;
      }
      if (fAcc) {
        const hay = `${p.customer_cc_last4 || ''} ${p.expiration || ''}`.toLowerCase();
        if (!hay.includes(fAcc)) return false;
      }
      if (fAddr) {
        const hay = `${p.cc_billing_address || ''} ${p.bank_billing_address || ''}`.toLowerCase();
        if (!hay.includes(fAddr)) return false;
      }
      if (fProc) {
        const hay = `${p.processed_by || ''}`.toLowerCase();
        if (!hay.includes(fProc)) return false;
      }
      if (fStat) {
        const hay = `${p.customer_status || ''}`.toLowerCase();
        if (!hay.includes(fStat)) return false;
      }
      return true;
    });
  }, [rows, colFilters, hasColFilters]);

  const clearAllFilters = () => {
    setQ('');
    setStatus('All');
    setMop('All');
    setPage(1);
    setColFilters(EMPTY_COL_FILTERS);
  };

  const countBadgeText = loading
    ? 'Loading...'
    : hasColFilters
      ? `${visibleRows.length} of ${total.toLocaleString()} methods`
      : `${total.toLocaleString()} ${total === 1 ? 'method' : 'methods'}`;

  return (
    <>
      {/* Header Slot - Compact vault security controls */}
      {canModify && (
        <AppHeaderSlot>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={openChangeCode}
              className="cust-btn cust-btn--secondary cust-btn--sm"
              title="Change your personal Payment Security Code"
            >
              <KeyRound />
              <span>Security Code</span>
            </button>
            <button
              type="button"
              onClick={lockVault}
              className="cust-btn cust-btn--amber cust-btn--sm"
              title="Lock Payment Vault"
            >
              <Lock />
              <span>Lock Vault</span>
            </button>
          </div>
        </AppHeaderSlot>
      )}

      <div className="cust-page pay-page">
        <div className="cust-inner">
          {/* Page Header */}
          <header className="cust-header">
            <div className="cust-header__titles">
              <h1 className="cust-title">Payment Vault &amp; Billing Methods</h1>
              <p className="cust-subtitle">
                AES-256-GCM encrypted cards/ACH with audited reveal &amp; role permissions
              </p>
            </div>
            {canModify && (
              <div className="cust-header__actions">
                <button
                  type="button"
                  onClick={() => setBulkOpen(true)}
                  className="cust-btn cust-btn--secondary"
                >
                  <ShieldAlert />
                  <span>Set All Passwords</span>
                </button>
                <button
                  type="button"
                  onClick={async () => {
                    await ensureCustomersList(false);
                    setImportOpen(true);
                  }}
                  className="cust-btn cust-btn--export"
                >
                  <Upload />
                  <span>Import CC/ACH</span>
                </button>
                <button
                  type="button"
                  onClick={async () => {
                    await ensureCustomersList(true);
                    setEditPay(null);
                    setMethodModalOpen(true);
                  }}
                  className="cust-btn cust-btn--primary"
                >
                  <Plus />
                  <span>Add Payment Method</span>
                </button>
              </div>
            )}
          </header>

        {/* Gradient Summary Stat Tiles */}
        <section className="cust-stat-grid" aria-label="Payment vault summary">
          <article className="cust-stat cust-stat--teal">
            <span className="cust-stat__icon" aria-hidden="true">
              <DollarSign />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">MTD Processed</div>
              <div className="cust-stat__value">{fmtMoney(summary?.mtd_processed_amount)}</div>
              <div className="cust-stat__hint">Paid &amp; settled this month</div>
            </div>
          </article>

          <article className="cust-stat cust-stat--amber">
            <span className="cust-stat__icon" aria-hidden="true">
              <Clock />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Pending Queue Items</div>
              <div className="cust-stat__value">{Number(summary?.pending_process_count ?? 0).toLocaleString()}</div>
              <div className="cust-stat__hint">{pageStats.held} hold/temp/cancelled on page</div>
            </div>
          </article>

          <article className="cust-stat cust-stat--blue">
            <span className="cust-stat__icon" aria-hidden="true">
              <Wallet />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Open Tracker Balance</div>
              <div className="cust-stat__value">{fmtMoney(summary?.pending_tracker_amount)}</div>
              <div className="cust-stat__hint">{total.toLocaleString()} total profiles matched</div>
            </div>
          </article>

          <article className="cust-stat cust-stat--violet">
            <span className="cust-stat__icon" aria-hidden="true">
              <CreditCard />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Active Payment Methods</div>
              <div className="cust-stat__value">{Number(summary?.available_methods_count ?? 0).toLocaleString()}</div>
              <div className="cust-stat__hint">
                {pageStats.cards} Card · {pageStats.ach} ACH · {pageStats.active} active on page
              </div>
            </div>
          </article>
        </section>

        {/* Payment Methods Directory Card */}
        <section className="cust-card cust-card--visible pay-table-card" aria-labelledby="payMethodsTitle">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon cust-card-icon--amber" aria-hidden="true">
                <CreditCard />
              </span>
              <div>
                <h2 id="payMethodsTitle" className="cust-card-title">
                  Payment methods
                </h2>
              </div>
              <span className="cust-count-pill">{countBadgeText}</span>
            </div>

            <div className="cust-card-head__right">
              <span className="pay-hint-chip">
                <Info aria-hidden="true" />
                <span>Audited vault · Use actions to reveal, edit, or add notes</span>
              </span>
              {hasAnyFilter && (
                <button type="button" onClick={clearAllFilters} className="cust-btn cust-btn--ghost">
                  <XCircle />
                  <span>Clear filters</span>
                </button>
              )}
            </div>
          </div>

          {/* Primary Search & Filter Toolbar */}
          <div className="cust-toolbar">
            <div className="cust-search">
              <Search aria-hidden="true" />
              <input
                type="text"
                value={q}
                onChange={(e) => {
                  setPage(1);
                  setQ(e.target.value);
                }}
                placeholder="Search pharmacy, cardholder, bank, last 4..."
                className="cust-input"
                aria-label="Search payment records"
              />
            </div>

            <select
              value={mop}
              onChange={(e) => {
                setPage(1);
                setMop(e.target.value);
              }}
              className="cust-select"
              aria-label="Filter by mode of payment"
            >
              <option value="All">All Modes</option>
              <option value="CREDIT CARD">CREDIT CARD</option>
              <option value="ACH">ACH</option>
              <option value="CHEQUE">CHEQUE</option>
              <option value="ACH CHEQUE">ACH CHEQUE</option>
              <option value="COD">COD</option>
            </select>

            <select
              value={status}
              onChange={(e) => {
                setPage(1);
                setStatus(e.target.value);
              }}
              className="cust-select"
              aria-label="Filter by payment status"
            >
              <option value="All">All Statuses</option>
              <option value="AVAILABLE">AVAILABLE</option>
              <option value="ON-HOLD">ON-HOLD</option>
              <option value="CANCELLED">CANCELLED</option>
              <option value="TEMPORARY">TEMPORARY</option>
              <option value="ONE-TIME PAYMENT">ONE-TIME PAYMENT</option>
            </select>

            {hasColFilters && (
              <span className="pay-toolbar-meta">
                Page filter: {visibleRows.length} of {rows.length} shown
              </span>
            )}
          </div>

          {/* Payments Table */}
          <div className="cust-table-scroll">
            <table className="cust-table pay-table">
              <thead>
                <tr className="cust-col-row">
                  <th scope="col">Customer</th>
                  <th scope="col">Cus. ID</th>
                  <th scope="col">MOP / Terms</th>
                  <th scope="col">Card / Bank</th>
                  <th scope="col">Masked Account / Exp</th>
                  <th scope="col">Billing Address</th>
                  <th scope="col">Processed by</th>
                  <th scope="col">Status</th>
                  <th scope="col" className="cust-right">
                    Actions
                  </th>
                </tr>
                <tr className="cust-filter-row">
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Filter customer..."
                      aria-label="Filter customer column on page"
                      value={colFilters.customer}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, customer: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Filter ID..."
                      aria-label="Filter customer ID column on page"
                      value={colFilters.id}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, id: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Filter MOP / terms..."
                      aria-label="Filter mode of payment or terms column on page"
                      value={colFilters.mop}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, mop: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Filter card / bank..."
                      aria-label="Filter cardholder or bank column on page"
                      value={colFilters.bank}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, bank: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Filter last 4 / exp..."
                      aria-label="Filter masked account or expiration column on page"
                      value={colFilters.account}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, account: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Filter address..."
                      aria-label="Filter billing address column on page"
                      value={colFilters.address}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, address: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Filter processor..."
                      aria-label="Filter processed by column on page"
                      value={colFilters.processedBy}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, processedBy: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Filter status..."
                      aria-label="Filter status column on page"
                      value={colFilters.status}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, status: e.target.value }))}
                    />
                  </th>
                  <th></th>
                </tr>
              </thead>

              <tbody>
                {loading ? (
                  Array.from({ length: 5 }).map((_, idx) => (
                    <tr key={`skel-${idx}`} aria-hidden="true">
                      <td><span className="cust-skel-bar" style={{ width: '78%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '40%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '68%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '72%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '64%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '70%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '50%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '60%' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '58%', marginLeft: 'auto' }} /></td>
                    </tr>
                  ))
                ) : !visibleRows.length ? (
                  <tr>
                    <td colSpan={9} className="cust-empty-cell">
                      <div className="pay-empty-box">
                        <span className="pay-empty-box__icon" aria-hidden="true">
                          <CreditCard />
                        </span>
                        <span>
                          {hasAnyFilter ? 'No payment records match the active filters.' : 'No payment records found.'}
                        </span>
                        {hasAnyFilter && (
                          <button type="button" onClick={clearAllFilters} className="cust-btn cust-btn--ghost">
                            <XCircle /> Clear filters
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ) : (
                  visibleRows.map((p, idx) => {
                    const mopMeta = getMopMeta(p.customer_mop);
                    const avatarTone = Math.abs((p.customer_id || idx) % 7);
                    const holderLabel = p.card_name || p.bank_name;
                    const billingAddress = p.cc_billing_address || p.bank_billing_address;

                    return (
                      <tr key={p.pay_id}>
                        <td>
                          <div className="cust-pharm-cell">
                            <span className={`cust-avatar cust-avatar--${avatarTone}`} aria-hidden="true">
                              {getInitials(p.customer_name)}
                            </span>
                            <div className="min-w-0">
                              <Link
                                to={`/payments/customer/${p.customer_id}`}
                                className="cust-pharm-name hover:text-brand-600 dark:hover:text-brand-400 hover:underline block"
                                title={`Open payment page for ${p.customer_name}`}
                              >
                                {p.customer_name}
                              </Link>
                              {p.customer_email && (
                                <div className="text-[11px] text-slate-400 truncate max-w-[200px]">
                                  {p.customer_email}
                                </div>
                              )}
                            </div>
                          </div>
                        </td>

                        <td>
                          <span className="cust-mono">{p.customer_no || p.customer_id || '—'}</span>
                        </td>

                        <td>
                          <div className="pay-mop-stack">
                            {p.customer_mop ? (
                              <span className={`pay-mop-pill pay-mop-pill--${mopMeta.variant}`} title={p.customer_mop}>
                                <span className="pay-mop-icon">{mopMeta.icon}</span>
                                <span className="pay-mop-text">{p.customer_mop}</span>
                              </span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                            {p.payment_terms && (
                              <span className="pay-terms-chip" title={p.payment_terms}>
                                {p.payment_terms}
                              </span>
                            )}
                          </div>
                        </td>

                        <td>
                          <div className="pay-holder-stack">
                            {holderLabel ? (
                              <span className="pay-holder-name">{holderLabel}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                            {p.routing_number && (
                              <span className="cust-no-chip cust-mono">Routing: {p.routing_number}</span>
                            )}
                          </div>
                        </td>

                        <td>
                          <div className="pay-account-stack">
                            <span className="cust-no-chip cust-mono pay-masked-chip">
                              •••• {p.customer_cc_last4 || 'XXXX'}
                            </span>
                            {p.expiration && (
                              <span className="pay-exp-sub cust-mono">Exp: {p.expiration}</span>
                            )}
                          </div>
                        </td>

                        <td>
                          {billingAddress ? (
                            <span className="cust-text-truncate" title={billingAddress}>
                              {billingAddress}
                            </span>
                          ) : (
                            <span className="cust-empty-dash">—</span>
                          )}
                        </td>

                        <td>
                          {p.processed_by ? (
                            <span className="text-xs font-medium text-slate-700 dark:text-slate-300">{p.processed_by}</span>
                          ) : (
                            <span className="cust-empty-dash">—</span>
                          )}
                        </td>

                        <td>
                          <StatusBadge status={p.customer_status} />
                        </td>

                        <td className="cust-right whitespace-nowrap">
                          <div className="cust-row-actions">
                            {canModify && (
                              <>
                                <button
                                  type="button"
                                  onClick={() => setManualAuthTarget({ customerId: p.customer_id, payId: p.pay_id })}
                                  className="pay-charge-btn"
                                  title="Manual Authorization & Receipt Email"
                                  aria-label={`Manual authorization for ${p.customer_name}`}
                                >
                                  <Send aria-hidden="true" />
                                  <span>Charge</span>
                                </button>
                                <button
                                  type="button"
                                  onClick={() => setVaultPromptPay(p)}
                                  className="cust-icon-btn"
                                  title="Open restricted payment vault"
                                  aria-label={`Open payment vault for ${p.customer_name}`}
                                >
                                  <Eye />
                                </button>
                                <button
                                  type="button"
                                  onClick={() => {
                                    setEditPay(p);
                                    setMethodModalOpen(true);
                                  }}
                                  className="cust-icon-btn cust-icon-btn--warning"
                                  title="Edit payment method"
                                  aria-label={`Edit payment method for ${p.customer_name}`}
                                >
                                  <Pencil />
                                </button>
                              </>
                            )}

                            <div className="pay-more-wrap" data-pay-menu>
                              <button
                                type="button"
                                onClick={() => setOpenMenuId((prev) => (prev === p.pay_id ? null : p.pay_id))}
                                className="cust-icon-btn"
                                title="More actions"
                                aria-label={`More actions for ${p.customer_name}`}
                                aria-expanded={openMenuId === p.pay_id}
                                aria-haspopup="menu"
                              >
                                <MoreHorizontal />
                              </button>
                              {openMenuId === p.pay_id && (
                                <div className="pay-action-menu" role="menu">
                                  <Link
                                    to={`/payments/customer/${p.customer_id}`}
                                    role="menuitem"
                                    onClick={() => setOpenMenuId(null)}
                                    className="pay-action-item"
                                  >
                                    <Building2 />
                                    <span>Customer Payment Page</span>
                                  </Link>
                                  {canModify && (
                                    <>
                                      <button
                                        type="button"
                                        role="menuitem"
                                        onClick={() => {
                                          setOpenMenuId(null);
                                          setHistoryTarget({
                                            customerId: p.customer_id,
                                            customerName: p.customer_name,
                                            customerEmail: p.customer_email || '',
                                            payId: p.pay_id,
                                            last4: p.customer_cc_last4 || '',
                                          });
                                        }}
                                        className="pay-action-item"
                                      >
                                        <History />
                                        <span>Charge History &amp; Logs</span>
                                      </button>
                                      <a
                                        href={paymentService.exportAuthFormUrl(p.pay_id)}
                                        target="_blank"
                                        rel="noreferrer"
                                        role="menuitem"
                                        onClick={() => setOpenMenuId(null)}
                                        className="pay-action-item"
                                      >
                                        <FileDown />
                                        <span>Export Auth Form PDF</span>
                                      </a>
                                    </>
                                  )}
                                  <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => {
                                      setOpenMenuId(null);
                                      setNotesPay(p);
                                    }}
                                    className="pay-action-item"
                                  >
                                    <MessageSquare />
                                    <span>Payment Notes</span>
                                  </button>
                                  {canModify && (
                                    <>
                                      <div className="pay-action-divider" />
                                      <button
                                        type="button"
                                        role="menuitem"
                                        onClick={() => {
                                          setOpenMenuId(null);
                                          handleDeletePayment(p);
                                        }}
                                        className="pay-action-item pay-action-item--danger"
                                      >
                                        <Trash2 />
                                        <span>Delete Method</span>
                                      </button>
                                    </>
                                  )}
                                </div>
                              )}
                            </div>
                          </div>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>

          <Pagination page={page} limit={limit} total={total} onPageChange={setPage} />
        </section>
      </div>

      <PaymentNotesModal pay={notesPay} onClose={() => setNotesPay(null)} />

      <VaultPasswordModal
        pay={vaultPromptPay}
        onClose={() => setVaultPromptPay(null)}
        onVerified={(verifiedPay, revealed) => {
          setVaultPromptPay(null);
          navigate(`/payments/vault/${verifiedPay.pay_id}`, { state: { revealed } });
        }}
      />

      <PaymentMethodFormModal
        open={methodModalOpen}
        editingPay={editPay}
        customers={customers}
        onClose={() => {
          setMethodModalOpen(false);
          setEditPay(null);
        }}
        onSaved={loadPayments}
      />

      <PaymentBulkResetModal open={bulkOpen} onClose={() => setBulkOpen(false)} />
    </div>

    {manualAuthTarget && (
      <ManualAuthModal
        open={Boolean(manualAuthTarget)}
        onClose={() => setManualAuthTarget(null)}
        customerId={manualAuthTarget.customerId}
        initialPayId={manualAuthTarget.payId}
        onSuccess={() => {
          loadPayments();
        }}
      />
    )}

    {historyTarget && (
      <ChargeHistoryModal
        open={Boolean(historyTarget)}
        onClose={() => setHistoryTarget(null)}
        customerId={historyTarget.customerId}
        customerName={historyTarget.customerName}
        customerEmail={historyTarget.customerEmail}
        payId={historyTarget.payId}
        last4={historyTarget.last4}
      />
    )}

    <ImportPaymentModal
      open={importOpen}
      onClose={() => setImportOpen(false)}
      customers={customers}
      onImported={() => {
        loadPayments();
      }}
    />
    </>
  );
}

export const PaymentsPage: React.FC = () => (
  <PaymentSecurityGate>
    {({ lockVault, openChangeCode }) => (
      <PaymentsPageInner lockVault={lockVault} openChangeCode={openChangeCode} />
    )}
  </PaymentSecurityGate>
);
