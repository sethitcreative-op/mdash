import React, { useEffect, useRef, useState } from 'react';
import {
  Building2,
  CheckCircle2,
  CreditCard,
  DollarSign,
  FileDown,
  Mail,
  Plus,
  Receipt,
  ShieldCheck,
} from 'lucide-react';
import { erpService, paymentService } from '../../services';
import { fmtMoney, todayYmd } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { useToast } from '../../context/ToastContext';
import { CustomerSelect } from '../../components/CustomerSelect';
import { Modal } from '../../components/Modal';
import { triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { CardValidationCard } from './components/CardValidationBadge';
import { PaymentMethodFormContent, type PaymentMethodFormHandle } from './components/PaymentMethodFormModal';
import { paymentRowToValidationPreview } from './paymentHelpers';
import type { CardValidationResult, CustomerRow, OpenInvoiceOption, PaymentRow } from '../../types';

const normalizeInvLookup = (val?: string | null): string =>
  String(val || '').trim().replace(/^#/, '').toUpperCase();

const parseAmountFallback = (raw?: string | number | null): string => {
  if (raw === undefined || raw === null) return '';
  const cleaned = String(raw).replace(/[^0-9.-]/g, '').trim();
  const num = Number(cleaned);
  return Number.isFinite(num) && num > 0 ? num.toFixed(2) : '';
};

interface ManualAuthPanelProps {
  customerId: number;
  customerName: string;
  customerEmail?: string;
  payments: PaymentRow[];
  openInvoices: OpenInvoiceOption[];
  initialPayId?: number;
  initialInvoiceNo?: string;
  initialAmount?: string | number;
  formId?: string;
  onSuccess?: () => void;
  onAddPaymentMethod?: () => void;
  showSubmitButton?: boolean;
  onBusyChange?: (busy: boolean) => void;
}

export const ManualAuthPanel: React.FC<ManualAuthPanelProps> = ({
  customerId,
  customerName,
  customerEmail = '',
  payments,
  openInvoices,
  initialPayId = 0,
  initialInvoiceNo = '',
  initialAmount = '',
  formId = 'manual-auth-form',
  onSuccess,
  onAddPaymentMethod,
  showSubmitButton = false,
  onBusyChange,
}) => {
  const { user } = useAuth();
  const { settings: siteCompany } = useCompanySettings();
  const { notify } = useToast();

  const [payId, setPayId] = useState<number>(initialPayId || payments[0]?.pay_id || 0);
  const [selectedInvKey, setSelectedInvKey] = useState<string>('');
  const [invNumber, setInvNumber] = useState('');
  const [erpInvoiceId, setErpInvoiceId] = useState<number | null>(null);
  const [amount, setAmount] = useState('');
  const [chargeDate, setChargeDate] = useState(todayYmd());
  const [status, setStatus] = useState('PAID');
  const [authCode, setAuthCode] = useState('');
  const [transNumber, setTransNumber] = useState('');
  const [authorizedBy, setAuthorizedBy] = useState(user?.full_name || '');
  const [notes, setNotes] = useState('');

  const [sendEmail, setSendEmail] = useState(true);
  const [recipientEmail, setRecipientEmail] = useState(customerEmail);
  const [ccEmails, setCcEmails] = useState('');
  const [emailSubject, setEmailSubject] = useState('');
  const [emailMessage, setEmailMessage] = useState('');

  const [busy, setBusy] = useState(false);
  const [validatingCard, setValidatingCard] = useState(false);
  const [cardValidation, setCardValidation] = useState<CardValidationResult | null>(null);
  const [errorMsg, setErrorMsg] = useState('');
  const makeIdemKey = () =>
    typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
      ? `ma_${crypto.randomUUID()}`
      : `ma_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
  const [idempotencyKey, setIdempotencyKey] = useState<string>(makeIdemKey);
  const [result, setResult] = useState<{
    proc_trackerid: number;
    auth_code: string;
    trans_number: string;
    amount: number;
    card_validation?: CardValidationResult | null;
    email_sent: boolean;
    email_to: string;
    email_error?: string;
    receipt_pdf_url: string;
  } | null>(null);

  const appliedInitialKeyRef = useRef<string>('');

  useEffect(() => {
    setRecipientEmail(customerEmail || '');
    setSelectedInvKey('');
    setInvNumber('');
    setErpInvoiceId(null);
    setAmount('');
    setErrorMsg('');
    setResult(null);
    appliedInitialKeyRef.current = '';
  }, [customerId, customerEmail]);

  useEffect(() => {
    const initKey = `${customerId}|${normalizeInvLookup(initialInvoiceNo)}|${parseAmountFallback(initialAmount)}`;
    if (appliedInitialKeyRef.current === initKey) {
      return;
    }
    appliedInitialKeyRef.current = initKey;

    const targetNorm = normalizeInvLookup(initialInvoiceNo);
    if (!targetNorm) {
      const fallbackAmt = parseAmountFallback(initialAmount);
      if (fallbackAmt) {
        setAmount(fallbackAmt);
      }
      return;
    }
    const matched = openInvoices.find((i) => normalizeInvLookup(i.invoice_no) === targetNorm);
    if (matched) {
      setSelectedInvKey(`${matched.source}:${matched.invoice_no}`);
      setInvNumber(matched.invoice_no);
      setErpInvoiceId(matched.erp_invoice_id ?? null);
      setAmount(matched.balance_due.toFixed(2));
    } else {
      setSelectedInvKey('');
      setInvNumber(initialInvoiceNo.trim());
      setErpInvoiceId(null);
      const fallbackAmt = parseAmountFallback(initialAmount);
      if (fallbackAmt) {
        setAmount(fallbackAmt);
      }
    }
  }, [customerId, initialInvoiceNo, initialAmount, openInvoices]);

  useEffect(() => {
    if (initialPayId > 0 && payments.some((p) => p.pay_id === initialPayId)) {
      setPayId(initialPayId);
    } else if (payments.length && !payments.some((p) => p.pay_id === payId)) {
      const avail = payments.find((p) => String(p.customer_status).toUpperCase() === 'AVAILABLE');
      setPayId(avail?.pay_id || payments[0].pay_id);
    } else if (payments.length === 0) {
      setPayId(0);
    }
  }, [initialPayId, payments, payId]);

  const selectedPay = payments.find((p) => p.pay_id === payId) || null;
  const isSelectedCreditCard = String(selectedPay?.customer_mop || '').toUpperCase() === 'CREDIT CARD';

  useEffect(() => {
    if (selectedPay && String(selectedPay.customer_mop || '').toUpperCase() === 'CREDIT CARD') {
      setCardValidation(paymentRowToValidationPreview(selectedPay));
    } else {
      setCardValidation(null);
    }
  }, [payId, selectedPay]);

  const handleValidateSelectedCard = async () => {
    if (!payId || !isSelectedCreditCard) return;
    setValidatingCard(true);
    try {
      const res = await paymentService.validateCard({ pay_id: payId, force_refresh: true });
      if (res?.success && res.data) {
        setCardValidation(res.data);
        if (!res.data.is_valid) {
          notify(res.data.error || 'Selected card failed validation.', 'error');
        } else if (res.data.expired || res.data.expiry_valid === false) {
          notify('Card expiration date is expired or invalid.', 'warning');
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
      notify(err?.message || 'Card validation failed.', 'error');
    } finally {
      setValidatingCard(false);
    }
  };

  const setBusyState = (next: boolean) => {
    setBusy(next);
    onBusyChange?.(next);
  };

  const handleInvoiceSelect = (val: string) => {
    setSelectedInvKey(val);
    if (!val) {
      setErpInvoiceId(null);
      return;
    }
    const found = openInvoices.find((i) => `${i.source}:${i.invoice_no}` === val);
    if (found) {
      setInvNumber(found.invoice_no);
      setErpInvoiceId(found.erp_invoice_id ?? null);
      setAmount(found.balance_due.toFixed(2));
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!payId) {
      notify('Please select a payment card or account.', 'warning');
      return;
    }
    const numAmt = parseFloat(amount);
    if (!Number.isFinite(numAmt) || numAmt <= 0) {
      notify('Please enter a charge amount greater than $0.00.', 'warning');
      return;
    }
    if (sendEmail && !recipientEmail.trim()) {
      notify('Please enter the pharmacy registered email address (or uncheck auto-email).', 'warning');
      return;
    }

    setBusyState(true);
    setResult(null);
    setErrorMsg('');
    try {
      const res = await paymentService.manualAuthorization({
        customer_id: customerId,
        pay_id: payId,
        amount: numAmt,
        charge_date: chargeDate,
        inv_number: invNumber.trim(),
        erp_invoice_id: erpInvoiceId,
        status,
        auth_code: authCode.trim() || undefined,
        trans_number: transNumber.trim() || undefined,
        authorized_by: authorizedBy.trim() || undefined,
        notes: notes.trim() || undefined,
        send_email: sendEmail,
        recipient_email: recipientEmail.trim() || undefined,
        cc_emails: ccEmails.trim() || undefined,
        email_subject: emailSubject.trim() || undefined,
        email_message: emailMessage.trim() || undefined,
        idempotency_key: idempotencyKey,
      });

      if (res?.success && res.data) {
        setResult(res.data);
        setIdempotencyKey(makeIdemKey());
        if (res.data.card_validation) {
          setCardValidation(res.data.card_validation);
        }
        if (sendEmail) {
          if (res.data.email_sent) {
            notify(`Card charged (${fmtMoney(res.data.amount)}) & CC/Invoice PDFs emailed to ${res.data.email_to}.`, 'success');
          } else {
            notify(`Card charged, but email failed: ${res.data.email_error || 'Check SMTP configuration'}`, 'warning');
          }
        } else {
          notify(`Payment process recorded (${fmtMoney(res.data.amount)}).`, 'success');
        }
        onSuccess?.();
      } else {
        const msg = res?.message || 'Unable to process payment.';
        setErrorMsg(msg);
        notify(msg, 'error');
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
      }
      const msg = err?.message || 'Payment process failed.';
      setErrorMsg(msg);
      notify(msg, 'error');
    } finally {
      setBusyState(false);
    }
  };

  const parsedAmount = parseFloat(amount);
  const isSectionOneComplete = Boolean(payId > 0 && Number.isFinite(parsedAmount) && parsedAmount > 0);
  const isSectionTwoComplete = Boolean(chargeDate.trim() && status.trim() && authorizedBy.trim());
  const isSectionThreeComplete = !sendEmail || Boolean(recipientEmail.trim());

  const renderStatusBadge = (complete: boolean) => (
    <span
      className={`inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold border transition-colors shrink-0 ${
        complete
          ? 'bg-emerald-50 text-emerald-700 border-emerald-200 dark:bg-emerald-950/40 dark:text-emerald-300 dark:border-emerald-800/60'
          : 'bg-slate-100 text-slate-500 border-slate-200 dark:bg-slate-800/70 dark:text-slate-400 dark:border-slate-700'
      }`}
    >
      <CheckCircle2
        className={`w-3.5 h-3.5 ${
          complete ? 'text-emerald-600 dark:text-emerald-400' : 'text-slate-400 dark:text-slate-500'
        }`}
      />
      {complete ? 'Complete' : 'Incomplete'}
    </span>
  );

  return (
    <div className="space-y-4">
      {errorMsg && (
        <div
          role="alert"
          className="rounded-xl border border-rose-200 dark:border-rose-800/70 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs font-medium text-rose-700 dark:text-rose-200 flex items-center justify-between gap-3"
        >
          <span>{errorMsg}</span>
          <button
            type="button"
            onClick={() => setIdempotencyKey(makeIdemKey())}
            className="shrink-0 underline font-semibold hover:no-underline"
          >
            New Retry Key
          </button>
        </div>
      )}
      {result && (
        <div className="pay-auth-success">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="space-y-1">
              <div className="flex items-center gap-2 font-bold text-sm text-emerald-800 dark:text-emerald-200">
                <CheckCircle2 className="w-4 h-4" />
                <span>Payment Process Recorded — {fmtMoney(result.amount)}</span>
              </div>
              <div className="text-xs text-emerald-700 dark:text-emerald-300 flex flex-wrap gap-3">
                <span>Auth Code: <strong className="cust-mono">{result.auth_code}</strong></span>
                <span>Trans #: <strong className="cust-mono">{result.trans_number}</strong></span>
                <span>
                  Email:{' '}
                  {result.email_sent
                    ? `Sent CC Receipt + Invoice PDF to ${result.email_to}`
                    : result.email_error || 'Not sent'}
                </span>
              </div>
            </div>
            <div className="flex items-center gap-2">
              <a
                href={paymentService.receiptPdfUrl(result.proc_trackerid, true)}
                className="cust-btn cust-btn--export cust-btn--sm"
              >
                <FileDown /> CC Receipt PDF
              </a>
            </div>
          </div>
        </div>
      )}

      <form id={formId} onSubmit={handleSubmit} className="space-y-4">
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 items-stretch">
          <div className="rounded-2xl border border-slate-200/90 dark:border-slate-700/80 bg-white dark:bg-slate-900/70 shadow-sm flex flex-col overflow-hidden">
            <div className="flex items-center justify-between gap-2 px-4 py-3 border-b border-slate-100 dark:border-slate-800 bg-slate-50/75 dark:bg-slate-800/40">
              <div className="flex items-center gap-2 min-w-0">
                <span className="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-indigo-50 text-indigo-600 dark:bg-indigo-950/60 dark:text-indigo-300 border border-indigo-100 dark:border-indigo-800/50 shrink-0">
                  <CreditCard className="w-3.5 h-3.5" />
                </span>
                <span className="text-[13px] font-bold text-slate-800 dark:text-slate-100 truncate">
                  1. Card &amp; Invoice Selection
                </span>
              </div>
              {renderStatusBadge(isSectionOneComplete)}
            </div>
            <div className="p-4 flex-1 grid grid-cols-1 sm:grid-cols-2 gap-3.5 content-start">
              <div className="sm:col-span-2">
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-card">
                    Payment Method / Card <span className="cust-req">*</span>
                  </label>
                  <div className="flex items-center gap-2">
                    {onAddPaymentMethod && (
                      <button
                        type="button"
                        onClick={onAddPaymentMethod}
                        className="inline-flex items-center gap-1 rounded-full bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200/80 dark:border-emerald-700/60 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-300 hover:bg-emerald-100 cursor-pointer"
                      >
                        <Plus className="w-3 h-3" />
                        <span>Add Method</span>
                      </button>
                    )}
                    {isSelectedCreditCard && (
                      <button
                        type="button"
                        onClick={handleValidateSelectedCard}
                        disabled={validatingCard || !payId}
                        className="inline-flex items-center gap-1 rounded-full bg-indigo-50 dark:bg-indigo-950/60 border border-indigo-200/80 dark:border-indigo-700/60 px-2 py-0.5 text-[11px] font-semibold text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100 disabled:opacity-45 cursor-pointer"
                      >
                        <ShieldCheck className="w-3 h-3" />
                        <span>{validatingCard ? 'Validating...' : 'Validate'}</span>
                      </button>
                    )}
                  </div>
                </div>
                <select
                  id="ma-card"
                  required
                  value={payId || ''}
                  onChange={(e) => setPayId(Number(e.target.value))}
                  className="cust-select pay-select-full"
                >
                  <option value="">-- Select Card / Account --</option>
                  {payments.map((p) => (
                    <option key={p.pay_id} value={p.pay_id}>
                      {p.customer_mop} · {p.card_brand ? `${p.card_brand} · ` : ''}{p.card_name || p.bank_name || 'Holder'} · •••• {p.customer_cc_last4 || 'XXXX'} ({p.customer_status})
                    </option>
                  ))}
                </select>
                {payments.length === 0 && (
                  <div className="mt-2 flex items-center justify-between gap-2 rounded-lg border border-amber-200 dark:border-amber-800/60 bg-amber-50/70 dark:bg-amber-950/30 px-2.5 py-1.5 text-[11px] text-amber-800 dark:text-amber-200">
                    <span>No saved card/ACH method for {customerName} yet.</span>
                    {onAddPaymentMethod && (
                      <button
                        type="button"
                        onClick={onAddPaymentMethod}
                        className="font-bold underline hover:no-underline shrink-0 cursor-pointer"
                      >
                        + Add Payment Method
                      </button>
                    )}
                  </div>
                )}
                {isSelectedCreditCard && (cardValidation || validatingCard) && (
                  <div className="mt-2">
                    <CardValidationCard
                      result={cardValidation}
                      loading={validatingCard}
                      onRevalidate={handleValidateSelectedCard}
                      revalidateLabel="Re-check"
                      compact
                    />
                  </div>
                )}
              </div>

              <div className="sm:col-span-2">
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-open-inv">
                    Link Unpaid Invoice <span className="text-[11px] font-normal text-slate-400">(optional)</span>
                  </label>
                </div>
                <select
                  id="ma-open-inv"
                  value={selectedInvKey}
                  onChange={(e) => handleInvoiceSelect(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="">-- Select Open Invoice or enter manually --</option>
                  {openInvoices.map((inv) => (
                    <option key={`${inv.source}:${inv.invoice_no}`} value={`${inv.source}:${inv.invoice_no}`}>
                      {inv.invoice_no} — Balance: {fmtMoney(inv.balance_due)} ({inv.status})
                    </option>
                  ))}
                </select>
              </div>

              <div>
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-inv-no">
                    <Receipt className="trk-label-icon" /> Invoice Number
                  </label>
                </div>
                <input
                  id="ma-inv-no"
                  type="text"
                  value={invNumber}
                  onChange={(e) => {
                    setInvNumber(e.target.value);
                    setSelectedInvKey('');
                    setErpInvoiceId(null);
                  }}
                  placeholder="e.g. CINV-1042"
                  className="cust-input cust-mono w-full"
                />
              </div>

              <div>
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-amount">
                    <DollarSign className="trk-label-icon" /> Amount (USD) <span className="cust-req">*</span>
                  </label>
                </div>
                <input
                  id="ma-amount"
                  type="number"
                  step="0.01"
                  min="0.01"
                  required
                  value={amount}
                  onChange={(e) => setAmount(e.target.value)}
                  placeholder="0.00"
                  className="cust-input cust-mono w-full"
                />
              </div>
            </div>
          </div>

          <div className="rounded-2xl border border-slate-200/90 dark:border-slate-700/80 bg-white dark:bg-slate-900/70 shadow-sm flex flex-col overflow-hidden">
            <div className="flex items-center justify-between gap-2 px-4 py-3 border-b border-slate-100 dark:border-slate-800 bg-slate-50/75 dark:bg-slate-800/40">
              <div className="flex items-center gap-2 min-w-0">
                <span className="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-indigo-50 text-indigo-600 dark:bg-indigo-950/60 dark:text-indigo-300 border border-indigo-100 dark:border-indigo-800/50 shrink-0">
                  <ShieldCheck className="w-3.5 h-3.5" />
                </span>
                <span className="text-[13px] font-bold text-slate-800 dark:text-slate-100 truncate">
                  2. Authorization Details
                </span>
              </div>
              {renderStatusBadge(isSectionTwoComplete)}
            </div>
            <div className="p-4 flex-1 grid grid-cols-1 sm:grid-cols-2 gap-3.5 content-start">
              <div>
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-date">Charge Date</label>
                </div>
                <input
                  id="ma-date"
                  type="date"
                  required
                  value={chargeDate}
                  onChange={(e) => setChargeDate(e.target.value)}
                  className="cust-input w-full"
                />
              </div>
              <div>
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-status">Status</label>
                </div>
                <select
                  id="ma-status"
                  value={status}
                  onChange={(e) => setStatus(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="PAID">PAID</option>
                  <option value="PENDING">PENDING</option>
                  <option value="TO PROCESS">TO PROCESS</option>
                  <option value="DECLINED">DECLINED</option>
                </select>
              </div>
              <div className="sm:col-span-2">
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-auth-by">Authorized By</label>
                </div>
                <input
                  id="ma-auth-by"
                  type="text"
                  value={authorizedBy}
                  onChange={(e) => setAuthorizedBy(e.target.value)}
                  placeholder="Staff / Authorization source"
                  className="cust-input w-full"
                />
              </div>
              <div>
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-auth-code">Auth Code</label>
                </div>
                <input
                  id="ma-auth-code"
                  type="text"
                  value={authCode}
                  onChange={(e) => setAuthCode(e.target.value)}
                  placeholder="Auto-generated if blank"
                  className="cust-input cust-mono w-full"
                />
              </div>
              <div>
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-trans-no">Transaction #</label>
                </div>
                <input
                  id="ma-trans-no"
                  type="text"
                  value={transNumber}
                  onChange={(e) => setTransNumber(e.target.value)}
                  placeholder="Auto-generated if blank"
                  className="cust-input cust-mono w-full"
                />
              </div>
              <div className="sm:col-span-2">
                <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="ma-notes">Charge Notes</label>
                </div>
                <input
                  id="ma-notes"
                  type="text"
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  placeholder="Optional remarks..."
                  className="cust-input w-full"
                />
              </div>
            </div>
          </div>
        </div>

        <div className="rounded-2xl border border-slate-200/90 dark:border-slate-700/80 bg-white dark:bg-slate-900/70 shadow-sm overflow-hidden">
          <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-b border-slate-100 dark:border-slate-800 bg-slate-50/75 dark:bg-slate-800/40">
            <div className="flex items-center gap-2 min-w-0">
              <span className="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-indigo-50 text-indigo-600 dark:bg-indigo-950/60 dark:text-indigo-300 border border-indigo-100 dark:border-indigo-800/50 shrink-0">
                <Mail className="w-3.5 h-3.5" />
              </span>
              <span className="text-[13px] font-bold text-slate-800 dark:text-slate-100 truncate">
                3. Auto-Email CC Receipt &amp; Invoice PDF
              </span>
            </div>
            <div className="flex items-center gap-3">
              <label className="inline-flex items-center gap-2 text-xs font-semibold cursor-pointer text-slate-700 dark:text-slate-200 select-none">
                <input
                  type="checkbox"
                  checked={sendEmail}
                  onChange={(e) => setSendEmail(e.target.checked)}
                  className="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                />
                <span>Send email automatically</span>
              </label>
              {renderStatusBadge(isSectionThreeComplete)}
            </div>
          </div>

          {sendEmail && (
            <div className="p-4 space-y-3.5">
              <div className="pay-attach-banner">
                <Mail className="w-4 h-4 shrink-0" />
                <span>
                  Auto-attaches <strong>CC Charge Receipt PDF</strong> + <strong>Invoice PDF</strong> to the pharmacy&apos;s registered email.
                </span>
              </div>
              <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5 items-start">
                <div>
                  <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                    <label className="cust-label !mb-0" htmlFor="ma-email-to">
                      Pharmacy Registered Email <span className="cust-req">*</span>
                    </label>
                  </div>
                  <input
                    id="ma-email-to"
                    type="email"
                    required={sendEmail}
                    value={recipientEmail}
                    onChange={(e) => setRecipientEmail(e.target.value)}
                    placeholder="pharmacy@example.com"
                    className="cust-input w-full"
                  />
                </div>
                <div>
                  <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                    <label className="cust-label !mb-0" htmlFor="ma-email-cc">
                      CC Emails <span className="text-[11px] font-normal text-slate-400">(optional)</span>
                    </label>
                  </div>
                  <input
                    id="ma-email-cc"
                    type="text"
                    value={ccEmails}
                    onChange={(e) => setCcEmails(e.target.value)}
                    placeholder="Comma-separated CC emails"
                    className="cust-input w-full"
                  />
                </div>
                <div>
                  <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                    <label className="cust-label !mb-0" htmlFor="ma-email-subj">
                      Email Subject <span className="text-[11px] font-normal text-slate-400">(optional)</span>
                    </label>
                  </div>
                  <input
                    id="ma-email-subj"
                    type="text"
                    value={emailSubject}
                    onChange={(e) => setEmailSubject(e.target.value)}
                    placeholder={`Payment Receipt & Invoice #... - ${siteCompany.company_name || 'Medical General Products, LLC'}`}
                    className="cust-input w-full"
                  />
                </div>
                <div>
                  <div className="min-h-[24px] flex items-center justify-between gap-2 mb-1">
                    <label className="cust-label !mb-0" htmlFor="ma-email-msg">
                      Custom Email Message <span className="text-[11px] font-normal text-slate-400">(optional)</span>
                    </label>
                  </div>
                  <input
                    id="ma-email-msg"
                    type="text"
                    value={emailMessage}
                    onChange={(e) => setEmailMessage(e.target.value)}
                    placeholder="Leave blank for standard confirmation message..."
                    className="cust-input w-full"
                  />
                </div>
              </div>
            </div>
          )}
        </div>

        {showSubmitButton && (
          <div className="flex justify-end">
            <button type="submit" disabled={busy} className="cust-btn cust-btn--primary">
              <ShieldCheck />
              <span>{busy ? 'Processing Charge...' : 'Authorize Charge & Send Receipt'}</span>
            </button>
          </div>
        )}
      </form>
    </div>
  );
};

