import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import {
  ArrowLeft,
  CreditCard,
  DollarSign,
  Eye,
  FileDown,
  History,
  KeyRound,
  Landmark,
  Lock,
  Mail,
  MapPin,
  Pencil,
  Phone,
  Plus,
  Send,
  Upload,
  Wallet,
} from 'lucide-react';
import { erpService, paymentService } from '../../services';
import { fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { useVaultReveal } from '../../context/VaultRevealContext';
import { StatusBadge } from '../../components/StatusBadge';
import { AppHeaderSlot } from '../../components/AppShell';
import type { CustomerPaymentProfile, CustomerRow, PaymentRow } from '../../types';
import { PaymentSecurityGate, triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { ChargeHistoryPanel } from './ChargeHistoryPanel';
import { ImportPaymentModal } from './ImportPaymentModal';
import { ManualAuthPanel } from './ManualAuthModal';
import { getInitials, isExpirationInPast, parseExpirationMmYy } from './paymentHelpers';
import { CardValidationPill } from './components/CardValidationBadge';
import { PaymentMethodFormModal } from './components/PaymentMethodFormModal';
import { VaultPasswordModal } from './components/VaultPasswordModal';
import './payment.css';

type CustomerTab = 'methods' | 'manual_auth' | 'history';

function CustomerPaymentPageInner({
  lockVault,
  openChangeCode,
}: {
  lockVault: () => Promise<void>;
  openChangeCode: () => void;
}) {
  const { customerId } = useParams<{ customerId: string }>();
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const { user } = useAuth();
  const { notify } = useToast();
  const { setRevealed } = useVaultReveal();

  const custId = Number(customerId || 0);
  const canModify = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const [tab, setTab] = useState<CustomerTab>('methods');
  const [loading, setLoading] = useState(true);
  const [profile, setProfile] = useState<CustomerPaymentProfile | null>(null);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);
  const [selectedPayIdForAuth, setSelectedPayIdForAuth] = useState<number>(0);

  // Add / Edit, Import, and Vault Password modals
  const [formOpen, setFormOpen] = useState(false);
  const [importOpen, setImportOpen] = useState(false);
  const [editingPay, setEditingPay] = useState<PaymentRow | null>(null);
  const [vaultPromptPay, setVaultPromptPay] = useState<PaymentRow | null>(null);

  useEffect(() => {
    if (searchParams.get('action') === 'import') {
      if (canModify) {
        setImportOpen(true);
      }
      const next = new URLSearchParams(searchParams);
      next.delete('action');
      setSearchParams(next, { replace: true });
    }
  }, [searchParams, canModify, setSearchParams]);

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
    setFormOpen(true);
  };

  const openEditModal = (p: PaymentRow) => {
    setEditingPay(p);
    setFormOpen(true);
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
            <Link
              to={custId ? `/customers?customer_id=${custId}` : '/customers'}
              className="cust-btn cust-btn--secondary cust-btn--sm"
              title="Return to Customers directory"
            >
              <ArrowLeft />
              <span>Back to Customer</span>
            </Link>
            <Link to="/trackers?tab=cards" className="cust-btn cust-btn--secondary cust-btn--sm">
              <ArrowLeft />
              <span>All Credit Cards</span>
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
              <span className="cust-kicker">Credit Cards / Customer Vault</span>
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
                  className="cust-btn cust-btn--secondary"
                >
                  <Upload />
                  <span>Import ACH/CC</span>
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
      <ImportPaymentModal
        open={importOpen}
        onClose={() => setImportOpen(false)}
        customers={customers}
        defaultCustomerId={custId}
        onImported={loadProfile}
      />
      <VaultPasswordModal
        pay={vaultPromptPay}
        onClose={() => setVaultPromptPay(null)}
        onVerified={(verifiedPay, revealed) => {
          setVaultPromptPay(null);
          setRevealed(verifiedPay.pay_id, revealed);
          navigate(`/payments/vault/${verifiedPay.pay_id}`);
        }}
      />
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
                    const parsedExp = !isAch ? parseExpirationMmYy(p.exp_ym || p.expiration || '') : null;
                    const expiredCard = Boolean(parsedExp && isExpirationInPast(parsedExp.year, parsedExp.month));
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
                            <div className="flex flex-col items-start gap-1">
                              <span>•••• {p.customer_cc_last4 || '0000'}</span>
                              <CardValidationPill
                                brand={p.card_brand}
                                isValid={p.card_is_valid}
                                isTest={p.card_is_test}
                                riskLevel={p.card_risk_level}
                              />
                            </div>
                          )}
                        </td>
                        <td className="font-mono text-xs">
                          {isAch ? (
                            p.routing_number || '—'
                          ) : (
                            <span className={expiredCard ? 'text-rose-600 dark:text-rose-400 font-semibold' : ''}>
                              {p.expiration || p.exp_ym || '—'}
                              {expiredCard ? ' · EXPIRED' : ''}
                            </span>
                          )}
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
                              onClick={() => setVaultPromptPay(p)}
                              className="cust-icon-btn"
                              title="Open restricted payment vault"
                              aria-label="Open restricted payment vault"
                            >
                              <Eye />
                            </button>
                            <button
                              type="button"
                              onClick={async () => {
                                try {
                                  await paymentService.exportAuthFormPdf({ pay_id: p.pay_id });
                                } catch (err: any) {
                                  notify(err?.message || 'Failed to export authorization form.', 'error');
                                }
                              }}
                              className="cust-icon-btn"
                              title="Export Auth Form PDF"
                              aria-label="Export Auth Form PDF"
                            >
                              <FileDown />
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

      <PaymentMethodFormModal
        open={formOpen}
        editingPay={editingPay}
        fixedCustomer={
          cust
            ? {
                customer_id: cust.customer_id,
                customer_name: cust.customer_name,
                customer_no: cust.customer_no,
                customer_email: cust.customer_email || '',
                customer_phone: cust.customer_phone || '',
                defaultTerms: cust.payment_terms_label || 'NET 30',
                defaultBillingAddress: cust.billing_address || cust.shipping_address || '',
                defaultShippingAddress: cust.shipping_address || '',
              }
            : null
        }
        onClose={() => setFormOpen(false)}
        onSaved={loadProfile}
      />
      <ImportPaymentModal
        open={importOpen}
        onClose={() => setImportOpen(false)}
        customers={customers}
        defaultCustomerId={custId}
        onImported={loadProfile}
      />
      <VaultPasswordModal
        pay={vaultPromptPay}
        onClose={() => setVaultPromptPay(null)}
        onVerified={(verifiedPay, revealed) => {
          setVaultPromptPay(null);
          setRevealed(verifiedPay.pay_id, revealed);
          navigate(`/payments/vault/${verifiedPay.pay_id}`);
        }}
      />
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
