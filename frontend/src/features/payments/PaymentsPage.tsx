import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import {
  AlertTriangle,
  Building2,
  Check,
  CheckCircle2,
  Clock,
  CreditCard,
  DollarSign,
  Eye,
  FileDown,
  History,
  Info,
  KeyRound,
  Landmark,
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
import { fmtMoney, todayYmd } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import { AppHeaderSlot } from '../../components/AppShell';
import type { CustomerRow, PaymentRow } from '../../types';
import { PaymentSecurityGate, triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { ChargeHistoryModal, ChargeHistoryPanel } from './ChargeHistoryPanel';
import { ManualAuthModal } from './ManualAuthModal';
import { ImportPaymentModal } from './ImportPaymentModal';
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

const BULK_STEPS: ReadonlyArray<{ step: 1 | 2 | 3 | 4; label: string }> = [
  { step: 1, label: 'Send OTP' },
  { step: 2, label: 'Verify OTP' },
  { step: 3, label: 'Account' },
  { step: 4, label: 'Reset' },
];

function getInitials(name?: string): string {
  const parts = String(name || '')
    .trim()
    .split(/\s+/)
    .filter(Boolean);
  if (!parts.length) return '?';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[1][0]).toUpperCase();
}

function getMopMeta(mopRaw?: string): { variant: 'ach' | 'cc' | 'neutral'; icon: React.ReactNode } {
  const upper = String(mopRaw || '').trim().toUpperCase();
  if (upper === 'ACH') {
    return { variant: 'ach', icon: <Landmark aria-hidden="true" /> };
  }
  if (upper === 'CREDIT CARD') {
    return { variant: 'cc', icon: <CreditCard aria-hidden="true" /> };
  }
  if (upper.includes('ACH')) {
    return { variant: 'ach', icon: <Landmark aria-hidden="true" /> };
  }
  return { variant: 'neutral', icon: <Wallet aria-hidden="true" /> };
}

function PaymentsPageInner({
  lockVault,
  openChangeCode,
}: {
  lockVault: () => Promise<void>;
  openChangeCode: () => void;
}) {
  const { user } = useAuth();
  const { notify } = useToast();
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

  // Reveal modal
  const [revealPay, setRevealPay] = useState<PaymentRow | null>(null);
  const [revealPwd, setRevealPwd] = useState('');
  const [revealedData, setRevealedData] = useState<{ card?: string; cvv?: string } | null>(null);
  const [revealBusy, setRevealBusy] = useState(false);

  // Payment Notes modal
  const [notesPay, setNotesPay] = useState<PaymentRow | null>(null);
  const [notesList, setNotesList] = useState<any[]>([]);
  const [noteText, setNoteText] = useState('');

  // Add Payment modal
  const [addOpen, setAddOpen] = useState(false);
  const [addCustId, setAddCustId] = useState('');
  const [addMop, setAddMop] = useState('CREDIT CARD');
  const [addTerms, setAddTerms] = useState('NET 30');
  const [addStatus, setAddStatus] = useState('AVAILABLE');
  const [addCardNum, setAddCardNum] = useState('');
  const [addExp, setAddExp] = useState('');
  const [addCvv, setAddCvv] = useState('');
  const [addCardName, setAddCardName] = useState('');
  const [addBillAddr, setAddBillAddr] = useState('');
  const [addBankName, setAddBankName] = useState('');
  const [addAccNum, setAddAccNum] = useState('');
  const [addRouting, setAddRouting] = useState('');
  const [addNameOnBank, setAddNameOnBank] = useState('');
  const [addBusy, setAddBusy] = useState(false);

  // Edit Payment modal
  const [editPay, setEditPay] = useState<PaymentRow | null>(null);
  const [editMop, setEditMop] = useState('CREDIT CARD');
  const [editTerms, setEditTerms] = useState('NET 30');
  const [editStatus, setEditStatus] = useState('AVAILABLE');
  const [editCardNum, setEditCardNum] = useState('');
  const [editExp, setEditExp] = useState('');
  const [editCvv, setEditCvv] = useState('');
  const [editCardName, setEditCardName] = useState('');
  const [editBillAddr, setEditBillAddr] = useState('');
  const [editBankName, setEditBankName] = useState('');
  const [editRouting, setEditRouting] = useState('');
  const [editNameOnBank, setEditNameOnBank] = useState('');

  // Bulk Password Reset 4-step modal
  const [bulkOpen, setBulkOpen] = useState(false);
  const [bulkStep, setBulkStep] = useState<1 | 2 | 3 | 4>(1);
  const [bulkOtp, setBulkOtp] = useState('');
  const [bulkLoginPwd, setBulkLoginPwd] = useState('');
  const [bulkNewPwd, setBulkNewPwd] = useState('');
  const [bulkBusy, setBulkBusy] = useState(false);

  // Reveal modal tabs: 'credentials' | 'history'
  const [revealTab, setRevealTab] = useState<'credentials' | 'history'>('credentials');

  // Enhanced modals & export
  const [importOpen, setImportOpen] = useState(false);
  const [manualAuthTarget, setManualAuthTarget] = useState<{ customerId: number; payId: number } | null>(null);
  const [historyTarget, setHistoryTarget] = useState<{
    customerId: number;
    customerName: string;
    customerEmail: string;
    payId: number;
    last4: string;
  } | null>(null);
  const [exportBusy, setExportBusy] = useState(false);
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

  const handleRevealSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!revealPay || !revealPwd) return;
    setRevealBusy(true);
    try {
      const res = await paymentService.reveal(revealPay.pay_id, revealPwd);
      if (res?.status === 'success' || res?.success) {
        setRevealedData({
          card: res.card_number || res.ccnum || res.account_number || res.decrypted_value || 'Verified',
          cvv: res.security_code || res.cvv || '',
        });
      } else {
        notify(res?.message || 'Incorrect verification password.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Verification failed.', 'error');
    } finally {
      setRevealBusy(false);
    }
  };

  const openNotes = async (p: PaymentRow) => {
    setNotesPay(p);
    setNotesList([]);
    try {
      const res = await paymentService.getNotes(p.pay_id);
      setNotesList(res?.notes || []);
    } catch {
      setNotesList([]);
    }
  };

  const handleAddPayNote = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!notesPay || !noteText.trim()) return;
    try {
      const res = await paymentService.addNote(notesPay.pay_id, noteText.trim());
      if (res?.success || res?.status === 'success') {
        setNoteText('');
        openNotes(notesPay);
        notify('Payment note saved.', 'success');
      } else {
        notify(res?.message || 'Unable to add note.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Error saving note.', 'error');
    }
  };

  const handleAddPayment = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!addCustId) {
      notify('Please select a customer.', 'warning');
      return;
    }
    setAddBusy(true);
    try {
      const fields: Record<string, string> = {
        customer_pay_id: addCustId,
        modeofpayment: addMop,
        payment_terms: addTerms,
        status: addStatus,
        'cc_date[]': todayYmd(),
      };
      if (addMop === 'CREDIT CARD') {
        fields['ccnum[]'] = addCardNum.trim();
        fields['expiration[]'] = addExp.trim();
        fields['security_code[]'] = addCvv.trim();
        fields['card_name[]'] = addCardName.trim();
        fields['cc_billing_address[]'] = addBillAddr.trim();
      } else {
        fields['acc_num[]'] = addAccNum.trim();
        fields['bank_name[]'] = addBankName.trim();
        fields['routing_number[]'] = addRouting.trim();
        fields['ach_date[]'] = todayYmd();
        fields['name_on_bank[]'] = addNameOnBank.trim();
        fields['bank_billing_address[]'] = addBillAddr.trim();
      }
      const res = await paymentService.addPayment(fields);
      if (res?.success) {
        notify(res.message || 'Payment method saved.', 'success');
        setAddOpen(false);
        loadPayments();
      } else {
        notify(res?.message || 'Failed to save payment method.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save payment method.', 'error');
    } finally {
      setAddBusy(false);
    }
  };

  const handleEditPayment = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editPay) return;
    setAddBusy(true);
    try {
      const res = await paymentService.updatePayment({
        pay_id: editPay.pay_id,
        modeofpayment: editMop,
        payment_terms: editTerms,
        status: editStatus,
        ccnum: editCardNum,
        expiration: editExp,
        security_code: editCvv,
        card_name: editCardName,
        cc_billing_address: editBillAddr,
        bank_name: editBankName,
        routing_number: editRouting,
        name_on_bank: editNameOnBank,
        bank_billing_address: editBillAddr,
      });
      if (res?.success || res?.status === 'success') {
        notify('Payment record updated.', 'success');
        setEditPay(null);
        loadPayments();
      } else {
        notify(res?.message || 'Failed to update payment.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Error updating payment.', 'error');
    } finally {
      setAddBusy(false);
    }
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

  const runBulkStep = async (action: string, extra: Record<string, string> = {}) => {
    setBulkBusy(true);
    try {
      const res = await paymentService.runBulkPasswordResetStep(action, extra);
      if (!res?.success) {
        notify(res?.message || 'Step failed.', 'error');
        return;
      }
      if (action === 'send_otp') {
        notify(res.message || 'OTP sent to admin email.', 'info');
        setBulkStep(2);
      } else if (action === 'verify_otp') {
        setBulkStep(3);
      } else if (action === 'verify_login') {
        setBulkStep(4);
      } else if (action === 'reset_password') {
        notify(res.message || 'Payment vault passwords updated.', 'success');
        setBulkOpen(false);
      }
    } catch (err: any) {
      notify(err?.message || 'Bulk reset request failed.', 'error');
    } finally {
      setBulkBusy(false);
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

  const handleExportFormFromInput = async (mode: 'add' | 'edit') => {
    setExportBusy(true);
    try {
      if (mode === 'add') {
        const custObj = customers.find((c) => String(c.customer_id) === String(addCustId));
        await paymentService.exportAuthFormFromInput({
          ...(Number(addCustId || 0) > 0 ? { customer_id: Number(addCustId) } : {}),
          customer_name: custObj?.customer_name || '',
          customer_no: custObj?.customer_no || '',
          customer_email: custObj?.customer_email || '',
          customer_phone: custObj?.customer_phone || '',
          customer_mop: addMop,
          payment_terms: addTerms,
          customer_cc_num: addMop === 'CREDIT CARD' ? addCardNum.trim() : addAccNum.trim(),
          exp_ym: addExp.trim(),
          card_name: addCardName.trim(),
          bank_name: addBankName.trim(),
          routing_number: addRouting.trim(),
          name_on_bank: addNameOnBank.trim(),
          billing_address: addBillAddr.trim(),
        });
      } else if (editPay) {
        await paymentService.exportAuthFormFromInput({
          customer_id: editPay.customer_id,
          customer_name: editPay.customer_name,
          customer_no: editPay.customer_no || '',
          customer_email: editPay.customer_email || '',
          customer_mop: editMop,
          payment_terms: editTerms,
          customer_cc_num: editCardNum.trim() || (editPay.customer_cc_last4 ? `**** **** **** ${editPay.customer_cc_last4}` : ''),
          exp_ym: editExp.trim(),
          card_name: editCardName.trim(),
          bank_name: editBankName.trim(),
          routing_number: editRouting.trim(),
          name_on_bank: editNameOnBank.trim(),
          billing_address: editBillAddr.trim(),
        });
      }
      notify('CC/ACH Authorization Form PDF exported.', 'success');
    } catch (err: any) {
      notify(err?.message || 'Failed to export CC/ACH Authorization Form.', 'error');
    } finally {
      setExportBusy(false);
    }
  };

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
                  onClick={() => {
                    setBulkStep(1);
                    setBulkOtp('');
                    setBulkLoginPwd('');
                    setBulkNewPwd('');
                    setBulkOpen(true);
                  }}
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
                    setAddOpen(true);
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
                                  onClick={() => {
                                    setRevealPay(p);
                                    setRevealPwd('');
                                    setRevealedData(null);
                                    setRevealTab('credentials');
                                  }}
                                  className="cust-icon-btn"
                                  title="Reveal payment vault"
                                  aria-label={`Reveal payment details for ${p.customer_name}`}
                                >
                                  <Eye />
                                </button>
                                <button
                                  type="button"
                                  onClick={() => {
                                    setEditPay(p);
                                    setEditMop(p.customer_mop || 'CREDIT CARD');
                                    setEditTerms(p.payment_terms || 'NET 30');
                                    setEditStatus(p.customer_status || 'AVAILABLE');
                                    setEditCardNum('');
                                    setEditCvv('');
                                    setEditExp(p.exp_ym || '');
                                    setEditCardName(p.card_name || '');
                                    setEditBankName(p.bank_name || '');
                                    setEditRouting(p.routing_number || '');
                                    setEditNameOnBank(p.name_on_bank || '');
                                    setEditBillAddr(p.cc_billing_address || p.bank_billing_address || '');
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
                                      openNotes(p);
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

      {/* Reveal Modal */}
      <Modal
        open={Boolean(revealPay)}
        onClose={() => {
          setRevealPay(null);
          setRevealedData(null);
          setRevealPwd('');
          setRevealTab('credentials');
        }}
        title={`Reveal Payment Vault — ${revealPay?.customer_name || ''}`}
        subtitle="Audited in sensitive_access_logs & log_entries"
        icon={<ShieldCheck />}
        tone={revealedData ? 'teal' : 'indigo'}
        size="md"
        footer={
          !revealedData ? (
            <>
              <button
                type="button"
                onClick={() => setRevealPay(null)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="pay-reveal-form"
                disabled={revealBusy}
                className="cust-btn cust-btn--primary"
              >
                <Eye /> {revealBusy ? 'Unlocking...' : 'Reveal'}
              </button>
            </>
          ) : (
            <button
              type="button"
              onClick={() => {
                setRevealPay(null);
                setRevealedData(null);
                setRevealTab('credentials');
              }}
              className="cust-btn cust-btn--primary"
            >
              Close &amp; Clear Screen
            </button>
          )
        }
      >
        {!revealedData ? (
          <form id="pay-reveal-form" onSubmit={handleRevealSubmit} className="space-y-4">
            <div className="cust-warning-banner">
              <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
              <span>
                Verification required to decrypt this vault entry. Every reveal attempt is recorded in the security audit log.
              </span>
            </div>
            <div className="cust-modal-panel !mt-0">
              <div className="cust-modal-section-label">Vault verification</div>
              <label className="cust-label" htmlFor="pay-reveal-pwd">
                Vault Password <span className="cust-req">*</span>
              </label>
              <input
                id="pay-reveal-pwd"
                type="password"
                required
                value={revealPwd}
                onChange={(e) => setRevealPwd(e.target.value)}
                placeholder="Enter vault password"
                className="cust-input"
                autoFocus
              />
            </div>
          </form>
        ) : (
          <div className="space-y-4">
            {/* Tabs */}
            <div className="cust-tabs">
              <button
                type="button"
                onClick={() => setRevealTab('credentials')}
                className={`cust-tab ${revealTab === 'credentials' ? 'cust-tab--active' : ''}`}
              >
                <ShieldAlert className="w-3.5 h-3.5" />
                <span>Credentials</span>
              </button>
              <button
                type="button"
                onClick={() => setRevealTab('history')}
                className={`cust-tab ${revealTab === 'history' ? 'cust-tab--active' : ''}`}
              >
                <Clock className="w-3.5 h-3.5" />
                <span>Credit Statement</span>
              </button>
            </div>

            {revealTab === 'credentials' && (
              <>
                <div className="pay-reveal-card">
                  <div className="cust-modal-section-label">Decrypted credentials</div>
                  <div className="pay-reveal-row">
                    <span className="pay-reveal-label">Card / Account #</span>
                    <span className="cust-mono pay-reveal-value">{revealedData.card}</span>
                  </div>
                  {revealedData.cvv && (
                    <div className="pay-reveal-row">
                      <span className="pay-reveal-label">CVV / Security Code</span>
                      <span className="cust-mono pay-reveal-value">{revealedData.cvv}</span>
                    </div>
                  )}
                </div>
                <div className="cust-warning-banner">
                  <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
                  <span>Close this window right after use to clear decrypted values from memory and screen.</span>
                </div>
              </>
            )}

            {revealTab === 'history' && revealPay && (
              <ChargeHistoryPanel
                customerId={revealPay.customer_id}
                payId={revealPay.pay_id}
                last4={revealPay.customer_cc_last4 || ''}
                customerEmail={revealPay.customer_email || ''}
                compact
              />
            )}
          </div>
        )}
      </Modal>

      {/* Notes Modal */}
      <Modal
        open={Boolean(notesPay)}
        onClose={() => setNotesPay(null)}
        title={`Payment Notes — ${notesPay?.customer_name || ''}`}
        subtitle="Internal activity and payment remarks"
        icon={<MessageSquare />}
        tone="teal"
        size="md"
        footer={
          <button type="button" onClick={() => setNotesPay(null)} className="cust-btn cust-btn--secondary">
            Close
          </button>
        }
      >
        <div>
          <div className="cust-modal-section-label">Activity thread</div>
          <div className="cust-notes-box erp-scroll-thin">
            {!notesList.length ? (
              <div className="pay-note-empty">
                <span className="pay-note-empty__icon" aria-hidden="true">
                  <MessageSquare className="w-5 h-5" />
                </span>
                <span>No notes found.</span>
              </div>
            ) : (
              <div className="pay-note-list">
                {notesList.map((n) => (
                  <div key={n.notes_id} className="pay-note-item">
                    <span className="pay-note-avatar" aria-hidden="true">
                      {getInitials(n.user_name)}
                    </span>
                    <div className="pay-note-content">
                      <div className="pay-note-header">
                        <span className="pay-note-author">{n.user_name}</span>
                        <span className="pay-note-date">{n.date}</span>
                      </div>
                      <p className="pay-note-body">{n.notes}</p>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>

          <form onSubmit={handleAddPayNote} className="pay-note-form">
            <input
              type="text"
              value={noteText}
              onChange={(e) => setNoteText(e.target.value)}
              placeholder="Write payment note..."
              className="cust-input flex-1"
            />
            <button type="submit" className="cust-btn cust-btn--primary">
              <Send /> Add
            </button>
          </form>
        </div>
      </Modal>

      {/* Add Payment Modal */}
      <Modal
        open={addOpen}
        onClose={() => setAddOpen(false)}
        title="Add Payment Method"
        subtitle="Register an encrypted card, ACH, or cheque profile"
        icon={<Plus />}
        tone="indigo"
        size="lg"
        footer={
          <div className="w-full flex flex-wrap items-center justify-between gap-2">
            <button
              type="button"
              onClick={() => handleExportFormFromInput('add')}
              disabled={exportBusy}
              className="cust-btn cust-btn--secondary"
            >
              <FileDown className="w-4 h-4" />
              {exportBusy ? 'Generating PDF…' : 'Export CC/ACH Form PDF'}
            </button>
            <div className="flex items-center gap-2">
              <button type="button" onClick={() => setAddOpen(false)} className="cust-btn cust-btn--secondary">
                Cancel
              </button>
              <button type="submit" form="pay-add-form" disabled={addBusy} className="cust-btn cust-btn--primary">
                <CheckCircle2 /> {addBusy ? 'Saving...' : 'Save Payment Method'}
              </button>
            </div>
          </div>
        }
      >
        <form id="pay-add-form" onSubmit={handleAddPayment} className="space-y-4">
          <div className="cust-modal-panel !mt-0">
            <div className="cust-modal-section-label">Account &amp; billing terms</div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className="cust-label" htmlFor="pay-add-customer">
                  Customer <span className="cust-req">*</span>
                </label>
                <select
                  id="pay-add-customer"
                  required
                  value={addCustId}
                  onChange={(e) => setAddCustId(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="">-- Select Customer --</option>
                  {customers.map((c) => (
                    <option key={c.customer_id} value={c.customer_id}>
                      {c.customer_name}
                    </option>
                  ))}
                </select>
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-add-mop">
                  Mode of Payment
                </label>
                <select
                  id="pay-add-mop"
                  value={addMop}
                  onChange={(e) => setAddMop(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="CREDIT CARD">CREDIT CARD</option>
                  <option value="ACH">ACH</option>
                  <option value="CHEQUE">CHEQUE</option>
                  <option value="ACH CHEQUE">ACH CHEQUE</option>
                  <option value="COD">COD</option>
                </select>
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-add-terms">
                  Payment Terms
                </label>
                <select
                  id="pay-add-terms"
                  value={addTerms}
                  onChange={(e) => setAddTerms(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="NET 30">NET 30</option>
                  <option value="NET 15">NET 15</option>
                  <option value="NET 10">NET 10</option>
                  <option value="AUTOPAY ON DUE">AUTOPAY ON DUE</option>
                  <option value="AUTOPAY COD">AUTOPAY COD</option>
                </select>
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-add-status">
                  Status
                </label>
                <select
                  id="pay-add-status"
                  value={addStatus}
                  onChange={(e) => setAddStatus(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="AVAILABLE">AVAILABLE</option>
                  <option value="ON-HOLD">ON-HOLD</option>
                  <option value="TEMPORARY">TEMPORARY</option>
                  <option value="ONE-TIME PAYMENT">ONE-TIME PAYMENT</option>
                  <option value="CANCELLED">CANCELLED</option>
                </select>
              </div>
            </div>
          </div>

          <div className="cust-modal-panel">
            <div className="cust-modal-section-label">
              {addMop === 'CREDIT CARD' ? 'Encrypted card details' : 'Bank & ACH details'}
            </div>

            {addMop === 'CREDIT CARD' ? (
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="cust-label" htmlFor="pay-add-cardname">
                    Cardholder Name <span className="cust-req">*</span>
                  </label>
                  <input
                    id="pay-add-cardname"
                    type="text"
                    required
                    placeholder="Cardholder Name"
                    value={addCardName}
                    onChange={(e) => setAddCardName(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pay-add-ccnum">
                    Card Number <span className="cust-req">*</span>
                  </label>
                  <input
                    id="pay-add-ccnum"
                    type="text"
                    required
                    placeholder="Card Number"
                    value={addCardNum}
                    onChange={(e) => setAddCardNum(e.target.value)}
                    className="cust-input cust-mono"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pay-add-exp">
                    Expiration <span className="cust-req">*</span>
                  </label>
                  <input
                    id="pay-add-exp"
                    type="month"
                    required
                    value={addExp}
                    onChange={(e) => setAddExp(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pay-add-cvv">
                    CVV <span className="cust-req">*</span>
                  </label>
                  <input
                    id="pay-add-cvv"
                    type="text"
                    required
                    placeholder="CVV (leading zero preserved)"
                    value={addCvv}
                    onChange={(e) => setAddCvv(e.target.value)}
                    className="cust-input cust-mono"
                  />
                </div>
              </div>
            ) : (
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="cust-label" htmlFor="pay-add-bank">
                    Bank Name
                  </label>
                  <input
                    id="pay-add-bank"
                    type="text"
                    placeholder="Bank Name"
                    value={addBankName}
                    onChange={(e) => setAddBankName(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pay-add-acc">
                    Account Number
                  </label>
                  <input
                    id="pay-add-acc"
                    type="text"
                    placeholder="Account Number"
                    value={addAccNum}
                    onChange={(e) => setAddAccNum(e.target.value)}
                    className="cust-input cust-mono"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pay-add-routing">
                    Routing Number
                  </label>
                  <input
                    id="pay-add-routing"
                    type="text"
                    placeholder="Routing Number"
                    value={addRouting}
                    onChange={(e) => setAddRouting(e.target.value)}
                    className="cust-input cust-mono"
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pay-add-bankholder">
                    Name on Bank
                  </label>
                  <input
                    id="pay-add-bankholder"
                    type="text"
                    placeholder="Name on Bank"
                    value={addNameOnBank}
                    onChange={(e) => setAddNameOnBank(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
            )}

            <div className="mt-3">
              <label className="cust-label" htmlFor="pay-add-billaddr">
                Billing Address
              </label>
              <input
                id="pay-add-billaddr"
                type="text"
                placeholder="Billing Address"
                value={addBillAddr}
                onChange={(e) => setAddBillAddr(e.target.value)}
                className="cust-input"
              />
            </div>
          </div>
        </form>
      </Modal>

      {/* Edit Payment Modal */}
      <Modal
        open={Boolean(editPay)}
        onClose={() => setEditPay(null)}
        title={`Edit Payment — ${editPay?.customer_name || ''}`}
        subtitle="Update payment terms, encrypted credentials, or status"
        icon={<Pencil />}
        tone="amber"
        size="md"
        footer={
          <div className="w-full flex flex-wrap items-center justify-between gap-2">
            <button
              type="button"
              onClick={() => handleExportFormFromInput('edit')}
              disabled={exportBusy}
              className="cust-btn cust-btn--secondary"
            >
              <FileDown className="w-4 h-4" />
              {exportBusy ? 'Generating PDF…' : 'Export CC/ACH Form PDF'}
            </button>
            <div className="flex items-center gap-2">
              <button type="button" onClick={() => setEditPay(null)} className="cust-btn cust-btn--secondary">
                Cancel
              </button>
              <button type="submit" form="pay-edit-form" disabled={addBusy} className="cust-btn cust-btn--primary">
                <CheckCircle2 /> {addBusy ? 'Saving...' : 'Save'}
              </button>
            </div>
          </div>
        }
      >
        <form id="pay-edit-form" onSubmit={handleEditPayment} className="space-y-4">
          <div className="cust-modal-panel !mt-0">
            <div className="cust-modal-section-label">Method configuration</div>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <div>
                <label className="cust-label" htmlFor="pay-edit-mop">
                  Mode
                </label>
                <select
                  id="pay-edit-mop"
                  value={editMop}
                  onChange={(e) => setEditMop(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="CREDIT CARD">CREDIT CARD</option>
                  <option value="ACH">ACH</option>
                  <option value="CHEQUE">CHEQUE</option>
                  <option value="COD">COD</option>
                </select>
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-edit-terms">
                  Terms
                </label>
                <select
                  id="pay-edit-terms"
                  value={editTerms}
                  onChange={(e) => setEditTerms(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="NET 30">NET 30</option>
                  <option value="NET 15">NET 15</option>
                  <option value="NET 10">NET 10</option>
                  <option value="AUTOPAY ON DUE">AUTOPAY ON DUE</option>
                  <option value="AUTOPAY COD">AUTOPAY COD</option>
                </select>
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-edit-status">
                  Status
                </label>
                <select
                  id="pay-edit-status"
                  value={editStatus}
                  onChange={(e) => setEditStatus(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="AVAILABLE">AVAILABLE</option>
                  <option value="ON-HOLD">ON-HOLD</option>
                  <option value="CANCELLED">CANCELLED</option>
                  <option value="TEMPORARY">TEMPORARY</option>
                  <option value="ONE-TIME PAYMENT">ONE-TIME PAYMENT</option>
                </select>
              </div>
            </div>
          </div>

          <div className="cust-modal-panel">
            <div className="cust-modal-section-label">Card &amp; bank credentials</div>
            <div>
              <label className="cust-label" htmlFor="pay-edit-cardname">
                Cardholder / Name on Bank
              </label>
              <input
                id="pay-edit-cardname"
                type="text"
                placeholder="Cardholder / Name on Bank"
                value={editCardName}
                onChange={(e) => setEditCardName(e.target.value)}
                className="cust-input"
              />
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-3">
              <div>
                <label className="cust-label" htmlFor="pay-edit-ccnum">
                  New Card/Acc #
                </label>
                <input
                  id="pay-edit-ccnum"
                  type="text"
                  placeholder="New Card/Acc # (optional)"
                  value={editCardNum}
                  onChange={(e) => setEditCardNum(e.target.value)}
                  className="cust-input cust-mono"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-edit-exp">
                  Expiration
                </label>
                <input
                  id="pay-edit-exp"
                  type="month"
                  value={editExp}
                  onChange={(e) => setEditExp(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-edit-cvv">
                  New CVV
                </label>
                <input
                  id="pay-edit-cvv"
                  type="text"
                  placeholder="New CVV (optional)"
                  value={editCvv}
                  onChange={(e) => setEditCvv(e.target.value)}
                  className="cust-input cust-mono"
                />
              </div>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-3">
              <div>
                <label className="cust-label" htmlFor="pay-edit-bankname">
                  Bank Name
                </label>
                <input
                  id="pay-edit-bankname"
                  type="text"
                  placeholder="Bank Name"
                  value={editBankName}
                  onChange={(e) => setEditBankName(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-edit-routing">
                  Routing Number
                </label>
                <input
                  id="pay-edit-routing"
                  type="text"
                  placeholder="Routing Number"
                  value={editRouting}
                  onChange={(e) => setEditRouting(e.target.value)}
                  className="cust-input cust-mono"
                />
              </div>
            </div>

            <div className="mt-3">
              <label className="cust-label" htmlFor="pay-edit-namebank">
                Name on Bank
              </label>
              <input
                id="pay-edit-namebank"
                type="text"
                placeholder="Name on Bank"
                value={editNameOnBank}
                onChange={(e) => setEditNameOnBank(e.target.value)}
                className="cust-input"
              />
            </div>

            <div className="mt-3">
              <label className="cust-label" htmlFor="pay-edit-billaddr">
                Billing Address
              </label>
              <input
                id="pay-edit-billaddr"
                type="text"
                placeholder="Billing Address"
                value={editBillAddr}
                onChange={(e) => setEditBillAddr(e.target.value)}
                className="cust-input"
              />
            </div>
          </div>
        </form>
      </Modal>

      {/* Bulk Vault Password Reset Modal (4-Step Wizard) */}
      <Modal
        open={bulkOpen}
        onClose={() => setBulkOpen(false)}
        title="Set All Vault Passwords"
        subtitle={`Step ${bulkStep} of 4 — Security verification wizard`}
        icon={<ShieldAlert />}
        tone={bulkStep === 4 ? 'teal' : 'amber'}
        size="sm"
        footer={
          <>
            <button type="button" onClick={() => setBulkOpen(false)} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            {bulkStep === 1 && (
              <button
                type="button"
                disabled={bulkBusy}
                onClick={() => runBulkStep('send_otp')}
                className="cust-btn cust-btn--primary"
              >
                {bulkBusy ? 'Sending...' : 'Send Security OTP'}
              </button>
            )}
            {bulkStep === 2 && (
              <button type="submit" form="pay-bulk-form" disabled={bulkBusy} className="cust-btn cust-btn--primary">
                Verify OTP
              </button>
            )}
            {bulkStep === 3 && (
              <button type="submit" form="pay-bulk-form" disabled={bulkBusy} className="cust-btn cust-btn--primary">
                Confirm Account Password
              </button>
            )}
            {bulkStep === 4 && (
              <button type="submit" form="pay-bulk-form" disabled={bulkBusy} className="cust-btn cust-btn--teal">
                Apply to All Payment Records
              </button>
            )}
          </>
        }
      >
        <div>
          {/* Gradient 4-step progress indicator */}
          <div className="pay-wizard" aria-label={`Step ${bulkStep} of 4`}>
            <div className="pay-wizard-track">
              <div
                className={`pay-wizard-fill ${bulkStep === 4 ? 'pay-wizard-fill--done' : ''}`}
                style={{ width: `${(bulkStep / 4) * 100}%` }}
              />
            </div>
            <div className="pay-wizard-steps">
              {BULK_STEPS.map(({ step, label }) => {
                const stateClass =
                  step < bulkStep
                    ? 'pay-wizard-step--done'
                    : step === bulkStep
                      ? 'pay-wizard-step--active'
                      : 'pay-wizard-step--upcoming';
                return (
                  <div key={step} className={`pay-wizard-step ${stateClass}`}>
                    <span className="pay-wizard-step__num">
                      {step < bulkStep ? <Check className="w-3 h-3" aria-hidden="true" /> : step}
                    </span>
                    <span className="pay-wizard-step__label">{label}</span>
                  </div>
                );
              })}
            </div>
          </div>

          {bulkStep === 1 && (
            <div className="space-y-3">
              <div className="cust-warning-banner">
                <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
                <span>
                  Send a 6-digit security verification OTP to the configured Admin email first.
                </span>
              </div>
              <div className="cust-modal-panel !mt-0">
                <div className="cust-modal-section-label">Step 1 · Dispatch verification code</div>
                <p className="pay-wizard-desc">
                  This multi-step check ensures only authorized administrators can rotate vault reveal passwords across all payment profiles.
                </p>
              </div>
            </div>
          )}

          {bulkStep === 2 && (
            <form
              id="pay-bulk-form"
              onSubmit={(e) => {
                e.preventDefault();
                runBulkStep('verify_otp', { otp: bulkOtp });
              }}
            >
              <div className="cust-modal-panel !mt-0">
                <div className="cust-modal-section-label">Step 2 · Email OTP verification</div>
                <label className="cust-label" htmlFor="pay-bulk-otp">
                  6-Digit OTP <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-bulk-otp"
                  type="text"
                  value={bulkOtp}
                  onChange={(e) => setBulkOtp(e.target.value)}
                  placeholder="Enter 6-digit OTP"
                  className="cust-input cust-mono pay-otp-input"
                  autoFocus
                />
              </div>
            </form>
          )}

          {bulkStep === 3 && (
            <form
              id="pay-bulk-form"
              onSubmit={(e) => {
                e.preventDefault();
                runBulkStep('verify_login', { login_password: bulkLoginPwd });
              }}
            >
              <div className="cust-modal-panel !mt-0">
                <div className="cust-modal-section-label">Step 3 · Confirm account password</div>
                <label className="cust-label" htmlFor="pay-bulk-login">
                  Login Password <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-bulk-login"
                  type="password"
                  value={bulkLoginPwd}
                  onChange={(e) => setBulkLoginPwd(e.target.value)}
                  placeholder="Confirm your own login password"
                  className="cust-input"
                  autoFocus
                />
              </div>
            </form>
          )}

          {bulkStep === 4 && (
            <form
              id="pay-bulk-form"
              onSubmit={(e) => {
                e.preventDefault();
                runBulkStep('reset_password', { password: bulkNewPwd });
              }}
              className="space-y-3"
            >
              <div className="pay-verified-pill">
                <KeyRound className="w-4 h-4" aria-hidden="true" />
                <span>Identity Verified</span>
              </div>
              <div className="cust-modal-panel !mt-0">
                <div className="cust-modal-section-label">Step 4 · Set new vault password</div>
                <label className="cust-label" htmlFor="pay-bulk-new">
                  New Vault Reveal Password <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-bulk-new"
                  type="password"
                  value={bulkNewPwd}
                  onChange={(e) => setBulkNewPwd(e.target.value)}
                  placeholder="New vault reveal password (8+ chars)"
                  className="cust-input"
                  autoFocus
                />
              </div>
            </form>
          )}
        </div>
      </Modal>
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