export type PaymentProcessModalMode = 'process' | 'method';

export const ManualAuthModal: React.FC<{
  open: boolean;
  onClose: () => void;
  customerId?: number;
  customers?: CustomerRow[];
  initialCustomerName?: string;
  initialPayId?: number;
  initialInvoiceNo?: string;
  initialAmount?: string | number;
  initialMode?: PaymentProcessModalMode;
  onSuccess?: () => void;
}> = ({
  open,
  onClose,
  customerId = 0,
  customers: passedCustomers,
  initialCustomerName = '',
  initialPayId = 0,
  initialInvoiceNo = '',
  initialAmount = '',
  initialMode = 'process',
  onSuccess,
}) => {
  const { notify } = useToast();
  const methodFormRef = useRef<PaymentMethodFormHandle | null>(null);
  const [mode, setMode] = useState<PaymentProcessModalMode>(initialMode);
  const [customersList, setCustomersList] = useState<CustomerRow[]>(passedCustomers || []);
  const [selectedCustId, setSelectedCustId] = useState<number>(customerId > 0 ? customerId : 0);
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [methodBusy, setMethodBusy] = useState(false);
  const [methodExportBusy, setMethodExportBusy] = useState(false);
  const [methodMop, setMethodMop] = useState('CREDIT CARD');
  const [profileNonce, setProfileNonce] = useState(0);
  const [preferredPayId, setPreferredPayId] = useState<number>(initialPayId);
  const [profile, setProfile] = useState<{
    customer_id: number;
    customer_no?: string;
    customer_name: string;
    customer_email: string;
    customer_phone?: string;
    defaultTerms?: string;
    defaultBillingAddress?: string;
    defaultShippingAddress?: string;
    payments: PaymentRow[];
    open_invoices: OpenInvoiceOption[];
  } | null>(null);

  useEffect(() => {
    if (passedCustomers && passedCustomers.length > 0) {
      setCustomersList(passedCustomers);
    }
  }, [passedCustomers]);

  useEffect(() => {
    if (!open) return;
    setMode(initialMode);
    setPreferredPayId(initialPayId);
    if (customerId > 0) {
      setSelectedCustId(customerId);
    } else {
      setSelectedCustId(0);
      setProfile(null);
    }
    if ((!passedCustomers || passedCustomers.length === 0) && customerId <= 0) {
      erpService
        .listCustomers('')
        .then((res) => {
          if (res?.success && Array.isArray(res.data)) {
            setCustomersList(res.data);
          }
        })
        .catch(() => {});
    }
  }, [open, customerId, initialPayId, initialMode, passedCustomers]);

  useEffect(() => {
    if (!open || selectedCustId > 0 || !initialCustomerName.trim() || customersList.length === 0) return;
    const needle = initialCustomerName.trim().toUpperCase();
    const matched = customersList.find((c) => String(c.customer_name || '').trim().toUpperCase() === needle);
    if (matched) {
      setSelectedCustId(Number(matched.customer_id));
    }
  }, [open, selectedCustId, initialCustomerName, customersList]);

  useEffect(() => {
    if (!open || selectedCustId <= 0) {
      if (selectedCustId <= 0) setProfile(null);
      return;
    }
    let cancelled = false;
    setLoading(true);
    paymentService
      .getCustomerProfile(selectedCustId)
      .then((res) => {
        if (!cancelled && res?.success && res.data) {
          const c = res.data.customer;
          const nextPayments = res.data.payments || [];
          setProfile({
            customer_id: c.customer_id,
            customer_no: c.customer_no,
            customer_name: c.customer_name,
            customer_email: c.customer_email || '',
            customer_phone: c.customer_phone || '',
            defaultTerms: c.payment_terms_label || 'NET 30',
            defaultBillingAddress: c.billing_address || c.shipping_address || '',
            defaultShippingAddress: c.shipping_address || '',
            payments: nextPayments,
            open_invoices: res.data.open_invoices || [],
          });
        }
      })
      .catch((err: any) => {
        if (!cancelled) {
          if (err?.status === 423) triggerPaymentGateLockEvent();
          notify(err?.message || 'Unable to load customer payment profile.', 'error');
        }
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [open, selectedCustId, profileNonce, notify]);

  const canSwitchCustomer = customerId <= 0;
  const activeCustomerTitle =
    profile?.customer_name ||
    customersList.find((c) => Number(c.customer_id) === selectedCustId)?.customer_name ||
    initialCustomerName ||
    '';
  const isAnyBusy = busy || methodBusy || methodExportBusy;
  const isMethodCardMode = methodMop === 'CREDIT CARD';
  const modalTitle =
    mode === 'method'
      ? activeCustomerTitle
        ? `Add Payment Method — ${activeCustomerTitle}`
        : 'Add Payment Method'
      : activeCustomerTitle
        ? `Add Payment Process — ${activeCustomerTitle}`
        : 'Add Payment Process';
  const modalSubtitle =
    mode === 'process'
      ? 'Charge card, sync Process Tracker / ERP Invoices, and auto-email CC & Invoice PDFs'
      : 'Register an encrypted card, ACH, or cheque profile in the Payment Vault';

  const fixedCustomerForMethod =
    !canSwitchCustomer && profile
      ? {
          customer_id: profile.customer_id,
          customer_name: profile.customer_name,
          customer_no: profile.customer_no,
          customer_email: profile.customer_email,
          customer_phone: profile.customer_phone,
          defaultTerms: profile.defaultTerms,
          defaultBillingAddress: profile.defaultBillingAddress,
          defaultShippingAddress: profile.defaultShippingAddress,
        }
      : null;

  return (
    <Modal
      open={open}
      onClose={() => !isAnyBusy && onClose()}
      title={modalTitle}
      subtitle={modalSubtitle}
      icon={mode === 'process' ? <CreditCard /> : <Plus />}
      tone="indigo"
      size="2xl"
      footer={
        mode === 'process' ? (
          <>
            <button type="button" onClick={onClose} disabled={isAnyBusy} className="cust-btn cust-btn--secondary">
              Close
            </button>
            {!loading && profile && (
              <button type="submit" form="modal-manual-auth-form" disabled={busy} className="cust-btn cust-btn--primary">
                <ShieldCheck /> {busy ? 'Processing...' : 'Authorize & Charge Card'}
              </button>
            )}
          </>
        ) : (
          <div className="w-full flex flex-wrap items-center justify-between gap-2">
            <button
              type="button"
              onClick={() => void methodFormRef.current?.exportFormPdf()}
              disabled={methodExportBusy}
              className="cust-btn cust-btn--secondary"
            >
              <FileDown className="w-4 h-4" />
              {methodExportBusy
                ? 'Generating PDF…'
                : `Export ${isMethodCardMode ? 'CC' : methodMop === 'ACH' ? 'ACH' : methodMop} Form PDF`}
            </button>
            <div className="flex items-center gap-2">
              <button type="button" onClick={onClose} disabled={isAnyBusy} className="cust-btn cust-btn--secondary">
                Cancel
              </button>
              <button type="submit" form="modal-pay-method-form" disabled={methodBusy} className="cust-btn cust-btn--primary">
                <CheckCircle2 /> {methodBusy ? 'Saving...' : 'Save Payment Method'}
              </button>
            </div>
          </div>
        )
      }
    >
      <div className="space-y-4">
        {/* Refined mode switcher: Add Payment Process vs Add Payment Method */}
        <div className="flex items-center justify-between flex-wrap gap-3 pb-1 border-b border-slate-100 dark:border-slate-800/80">
          <div
            role="tablist"
            aria-label="Payment modal mode"
            className="relative grid grid-cols-2 w-full sm:w-[400px] p-1 rounded-xl bg-slate-100/90 dark:bg-slate-800/80 border border-slate-200/90 dark:border-slate-700/80"
          >
            <span
              aria-hidden="true"
              className="pointer-events-none absolute top-1 bottom-1 left-1 w-[calc(50%-0.25rem)] rounded-lg bg-gradient-to-r from-[#7C5CFF] to-[#2F6BFF] shadow-sm shadow-indigo-500/30 transition-transform duration-200 ease-out"
              style={{ transform: mode === 'method' ? 'translateX(100%)' : 'translateX(0)' }}
            />
            <button
              type="button"
              role="tab"
              aria-selected={mode === 'process'}
              disabled={isAnyBusy}
              onClick={() => setMode('process')}
              className={`relative z-10 inline-flex items-center justify-center gap-2 h-9 px-3 rounded-lg text-xs sm:text-[13px] font-semibold transition-colors whitespace-nowrap cursor-pointer ${
                mode === 'process'
                  ? 'text-white'
                  : 'text-slate-600 dark:text-slate-300 hover:text-indigo-700 dark:hover:text-indigo-200'
              }`}
            >
              <ShieldCheck className="w-4 h-4 shrink-0" />
              <span>Add Payment Process</span>
            </button>
            <button
              type="button"
              role="tab"
              aria-selected={mode === 'method'}
              disabled={isAnyBusy}
              onClick={() => setMode('method')}
              className={`relative z-10 inline-flex items-center justify-center gap-2 h-9 px-3 rounded-lg text-xs sm:text-[13px] font-semibold transition-colors whitespace-nowrap cursor-pointer ${
                mode === 'method'
                  ? 'text-white'
                  : 'text-slate-600 dark:text-slate-300 hover:text-indigo-700 dark:hover:text-indigo-200'
              }`}
            >
              <Plus className="w-4 h-4 shrink-0" />
              <span>Add Payment Method</span>
            </button>
          </div>
          {profile && mode === 'process' && (
            <div className="flex items-center gap-2 text-xs">
              <span className="inline-flex items-center gap-1.5 rounded-full bg-indigo-50 dark:bg-indigo-950/50 border border-indigo-200/70 dark:border-indigo-800/60 px-2.5 py-1 font-semibold text-indigo-700 dark:text-indigo-300">
                <CreditCard className="w-3.5 h-3.5" />
                {profile.payments.length} Saved {profile.payments.length === 1 ? 'Method' : 'Methods'}
              </span>
              <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-50 dark:bg-amber-950/50 border border-amber-200/70 dark:border-amber-800/60 px-2.5 py-1 font-semibold text-amber-700 dark:text-amber-300">
                <Receipt className="w-3.5 h-3.5" />
                {profile.open_invoices.length} Open {profile.open_invoices.length === 1 ? 'Invoice' : 'Invoices'}
              </span>
            </div>
          )}
        </div>

        {mode === 'process' ? (
          <>
            {canSwitchCustomer && (
              <div className="rounded-2xl border border-slate-200/90 dark:border-slate-700/80 bg-slate-50/75 dark:bg-slate-800/35 px-4 py-3.5">
                <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
                  <div className="flex-1 min-w-0 max-w-xl">
                    <label className="cust-label !mb-1.5" htmlFor="ma-customer-picker">
                      <Building2 className="trk-label-icon" />
                      <span>Customer / Pharmacy <span className="cust-req">*</span></span>
                    </label>
                    <CustomerSelect
                      id="ma-customer-picker"
                      customers={customersList}
                      value={selectedCustId > 0 ? String(selectedCustId) : ''}
                      onChange={(nextCid) => {
                        setPreferredPayId(0);
                        setSelectedCustId(Number(nextCid || 0));
                      }}
                      placeholder="Search customer by name or #..."
                    />
                  </div>
                  {profile && (
                    <button
                      type="button"
                      onClick={() => setMode('method')}
                      className="cust-btn cust-btn--secondary cust-btn--sm shrink-0"
                    >
                      <Plus />
                      <span>New Payment Method</span>
                    </button>
                  )}
                </div>
              </div>
            )}

            {selectedCustId <= 0 ? (
              <div className="rounded-2xl border border-dashed border-slate-200 dark:border-slate-700 bg-slate-50/60 dark:bg-slate-800/25 py-12 px-4 text-center">
                <span className="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-indigo-50 dark:bg-indigo-950/60 text-indigo-600 dark:text-indigo-300 border border-indigo-100 dark:border-indigo-800/50 mb-3">
                  <Building2 className="w-5 h-5" />
                </span>
                <p className="text-sm font-semibold text-slate-700 dark:text-slate-200">
                  Choose a customer to get started
                </p>
                <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                  Saved payment methods, open invoices, and the registered email will load automatically.
                </p>
              </div>
            ) : loading || !profile ? (
              <div className="rounded-2xl border border-slate-200/80 dark:border-slate-800 bg-slate-50/60 dark:bg-slate-800/25 py-12 text-center text-sm text-slate-500 dark:text-slate-400">
                Loading customer cards and unpaid invoices...
              </div>
            ) : (
              <ManualAuthPanel
                customerId={selectedCustId}
                customerName={profile.customer_name}
                customerEmail={profile.customer_email}
                payments={profile.payments}
                openInvoices={profile.open_invoices}
                initialPayId={preferredPayId}
                initialInvoiceNo={initialInvoiceNo}
                initialAmount={initialAmount}
                formId="modal-manual-auth-form"
                onBusyChange={setBusy}
                onAddPaymentMethod={() => setMode('method')}
                onSuccess={() => {
                  setProfileNonce((n) => n + 1);
                  onSuccess?.();
                }}
              />
            )}
          </>
        ) : (
          <PaymentMethodFormContent
            ref={methodFormRef}
            active={open && mode === 'method'}
            editingPay={null}
            customers={customersList}
            fixedCustomer={fixedCustomerForMethod}
            defaultCustomerId={canSwitchCustomer && selectedCustId > 0 ? selectedCustId : undefined}
            formId="modal-pay-method-form"
            onBusyChange={setMethodBusy}
            onExportBusyChange={setMethodExportBusy}
            onMopChange={setMethodMop}
            onCustomerChange={(cid) => {
              if (canSwitchCustomer && cid > 0) {
                setPreferredPayId(0);
                setSelectedCustId(cid);
              }
            }}
            onSaved={(savedCustId) => {
              if (savedCustId && savedCustId > 0) {
                setSelectedCustId(savedCustId);
              }
              setPreferredPayId(0);
              setProfileNonce((n) => n + 1);
              setMode('process');
              onSuccess?.();
            }}
          />
        )}
      </div>
    </Modal>
  );
};
