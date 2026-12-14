import React, { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
  ArrowLeft,
  CheckCircle2,
  CreditCard,
  DollarSign,
  Download,
  Eye,
  FileDown,
  History,
  KeyRound,
  Landmark,
  Lock,
  Mail,
  MapPin,
  MessageSquare,
  MoreHorizontal,
  Pencil,
  Phone,
  Plus,
  Send,
  ShieldCheck,
  Trash2,
  Upload,
  Wallet,
} from 'lucide-react';
import { erpService, paymentService } from '../../services';
import { fmtMoney, todayYmd } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import { AppHeaderSlot } from '../../components/AppShell';
import type { CustomerPaymentProfile, CustomerRow, PaymentRow } from '../../types';
import { PaymentSecurityGate, triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { ChargeHistoryModal, ChargeHistoryPanel } from './ChargeHistoryPanel';
import { ManualAuthPanel } from './ManualAuthModal';
import { ImportPaymentModal } from './ImportPaymentModal';
import './payment.css';

type CustomerTab = 'methods' | 'manual_auth' | 'history';

const getInitials = (name: string) =>
  String(name || '')
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0] || '')
    .join('')
    .toUpperCase() || 'PH';

function CustomerPaymentPageInner({
  lockVault,
  openChangeCode,
}: {
  lockVault: () => Promise<void>;
  openChangeCode: () => void;
}) {
  const { customerId } = useParams<{ customerId: string }>();
  const navigate = useNavigate();
  const { user } = useAuth();
  const { notify } = useToast();

  const custId = Number(customerId || 0);
  const canModify = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const [tab, setTab] = useState<CustomerTab>('methods');
  const [loading, setLoading] = useState(true);
  const [profile, setProfile] = useState<CustomerPaymentProfile | null>(null);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);
  const [selectedPayIdForAuth, setSelectedPayIdForAuth] = useState<number>(0);

  // Add / Edit modal
  const [formOpen, setFormOpen] = useState(false);
  const [editingPay, setEditingPay] = useState<PaymentRow | null>(null);
  const [formMop, setFormMop] = useState('CREDIT CARD');
  const [formTerms, setFormTerms] = useState('NET 30');
  const [formStatus, setFormStatus] = useState('AVAILABLE');
  const [formCardNum, setFormCardNum] = useState('');
  const [formCvv, setFormCvv] = useState('');
  const [formExp, setFormExp] = useState('');
  const [formCardName, setFormCardName] = useState('');
  const [formBankName, setFormBankName] = useState('');
  const [formRouting, setFormRouting] = useState('');
  const [formNameOnBank, setFormNameOnBank] = useState('');
  const [formBillAddr, setFormBillAddr] = useState('');
  const [formBusy, setFormBusy] = useState(false);
  const [exportBusy, setExportBusy] = useState(false);

  // Reveal modal
  const [revealPay, setRevealPay] = useState<PaymentRow | null>(null);
  const [revealPwd, setRevealPwd] = useState('');
  const [revealBusy, setRevealBusy] = useState(false);
  const [revealedData, setRevealedData] = useState<any | null>(null);

  // Notes modal
  const [notesPay, setNotesPay] = useState<PaymentRow | null>(null);
  const [notesList, setNotesList] = useState<any[]>([]);
  const [notesLoading, setNotesLoading] = useState(false);
  const [newNote, setNewNote] = useState('');
  const [noteBusy, setNoteBusy] = useState(false);

  // Card-specific Charge History modal
  const [historyPay, setHistoryPay] = useState<PaymentRow | null>(null);

  // Import modal
  const [importOpen, setImportOpen] = useState(false);

  // Row overflow action menu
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

  const loadCustomersList = useCallback(async () => {
    try {
      const res = await erpService.listCustomers('');
      if (res?.success && Array.isArray(res.data)) {
        setCustomers(res.data);
      }
    } catch {
      // ignore non-critical dropdown error
    }
  }, []);

  const loadProfile = useCallback(async () => {
    if (!custId) {
      setLoading(false);
      return;
    }
    setLoading(true);
    try {
      const res = await paymentService.getCustomerProfile(custId);
      if (res?.success && res.data) {
        setProfile(res.data);
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Unable to load customer payment profile.', 'error');
    } finally {
      setLoading(false);
    }
  }, [custId, notify]);

  useEffect(() => {
    loadProfile();
    loadCustomersList();
  }, [loadProfile, loadCustomersList]);

  const openAddModal = () => {
    setEditingPay(null);
    setFormMop('CREDIT CARD');
    setFormTerms(profile?.customer.payment_terms_label || 'NET 30');
    setFormStatus('AVAILABLE');
    setFormCardNum('');
    setFormCvv('');
    setFormExp('');
    setFormCardName(profile?.customer.customer_name || '');
    setFormBankName('');
    setFormRouting('');
    setFormNameOnBank(profile?.customer.customer_name || '');
    setFormBillAddr(profile?.customer.billing_address || profile?.customer.shipping_address || '');
    setFormOpen(true);
  };

  const openEditModal = (p: PaymentRow) => {
    setEditingPay(p);
    setFormMop(p.customer_mop || 'CREDIT CARD');
    setFormTerms(p.payment_terms || 'NET 30');
    setFormStatus(p.customer_status || 'AVAILABLE');
    setFormCardNum('');
    setFormCvv('');
    setFormExp(p.exp_ym || '');
    setFormCardName(p.card_name || '');
    setFormBankName(p.bank_name || '');
    setFormRouting(p.routing_number || '');
    setFormNameOnBank(p.name_on_bank || '');
    setFormBillAddr(p.cc_billing_address || p.bank_billing_address || '');
    setFormOpen(true);
  };

  const handleSaveMethod = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!custId) return;
    setFormBusy(true);
    try {
      const isAch = formMop === 'ACH';
      if (editingPay) {
        const res = await paymentService.updatePayment({
          pay_id: editingPay.pay_id,
          modeofpayment: formMop,
          payment_terms: formTerms,
          status: formStatus,
          ccnum: formCardNum.trim(),
          expiration: isAch ? '' : formExp.trim(),
          security_code: isAch ? '' : formCvv.trim(),
          card_name: isAch ? '' : formCardName.trim(),
          cc_billing_address: isAch ? '' : formBillAddr.trim(),
          bank_name: isAch ? formBankName.trim() : '',
          routing_number: isAch ? formRouting.trim() : '',
          name_on_bank: isAch ? formNameOnBank.trim() : '',
          bank_billing_address: isAch ? formBillAddr.trim() : '',
        });
        notify(res?.message || 'Payment method updated.', 'success');
      } else {
        const fields: Record<string, string> = {
          customer_pay_id: String(custId),
          modeofpayment: formMop,
          payment_terms: formTerms,
          status: formStatus,
          'cc_date[]': todayYmd(),
        };
        if (!isAch) {
          fields['ccnum[]'] = formCardNum.trim();
          fields['expiration[]'] = formExp.trim();
          fields['security_code[]'] = formCvv.trim();
          fields['card_name[]'] = formCardName.trim();
          fields['cc_billing_address[]'] = formBillAddr.trim();
        } else {
          fields['acc_num[]'] = formCardNum.trim();
          fields['bank_name[]'] = formBankName.trim();
          fields['routing_number[]'] = formRouting.trim();
          fields['ach_date[]'] = todayYmd();
          fields['name_on_bank[]'] = formNameOnBank.trim();
          fields['bank_billing_address[]'] = formBillAddr.trim();
        }
        const res = await paymentService.addPayment(fields);
        notify(res?.message || 'Payment method added.', 'success');
      }
      setFormOpen(false);
      await loadProfile();
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Failed to save payment method.', 'error');
    } finally {
      setFormBusy(false);
    }
  };

  const handleExportFormFromInputs = async () => {
    setExportBusy(true);
    try {
      await paymentService.exportAuthFormFromInput({
        customer_id: custId,
        customer_name: profile?.customer.customer_name || '',
        customer_no: profile?.customer.customer_no || '',
        customer_email: profile?.customer.customer_email || '',
        customer_phone: profile?.customer.customer_phone || '',
        customer_mop: formMop,
        payment_terms: formTerms,
        customer_cc_num: formCardNum.trim() || (editingPay?.customer_cc_last4 ? `**** **** **** ${editingPay.customer_cc_last4}` : ''),
        exp_ym: formExp.trim(),
        card_name: formCardName.trim(),
        bank_name: formBankName.trim(),
        routing_number: formRouting.trim(),
        name_on_bank: formNameOnBank.trim(),
        billing_address: formBillAddr.trim(),
      });
      notify('Authorization form PDF exported.', 'success');
    } catch (err: any) {
      notify(err?.message || 'Unable to export CC/ACH form.', 'error');
    } finally {
      setExportBusy(false);
    }
  };

  const handleDeletePayment = async (p: PaymentRow) => {
    if (!window.confirm(`Delete ${p.customer_mop} ending in ${p.customer_cc_last4 || '****'}?`)) {
      return;
    }
    try {
      const res = await paymentService.deletePayment(p.pay_id);
      notify(res?.message || 'Payment method deleted.', 'success');
      await loadProfile();
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Failed to delete payment method.', 'error');
    }
  };

  const handleReveal = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!revealPay) return;
    setRevealBusy(true);
    try {
      const res = await paymentService.reveal(revealPay.pay_id, revealPwd);
      if (res?.success || res?.status === 'success') {
        setRevealedData(res);
      } else {
        notify(res?.message || 'Invalid vault password.', 'error');
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Invalid vault password.', 'error');
    } finally {
      setRevealBusy(false);
    }
  };

  const openNotes = async (p: PaymentRow) => {
    setNotesPay(p);
    setNewNote('');
    setNotesList([]);
    setNotesLoading(true);
    try {
      const res = await paymentService.getNotes(p.pay_id);
      if (res?.success) {
        setNotesList(Array.isArray(res.notes) ? res.notes : []);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load notes.', 'error');
    } finally {
      setNotesLoading(false);
    }
  };

  const handleAddNote = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!notesPay || !newNote.trim()) return;
    setNoteBusy(true);
    try {
      await paymentService.addNote(notesPay.pay_id, newNote.trim());
      setNewNote('');
      const res = await paymentService.getNotes(notesPay.pay_id);
      setNotesList(Array.isArray(res?.notes) ? res.notes : []);
      notify('Payment note saved.', 'success');
    } catch (err: any) {
      notify(err?.message || 'Unable to save note.', 'error');
    } finally {
      setNoteBusy(false);
    }
  };

  const cust = profile?.customer;
  const summary = profile?.summary;
  const payments = profile?.payments || [];
  const openInvoices = profile?.open_invoices || [];

  return (
    <>
      {canModify && (
        <AppHeaderSlot>
          <div className="flex items-center gap-2">
            <Link to="/payments" className="cust-btn cust-btn--secondary cust-btn--sm">
              <ArrowLeft />
              <span>All Payments</span>
            </Link>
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
              <span>Lock</span>
            </button>
          </div>
        </AppHeaderSlot>
      )}

      <div className="cust-page pay-page">
        <div className="cust-inner">
          <header className="cust-header">
            <div className="cust-header__titles">
              <span className="cust-kicker">Payments / Customer Vault</span>
              <h1 className="cust-title">
                {loading ? 'Customer Payment Profile' : cust?.customer_name || `Customer #${custId}`}
              </h1>
              <p className="cust-subtitle">
                Saved CC &amp; ACH billing methods, manual authorizations, and audited charge history
              </p>
            </div>
            {canModify && (
              <div className="cust-header__actions">
                <button
                  type="button"
                  onClick={() => setImportOpen(true)}
                  className="cust-btn cust-btn--export"
                >
                  <Upload />
                  <span>Import CC/ACH</span>
                </button>
                <button
                  type="button"
                  onClick={openAddModal}
                  className="cust-btn cust-btn--primary"
                >
                  <Plus />
                  <span>Add Payment Method</span>
                </button>
              </div>
            )}
          </header>

          {/* Pharmacy Selector & Header Banner */}
          <section className="cust-card pay-cust-banner">
            <div className="p-5 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
              <div className="flex items-start gap-4 min-w-0">
                <span className="cust-avatar cust-avatar--0 w-12 h-12 text-base shrink-0">
                  {getInitials(cust?.customer_name || '')}
                </span>
                <div className="min-w-0">
                  <div className="flex flex-wrap items-center gap-2">
                    <h2 className="text-lg font-extrabold text-slate-900 dark:text-white truncate">
                      {loading ? 'Loading customer…' : cust?.customer_name || `Customer #${custId}`}
                    </h2>
                    {cust?.customer_no && (
                      <span className="pay-terms-chip">#{cust.customer_no}</span>
                    )}
                    {cust?.pharmacy_status && <StatusBadge status={cust.pharmacy_status} />}
                  </div>
                  <div className="mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600 dark:text-slate-300">
                    <span className="inline-flex items-center gap-1.5">
                      <Mail className="w-3.5 h-3.5 text-brand-500" />
                      <strong>Registered Email:</strong>{' '}
                      {cust?.customer_email ? (
                        <span className="text-emerald-700 dark:text-emerald-300 font-semibold">{cust.customer_email}</span>
                      ) : (
                        <span className="text-amber-600 dark:text-amber-400">No email on file</span>
                      )}
                    </span>
                    {cust?.customer_phone && (
                      <span className="inline-flex items-center gap-1.5">
                        <Phone className="w-3.5 h-3.5 text-slate-400" />
                        {cust.customer_phone}
                      </span>
                    )}
                    {(cust?.billing_address || cust?.shipping_address) && (
                      <span className="inline-flex items-center gap-1.5">
                        <MapPin className="w-3.5 h-3.5 text-slate-400" />
                        {cust.billing_address || cust.shipping_address}
                      </span>
                    )}
                  </div>
                </div>
              </div>

              <div className="flex flex-wrap items-center gap-2 shrink-0">
                <div className="min-w-[240px]">
                  <label htmlFor="pay-switch-pharmacy" className="cust-label">
                    Switch Pharmacy
                  </label>
                  <select
                    id="pay-switch-pharmacy"
                    value={custId || ''}
                    onChange={(e) => {
                      const nextId = Number(e.target.value || 0);
                      if (nextId > 0) navigate(`/payments/customer/${nextId}`);
                    }}
                    className="cust-select w-full"
                  >
                    {customers.length === 0 && cust && (
                      <option value={cust.customer_id}>{cust.customer_name}</option>
                    )}
                    {customers.map((c) => (
                      <option key={c.customer_id} value={c.customer_id}>
                        {c.customer_name} {c.customer_no ? `(#${c.customer_no})` : ''}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            </div>
          </section>

      {/* KPI Row */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-5">
        <div className="pay-mini-stat">
          <div className="flex items-center justify-between text-xs font-semibold text-slate-500">
            <span>Total Charged</span>
            <DollarSign className="w-4 h-4 text-emerald-500" />
          </div>
          <div className="mt-1.5 text-xl font-extrabold text-slate-900 dark:text-white">
            {fmtMoney(summary?.total_charged || 0)}
          </div>
          <div className="text-[11px] text-slate-500 mt-0.5">{summary?.charge_count || 0} recorded charge(s)</div>
        </div>

        <div className="pay-mini-stat">
          <div className="flex items-center justify-between text-xs font-semibold text-slate-500">
            <span>Open Invoice Balance</span>
            <Wallet className="w-4 h-4 text-amber-500" />
          </div>
          <div className="mt-1.5 text-xl font-extrabold text-slate-900 dark:text-white">
            {fmtMoney(summary?.open_balance || 0)}
          </div>
          <div className="text-[11px] text-slate-500 mt-0.5">
            {summary?.open_invoices_count || 0} open invoice(s)
          </div>
        </div>

        <div className="pay-mini-stat">
          <div className="flex items-center justify-between text-xs font-semibold text-slate-500">
            <span>Saved Payment Methods</span>
            <CreditCard className="w-4 h-4 text-brand-500" />
          </div>
          <div className="mt-1.5 text-xl font-extrabold text-slate-900 dark:text-white">
            {summary?.active_methods || 0} / {summary?.total_methods || 0}
          </div>
          <div className="text-[11px] text-slate-500 mt-0.5">Active / Total CC & ACH</div>
        </div>

        <div className="pay-mini-stat">
          <div className="flex items-center justify-between text-xs font-semibold text-slate-500">
            <span>Quick Action</span>
            <Send className="w-4 h-4 text-indigo-500" />
          </div>
          <div className="mt-2">
            <button
              type="button"
              onClick={() => {
                if (!selectedPayIdForAuth && payments[0]) {
                  setSelectedPayIdForAuth(payments[0].pay_id);
                }
                setTab('manual_auth');
              }}
              className="w-full cust-btn cust-btn--primary justify-center"
            >
              <Send className="w-3.5 h-3.5" /> Manual Authorization
            </button>
          </div>
        </div>
      </div>

      {/* Tabs */}
      <section className="cust-card cust-card--visible">
        <div className="pay-cust-tabs-bar">
          <div className="cust-tabs" role="tablist" aria-label="Customer payment workspace">
            <button
              type="button"
              role="tab"
              aria-selected={tab === 'methods'}
              onClick={() => setTab('methods')}
              className={`cust-tab ${tab === 'methods' ? 'cust-tab--active' : ''}`}
            >
              <CreditCard />
              <span>Saved CC / ACH</span>
              <span className="cust-tab__count">{payments.length}</span>
            </button>
            <button
              type="button"
              role="tab"
              aria-selected={tab === 'manual_auth'}
              onClick={() => setTab('manual_auth')}
              className={`cust-tab ${tab === 'manual_auth' ? 'cust-tab--active' : ''}`}
            >
              <Send />
              <span>Manual Authorization</span>
              <span className="cust-tab__count">{openInvoices.length}</span>
            </button>
            <button
              type="button"
              role="tab"
              aria-selected={tab === 'history'}
              onClick={() => setTab('history')}
              className={`cust-tab ${tab === 'history' ? 'cust-tab--active' : ''}`}
            >
              <History />
              <span>Charge History &amp; Audit Logs</span>
            </button>
          </div>
        </div>

        {/* Tab 1: Saved Methods */}
        {tab === 'methods' && (
          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>Method</th>
                  <th>Account / Cardholder</th>
                  <th>Last 4 / Bank</th>
                  <th>Exp / Routing</th>
                  <th>Terms</th>
                  <th>Status</th>
                  <th className="cust-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {loading && payments.length === 0 ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell">
                      <div className="cust-empty-box">Loading payment methods…</div>
                    </td>
                  </tr>
                ) : payments.length === 0 ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell">
                      <div className="cust-empty-box">No payment methods saved for this pharmacy yet.</div>
                    </td>
                  </tr>
                ) : (
                  payments.map((p) => {
                    const isAch = p.customer_mop === 'ACH';
                    const menuOpen = openMenuId === p.pay_id;
                    return (
                      <tr key={p.pay_id}>
                        <td>
                          <span className="inline-flex items-center gap-1.5 font-semibold text-xs">
                            {isAch ? (
                              <Landmark className="w-3.5 h-3.5 text-indigo-500" />
                            ) : (
                              <CreditCard className="w-3.5 h-3.5 text-brand-500" />
                            )}
                            {p.customer_mop}
                          </span>
                        </td>
                        <td>
                          <div className="font-semibold text-slate-900 dark:text-white text-xs">
                            {isAch ? p.name_on_bank || '—' : p.card_name || '—'}
                          </div>
                          {(p.cc_billing_address || p.bank_billing_address) && (
                            <div className="text-[11px] text-slate-500 truncate max-w-[240px]">
                              {p.cc_billing_address || p.bank_billing_address}
                            </div>
                          )}
                        </td>
                        <td className="font-mono text-xs">
                          {isAch ? (
                            <span>
                              {p.bank_name || 'Bank'} • ****{p.customer_cc_last4 || '0000'}
                            </span>
                          ) : (
                            <span>•••• {p.customer_cc_last4 || '0000'}</span>
                          )}
                        </td>
                        <td className="font-mono text-xs">
                          {isAch ? p.routing_number || '—' : p.expiration || p.exp_ym || '—'}
                        </td>
                        <td>
                          <span className="pay-terms-chip">{p.payment_terms || '—'}</span>
                        </td>
                        <td>
                          <StatusBadge status={p.customer_status} />
                        </td>
                        <td className="cust-right whitespace-nowrap">
                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => {
                                setSelectedPayIdForAuth(p.pay_id);
                                setTab('manual_auth');
                              }}
                              className="pay-charge-btn"
                              title="Charge with Manual Authorization"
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
                              }}
                              className="cust-icon-btn"
                              title="Reveal payment credentials"
                              aria-label="Reveal payment credentials"
                            >
                              <Eye />
                            </button>
                            <button
                              type="button"
                              onClick={() => openEditModal(p)}
                              className="cust-icon-btn cust-icon-btn--warning"
                              title="Edit payment method"
                              aria-label="Edit payment method"
                            >
                              <Pencil />
                            </button>
                            <div className="pay-more-wrap" data-pay-menu>
                              <button
                                type="button"
                                onClick={() => setOpenMenuId((prev) => (prev === p.pay_id ? null : p.pay_id))}
                                className="cust-icon-btn"
                                title="More actions"
                                aria-label="More payment method actions"
                                aria-expanded={menuOpen}
                                aria-haspopup="menu"
                              >
                                <MoreHorizontal />
                              </button>
                              {menuOpen && (
                                <div className="pay-action-menu" role="menu">
                                  <button
                                    type="button"
                                    role="menuitem"
                                    onClick={() => {
                                      setOpenMenuId(null);
                                      setHistoryPay(p);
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
        )}

        {/* Tab 2: Manual Authorization */}
        {tab === 'manual_auth' && cust && (
          <div className="p-5">
            <ManualAuthPanel
              customerId={cust.customer_id}
              customerName={cust.customer_name}
              customerEmail={cust.customer_email || ''}
              payments={payments}
              openInvoices={openInvoices}
              initialPayId={selectedPayIdForAuth || payments[0]?.pay_id || 0}
              showSubmitButton
              onSuccess={() => {
                loadProfile();
              }}
            />
          </div>
        )}

        {/* Tab 3: Charge History & Logs */}
        {tab === 'history' && cust && (
          <div className="p-5">
            <ChargeHistoryPanel
              customerId={cust.customer_id}
              customerEmail={cust.customer_email || ''}
            />
          </div>
        )}
      </section>

      {/* Add / Edit Payment Method Modal (includes Export CC/ACH Form PDF) */}
      <Modal
        open={formOpen}
        onClose={() => setFormOpen(false)}
        title={editingPay ? 'Edit Payment Method' : 'Add Payment Method'}
        size="lg"
        footer={
          <div className="w-full flex flex-wrap items-center justify-between gap-2">
            <button
              type="button"
              onClick={handleExportFormFromInputs}
              disabled={exportBusy}
              className="cust-btn cust-btn--secondary"
            >
              <FileDown className="w-4 h-4" />
              {exportBusy ? 'Generating PDF…' : 'Export CC/ACH Form PDF'}
            </button>
            <div className="flex items-center gap-2">
              <button type="button" onClick={() => setFormOpen(false)} className="cust-btn cust-btn--secondary">
                Cancel
              </button>
              <button type="submit" form="cust-pay-form" disabled={formBusy} className="cust-btn cust-btn--primary">
                <CheckCircle2 /> {formBusy ? 'Saving…' : editingPay ? 'Save Changes' : 'Save Payment Method'}
              </button>
            </div>
          </div>
        }
      >
        <form id="cust-pay-form" onSubmit={handleSaveMethod} className="space-y-4">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div>
              <label className="cust-label">Method of Payment</label>
              <select value={formMop} onChange={(e) => setFormMop(e.target.value)} className="cust-select w-full">
                <option value="CREDIT CARD">CREDIT CARD</option>
                <option value="ACH">ACH</option>
              </select>
            </div>
            <div>
              <label className="cust-label">Payment Terms</label>
              <select value={formTerms} onChange={(e) => setFormTerms(e.target.value)} className="cust-select w-full">
                <option value="CC">CC</option>
                <option value="ACH">ACH</option>
                <option value="NET 7">NET 7</option>
                <option value="NET 15">NET 15</option>
                <option value="NET 30">NET 30</option>
                <option value="NET 60">NET 60</option>
                <option value="COD">COD</option>
                <option value="PREPAID">PREPAID</option>
              </select>
            </div>
            <div>
              <label className="cust-label">Status</label>
              <select value={formStatus} onChange={(e) => setFormStatus(e.target.value)} className="cust-select w-full">
                <option value="AVAILABLE">AVAILABLE</option>
                <option value="EXPIRED">EXPIRED</option>
                <option value="DECLINED">DECLINED</option>
                <option value="INACTIVE">INACTIVE</option>
              </select>
            </div>
          </div>

          {formMop !== 'ACH' ? (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
              <div>
                <label className="cust-label">{editingPay ? 'New Card Number (leave blank to keep)' : 'Card Number *'}</label>
                <input
                  type="text"
                  value={formCardNum}
                  onChange={(e) => setFormCardNum(e.target.value)}
                  required={!editingPay}
                  placeholder={editingPay ? `•••• ${editingPay.customer_cc_last4 || ''}` : '4111 1111 1111 1111'}
                  className="cust-input w-full"
                />
              </div>
              <div>
                <label className="cust-label">Cardholder Name</label>
                <input
                  type="text"
                  value={formCardName}
                  onChange={(e) => setFormCardName(e.target.value)}
                  className="cust-input w-full"
                />
              </div>
              <div>
                <label className="cust-label">Expiration (YYYY-MM)</label>
                <input
                  type="month"
                  value={formExp}
                  onChange={(e) => setFormExp(e.target.value)}
                  className="cust-input w-full"
                />
              </div>
              <div>
                <label className="cust-label">{editingPay ? 'New CVV (optional)' : 'CVV / CVC *'}</label>
                <input
                  type="password"
                  value={formCvv}
                  onChange={(e) => setFormCvv(e.target.value)}
                  required={!editingPay}
                  maxLength={4}
                  placeholder="•••"
                  className="cust-input w-full"
                />
              </div>
            </div>
          ) : (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
              <div>
                <label className="cust-label">{editingPay ? 'New Account Number (leave blank to keep)' : 'Bank Account Number *'}</label>
                <input
                  type="text"
                  value={formCardNum}
                  onChange={(e) => setFormCardNum(e.target.value)}
                  required={!editingPay}
                  className="cust-input w-full"
                />
              </div>
              <div>
                <label className="cust-label">Routing Number</label>
                <input
                  type="text"
                  value={formRouting}
                  onChange={(e) => setFormRouting(e.target.value)}
                  className="cust-input w-full"
                />
              </div>
              <div>
                <label className="cust-label">Bank Name</label>
                <input
                  type="text"
                  value={formBankName}
                  onChange={(e) => setFormBankName(e.target.value)}
                  className="cust-input w-full"
                />
              </div>
              <div>
                <label className="cust-label">Name on Bank Account</label>
                <input
                  type="text"
                  value={formNameOnBank}
                  onChange={(e) => setFormNameOnBank(e.target.value)}
                  className="cust-input w-full"
                />
              </div>
            </div>
          )}

          <div>
            <label className="cust-label">Billing Address</label>
            <input
              type="text"
              value={formBillAddr}
              onChange={(e) => setFormBillAddr(e.target.value)}
              placeholder="Street, City, State, ZIP"
              className="cust-input w-full"
            />
          </div>
        </form>
      </Modal>

      {/* Reveal Modal */}
      <Modal
        open={Boolean(revealPay)}
        onClose={() => setRevealPay(null)}
        title={`Reveal Payment Vault — ${revealPay?.customer_mop || ''} •••• ${revealPay?.customer_cc_last4 || ''}`}
        size="md"
        footer={
          <button type="button" onClick={() => setRevealPay(null)} className="cust-btn cust-btn--secondary">
            Close
          </button>
        }
      >
        {!revealedData ? (
          <form onSubmit={handleReveal} className="space-y-4">
            <div className="p-3 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-xs text-amber-800 dark:text-amber-300 flex items-center gap-2">
              <ShieldCheck className="w-4 h-4 shrink-0" />
              Enter the card vault password to decrypt and log access.
            </div>
            <div>
              <label className="cust-label">Vault Password</label>
              <input
                type="password"
                value={revealPwd}
                onChange={(e) => setRevealPwd(e.target.value)}
                required
                autoFocus
                className="cust-input w-full"
              />
            </div>
            <div className="flex justify-end">
              <button type="submit" disabled={revealBusy} className="cust-btn cust-btn--primary">
                <Eye /> {revealBusy ? 'Decrypting…' : 'Decrypt Credentials'}
              </button>
            </div>
          </form>
        ) : (
          <div className="space-y-3 text-sm">
            <div className="grid grid-cols-2 gap-3 p-3.5 rounded-lg bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700">
              <div>
                <div className="text-[11px] text-slate-500">Number</div>
                <div className="font-mono font-bold text-slate-900 dark:text-white">
                  {revealedData.card || revealedData.card_number || revealedData.account_number || '—'}
                </div>
              </div>
              <div>
                <div className="text-[11px] text-slate-500">
                  {revealPay?.customer_mop === 'ACH' ? 'Routing' : 'Exp / CVV'}
                </div>
                <div className="font-mono font-bold text-slate-900 dark:text-white">
                  {revealPay?.customer_mop === 'ACH'
                    ? revealPay?.routing_number || '—'
                    : `${revealPay?.expiration || revealPay?.exp_ym || '—'} / ${revealedData.cvv || revealedData.security_code || '—'}`}
                </div>
              </div>
              <div className="col-span-2">
                <div className="text-[11px] text-slate-500">Name</div>
                <div className="font-semibold text-slate-800 dark:text-slate-100">
                  {revealPay?.card_name || revealPay?.name_on_bank || '—'}
                </div>
              </div>
              <div className="col-span-2">
                <div className="text-[11px] text-slate-500">Billing Address</div>
                <div className="text-xs text-slate-700 dark:text-slate-300">
                  {revealPay?.cc_billing_address || revealPay?.bank_billing_address || '—'}
                </div>
              </div>
            </div>
            <div className="flex justify-end">
              <a
                href={revealPay ? paymentService.exportAuthFormUrl(revealPay.pay_id, true) : '#'}
                target="_blank"
                rel="noreferrer"
                className="cust-btn cust-btn--secondary"
              >
                <Download className="w-4 h-4" /> Export Full CC/ACH Form PDF
              </a>
            </div>
          </div>
        )}
      </Modal>

      {/* Notes Modal */}
      <Modal
        open={Boolean(notesPay)}
        onClose={() => setNotesPay(null)}
        title={`Payment Notes — ${notesPay?.customer_mop || ''} •••• ${notesPay?.customer_cc_last4 || ''}`}
        size="md"
        footer={
          <button type="button" onClick={() => setNotesPay(null)} className="cust-btn cust-btn--secondary">
            Close
          </button>
        }
      >
        <div className="space-y-4">
          <form onSubmit={handleAddNote} className="flex gap-2">
            <input
              type="text"
              value={newNote}
              onChange={(e) => setNewNote(e.target.value)}
              placeholder="Add an internal payment note…"
              className="cust-input flex-1"
            />
            <button type="submit" disabled={noteBusy || !newNote.trim()} className="cust-btn cust-btn--primary">
              {noteBusy ? 'Saving…' : 'Add'}
            </button>
          </form>
          <div className="max-h-72 overflow-y-auto space-y-2 erp-scroll-thin">
            {notesLoading ? (
              <div className="text-xs text-slate-500 py-4 text-center">Loading notes…</div>
            ) : notesList.length === 0 ? (
              <div className="text-xs text-slate-500 py-4 text-center">No notes recorded yet.</div>
            ) : (
              notesList.map((n: any, idx: number) => (
                <div
                  key={n.notes_id || n.id || idx}
                  className="p-3 rounded-lg bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 text-xs"
                >
                  <div className="font-medium text-slate-800 dark:text-slate-100">{n.notes}</div>
                  <div className="text-[11px] text-slate-400 mt-1">
                    {n.created_by || 'System'} • {n.created_at || ''}
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      </Modal>

      {/* Card Charge History Modal */}
      {historyPay && cust && (
        <ChargeHistoryModal
          open={Boolean(historyPay)}
          onClose={() => setHistoryPay(null)}
          customerId={cust.customer_id}
          customerName={cust.customer_name}
          customerEmail={cust.customer_email || ''}
          payId={historyPay.pay_id}
          last4={historyPay.customer_cc_last4 || ''}
        />
      )}

      {/* Import CC/ACH Modal */}
      {cust && (
        <ImportPaymentModal
          open={importOpen}
          onClose={() => setImportOpen(false)}
          customers={customers.length > 0 ? customers : ([cust] as unknown as CustomerRow[])}
          defaultCustomerId={cust.customer_id}
          onImported={() => {
            loadProfile();
          }}
        />
      )}
        </div>
      </div>
    </>
  );
}

export function CustomerPaymentPage() {
  return (
    <PaymentSecurityGate>
      {({ lockVault, openChangeCode }) => (
        <CustomerPaymentPageInner lockVault={lockVault} openChangeCode={openChangeCode} />
      )}
    </PaymentSecurityGate>
  );
}
