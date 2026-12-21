import React, { useEffect, useState } from 'react';
import {
  CheckCircle2,
  CreditCard,
  DollarSign,
  FileDown,
  Mail,
  Receipt,
  ShieldCheck,
} from 'lucide-react';
import { paymentService } from '../../services';
import { fmtMoney, todayYmd } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import { CardValidationCard } from './components/CardValidationBadge';
import { paymentRowToValidationPreview } from './paymentHelpers';
import type { CardValidationResult, OpenInvoiceOption, PaymentRow } from '../../types';

interface ManualAuthPanelProps {
  customerId: number;
  customerName: string;
  customerEmail?: string;
  payments: PaymentRow[];
  openInvoices: OpenInvoiceOption[];
  initialPayId?: number;
  formId?: string;
  onSuccess?: () => void;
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
  formId = 'manual-auth-form',
  onSuccess,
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

  useEffect(() => {
    if (initialPayId > 0) {
      setPayId(initialPayId);
    } else if (payments.length && !payments.some((p) => p.pay_id === payId)) {
      const avail = payments.find((p) => String(p.customer_status).toUpperCase() === 'AVAILABLE');
      setPayId(avail?.pay_id || payments[0].pay_id);
    }
  }, [initialPayId, payments, payId]);

  useEffect(() => {
    if (customerEmail && !recipientEmail) {
      setRecipientEmail(customerEmail);
    }
  }, [customerEmail, recipientEmail]);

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
          notify(`Manual authorization recorded (${fmtMoney(res.data.amount)}).`, 'success');
        }
        onSuccess?.();
      } else {
        const msg = res?.message || 'Unable to process manual authorization.';
        setErrorMsg(msg);
        notify(msg, 'error');
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
      }
      const msg = err?.message || 'Manual authorization failed.';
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
                <span>Manual Authorization Recorded — {fmtMoney(result.amount)}</span>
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
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 items-stretch">
          <div className="cust-modal-panel !mt-0 flex flex-col space-y-3">
            <div className="flex items-center justify-between gap-2">
              <div className="cust-modal-section-label !mb-0">1. Card &amp; Invoice Selection ({customerName})</div>
              {renderStatusBadge(isSectionOneComplete)}
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-1 gap-3">
            <div>
              <div className="flex items-center justify-between gap-2 mb-1">
                <label className="cust-label !mb-0" htmlFor="ma-card">
                  Payment Method / Card <span className="cust-req">*</span>
                </label>
                {isSelectedCreditCard && (
                  <button
                    type="button"
                    onClick={handleValidateSelectedCard}
                    disabled={validatingCard || !payId}
                    className="inline-flex items-center gap-1 text-[11px] font-semibold text-indigo-600 dark:text-indigo-300 hover:underline disabled:opacity-45"
                  >
                    <ShieldCheck className="w-3.5 h-3.5" />
                    <span>{validatingCard ? 'Validating...' : 'Validate Card'}</span>
                  </button>
                )}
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

            <div>
              <label className="cust-label" htmlFor="ma-open-inv">
                Link Unpaid Invoice (optional)
              </label>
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
              <label className="cust-label" htmlFor="ma-inv-no">
                <Receipt className="trk-label-icon" /> Invoice Number
              </label>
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
                className="cust-input cust-mono"
              />
            </div>

            <div>
              <label className="cust-label" htmlFor="ma-amount">
                <DollarSign className="trk-label-icon" /> Amount to Charge (USD) <span className="cust-req">*</span>
              </label>
              <input
                id="ma-amount"
                type="number"
                step="0.01"
                min="0.01"
                required
                value={amount}
                onChange={(e) => setAmount(e.target.value)}
                placeholder="0.00"
                className="cust-input cust-mono"
              />
            </div>
          </div>
        </div>

          <div className="cust-modal-panel !mt-0 flex flex-col space-y-3">
            <div className="flex items-center justify-between gap-2">
              <div className="cust-modal-section-label !mb-0">2. Authorization Details</div>
              {renderStatusBadge(isSectionTwoComplete)}
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className="cust-label" htmlFor="ma-date">Charge Date</label>
                <input
                  id="ma-date"
                  type="date"
                  required
                  value={chargeDate}
                  onChange={(e) => setChargeDate(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="ma-status">Status</label>
                <select
                  id="ma-status"
                  value={status}
                  onChange={(e) => setStatus(e.target.value)}
                  className="cust-select pay-select-full"
                >
                  <option value="PAID">PAID</option>
                  <option value="PAID IN ONE UP">PAID IN ONE UP</option>
                  <option value="PENDING">PENDING</option>
                  <option value="TO PROCESS">TO PROCESS</option>
                  <option value="DECLINED">DECLINED</option>
                </select>
              </div>
              <div className="sm:col-span-2">
                <label className="cust-label" htmlFor="ma-auth-by">Authorized By</label>
                <input
                  id="ma-auth-by"
                  type="text"
                  value={authorizedBy}
                  onChange={(e) => setAuthorizedBy(e.target.value)}
                  placeholder="Staff / Authorization source"
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="ma-auth-code">Auth Code (auto if blank)</label>
                <input
                  id="ma-auth-code"
                  type="text"
                  value={authCode}
                  onChange={(e) => setAuthCode(e.target.value)}
                  placeholder="Auto-generated if blank"
                  className="cust-input cust-mono"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="ma-trans-no">Transaction # (auto if blank)</label>
                <input
                  id="ma-trans-no"
                  type="text"
                  value={transNumber}
                  onChange={(e) => setTransNumber(e.target.value)}
                  placeholder="Auto-generated if blank"
                  className="cust-input cust-mono"
                />
              </div>
              <div className="sm:col-span-2">
                <label className="cust-label" htmlFor="ma-notes">Charge Notes</label>
                <input
                  id="ma-notes"
                  type="text"
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  placeholder="Optional remarks..."
                  className="cust-input"
                />
              </div>
            </div>
          </div>

          <div className="cust-modal-panel !mt-0 flex flex-col space-y-3">
            <div className="flex items-center justify-between gap-2">
              <div className="cust-modal-section-label !mb-0">3. Auto-Email CC Receipt &amp; Invoice PDF</div>
              {renderStatusBadge(isSectionThreeComplete)}
            </div>
            <label className="inline-flex items-center gap-2 text-xs font-semibold cursor-pointer text-slate-700 dark:text-slate-200">
              <input
                type="checkbox"
                checked={sendEmail}
                onChange={(e) => setSendEmail(e.target.checked)}
                className="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
              />
              <span>Send email automatically after charging</span>
            </label>

            {sendEmail && (
              <>
                <div className="pay-attach-banner">
                  <Mail className="w-4 h-4 shrink-0" />
                  <span>
                    Auto-attaches <strong>CC Charge Receipt PDF</strong> + <strong>Invoice PDF</strong> to the pharmacy&apos;s registered email.
                  </span>
                </div>
                <div className="grid grid-cols-1 gap-3">
                  <div>
                    <label className="cust-label" htmlFor="ma-email-to">
                      Pharmacy Registered Email <span className="cust-req">*</span>
                    </label>
                    <input
                      id="ma-email-to"
                      type="email"
                      required={sendEmail}
                      value={recipientEmail}
                      onChange={(e) => setRecipientEmail(e.target.value)}
                      placeholder="pharmacy@example.com"
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label" htmlFor="ma-email-cc">
                      CC Emails (optional)
                    </label>
                    <input
                      id="ma-email-cc"
                      type="text"
                      value={ccEmails}
                      onChange={(e) => setCcEmails(e.target.value)}
                      placeholder="Comma-separated CC emails"
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label" htmlFor="ma-email-subj">
                      Email Subject (optional)
                    </label>
                    <input
                      id="ma-email-subj"
                      type="text"
                      value={emailSubject}
                      onChange={(e) => setEmailSubject(e.target.value)}
                      placeholder={`Defaults to: Payment Receipt & Invoice #... - ${siteCompany.company_name || 'Medical General Products, LLC'}`}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label" htmlFor="ma-email-msg">
                      Custom Email Message (optional)
                    </label>
                    <textarea
                      id="ma-email-msg"
                      rows={2}
                      value={emailMessage}
                      onChange={(e) => setEmailMessage(e.target.value)}
                      placeholder="Leave blank for standard payment confirmation message..."
                      className="cust-input"
                    />
                  </div>
                </div>
              </>
            )}
          </div>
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

export const ManualAuthModal: React.FC<{
  open: boolean;
  onClose: () => void;
  customerId: number;
  initialPayId?: number;
  onSuccess?: () => void;
}> = ({ open, onClose, customerId, initialPayId = 0, onSuccess }) => {
  const { notify } = useToast();
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [profile, setProfile] = useState<{
    customer_name: string;
    customer_email: string;
    payments: PaymentRow[];
    open_invoices: OpenInvoiceOption[];
  } | null>(null);

  useEffect(() => {
    if (!open || customerId <= 0) return;
    setLoading(true);
    paymentService
      .getCustomerProfile(customerId)
      .then((res) => {
        if (res?.success && res.data) {
          setProfile({
            customer_name: res.data.customer.customer_name,
            customer_email: res.data.customer.customer_email || '',
            payments: res.data.payments || [],
            open_invoices: res.data.open_invoices || [],
          });
        }
      })
      .catch((err: any) => {
        if (err?.status === 423) triggerPaymentGateLockEvent();
        notify(err?.message || 'Unable to load customer payment profile.', 'error');
      })
      .finally(() => setLoading(false));
  }, [open, customerId, notify]);

  return (
    <Modal
      open={open}
      onClose={() => !busy && onClose()}
      title={`Manual Authorization — ${profile?.customer_name || 'Customer'}`}
      subtitle="Charge card, sync Process Tracker / ERP Invoices, and auto-email CC & Invoice PDFs"
      icon={<CreditCard />}
      tone="indigo"
      size="2xl"
      footer={
        <>
          <button type="button" onClick={onClose} disabled={busy} className="cust-btn cust-btn--secondary">
            Close
          </button>
          {!loading && profile && (
            <button type="submit" form="modal-manual-auth-form" disabled={busy} className="cust-btn cust-btn--primary">
              <ShieldCheck /> {busy ? 'Processing...' : 'Authorize & Charge Card'}
            </button>
          )}
        </>
      }
    >
      {loading || !profile ? (
        <div className="py-10 text-center text-sm text-slate-500 dark:text-slate-400">
          Loading customer cards and unpaid invoices...
        </div>
      ) : (
        <ManualAuthPanel
          customerId={customerId}
          customerName={profile.customer_name}
          customerEmail={profile.customer_email}
          payments={profile.payments}
          openInvoices={profile.open_invoices}
          initialPayId={initialPayId}
          formId="modal-manual-auth-form"
          onBusyChange={setBusy}
          onSuccess={onSuccess}
        />
      )}
    </Modal>
  );
};
