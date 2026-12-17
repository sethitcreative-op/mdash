import { useCallback, useEffect, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';
import {
  AlertTriangle,
  ArrowLeft,
  Building2,
  Calendar,
  Check,
  CheckCircle2,
  Copy,
  CreditCard,
  Download,
  FileSpreadsheet,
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
import { erpService, paymentService } from '../../services';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { StatusBadge } from '../../components/StatusBadge';
import { AppHeaderSlot } from '../../components/AppShell';
import type { CustomerRow, ImportPreviewRow, PaymentRow } from '../../types';
import { PaymentSecurityGate, triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { ChargeHistoryPanel } from './ChargeHistoryPanel';
import { getInitials, getMopMeta, isExpirationInPast, parseExpirationMmYy } from './paymentHelpers';
import { VaultPasswordModal, type RevealedCredentials } from './components/VaultPasswordModal';
import './payment.css';

type VaultTab = 'credentials' | 'charges' | 'audit' | 'import';

function PaymentVaultPageInner({
  lockVault,
  openChangeCode,
}: {
  lockVault: () => Promise<void>;
  openChangeCode: () => void;
}) {
  const { payId } = useParams<{ payId: string }>();
  const location = useLocation();
  const navigate = useNavigate();
  const { user } = useAuth();
  const { notify } = useToast();

  const numericPayId = Number(payId || 0);
  const canModify = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const initialRevealed =
    (location.state as { revealed?: RevealedCredentials } | null)?.revealed || null;

  const [tab, setTab] = useState<VaultTab>('credentials');
  const [loading, setLoading] = useState(true);
  const [pay, setPay] = useState<PaymentRow | null>(null);
  const [notFound, setNotFound] = useState(false);
  const [revealedData, setRevealedData] = useState<RevealedCredentials | null>(initialRevealed);
  const [copiedField, setCopiedField] = useState<string | null>(null);

  // Import ACH/CC form state (extracted into table)
  const [customers, setCustomers] = useState<CustomerRow[]>([]);
  const [importFile, setImportFile] = useState<File | null>(null);
  const [parsing, setParsing] = useState(false);
  const [committing, setCommitting] = useState(false);
  const [parseError, setParseError] = useState('');
  const [extractedRows, setExtractedRows] = useState<ImportPreviewRow[]>([]);
  const [selectedRows, setSelectedRows] = useState<Record<number, boolean>>({});
  const [importResult, setImportResult] = useState<{
    imported_count: number;
    skipped_count: number;
    errors: string[];
  } | null>(null);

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

  const loadCustomers = useCallback(async () => {
    try {
      const res = await erpService.listCustomers('');
      if (res?.success && Array.isArray(res.data)) {
        setCustomers(res.data);
      }
    } catch {
      // non-critical
    }
  }, []);

  useEffect(() => {
    setTab('credentials');
    loadMethod();
    loadCustomers();
  }, [loadMethod, loadCustomers]);

  const handleLockCredentials = () => {
    setRevealedData(null);
    navigate('/payments');
  };

  const handleCopy = async (label: string, value: string) => {
    if (!value || value === '—') return;
    try {
      await navigator.clipboard.writeText(value);
      setCopiedField(label);
      notify(`${label} copied to clipboard.`, 'info');
      window.setTimeout(() => setCopiedField((prev) => (prev === label ? null : prev)), 1800);
    } catch {
      notify('Unable to copy to clipboard.', 'error');
    }
  };

  const handleParseForm = async (targetFile: File) => {
    if (!pay) return;
    setImportFile(targetFile);
    setParsing(true);
    setParseError('');
    setImportResult(null);
    try {
      const res = await paymentService.parseImport(targetFile, pay.customer_id);
      const parsed = res?.data?.rows || [];
      setExtractedRows(parsed);
      const selMap: Record<number, boolean> = {};
      parsed.forEach((r) => {
        selMap[r.row_index] = r.customer_id > 0;
      });
      setSelectedRows(selMap);
      notify(`Extracted ${parsed.length} payment record(s) into the table.`, 'info');
    } catch (err: any) {
      if (err?.status === 423) triggerPaymentGateLockEvent();
      const errMsg = err?.message || 'Unable to extract data from uploaded file.';
      setExtractedRows([]);
      setParseError(errMsg);
      notify(errMsg, 'error');
    } finally {
      setParsing(false);
    }
  };

  const updateRowCustomer = (rowIndex: number, customerId: number) => {
    const cust = customers.find((c) => Number(c.customer_id) === customerId);
    setExtractedRows((prev) =>
      prev.map((r) =>
        r.row_index === rowIndex
          ? {
              ...r,
              customer_id: customerId,
              customer_name: cust?.customer_name || '',
              warnings: r.warnings.filter((w) => !w.includes('Customer not auto-matched')),
              valid: customerId > 0,
            }
          : r
      )
    );
    if (customerId > 0) {
      setSelectedRows((prev) => ({ ...prev, [rowIndex]: true }));
    }
  };

  const handleCommitExtracted = async () => {
    const picked = extractedRows.filter((r) => selectedRows[r.row_index]);
    if (!picked.length) {
      notify('Select at least one extracted row to import.', 'warning');
      return;
    }
    const missingCustomer = picked.find((r) => !r.customer_id);
    if (missingCustomer) {
      notify(`Row #${missingCustomer.row_index} needs a Customer selected before importing.`, 'warning');
      return;
    }

    setCommitting(true);
    try {
      const res = await paymentService.commitImport(picked);
      if (res?.success && res.data) {
        setImportResult(res.data);
        notify(
          `Imported ${res.data.imported_count} method(s)` +
            (res.data.skipped_count > 0 ? ` (${res.data.skipped_count} skipped)` : ''),
          res.data.imported_count > 0 ? 'success' : 'warning'
        );
        if (res.data.imported_count > 0) {
          loadMethod();
        }
      }
    } catch (err: any) {
      if (err?.status === 423) triggerPaymentGateLockEvent();
      notify(err?.message || 'Import failed.', 'error');
    } finally {
      setCommitting(false);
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
  const isAch = String(pay?.customer_mop || '').toUpperCase() === 'ACH';
  const parsedCardExp = !isAch ? parseExpirationMmYy(pay?.exp_ym || pay?.expiration || '') : null;
  const isExpiredCard = Boolean(parsedCardExp && isExpirationInPast(parsedCardExp.year, parsedCardExp.month));
  const cardStatusDisplay = isExpiredCard
    ? `${pay?.customer_status || 'AVAILABLE'} · EXPIRED`
    : (pay?.customer_status || 'AVAILABLE');
  const mopMeta = getMopMeta(pay?.customer_mop);
  const selectedCount = extractedRows.filter((r) => selectedRows[r.row_index]).length;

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
              <Link to="/payments" className="cust-btn cust-btn--secondary">
                <ArrowLeft />
                <span>Back to Payments</span>
              </Link>
              {pay && revealedData && (
                <a
                  href={paymentService.exportAuthFormUrl(pay.pay_id, true)}
                  target="_blank"
                  rel="noreferrer"
                  className="cust-btn cust-btn--primary"
                >
                  <Download />
                  <span>Export Full CC/ACH Form PDF</span>
                </a>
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
                  <Link to="/payments" className="cust-btn cust-btn--primary">
                    <ArrowLeft />
                    <span>Back to Payments</span>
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
                    <Link to="/payments" className="cust-btn cust-btn--secondary">
                      <ArrowLeft />
                      <span>Back to Payments</span>
                    </Link>
                  </div>
                </div>
              </section>
              <VaultPasswordModal
                pay={pay}
                onClose={() => navigate('/payments')}
                onVerified={(_verifiedPay, revealed) => setRevealedData(revealed)}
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
                <div className="pay-cust-tabs-bar">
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
                      onClick={() => setTab('import')}
                      className={`cust-tab ${tab === 'import' ? 'cust-tab--active' : ''}`}
                    >
                      <Upload className="w-4 h-4" />
                      <span>Import ACH/CC Form</span>
                      {extractedRows.length > 0 && (
                        <span className="cust-tab__count">{extractedRows.length}</span>
                      )}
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

                  {/* Tab 4: Audit Logs (Beside Import Form) */}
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

                  {/* Tab 4: Import ACH/CC Form Extracted into Table */}
                  {tab === 'import' && (
                    <div className="space-y-4">
                      <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                          <h3 className="text-sm font-bold text-slate-900 dark:text-white">
                            Import ACH / CC Authorization Form
                          </h3>
                          <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                            Upload a CC/ACH Authorization PDF, CSV, or Excel (.xlsx) file to extract fields into the table below.
                          </p>
                        </div>
                        <a
                          href={paymentService.importTemplateUrl()}
                          className="cust-btn cust-btn--export cust-btn--sm"
                        >
                          <Download /> CSV Template
                        </a>
                      </div>

                      <label className="pay-import-dropzone">
                        <FileSpreadsheet className="w-7 h-7 text-indigo-500" />
                        <div className="text-sm font-semibold text-slate-800 dark:text-slate-100">
                          {parsing
                            ? 'Extracting ACH / CC form...'
                            : importFile
                              ? `Selected: ${importFile.name} (click to choose another)`
                              : 'Click to upload CC/ACH Authorization PDF, CSV, or Excel (.xlsx)'}
                        </div>
                        <div className="text-xs text-slate-500 dark:text-slate-400">
                          Supports MGP CC/ACH Authorization PDFs, tabular PDFs, and bulk CSV / XLSX spreadsheets
                        </div>
                        <input
                          type="file"
                          accept=".pdf,.csv,.xlsx,application/pdf,text/csv"
                          className="hidden"
                          disabled={parsing || committing}
                          onChange={(e) => {
                            const f = e.target.files?.[0];
                            if (f) handleParseForm(f);
                          }}
                        />
                      </label>

                      {parseError && (
                        <div className="rounded-xl border border-rose-200 dark:border-rose-800/70 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs text-rose-800 dark:text-rose-200 flex items-start gap-2.5">
                          <AlertTriangle className="w-4 h-4 text-rose-600 dark:text-rose-400 shrink-0 mt-0.5" />
                          <div className="space-y-1">
                            <div className="font-bold">Could not extract rows to import: {parseError}</div>
                            <div className="text-[11px] opacity-90">
                              Scanned/image-only PDFs or unrecognized layouts cannot be parsed automatically, so no rows are staged for saving yet. Please upload a text-selectable MGP CC/ACH PDF or use the CSV Template / Excel (.xlsx) format.
                            </div>
                          </div>
                        </div>
                      )}

                      {importResult && (
                        <div className="pay-auth-success space-y-1">
                          <div className="font-bold text-sm text-emerald-800 dark:text-emerald-200">
                            Import Summary: {importResult.imported_count} imported · {importResult.skipped_count} skipped
                          </div>
                          {importResult.errors?.length > 0 && (
                            <ul className="text-xs text-amber-700 dark:text-amber-300 list-disc pl-4">
                              {importResult.errors.map((err, i) => (
                                <li key={i}>{err}</li>
                              ))}
                            </ul>
                          )}
                        </div>
                      )}

                      {extractedRows.length > 0 && (
                        <>
                          <div className="cust-table-scroll erp-scroll-thin">
                            <table className="cust-table">
                              <thead>
                                <tr className="cust-col-row">
                                  <th style={{ width: 36 }}>
                                    <input
                                      type="checkbox"
                                      checked={extractedRows.length > 0 && selectedCount === extractedRows.length}
                                      onChange={(e) => {
                                        const next: Record<number, boolean> = {};
                                        extractedRows.forEach((r) => {
                                          next[r.row_index] = e.target.checked;
                                        });
                                        setSelectedRows(next);
                                      }}
                                      aria-label="Select all extracted rows"
                                    />
                                  </th>
                                  <th>Customer / Pharmacy</th>
                                  <th>MOP / Terms</th>
                                  <th>Cardholder / Bank</th>
                                  <th>Account / Exp</th>
                                  <th>Billing Address</th>
                                  <th>Status / Warnings</th>
                                </tr>
                              </thead>
                              <tbody>
                                {extractedRows.map((r) => (
                                  <tr key={r.row_index}>
                                    <td>
                                      <input
                                        type="checkbox"
                                        checked={Boolean(selectedRows[r.row_index])}
                                        onChange={(e) =>
                                          setSelectedRows((prev) => ({
                                            ...prev,
                                            [r.row_index]: e.target.checked,
                                          }))
                                        }
                                      />
                                    </td>
                                    <td>
                                      <select
                                        value={r.customer_id || ''}
                                        onChange={(e) => updateRowCustomer(r.row_index, Number(e.target.value))}
                                        className="cust-select"
                                        style={{ maxWidth: 230 }}
                                      >
                                        <option value="">-- Select Customer --</option>
                                        {customers.map((c) => (
                                          <option key={c.customer_id} value={c.customer_id}>
                                            {c.customer_name} {c.customer_no ? `(${c.customer_no})` : ''}
                                          </option>
                                        ))}
                                      </select>
                                    </td>
                                    <td>
                                      <div className="text-xs font-semibold">{r.modeofpayment}</div>
                                      <div className="text-[11px] text-slate-500">
                                        {r.payment_terms} · {r.status}
                                      </div>
                                    </td>
                                    <td>
                                      <div className="text-xs font-semibold">
                                        {r.card_name || r.bank_name || r.name_on_bank || '—'}
                                      </div>
                                      {r.routing_number && (
                                        <div className="text-[11px] cust-mono text-slate-500">
                                          Routing: {r.routing_number}
                                        </div>
                                      )}
                                    </td>
                                    <td>
                                      <div className="cust-mono text-xs">•••• {r.last4 || 'XXXX'}</div>
                                      {r.expiration && (
                                        <div className="text-[11px] cust-mono text-slate-500">
                                          Exp: {r.expiration}
                                        </div>
                                      )}
                                    </td>
                                    <td>
                                      <div className="text-xs text-slate-600 dark:text-slate-300 max-w-[200px] truncate">
                                        {r.cc_billing_address || r.bank_billing_address || '—'}
                                      </div>
                                    </td>
                                    <td>
                                      {r.warnings.length > 0 ? (
                                        <div className="flex items-start gap-1 text-xs text-amber-600 dark:text-amber-400">
                                          <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
                                          <span>{r.warnings.join('; ')}</span>
                                        </div>
                                      ) : (
                                        <span className="text-xs text-emerald-600 dark:text-emerald-400 font-semibold">
                                          Ready
                                        </span>
                                      )}
                                    </td>
                                  </tr>
                                ))}
                              </tbody>
                            </table>
                          </div>

                          <div className="flex justify-end">
                            <button
                              type="button"
                              disabled={committing || selectedCount === 0}
                              onClick={handleCommitExtracted}
                              className="cust-btn cust-btn--primary"
                            >
                              <CheckCircle2 />
                              <span>{committing ? 'Importing...' : `Import ${selectedCount} Selected`}</span>
                            </button>
                          </div>
                        </>
                      )}
                    </div>
                  )}
                </div>
              </section>
            </>
          )}
        </div>
      </div>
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
