import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
  AlertTriangle,
  ArrowLeft,
  Building2,
  Calendar,
  Check,
  Copy,
  CreditCard,
  Download,
  Eye,
  EyeOff,
  FileText,
  KeyRound,
  Landmark,
  Lock,
  ShieldAlert,
  ShieldCheck,
  Upload,
  User,
  UserCheck,
} from 'lucide-react';
import { paymentService } from '../../services';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { useVaultReveal } from '../../context/VaultRevealContext';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';
import { AppHeaderSlot } from '../../components/AppShell';
import type { CardValidationResult, PaymentRow } from '../../types';
import { PaymentSecurityGate, triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { ChargeHistoryPanel } from './ChargeHistoryPanel';
import { CardValidationCard } from './components/CardValidationBadge';
import { getInitials, getMopMeta, isExpirationInPast, parseExpirationMmYy, paymentRowToValidationPreview } from './paymentHelpers';
import { VaultPasswordModal, type RevealedCredentials } from './components/VaultPasswordModal';
import './payment.css';

type VaultTab = 'credentials' | 'charges' | 'audit';

function PaymentVaultPageInner({
  lockVault,
  openChangeCode,
}: {
  lockVault: () => Promise<void>;
  openChangeCode: () => void;
}) {
  const { payId } = useParams<{ payId: string }>();
  const navigate = useNavigate();
  const { user } = useAuth();
  const { notify } = useToast();
  const { getRevealed, setRevealed, clearRevealed } = useVaultReveal();

  const numericPayId = Number(payId || 0);
  const canModify = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const [tab, setTab] = useState<VaultTab>('credentials');
  const [loading, setLoading] = useState(true);
  const [pay, setPay] = useState<PaymentRow | null>(null);
  const [notFound, setNotFound] = useState(false);
  const [revealedData, setRevealedData] = useState<RevealedCredentials | null>(() => getRevealed(numericPayId));
  const [copiedField, setCopiedField] = useState<string | null>(null);
  const [validatingCard, setValidatingCard] = useState(false);
  const [liveValidation, setLiveValidation] = useState<CardValidationResult | null>(null);
  const [exportFullOpen, setExportFullOpen] = useState(false);
  const [exportPwd, setExportPwd] = useState('');
  const [showExportPwd, setShowExportPwd] = useState(false);
  const [exportBusy, setExportBusy] = useState(false);
  const exportFormId = useId();
  const exportPwdId = useId();
  const clipboardClearTimerRef = useRef<number | null>(null);

  const loadMethod = useCallback(async () => {
    if (!numericPayId) {
      setNotFound(true);
      setLoading(false);
      return;
    }
    setLoading(true);
    setNotFound(false);
    try {
      const res = await paymentService.getMethodDetail(numericPayId);
      if (res?.success && res.data) {
        setPay(res.data);
        setLiveValidation(
          String(res.data.customer_mop || '').toUpperCase() === 'CREDIT CARD'
            ? paymentRowToValidationPreview(res.data)
            : null
        );
      } else {
        setNotFound(true);
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      if (err?.status === 404) {
        setNotFound(true);
      } else {
        notify(err?.message || 'Unable to load payment vault record.', 'error');
      }
    } finally {
      setLoading(false);
    }
  }, [numericPayId, notify]);

  useEffect(() => {
    setTab('credentials');
    setRevealedData(getRevealed(numericPayId));
    loadMethod();
  }, [loadMethod, numericPayId, getRevealed]);

  useEffect(() => () => {
    if (clipboardClearTimerRef.current !== null) {
      window.clearTimeout(clipboardClearTimerRef.current);
      clipboardClearTimerRef.current = null;
    }
  }, []);

  const handleLockCredentials = () => {
    clearRevealed(numericPayId);
    setRevealedData(null);
    navigate('/trackers?tab=cards', { replace: true });
  };

  const handleCopy = async (label: string, value: string) => {
    if (!value || value === '—') return;
    try {
      await navigator.clipboard.writeText(value);
      setCopiedField(label);
      notify(`${label} copied to clipboard (will clear in 20s).`, 'info');
      window.setTimeout(() => setCopiedField((prev) => (prev === label ? null : prev)), 1800);
      if (clipboardClearTimerRef.current !== null) {
        window.clearTimeout(clipboardClearTimerRef.current);
      }
      clipboardClearTimerRef.current = window.setTimeout(() => {
        navigator.clipboard?.writeText?.('').catch(() => {});
        clipboardClearTimerRef.current = null;
      }, 20000);
    } catch {
      notify('Unable to copy to clipboard.', 'error');
    }
  };

  const handleExportFullPdf = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!pay || !exportPwd) return;
    setExportBusy(true);
    try {
      await paymentService.exportAuthFormPdf({
        pay_id: pay.pay_id,
        include_full: true,
        cc_password: exportPwd,
      });
      setExportPwd('');
      setShowExportPwd(false);
      setExportFullOpen(false);
      notify('Full CC/ACH authorization form exported.', 'success');
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Unable to export unmasked PDF.', 'error');
    } finally {
      setExportBusy(false);
    }
  };

  const rawRevealedNumber =
    revealedData?.card ||
    revealedData?.card_number ||
    revealedData?.account_number ||
    revealedData?.decrypted_value ||
    '';
  const hasStoredNumber = Boolean(rawRevealedNumber && rawRevealedNumber !== 'Verified');
  const revealedNumber = hasStoredNumber ? rawRevealedNumber : 'Not stored (Legacy record)';
  const isAch = String(pay?.customer_mop || '').toUpperCase() !== 'CREDIT CARD';
  const parsedCardExp = !isAch ? parseExpirationMmYy(pay?.exp_ym || pay?.expiration || '') : null;
  const isExpiredCard = Boolean(parsedCardExp && isExpirationInPast(parsedCardExp.year, parsedCardExp.month));
  const cardStatusDisplay = isExpiredCard
    ? `${pay?.customer_status || 'AVAILABLE'} · EXPIRED`
    : (pay?.customer_status || 'AVAILABLE');
  const mopMeta = getMopMeta(pay?.customer_mop);

  const handleValidateVaultCard = async () => {
    if (!pay || isAch) return;
    setValidatingCard(true);
    try {
      const res = await paymentService.validateCard({
        pay_id: pay.pay_id,
        force_refresh: true,
      });
      if (res?.success && res.data) {
        setLiveValidation(res.data);
        if (!res.data.is_valid) {
          notify(res.data.error || 'Card failed validation.', 'error');
        } else if (res.data.expired || res.data.expiry_valid === false) {
          notify('Card number is valid, but expiration is expired or invalid.', 'warning');
        } else if (res.data.is_test_card) {
          notify(`${res.data.brand || 'Card'} validated (Test card detected).`, 'warning');
        } else {
          notify(`${res.data.brand || 'Card'} validated successfully.`, 'success');
        }
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Unable to validate card.', 'error');
    } finally {
      setValidatingCard(false);
    }
  };

  return (
    <>
      {canModify && (
        <AppHeaderSlot>
          <div className="flex items-center gap-2">
            {pay && (
              <Link
                to={`/payments/customer/${pay.customer_id}`}
                className="cust-btn cust-btn--secondary cust-btn--sm"
              >
                <Building2 />
                <span>Customer Vault</span>
              </Link>
            )}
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
              <span className="cust-kicker">Restricted Payment Vault · Method #{numericPayId}</span>
              <h1 className="cust-title">
                {loading
                  ? 'Loading Payment Vault...'
                  : pay
                    ? `Payment Vault — ${pay.customer_name}`
                    : 'Payment Method Not Found'}
              </h1>
              <p className="cust-subtitle">
                Audited in sensitive_access_logs &amp; log_entries · Scoped exclusively to this payment method
              </p>
            </div>
            <div className="cust-header__actions">
              {pay?.customer_id ? (
                <Link to={`/customers?customer_id=${pay.customer_id}`} className="cust-btn cust-btn--secondary">
                  <Building2 />
                  <span>Back to Customer</span>
                </Link>
              ) : null}
              <Link to="/trackers?tab=cards" className="cust-btn cust-btn--secondary">
                <ArrowLeft />
                <span>Back to Credit Cards</span>
              </Link>
              {pay && revealedData && (
                <button
                  type="button"
                  onClick={() => {
                    setExportPwd('');
                    setShowExportPwd(false);
                    setExportFullOpen(true);
                  }}
                  className="cust-btn cust-btn--primary"
                >
                  <Download />
                  <span>Export Full CC/ACH Form PDF</span>
                </button>
              )}
            </div>
          </header>

          {loading ? (
            <section className="cust-card">
              <div className="cust-card-body">
                <div className="cust-empty-box">Loading restricted payment method vault...</div>
              </div>
            </section>
          ) : notFound || !pay ? (
            <section className="cust-card">
              <div className="cust-card-body">
                <div className="cust-empty-box space-y-3">
                  <p>Payment method #{numericPayId} could not be found or is no longer available.</p>
                  <Link to="/trackers?tab=cards" className="cust-btn cust-btn--primary">
                    <ArrowLeft />
                    <span>Back to Credit Cards</span>
                  </Link>
                </div>
              </div>
            </section>
          ) : !revealedData ? (
            <>
              <section className="cust-card">
                <div className="cust-card-body">
                  <div className="cust-empty-box space-y-3">
                    <ShieldAlert className="w-8 h-8 text-indigo-500 mx-auto" />
                    <p className="font-semibold text-slate-800 dark:text-slate-100">
                      Vault password verification required to access this restricted payment method.
                    </p>
                    <Link to="/trackers?tab=cards" className="cust-btn cust-btn--secondary">
                      <ArrowLeft />
                      <span>Back to Credit Cards</span>
                    </Link>
                  </div>
                </div>
              </section>
              <VaultPasswordModal
                pay={pay}
                onClose={() => navigate('/trackers?tab=cards', { replace: true })}
                onVerified={(_verifiedPay, revealed) => {
                  setRevealed(numericPayId, revealed);
                  setRevealedData(revealed);
                }}
              />
            </>
          ) : (
            <>
              {/* Method Overview Banner */}
              <section className="cust-card pay-cust-banner pay-vault-banner">
                <div className="cust-card-body">
                  <div className="pay-vault-banner__top">
                    <div className="flex items-center gap-4 min-w-0">
                      <div className="pay-vault-avatar-wrap">
                        <div className="cust-avatar pay-vault-avatar">{getInitials(pay.customer_name)}</div>
                        <span className="pay-vault-avatar-shield" title="Vault Verified">
                          <ShieldCheck className="w-3 h-3" />
                        </span>
                      </div>
                      <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                          <h2 className="text-xl font-extrabold tracking-tight text-slate-900 dark:text-white truncate">
                            {pay.customer_name}
                          </h2>
                          {pay.customer_no && (
                            <span className="cust-no-chip cust-mono">{pay.customer_no}</span>
                          )}
                          <span className={`pay-mop-pill pay-mop-pill--${mopMeta.variant}`}>
                            <span className="pay-mop-icon">{mopMeta.icon}</span>
                            <span>{pay.customer_mop || 'METHOD'}</span>
                          </span>
                          <span className="pay-vault-last4-chip cust-mono">
                            •••• {pay.customer_cc_last4 || 'XXXX'}
                          </span>
                          <StatusBadge status={pay.customer_status} />
                        </div>
                      </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2 text-xs text-slate-500 dark:text-slate-400 shrink-0">
                      <span className="pay-vault-security-pill">
                        <Lock className="w-3 h-3" />
                        <span>PCI Scoped · Vault Unlocked</span>
                      </span>
                      <span className="text-slate-300 dark:text-slate-600">•</span>
                      <span className="font-medium">Method #{pay.pay_id}</span>
                    </div>
                  </div>

                  <div className="pay-vault-meta-grid">
                    <div className="pay-vault-meta-item">
                      <span className="pay-vault-meta-icon">
                        <FileText className="w-3.5 h-3.5" />
                      </span>
                      <div className="min-w-0">
                        <div className="pay-vault-meta-label">Payment Terms</div>
                        <div className="pay-vault-meta-value">{pay.payment_terms || 'NET 30'}</div>
                      </div>
                    </div>
                    <div className="pay-vault-meta-item">
                      <span className="pay-vault-meta-icon">
                        {isAch ? <Landmark className="w-3.5 h-3.5" /> : <User className="w-3.5 h-3.5" />}
                      </span>
                      <div className="min-w-0">
                        <div className="pay-vault-meta-label">{isAch ? 'Bank / Account' : 'Cardholder'}</div>
                        <div className="pay-vault-meta-value truncate">
                          {pay.card_name || pay.name_on_bank || pay.bank_name || '—'}
                        </div>
                      </div>
                    </div>
                    <div className="pay-vault-meta-item">
                      <span className="pay-vault-meta-icon">
                        <Calendar className="w-3.5 h-3.5" />
                      </span>
                      <div className="min-w-0">
                        <div className="pay-vault-meta-label">{isAch ? 'Routing #' : 'Expiration'}</div>
                        <div className="pay-vault-meta-value cust-mono">
                          {isAch ? (pay.routing_number || '—') : (pay.expiration || pay.exp_ym || '—')}
                        </div>
                      </div>
                    </div>
                    <div className="pay-vault-meta-item">
                      <span className="pay-vault-meta-icon">
                        <UserCheck className="w-3.5 h-3.5" />
                      </span>
                      <div className="min-w-0">
                        <div className="pay-vault-meta-label">Last Processed By</div>
                        <div className="pay-vault-meta-value truncate">{pay.processed_by || '—'}</div>
                      </div>
                    </div>
                  </div>
                </div>
              </section>

              {/* Main Vault Workspace Card */}
              <section className="cust-card">
                <div className="pay-cust-tabs-bar flex flex-wrap items-center justify-between gap-2">
                  <div className="cust-tabs">
                    <button
                      type="button"
                      onClick={() => setTab('credentials')}
                      className={`cust-tab ${tab === 'credentials' ? 'cust-tab--active' : ''}`}
                    >
                      <ShieldCheck className="w-4 h-4" />
                      <span>Credentials</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => setTab('charges')}
                      className={`cust-tab ${tab === 'charges' ? 'cust-tab--active' : ''}`}
                    >
                      <CreditCard className="w-4 h-4" />
                      <span>Card Charges</span>
                    </button>
                    <button
                      type="button"
                      onClick={() => setTab('audit')}
                      className={`cust-tab ${tab === 'audit' ? 'cust-tab--active' : ''}`}
                    >
                      <ShieldAlert className="w-4 h-4" />
                      <span>Audit Logs</span>
                    </button>
                  </div>
                  {canModify && pay.customer_id ? (
                    <Link
                      to={`/payments/customer/${pay.customer_id}?action=import`}
                      className="cust-btn cust-btn--secondary cust-btn--sm"
                      title="Import another ACH/CC form for this customer"
                    >
                      <Upload />
                      <span>Import ACH/CC Form</span>
                    </Link>
                  ) : null}
                </div>

                <div className="cust-card-body">
                  {/* Tab 1: Credentials */}
                  {tab === 'credentials' && (
                    <div className="space-y-5">
                      <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-stretch">
                        {/* Left: Visual Payment Card / Bank Vault Preview */}
                        <div className="lg:col-span-5">
                          <div
                            className={`h-full rounded-2xl p-6 text-white shadow-lg flex flex-col justify-between min-h-[210px] ${
                              isAch
                                ? 'bg-gradient-to-br from-emerald-800 via-teal-800 to-slate-900'
                                : 'bg-gradient-to-br from-slate-900 via-indigo-950 to-slate-900'
                            }`}
                          >
                            <div className="flex items-center justify-between gap-2">
                              <span className="inline-flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-white/85">
                                {isAch ? <Landmark className="w-4 h-4" /> : <CreditCard className="w-4 h-4" />}
                                <span>{pay.customer_mop || (isAch ? 'ACH' : 'CREDIT CARD')}</span>
                              </span>
                              <div className="flex items-center gap-1.5 flex-wrap justify-end">
                                <span
                                  className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-bold uppercase tracking-wide ${
                                    isExpiredCard || String(pay.customer_status || '').toUpperCase() !== 'AVAILABLE'
                                      ? 'bg-amber-400/25 text-amber-200 border border-amber-300/30'
                                      : 'bg-emerald-400/20 text-emerald-200 border border-emerald-300/30'
                                  }`}
                                >
                                  {cardStatusDisplay}
                                </span>
                                <span className="inline-flex items-center gap-1 rounded-full bg-white/15 px-2.5 py-0.5 text-[11px] font-semibold text-white">
                                  <ShieldCheck className="w-3.5 h-3.5 text-emerald-300" />
                                  Decrypted
                                </span>
                              </div>
                            </div>

                            <div className="my-5">
                              <div className="text-[11px] uppercase tracking-widest text-white/60 mb-1.5">
                                {isAch ? 'Account Number' : 'Card Number'}
                              </div>
                              <div className="flex items-center justify-between gap-3">
                                <span className="cust-mono text-xl sm:text-2xl font-bold tracking-wider break-all">
                                  {hasStoredNumber && !isAch && /^\d{12,19}$/.test(revealedNumber)
                                    ? revealedNumber.replace(/(\d{4})(?=\d)/g, '$1 ')
                                    : revealedNumber}
                                </span>
                                {hasStoredNumber && (
                                  <button
                                    type="button"
                                    onClick={() =>
                                      handleCopy(isAch ? 'Account number' : 'Card number', revealedNumber)
                                    }
                                    className="shrink-0 inline-flex items-center gap-1.5 rounded-lg bg-white/15 hover:bg-white/25 px-2.5 py-1.5 text-xs font-semibold text-white transition"
                                    title="Copy number"
                                  >
                                    {copiedField === (isAch ? 'Account number' : 'Card number') ? (
                                      <>
                                        <Check className="w-3.5 h-3.5 text-emerald-300" />
                                        <span>Copied</span>
                                      </>
                                    ) : (
                                      <>
                                        <Copy className="w-3.5 h-3.5" />
                                        <span>Copy</span>
                                      </>
                                    )}
                                  </button>
                                )}
                              </div>
                            </div>

                            <div className="flex items-end justify-between gap-4 pt-3 border-t border-white/15 text-xs">
                              <div className="min-w-0">
                                <div className="text-[10px] uppercase tracking-wider text-white/60">
                                  {isAch ? 'Name on Account' : 'Cardholder Name'}
                                </div>
                                <div className="font-semibold text-sm truncate mt-0.5">
                                  {pay.card_name || pay.name_on_bank || pay.customer_name || '—'}
                                </div>
                              </div>
                              <div className="text-right shrink-0">
                                <div className="text-[10px] uppercase tracking-wider text-white/60">
                                  {isAch ? 'Routing #' : 'Expires'}
                                </div>
                                <div className="cust-mono font-semibold text-sm mt-0.5">
                                  {isAch
                                    ? pay.routing_number || '—'
                                    : pay.expiration || pay.exp_ym || '—'}
                                </div>
                              </div>
                            </div>
                          </div>
                        </div>

                        {/* Right: Structured Credential Fields */}
                        <div className="lg:col-span-7 grid grid-cols-1 sm:grid-cols-2 gap-3">
                          <div className="rounded-xl border border-slate-200/90 dark:border-slate-700/70 bg-white dark:bg-slate-900/60 p-3.5 flex flex-col justify-between">
                            <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                              {isAch ? 'Account #' : 'Card / Account #'}
                            </span>
                            <div className="mt-1.5 flex items-center justify-between gap-2">
                              <span className="cust-mono text-sm font-bold text-slate-900 dark:text-white break-all">
                                {revealedNumber}
                              </span>
                              <button
                                type="button"
                                onClick={() => handleCopy('Number', revealedNumber)}
                                className="cust-icon-btn shrink-0"
                                title="Copy number"
                                aria-label="Copy number"
                              >
                                {copiedField === 'Number' ? <Check /> : <Copy />}
                              </button>
                            </div>
                          </div>

                          {isAch ? (
                            <div className="rounded-xl border border-slate-200/90 dark:border-slate-700/70 bg-white dark:bg-slate-900/60 p-3.5 flex flex-col justify-between">
                              <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                Routing #
                              </span>
                              <div className="mt-1.5 flex items-center justify-between gap-2">
                                <span className="cust-mono text-sm font-bold text-slate-900 dark:text-white">
                                  {pay.routing_number || '—'}
                                </span>
                                {pay.routing_number && (
                                  <button
                                    type="button"
                                    onClick={() => handleCopy('Routing number', pay.routing_number || '')}
                                    className="cust-icon-btn shrink-0"
                                    title="Copy routing number"
                                    aria-label="Copy routing number"
                                  >
                                    {copiedField === 'Routing number' ? <Check /> : <Copy />}
                                  </button>
                                )}
                              </div>
                            </div>
                          ) : (
                            <div className="rounded-xl border border-slate-200/90 dark:border-slate-700/70 bg-white dark:bg-slate-900/60 p-3.5 flex flex-col justify-between">
                              <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                Expiration
                              </span>
                              <span className="mt-1.5 cust-mono text-sm font-bold text-slate-900 dark:text-white">
                                {pay.expiration || pay.exp_ym || '—'}
                              </span>
                            </div>
                          )}

                          <div className="rounded-xl border border-slate-200/90 dark:border-slate-700/70 bg-white dark:bg-slate-900/60 p-3.5 flex flex-col justify-between">
                            <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                              Name on {isAch ? 'Account' : 'Card'}
                            </span>
                            <span className="mt-1.5 text-sm font-bold text-slate-900 dark:text-white">
                              {pay.card_name || pay.name_on_bank || '—'}
                            </span>
                          </div>

                          <div className="rounded-xl border border-slate-200/90 dark:border-slate-700/70 bg-white dark:bg-slate-900/60 p-3.5 flex flex-col justify-between">
                            <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                              Payment Terms
                            </span>
                            <span className="mt-1.5 text-sm font-bold text-slate-900 dark:text-white">
                              {pay.payment_terms || 'NET 30'}
                            </span>
                          </div>

                          {pay.bank_name && (
                            <div className="rounded-xl border border-slate-200/90 dark:border-slate-700/70 bg-white dark:bg-slate-900/60 p-3.5 sm:col-span-2 flex flex-col justify-between">
                              <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                                Bank Name
                              </span>
                              <span className="mt-1.5 text-sm font-bold text-slate-900 dark:text-white">
                                {pay.bank_name}
                              </span>
                            </div>
                          )}

                          <div className="rounded-xl border border-slate-200/90 dark:border-slate-700/70 bg-white dark:bg-slate-900/60 p-3.5 sm:col-span-2 flex flex-col justify-between">
                            <span className="text-[11px] font-semibold uppercase tracking-wider text-slate-500 dark:text-slate-400">
                              Billing Address
                            </span>
                            <span className="mt-1.5 text-sm font-semibold text-slate-900 dark:text-white">
                              {pay.cc_billing_address || pay.bank_billing_address || '—'}
                            </span>
                          </div>
                        </div>
                      </div>

                      {!isAch && (
                        <div className="space-y-2">
                          {liveValidation || validatingCard ? (
                            <CardValidationCard
                              result={liveValidation}
                              loading={validatingCard}
                              onRevalidate={hasStoredNumber ? handleValidateVaultCard : undefined}
                              revalidateLabel="Re-validate Card"
                            />
                          ) : (
                            hasStoredNumber && (
                              <div className="rounded-xl border border-slate-200 dark:border-slate-700 bg-slate-50/70 dark:bg-slate-900/40 px-4 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                                <span className="text-slate-600 dark:text-slate-300">
                                  Card Validator check has not been recorded for this card yet.
                                </span>
                                <button
                                  type="button"
                                  onClick={handleValidateVaultCard}
                                  disabled={validatingCard}
                                  className="cust-btn cust-btn--secondary cust-btn--sm"
                                >
                                  <ShieldCheck />
                                  <span>Run Card Validator</span>
                                </button>
                              </div>
                            )
                          )}
                        </div>
                      )}

                      <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                        <div className="cust-warning-banner flex-1 min-w-[260px]">
                          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
                          <span>
                            CVV/CVC is never stored in the vault per PCI compliance. Clear &amp; close this vault when finished.
                          </span>
                        </div>
                        <button
                          type="button"
                          onClick={handleLockCredentials}
                          className="cust-btn cust-btn--primary shrink-0"
                        >
                          <Lock /> Close &amp; Clear Credentials
                        </button>
                      </div>
                    </div>
                  )}

                  {/* Tab 2: Card Charges (Dedicated) */}
                  {tab === 'charges' && (
                    <ChargeHistoryPanel
                      key={`${pay.pay_id}-charges`}
                      customerId={pay.customer_id}
                      payId={pay.pay_id}
                      last4={pay.customer_cc_last4 || ''}
                      customerEmail={pay.customer_email || ''}
                      mode="charges_only"
                    />
                  )}

                  {/* Tab 3: Audit Logs */}
                  {tab === 'audit' && (
                    <ChargeHistoryPanel
                      key={`${pay.pay_id}-logs`}
                      customerId={pay.customer_id}
                      payId={pay.pay_id}
                      last4={pay.customer_cc_last4 || ''}
                      customerEmail={pay.customer_email || ''}
                      mode="logs_only"
                    />
                  )}
                </div>
              </section>
            </>
          )}
        </div>
      </div>

      <Modal
        open={exportFullOpen}
        onClose={() => {
          if (!exportBusy) {
            setExportPwd('');
            setShowExportPwd(false);
            setExportFullOpen(false);
          }
        }}
        title="Verify Card Password to Export Full PDF"
        subtitle="Audited unmasked CC/ACH authorization export"
        icon={<ShieldCheck />}
        tone="indigo"
        size="sm"
        footer={
          <>
            <button
              type="button"
              onClick={() => {
                setExportPwd('');
                setShowExportPwd(false);
                setExportFullOpen(false);
              }}
              disabled={exportBusy}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="submit"
              form={exportFormId}
              disabled={exportBusy || !exportPwd}
              className="cust-btn cust-btn--primary"
            >
              <Download /> {exportBusy ? 'Exporting...' : 'Verify & Export PDF'}
            </button>
          </>
        }
      >
        <form id={exportFormId} onSubmit={handleExportFullPdf} className="space-y-4">
          <div className="cust-warning-banner">
            <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
            <span>
              Re-enter this card&rsquo;s vault password to export the unmasked authorization form PDF. This download is logged.
            </span>
          </div>
          <div className="cust-modal-panel !mt-0">
            <label className="cust-label" htmlFor={exportPwdId}>
              Vault Password <span className="cust-req">*</span>
            </label>
            <div className="usr-pw-wrap">
              <input
                id={exportPwdId}
                type={showExportPwd ? 'text' : 'password'}
                required
                value={exportPwd}
                onChange={(e) => setExportPwd(e.target.value)}
                placeholder="Enter card vault password"
                className="cust-input"
                autoFocus
              />
              <button
                type="button"
                onClick={() => setShowExportPwd((v) => !v)}
                className="usr-pw-eye"
                aria-label={showExportPwd ? 'Hide password' : 'Show password'}
              >
                {showExportPwd ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
              </button>
            </div>
          </div>
        </form>
      </Modal>
    </>
  );
}

export function PaymentVaultPage() {
  return (
    <PaymentSecurityGate>
      {({ lockVault, openChangeCode }) => (
        <PaymentVaultPageInner lockVault={lockVault} openChangeCode={openChangeCode} />
      )}
    </PaymentSecurityGate>
  );
}
