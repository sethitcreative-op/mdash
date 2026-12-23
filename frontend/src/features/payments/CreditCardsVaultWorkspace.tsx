import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import {
  Building2,
  Clock,
  CreditCard,
  DollarSign,
  Download,
  Eye,
  FileDown,
  Filter,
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
  ShieldCheck,
  Trash2,
  Upload,
  Wallet,
  XCircle,
} from 'lucide-react';
import { erpService, paymentService } from '../../services';
import { csvCell } from '../../lib/csv';
import { fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { useVaultReveal } from '../../context/VaultRevealContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import { AppHeaderSlot } from '../../components/AppShell';
import type { CustomerRow, PaymentRow } from '../../types';
import { triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { ChargeHistoryModal } from './ChargeHistoryPanel';
import { ManualAuthModal } from './ManualAuthModal';
import { ImportPaymentModal } from './ImportPaymentModal';
import { getInitials, getMopMeta } from './paymentHelpers';
import { PaymentBulkResetModal } from './components/PaymentBulkResetModal';
import { PaymentMethodFormModal } from './components/PaymentMethodFormModal';
import { PaymentNotesModal } from './components/PaymentNotesModal';
import { VaultPasswordModal } from './components/VaultPasswordModal';
import { CardValidationPill } from './components/CardValidationBadge';
import { CardValidatorSettingsModal } from './components/CardValidatorSettingsModal';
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

function isCardExpired(exp?: string): boolean {
  if (!exp) return false;
  const m = String(exp).trim().match(/^(\d{1,2})\/(\d{2,4})$/);
  if (!m) return false;
  const month = Number(m[1]);
  let year = Number(m[2]);
  if (year < 100) year += 2000;
  if (month < 1 || month > 12) return false;
  const now = new Date();
  const curY = now.getFullYear();
  const curM = now.getMonth() + 1;
  return year < curY || (year === curY && month < curM);
}

export interface CreditCardsVaultWorkspaceProps {
  lockVault: () => Promise<void>;
  openChangeCode: () => void;
  embedded?: boolean;
  customers?: CustomerRow[];
  onTotalChange?: (total: number, loading: boolean) => void;
  onDataChanged?: () => void;
}

export const CreditCardsVaultWorkspace: React.FC<CreditCardsVaultWorkspaceProps> = ({
  lockVault,
  openChangeCode,
  embedded = false,
  customers: passedCustomers,
  onTotalChange,
  onDataChanged,
}) => {
  const { user } = useAuth();
  const { notify } = useToast();
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const canModify = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';
  const isAdmin = user?.role === 'ADMIN';

  const [q, setQ] = useState(() =>
    !embedded || searchParams.get('tab') === 'cards' ? searchParams.get('q') || '' : ''
  );
  const [status, setStatus] = useState('All');
  const [mop, setMop] = useState('All');
  const [page, setPage] = useState(1);
  const limit = 25;

  const [colFilters, setColFilters] = useState<ColumnFilters>(EMPTY_COL_FILTERS);
  const [showColFilters, setShowColFilters] = useState(false);

  const [summary, setSummary] = useState<any>({});
  const [rows, setRows] = useState<PaymentRow[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [customers, setCustomers] = useState<CustomerRow[]>(passedCustomers || []);

  // Notes, Vault Password, Add/Edit, and Bulk Reset modals
  const [notesPay, setNotesPay] = useState<PaymentRow | null>(null);
  const [vaultPromptPay, setVaultPromptPay] = useState<PaymentRow | null>(null);
  const [methodModalOpen, setMethodModalOpen] = useState(false);
  const [editPay, setEditPay] = useState<PaymentRow | null>(null);
  const [bulkOpen, setBulkOpen] = useState(false);
  const [validatorCfgOpen, setValidatorCfgOpen] = useState(false);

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
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const { setRevealed } = useVaultReveal();

  useEffect(() => {
    if (passedCustomers && passedCustomers.length > 0) {
      setCustomers(passedCustomers);
    }
  }, [passedCustomers]);

  useEffect(() => {
    const qp = searchParams.get('q') || '';
    if ((!embedded || searchParams.get('tab') === 'cards') && qp) {
      setPage(1);
      setQ(qp);
    }
    if (searchParams.get('action') === 'import') {
      if (canModify) {
        setImportOpen(true);
      }
      const next = new URLSearchParams(searchParams);
      next.delete('action');
      setSearchParams(next, { replace: true });
    }
  }, [searchParams, canModify, embedded, setSearchParams]);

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
    onTotalChange?.(total, true);
    try {
      const res = await paymentService.list({ q, status, mop, page, limit });
      if (res?.success && res.data) {
        setSummary(res.data.summary || {});
        setRows(res.data.rows || []);
        const nextTotal = res.data.total || 0;
        setTotal(nextTotal);
        onTotalChange?.(nextTotal, false);
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Unable to load payment records.', 'error');
      onTotalChange?.(total, false);
    } finally {
      setLoading(false);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [q, status, mop, page, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadPayments, 180);
    return () => window.clearTimeout(t);
  }, [loadPayments]);

  const ensureCustomersList = useCallback(async (force = false) => {
    if (!force && customers.length) return;
    const res = await erpService.listCustomers('').catch(() => ({ data: [] }));
    setCustomers(res?.data || []);
  }, [customers.length]);

  useEffect(() => {
    ensureCustomersList(false);
  }, [ensureCustomersList]);

  const handleDeletePayment = async (p: PaymentRow) => {
    if (deletingId === p.pay_id) return;
    if (!window.confirm(`Delete payment method for ${p.customer_name}?`)) return;
    setDeletingId(p.pay_id);
    try {
      const res = await paymentService.deletePayment(p.pay_id);
      if (res?.success || res?.status === 'success') {
        notify('Payment method deleted.', 'success');
        loadPayments();
        onDataChanged?.();
      } else {
        notify(res?.message || 'Unable to delete payment method.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    } finally {
      setDeletingId((prev) => (prev === p.pay_id ? null : prev));
    }
  };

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

  const activeColFilterCount = Object.values(colFilters).filter((v) => v.trim().length > 0).length;
  const hasColFilters = activeColFilterCount > 0;
  const hasAnyFilter = Boolean(q.trim() || status !== 'All' || mop !== 'All' || hasColFilters);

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

  const handleExportMethodsCsv = () => {
    if (!visibleRows.length) {
      notify('No payment methods to export.', 'warning');
      return;
    }
    const headers = [
      'Customer',
      'Customer ID',
      'Email',
      'Mode of Payment',
      'Terms',
      'Cardholder / Bank',
      'Masked Last 4',
      'Expiration',
      'Billing Address',
      'Processed By',
      'Status',
    ];
    const lines = [
      headers.map(csvCell).join(','),
      ...visibleRows.map((p) =>
        [
          p.customer_name,
          p.customer_no || p.customer_id,
          p.customer_email || '',
          p.customer_mop || '',
          p.payment_terms || '',
          p.card_name || p.bank_name || '',
          p.customer_cc_last4 ? `**** ${p.customer_cc_last4}` : '',
          p.expiration || '',
          p.cc_billing_address || p.bank_billing_address || '',
          p.processed_by || '',
          p.customer_status || '',
        ]
          .map(csvCell)
          .join(',')
      ),
    ];
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `payment_methods_${new Date().toISOString().slice(0, 10)}.csv`;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
    notify(`Exported ${visibleRows.length} masked payment method(s) to CSV.`, 'success');
  };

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

  const vaultActionButtons = canModify ? (
    <div className="flex flex-wrap items-center gap-2">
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
      {isAdmin && (
        <button
          type="button"
          onClick={() => setValidatorCfgOpen(true)}
          className="cust-btn cust-btn--secondary cust-btn--sm"
          title="Configure local Card Validator policies"
        >
          <ShieldCheck />
          <span>Validator Rules</span>
        </button>
      )}
      <button
        type="button"
        onClick={() => setBulkOpen(true)}
        className="cust-btn cust-btn--secondary cust-btn--sm"
      >
        <ShieldAlert />
        <span>Reset Vault Passwords</span>
      </button>
      <button
        type="button"
        onClick={async () => {
          await ensureCustomersList(false);
          setImportOpen(true);
        }}
        className="cust-btn cust-btn--export cust-btn--sm"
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
        className="cust-btn cust-btn--primary cust-btn--sm"
      >
        <Plus />
        <span>Add Payment Method</span>
      </button>
    </div>
  ) : null;

  const content = (
    <>
      {embedded && canModify && (
        <div className="cust-card mb-4">
          <div className="px-5 py-3.5 flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-2.5 min-w-0">
              <span className="cust-kicker !mb-0">
                <ShieldCheck className="w-3.5 h-3.5" /> Restricted Credit Card Vault · AES-256-GCM
              </span>
              <span className="text-xs text-slate-500 dark:text-slate-400 hidden xl:inline">
                Encrypted cards &amp; ACH profiles synced with Tracker Payments
              </span>
            </div>
            {vaultActionButtons}
          </div>
        </div>
      )}

      {/* Vault KPI Summary Strip */}
      <section className="pay-dir-kpi-grid" aria-label="Payment vault summary">
        <article className="pay-mini-stat pay-mini-stat--teal pay-kpi-card pay-dir-kpi">
          <div className="pay-kpi-head">
            <span className="pay-mini-stat__label">MTD Processed</span>
            <span className="pay-kpi-icon pay-kpi-icon--teal" aria-hidden="true">
              <DollarSign className="w-4 h-4" />
            </span>
          </div>
          <div className="pay-dir-kpi__value cust-num">{fmtMoney(summary?.mtd_processed_amount)}</div>
          <div className="pay-kpi-sub">Paid &amp; settled this month</div>
        </article>

        <article className="pay-mini-stat pay-mini-stat--amber pay-kpi-card pay-dir-kpi">
          <div className="pay-kpi-head">
            <span className="pay-mini-stat__label">Pending Queue</span>
            <span className="pay-kpi-icon pay-kpi-icon--amber" aria-hidden="true">
              <Clock className="w-4 h-4" />
            </span>
          </div>
          <div className="pay-dir-kpi__value cust-num">
            {Number(summary?.pending_process_count ?? 0).toLocaleString()}
          </div>
          <div className="pay-kpi-sub">{pageStats.held} hold / temp / cancelled on page</div>
        </article>

        <article className="pay-mini-stat pay-mini-stat--indigo pay-kpi-card pay-dir-kpi">
          <div className="pay-kpi-head">
            <span className="pay-mini-stat__label">Open Tracker Balance</span>
            <span className="pay-kpi-icon pay-kpi-icon--indigo" aria-hidden="true">
              <Wallet className="w-4 h-4" />
            </span>
          </div>
          <div className="pay-dir-kpi__value cust-num">{fmtMoney(summary?.pending_tracker_amount)}</div>
          <div className="pay-kpi-sub">{total.toLocaleString()} total profiles matched</div>
        </article>

        <article className="pay-mini-stat pay-mini-stat--emerald pay-kpi-card pay-dir-kpi">
          <div className="pay-kpi-head">
            <span className="pay-mini-stat__label">Active Methods</span>
            <span className="pay-kpi-icon pay-kpi-icon--emerald" aria-hidden="true">
              <CreditCard className="w-4 h-4" />
            </span>
          </div>
          <div className="pay-dir-kpi__value cust-num">
            {Number(summary?.available_methods_count ?? 0).toLocaleString()}
          </div>
          <div className="pay-kpi-sub">
            {pageStats.cards} Card · {pageStats.ach} ACH · {pageStats.active} active on page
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
                Credit cards &amp; payment methods
              </h2>
            </div>
            <span className="cust-count-pill">{countBadgeText}</span>
          </div>

          <div className="cust-card-head__right">
            <span className="pay-hint-chip">
              <Info aria-hidden="true" />
              <span>Audited vault · Reveal, charge, or edit</span>
            </span>
            <button
              type="button"
              onClick={() => setShowColFilters((v) => !v)}
              className={`cust-btn cust-btn--sm ${showColFilters || hasColFilters ? 'cust-btn--primary' : 'cust-btn--secondary'}`}
              title="Toggle per-column filters"
            >
              <Filter />
              <span>Column Filters{hasColFilters ? ` (${activeColFilterCount})` : ''}</span>
            </button>
            <button
              type="button"
              onClick={handleExportMethodsCsv}
              className="cust-btn cust-btn--export cust-btn--sm"
              title="Export masked payment methods to CSV"
            >
              <Download />
              <span>Export CSV</span>
            </button>
            {hasAnyFilter && (
              <button type="button" onClick={clearAllFilters} className="cust-btn cust-btn--ghost cust-btn--sm">
                <XCircle />
                <span>Clear</span>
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
              {(showColFilters || hasColFilters) && (
                <tr className="cust-filter-row">
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Customer..."
                      aria-label="Filter customer column on page"
                      value={colFilters.customer}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, customer: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="ID..."
                      aria-label="Filter customer ID column on page"
                      value={colFilters.id}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, id: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="MOP / terms..."
                      aria-label="Filter mode of payment or terms column on page"
                      value={colFilters.mop}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, mop: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Card / bank..."
                      aria-label="Filter cardholder or bank column on page"
                      value={colFilters.bank}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, bank: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Last 4 / exp..."
                      aria-label="Filter masked account or expiration column on page"
                      value={colFilters.account}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, account: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Address..."
                      aria-label="Filter billing address column on page"
                      value={colFilters.address}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, address: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Processor..."
                      aria-label="Filter processed by column on page"
                      value={colFilters.processedBy}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, processedBy: e.target.value }))}
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      className="cust-col-filter"
                      placeholder="Status..."
                      aria-label="Filter status column on page"
                      value={colFilters.status}
                      onChange={(e) => setColFilters((prev) => ({ ...prev, status: e.target.value }))}
                    />
                  </th>
                  <th></th>
                </tr>
              )}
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
                  const expired = isCardExpired(p.expiration);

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
                              <div className="text-[11px] text-slate-400 truncate max-w-[160px]">
                                {p.customer_email}
                              </div>
                            )}
                          </div>
                        </div>
                      </td>

                      <td className="whitespace-nowrap">
                        <span className="cust-no-chip cust-mono">{p.customer_no || p.customer_id || '—'}</span>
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

                      <td className="whitespace-nowrap">
                        <div className="pay-account-stack">
                          <span className="cust-no-chip cust-mono pay-masked-chip">
                            •••• {p.customer_cc_last4 || 'XXXX'}
                          </span>
                          {p.expiration && (
                            <span className={`pay-exp-sub cust-mono ${expired ? 'pay-exp-sub--expired' : ''}`}>
                              Exp: {p.expiration}
                              {expired ? ' · EXPIRED' : ''}
                            </span>
                          )}
                          {String(p.customer_mop || '').toUpperCase() === 'CREDIT CARD' && (
                            <CardValidationPill
                              brand={p.card_brand}
                              isValid={p.card_is_valid}
                              isTest={p.card_is_test}
                              riskLevel={p.card_risk_level}
                            />
                          )}
                        </div>
                      </td>

                      <td>
                        {billingAddress ? (
                          <span className="cust-text-truncate max-w-[180px] block" title={billingAddress}>
                            {billingAddress}
                          </span>
                        ) : (
                          <span className="cust-empty-dash">—</span>
                        )}
                      </td>

                      <td className="whitespace-nowrap">
                        {p.processed_by ? (
                          <span className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                            {p.processed_by}
                          </span>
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
                                    <button
                                      type="button"
                                      role="menuitem"
                                      onClick={async () => {
                                        setOpenMenuId(null);
                                        try {
                                          await paymentService.exportAuthFormPdf({ pay_id: p.pay_id });
                                        } catch (err: any) {
                                          notify(err?.message || 'Failed to export authorization form.', 'error');
                                        }
                                      }}
                                      className="pay-action-item"
                                    >
                                      <FileDown />
                                      <span>Export Auth Form PDF</span>
                                    </button>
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

      <PaymentNotesModal pay={notesPay} onClose={() => setNotesPay(null)} />

      <VaultPasswordModal
        pay={vaultPromptPay}
        onClose={() => setVaultPromptPay(null)}
        onVerified={(verifiedPay, revealed) => {
          setVaultPromptPay(null);
          setRevealed(verifiedPay.pay_id, revealed);
          navigate(`/payments/vault/${verifiedPay.pay_id}`);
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
        onSaved={() => {
          loadPayments();
          onDataChanged?.();
        }}
      />

      <PaymentBulkResetModal open={bulkOpen} onClose={() => setBulkOpen(false)} />

      <CardValidatorSettingsModal
        open={validatorCfgOpen}
        onClose={() => setValidatorCfgOpen(false)}
      />

      {manualAuthTarget && (
        <ManualAuthModal
          open={Boolean(manualAuthTarget)}
          onClose={() => setManualAuthTarget(null)}
          customerId={manualAuthTarget.customerId}
          initialPayId={manualAuthTarget.payId}
          onSuccess={() => {
            loadPayments();
            onDataChanged?.();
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
          onDataChanged?.();
        }}
      />
    </>
  );

  if (embedded) {
    return <div className="pay-page">{content}</div>;
  }

  return (
    <>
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
          <header className="cust-header">
            <div className="cust-header__titles">
              <span className="cust-kicker">
                <ShieldCheck className="w-3.5 h-3.5" /> Restricted Credit Card Vault · AES-256-GCM
              </span>
              <h1 className="cust-title">Credit Cards &amp; Billing Methods</h1>
              <p className="cust-subtitle">
                Encrypted credit cards &amp; ACH accounts synced with Tracker Payments, audited reveal, and instant charge authorization
              </p>
            </div>
            {canModify && (
              <div className="cust-header__actions">
                {isAdmin && (
                  <button
                    type="button"
                    onClick={() => setValidatorCfgOpen(true)}
                    className="cust-btn cust-btn--secondary"
                    title="Configure local Card Validator policies"
                  >
                    <ShieldCheck />
                    <span>Validator Rules</span>
                  </button>
                )}
                <button
                  type="button"
                  onClick={() => setBulkOpen(true)}
                  className="cust-btn cust-btn--secondary"
                >
                  <ShieldAlert />
                  <span>Reset Vault Passwords</span>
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

          {content}
        </div>
      </div>
    </>
  );
};
