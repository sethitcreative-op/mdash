import React, { useEffect, useState } from 'react';
import {
  AlertTriangle,
  ArrowRight,
  CheckCircle2,
  History,
  RotateCcw,
  ShieldCheck,
  Wallet,
  XCircle,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtDate, fmtMoney, todayYmd } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { ErpLineItemsEditor } from '../erp/ErpLineItemsEditor';
import { ErpProductPickerModal } from '../erp/ErpModals';
import type { CustomerRow, ErpLineItem } from '../../types';

export const CM_REASONS = [
  'Damaged Items',
  'Missing / Short Items',
  'Returned Items',
  'Delayed Order Compensation',
  'Price Adjustment',
  'Invoice Correction',
  'Other Client Compensation',
];

interface NewCreditMemoModalProps {
  open: boolean;
  onClose: () => void;
  customers: CustomerRow[];
  initialCustomerId?: number;
  isAgentSubmission?: boolean;
  onSaved: () => void;
}

export const NewCreditMemoModal: React.FC<NewCreditMemoModalProps> = ({
  open,
  onClose,
  customers,
  initialCustomerId = 0,
  isAgentSubmission = false,
  onSaved,
}) => {
  const { notify } = useToast();
  const [busy, setBusy] = useState(false);
  const [cmCustId, setCmCustId] = useState<number | ''>('');
  const [cmRecipient, setCmRecipient] = useState('');
  const [cmAddress, setCmAddress] = useState('');
  const [cmTerms, setCmTerms] = useState('Due on receipt');
  const [cmDate, setCmDate] = useState(todayYmd());
  const [cmNo, setCmNo] = useState('');
  const [cmAmt, setCmAmt] = useState('');
  const [cmDiscRate, setCmDiscRate] = useState(0);
  const [cmItems, setCmItems] = useState<ErpLineItem[]>([]);
  const [cmPickerOpen, setCmPickerOpen] = useState(false);
  const [cmReason, setCmReason] = useState(CM_REASONS[0]);
  const [cmNotes, setCmNotes] = useState('');
  const [cmSourceInvType, setCmSourceInvType] = useState<'NONE' | 'ERP_INVOICE' | 'MAIN_TRACKER'>('NONE');
  const [cmSourceInvId, setCmSourceInvId] = useState<number>(0);
  const [cmOpenInvoices, setCmOpenInvoices] = useState<any[]>([]);
  const [cmPdf, setCmPdf] = useState<File | null>(null);
  const [irPdf, setIrPdf] = useState<File | null>(null);

  const validCmItems = cmItems.filter((it) => it.description.trim() !== '');
  const cmSubtotal =
    Math.round(
      validCmItems.reduce(
        (s, it) =>
          s +
          (Number(it.qty) || 0) *
            (Number(it.unit_price) || 0) *
            (1 - (Number(it.discount_pct) || 0) / 100),
        0
      ) * 100
    ) / 100;
  const cmDiscAmt =
    Math.round(cmSubtotal * (Math.min(100, Math.max(0, Number(cmDiscRate) || 0)) / 100) * 100) / 100;
  const cmItemsTotal = Math.max(0, Math.round((cmSubtotal - cmDiscAmt) * 100) / 100);

  const handleCustomerPick = async (cid: number) => {
    setCmCustId(cid || '');
    setCmSourceInvType('NONE');
    setCmSourceInvId(0);
    setCmOpenInvoices([]);
    if (cid > 0) {
      const [invRes, custRes] = await Promise.all([
        erpService.listOpenInvoicesForCredit(cid).catch(() => ({ data: [] })),
        erpService.getCustomerDetail(cid).catch(() => ({ data: null })),
      ]);
      setCmOpenInvoices(invRes?.data || []);
      const c = custRes?.data;
      if (c) {
        setCmRecipient(c.customer_contact || c.contacts?.[0]?.contact_name || '');
        setCmAddress(c.billing_address || c.shipping_address || '');
        setCmTerms(c.payment_terms_label || 'Due on receipt');
      }
    } else {
      setCmRecipient('');
      setCmAddress('');
      setCmTerms('Due on receipt');
    }
  };

  useEffect(() => {
    if (!open) return;
    setCmDate(todayYmd());
    setCmNo('');
    setCmAmt('');
    setCmDiscRate(0);
    setCmItems([]);
    setCmReason(CM_REASONS[0]);
    setCmNotes('');
    setCmPdf(null);
    setIrPdf(null);
    if (initialCustomerId > 0) {
      void handleCustomerPick(initialCustomerId);
    } else {
      setCmCustId('');
      setCmRecipient('');
      setCmAddress('');
      setCmTerms('Due on receipt');
      setCmSourceInvType('NONE');
      setCmSourceInvId(0);
      setCmOpenInvoices([]);
    }
  }, [open, initialCustomerId]);

  const handleCreateCm = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!cmCustId) {
      notify('Please select a Pharmacy / Customer.', 'warning');
      return;
    }
    const amt = validCmItems.length > 0 ? cmItemsTotal : parseFloat(cmAmt);
    if (!Number.isFinite(amt) || amt <= 0) {
      notify(
        validCmItems.length > 0
          ? 'Line items total must be greater than $0.00.'
          : 'Add product line items or enter a Credit Amount greater than $0.00.',
        'warning'
      );
      return;
    }
    setBusy(true);
    try {
      const fd = new FormData();
      fd.append('customer_id', String(cmCustId));
      fd.append('date', cmDate);
      fd.append('credit_no', cmNo.trim());
      fd.append('balance_credit', String(amt));
      fd.append('reason', cmReason);
      fd.append('notes', cmNotes.trim());
      fd.append('recipient_contact', cmRecipient.trim());
      fd.append('address', cmAddress.trim());
      fd.append('payment_terms', cmTerms.trim() || 'Due on receipt');
      fd.append('discount_rate', String(cmDiscRate || 0));
      if (validCmItems.length > 0) {
        fd.append('items', JSON.stringify(validCmItems));
      }
      if (cmSourceInvType === 'ERP_INVOICE' && cmSourceInvId > 0) {
        fd.append('source_invoice_id', String(cmSourceInvId));
      } else if (cmSourceInvType === 'MAIN_TRACKER' && cmSourceInvId > 0) {
        fd.append('source_main_tracker_id', String(cmSourceInvId));
      }
      if (cmPdf) fd.append('credit_memo_pdf', cmPdf);
      if (irPdf) fd.append('incident_report_pdf', irPdf);

      const res = await erpService.saveCreditMemo(fd);
      if (res?.success) {
        notify(
          res.message ||
            (isAgentSubmission
              ? 'Credit Memo submitted for Admin approval.'
              : 'Credit Memo saved.'),
          'success'
        );
        onClose();
        onSaved();
      } else {
        notify(res?.message || 'Unable to save Credit Memo.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save Credit Memo.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <Modal
        open={open}
        onClose={() => !busy && onClose()}
        title={isAgentSubmission ? 'Submit Credit Memo for Approval' : 'New Credit Memo'}
        subtitle={
          isAgentSubmission
            ? 'Submit a credit memo request with items or lump-sum amount for Admin review and approval'
            : 'Add credited products or enter a lump-sum amount; auto-generates a Credit Memo PDF with optional PDF attachment'
        }
        icon={<Wallet />}
        tone="teal"
        size="2xl"
        footer={
          <>
            <button
              type="button"
              disabled={busy}
              onClick={onClose}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="submit"
              form="erp-new-cm-form"
              disabled={busy}
              className="cust-btn cust-btn--primary"
            >
              {busy
                ? isAgentSubmission
                  ? 'Submitting...'
                  : 'Saving...'
                : isAgentSubmission
                  ? 'Submit for Approval'
                  : 'Save Credit Memo'}
            </button>
          </>
        }
      >
        <form id="erp-new-cm-form" onSubmit={handleCreateCm} className="space-y-4">
          {isAgentSubmission && (
            <div className="cust-info-banner">
              <ShieldCheck className="w-4 h-4 shrink-0" />
              <span className="text-sm">
                This Credit Memo will be placed in <strong>Pending Approval</strong> and sent to Admin
                for review. It cannot be applied to invoices until approved.
              </span>
            </div>
          )}
          <div className="erp-editor-grid">
            <div className="cust-info-card">
              <div className="cust-info-card__label">Customer &amp; Recipient Details</div>
              <div className="erp-field-stack">
                <div>
                  <label className="cust-label">
                    Customer <span className="cust-req">*</span>
                  </label>
                  <select
                    required
                    value={cmCustId}
                    onChange={(e) => handleCustomerPick(Number(e.target.value) || 0)}
                    className="cust-select !w-full"
                  >
                    <option value="">-- Select Pharmacy / Customer --</option>
                    {customers.map((c) => (
                      <option key={c.customer_id} value={c.customer_id}>
                        {c.display_label || c.customer_name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="cust-label">Recipient</label>
                  <input
                    type="text"
                    value={cmRecipient}
                    onChange={(e) => setCmRecipient(e.target.value)}
                    placeholder="Contact name"
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label">Address</label>
                  <textarea
                    rows={2}
                    value={cmAddress}
                    onChange={(e) => setCmAddress(e.target.value)}
                    className="cust-input erp-textarea"
                  />
                </div>
              </div>
            </div>

            <div className="cust-info-card">
              <div className="cust-info-card__label">Credit Schedule, Reason &amp; Source Invoice</div>
              <div className="erp-field-stack">
                <div className="erp-field-row2">
                  <div>
                    <label className="cust-label">
                      Date <span className="cust-req">*</span>
                    </label>
                    <input
                      type="date"
                      required
                      value={cmDate}
                      onChange={(e) => setCmDate(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">Credit #</label>
                    <input
                      type="text"
                      placeholder="Auto (CM-*) if blank"
                      value={cmNo}
                      onChange={(e) => setCmNo(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                </div>
                <div className="erp-field-row2">
                  <div>
                    <label className="cust-label">Payment Terms</label>
                    <input
                      type="text"
                      value={cmTerms}
                      onChange={(e) => setCmTerms(e.target.value)}
                      className="cust-input"
                    />
                  </div>
                  <div>
                    <label className="cust-label">
                      Reason <span className="cust-req">*</span>
                    </label>
                    <select
                      value={cmReason}
                      onChange={(e) => setCmReason(e.target.value)}
                      className="cust-select !w-full"
                    >
                      {CM_REASONS.map((r) => (
                        <option key={r} value={r}>
                          {r}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>
                <div>
                  <label className="cust-label">
                    Direct Apply to Unpaid Invoice (optional — blank holds as Store Credit)
                  </label>
                  <select
                    value={cmSourceInvType === 'NONE' ? '' : `${cmSourceInvType}:${cmSourceInvId}`}
                    onChange={(e) => {
                      const val = e.target.value;
                      if (!val) {
                        setCmSourceInvType('NONE');
                        setCmSourceInvId(0);
                      } else {
                        const [t, idS] = val.split(':');
                        setCmSourceInvType(t === 'MAIN_TRACKER' ? 'MAIN_TRACKER' : 'ERP_INVOICE');
                        setCmSourceInvId(Number(idS) || 0);
                      }
                    }}
                    className="cust-select !w-full"
                  >
                    <option value="">
                      Hold as Available Store Credit (Paid order / Wait for next order)
                    </option>
                    {cmOpenInvoices.map((inv) => (
                      <option
                        key={`${inv.target_type}:${inv.id}`}
                        value={`${inv.target_type}:${inv.id}`}
                      >
                        Apply directly to {inv.invoice_no} ({inv.invoice_date}) — Balance Due:{' '}
                        {fmtMoney(inv.balance_due)}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            </div>
          </div>

          <ErpLineItemsEditor
            items={cmItems}
            onChange={setCmItems}
            onOpenPicker={() => setCmPickerOpen(true)}
            addPickerLabel="Add Product or Service"
            emptyText='No product items added yet. Click "Add Product or Service" to credit specific items, or enter a lump-sum Credit Amount below.'
          />

          <div className="erp-editor-grid">
            <div className="cust-info-card erp-field-stack">
              <div>
                <label className="cust-label">Document Note / Details</label>
                <textarea
                  rows={2}
                  value={cmNotes}
                  onChange={(e) => setCmNotes(e.target.value)}
                  placeholder="Damaged lot, shortage details, or compensation note..."
                  className="cust-input erp-textarea"
                />
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="cust-label">Credit Memo PDF (optional upload)</label>
                  <input
                    type="file"
                    accept="application/pdf"
                    onChange={(e) => setCmPdf(e.target.files?.[0] || null)}
                    className="cust-input text-xs"
                  />
                </div>
                <div>
                  <label className="cust-label">Incident Report PDF (optional upload)</label>
                  <input
                    type="file"
                    accept="application/pdf"
                    onChange={(e) => setIrPdf(e.target.files?.[0] || null)}
                    className="cust-input text-xs"
                  />
                </div>
              </div>
            </div>

            <div className="erp-totals-card">
              <div className="cust-info-card__label" style={{ marginBottom: 4 }}>
                Credit Memo Summary
              </div>
              {validCmItems.length > 0 ? (
                <>
                  <div className="erp-totals-row">
                    <span>Subtotal</span>
                    <span className="cust-num">{fmtMoney(cmSubtotal)}</span>
                  </div>
                  <div className="erp-totals-row">
                    <span>Discount Rate (%)</span>
                    <input
                      type="number"
                      min="0"
                      max="100"
                      step="0.01"
                      value={cmDiscRate}
                      onChange={(e) => setCmDiscRate(parseFloat(e.target.value) || 0)}
                      className="cust-input cust-input--sm erp-totals-disc-input"
                    />
                  </div>
                  <div className="erp-totals-row">
                    <span>Discount Amount</span>
                    <span className="cust-num">-{fmtMoney(cmDiscAmt)}</span>
                  </div>
                  <hr className="erp-totals-divider" />
                  <div className="erp-totals-grand">
                    <span>Total Credit</span>
                    <span className="cust-num">{fmtMoney(cmItemsTotal)}</span>
                  </div>
                </>
              ) : (
                <div className="space-y-2 pt-1">
                  <label className="cust-label">
                    Lump-Sum Credit Amount (USD) <span className="cust-req">*</span>
                  </label>
                  <input
                    type="number"
                    step="0.01"
                    min="0.01"
                    placeholder="0.00"
                    value={cmAmt}
                    onChange={(e) => setCmAmt(e.target.value)}
                    className="cust-input"
                  />
                  <p className="text-[11px] text-slate-500 dark:text-slate-400">
                    Used when issuing a dollar credit without itemized product rows.
                  </p>
                </div>
              )}
            </div>
          </div>
        </form>
      </Modal>

      <ErpProductPickerModal
        open={cmPickerOpen}
        canCreateProduct={false}
        onClose={() => setCmPickerOpen(false)}
        onOpenNewProduct={() => {}}
        onSelect={(p) => {
          const item: ErpLineItem = {
            product_id: p.id,
            sku: p.sku || '',
            description: p.name + (p.description && p.description !== p.name ? ` - ${p.description}` : ''),
            pack_qty: 1,
            qty: 1,
            unit_price: p.final_price || 0,
            discount_pct: 0,
            location: p.default_location || 'MAIN WAREHOUSE',
          };
          setCmItems((prev) => [...prev, item]);
        }}
        onSelectMultiple={(products) => {
          const nextItems: ErpLineItem[] = products.map((p) => ({
            product_id: p.id,
            sku: p.sku || '',
            description: p.name + (p.description && p.description !== p.name ? ` - ${p.description}` : ''),
            pack_qty: 1,
            qty: 1,
            unit_price: p.final_price || 0,
            discount_pct: 0,
            location: p.default_location || 'MAIN WAREHOUSE',
          }));
          setCmItems((prev) => [...prev, ...nextItems]);
          notify(`Added ${nextItems.length} ${nextItems.length === 1 ? 'item' : 'items'} to credit memo.`, 'success');
        }}
      />
    </>
  );
};

interface ReviewCreditMemoModalProps {
  creditMemo: any | null;
  onClose: () => void;
  onReviewed: () => void;
}

export const ReviewCreditMemoModal: React.FC<ReviewCreditMemoModalProps> = ({
  creditMemo,
  onClose,
  onReviewed,
}) => {
  const { notify } = useToast();
  const [notes, setNotes] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    setNotes('');
  }, [creditMemo]);

  const handleDecision = async (decision: 'approve' | 'reject') => {
    if (!creditMemo) return;
    if (decision === 'reject' && !notes.trim()) {
      notify('Please enter a reason when rejecting a credit memo.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.reviewCreditMemo(
        Number(creditMemo.creditmemo_id),
        decision,
        notes.trim()
      );
      if (res?.success) {
        notify(
          res.message || (decision === 'approve' ? 'Credit Memo approved.' : 'Credit Memo rejected.'),
          'success'
        );
        onClose();
        onReviewed();
      } else {
        notify(res?.message || 'Unable to process review decision.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to process review decision.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={Boolean(creditMemo)}
      onClose={() => !busy && onClose()}
      title={`Review Credit Memo ${creditMemo?.credit_no || ''}`}
      subtitle="Approve to activate Store Credit / linked invoice deduction, or reject with a reason"
      icon={<ShieldCheck />}
      tone="amber"
      size="md"
      footer={
        <div className="flex flex-wrap items-center justify-between gap-2 w-full">
          <button
            type="button"
            disabled={busy}
            onClick={onClose}
            className="cust-btn cust-btn--secondary"
          >
            Cancel
          </button>
          <div className="flex flex-wrap items-center gap-2">
            <button
              type="button"
              disabled={busy}
              onClick={() => handleDecision('reject')}
              className="cust-btn cust-btn--danger"
            >
              <XCircle />
              <span>Reject</span>
            </button>
            <button
              type="button"
              disabled={busy}
              onClick={() => handleDecision('approve')}
              className="cust-btn cust-btn--primary"
            >
              <CheckCircle2 />
              <span>{busy ? 'Processing...' : 'Approve Credit Memo'}</span>
            </button>
          </div>
        </div>
      }
    >
      {creditMemo && (
        <div className="space-y-4">
          <div className="cust-modal-panel !mt-0">
            <div className="cust-modal-section-label">Submission Summary</div>
            <div className="cust-kv">
              <span>Pharmacy</span>
              <span className="font-semibold">{creditMemo.pharmacy_name || '—'}</span>
            </div>
            <div className="cust-kv">
              <span>Credit #</span>
              <span className="cust-mono">{creditMemo.credit_no || '—'}</span>
            </div>
            <div className="cust-kv">
              <span>Date</span>
              <span className="cust-mono">{fmtDate(creditMemo.date)}</span>
            </div>
            <div className="cust-kv">
              <span>Amount</span>
              <span className="font-bold text-emerald-700 dark:text-emerald-300">
                {fmtMoney(creditMemo.balance_credit)}
              </span>
            </div>
            <div className="cust-kv">
              <span>Reason</span>
              <span>{creditMemo.reason || 'Damaged Items'}</span>
            </div>
            <div className="cust-kv">
              <span>Submitted By</span>
              <span>{creditMemo.submitted_by_name || creditMemo.uploaded_by || '—'}</span>
            </div>
            {creditMemo.source_invoice_no && (
              <div className="cust-kv">
                <span>Requested Invoice</span>
                <span className="cust-no-chip">{creditMemo.source_invoice_no}</span>
              </div>
            )}
            {creditMemo.notes && (
              <div className="cust-kv">
                <span>Agent Notes</span>
                <span>{creditMemo.notes}</span>
              </div>
            )}
          </div>

          <div>
            <label htmlFor="cmReviewNotes" className="cust-label">
              Admin Review Notes <span className="text-[11px] font-normal text-slate-400">(required if rejecting)</span>
            </label>
            <textarea
              id="cmReviewNotes"
              rows={3}
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
              placeholder="Approval note or reason for rejection..."
              className="cust-input erp-textarea"
            />
          </div>
        </div>
      )}
    </Modal>
  );
};

interface ApplyCreditMemoModalProps {
  creditMemo: any | null;
  onClose: () => void;
  onApplied: () => void;
}

export const ApplyCreditMemoModal: React.FC<ApplyCreditMemoModalProps> = ({
  creditMemo,
  onClose,
  onApplied,
}) => {
  const { notify } = useToast();
  const [busy, setBusy] = useState(false);
  const [loadingInvs, setLoadingInvs] = useState(false);
  const [applyInvoices, setApplyInvoices] = useState<any[]>([]);
  const [applySelInv, setApplySelInv] = useState('');
  const [applyAmt, setApplyAmt] = useState('');
  const [applyNotes, setApplyNotes] = useState('');

  useEffect(() => {
    if (!creditMemo) return;
    setApplySelInv('');
    setApplyAmt(String(creditMemo.remaining_credit || creditMemo.balance_credit || '0'));
    setApplyNotes('');
    setApplyInvoices([]);
    if (Number(creditMemo.customer_id) > 0) {
      setLoadingInvs(true);
      erpService
        .listOpenInvoicesForCredit(Number(creditMemo.customer_id))
        .then((res) => setApplyInvoices(res?.data || []))
        .catch(() => setApplyInvoices([]))
        .finally(() => setLoadingInvs(false));
    }
  }, [creditMemo]);

  const handleApplyCm = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!creditMemo || !applySelInv) {
      notify('Select an unpaid invoice to apply this credit to.', 'warning');
      return;
    }
    const [tType, tIdStr] = applySelInv.split(':');
    const amt = parseFloat(applyAmt);
    if (!Number.isFinite(amt) || amt <= 0) {
      notify('Enter a valid amount to apply.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.applyCreditMemo({
        creditmemo_id: Number(creditMemo.creditmemo_id),
        target_type: tType === 'MAIN_TRACKER' ? 'MAIN_TRACKER' : 'ERP_INVOICE',
        target_id: Number(tIdStr),
        amount: amt,
        notes: applyNotes,
        application_type: 'Store Credit Applied',
      });
      if (res?.success) {
        notify(res.message || 'Credit Memo applied to invoice.', 'success');
        onClose();
        onApplied();
      } else {
        notify(res?.message || 'Unable to apply Credit Memo.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to apply Credit Memo.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={Boolean(creditMemo)}
      onClose={() => !busy && onClose()}
      title={`Apply Credit Memo ${creditMemo?.credit_no || ''}`}
      subtitle={`Available Credit: ${fmtMoney(creditMemo?.remaining_credit)} for ${creditMemo?.pharmacy_name || ''}`}
      icon={<ArrowRight />}
      tone="teal"
      size="md"
      footer={
        <>
          <button
            type="button"
            disabled={busy}
            onClick={onClose}
            className="cust-btn cust-btn--secondary"
          >
            Cancel
          </button>
          <button
            type="submit"
            form="erp-apply-cm-form"
            disabled={busy}
            className="cust-btn cust-btn--primary"
          >
            {busy ? 'Applying...' : 'Apply to Invoice'}
          </button>
        </>
      }
    >
      <form id="erp-apply-cm-form" onSubmit={handleApplyCm} className="space-y-3.5">
        <div>
          <label className="cust-label">
            Target Unpaid Invoice <span className="cust-req">*</span>
          </label>
          <select
            required
            value={applySelInv}
            onChange={(e) => {
              const v = e.target.value;
              setApplySelInv(v);
              const found = applyInvoices.find((inv) => `${inv.target_type}:${inv.id}` === v);
              if (found) {
                const maxAllowed = Math.min(
                  Number(creditMemo?.remaining_credit || 0),
                  Number(found.balance_due || 0)
                );
                setApplyAmt(maxAllowed.toFixed(2));
              }
            }}
            className="cust-select !w-full"
          >
            <option value="">
              {loadingInvs ? 'Loading unpaid invoices...' : '-- Select Unpaid Invoice --'}
            </option>
            {applyInvoices.map((inv) => (
              <option key={`${inv.target_type}:${inv.id}`} value={`${inv.target_type}:${inv.id}`}>
                {inv.invoice_no} ({inv.invoice_date}) — Balance Due: {fmtMoney(inv.balance_due)}
              </option>
            ))}
          </select>
          {!loadingInvs && !applyInvoices.length && (
            <p className="text-xs text-amber-600 dark:text-amber-400 mt-1">
              {Number(creditMemo?.customer_id) > 0
                ? 'No unpaid invoices found for this pharmacy right now. Leave as Store Credit until their next order.'
                : 'This legacy credit memo is not yet linked to a Customer record. Edit the pharmacy name or apply from an invoice after linking.'}
            </p>
          )}
        </div>
        <div>
          <label className="cust-label">
            Amount to Apply (USD) <span className="cust-req">*</span>
          </label>
          <input
            type="number"
            step="0.01"
            min="0.01"
            required
            value={applyAmt}
            onChange={(e) => setApplyAmt(e.target.value)}
            className="cust-input"
          />
        </div>
        <div>
          <label className="cust-label">Notes</label>
          <input
            type="text"
            value={applyNotes}
            onChange={(e) => setApplyNotes(e.target.value)}
            placeholder="Applied to new order / invoice"
            className="cust-input"
          />
        </div>
      </form>
    </Modal>
  );
};

interface CreditMemoHistoryModalProps {
  creditMemo: any | null;
  canManage: boolean;
  onClose: () => void;
  onReversed: () => void;
}

export const CreditMemoHistoryModal: React.FC<CreditMemoHistoryModalProps> = ({
  creditMemo,
  canManage,
  onClose,
  onReversed,
}) => {
  const { notify } = useToast();
  const [busy, setBusy] = useState(false);
  const [revAppId, setRevAppId] = useState(0);
  const [revReason, setRevReason] = useState('');

  useEffect(() => {
    setRevAppId(0);
    setRevReason('');
  }, [creditMemo]);

  const handleReverseApp = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!revAppId || !revReason.trim()) {
      notify('Reversal reason is required.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.reverseCreditApp(revAppId, revReason.trim());
      if (res?.success) {
        notify('Credit application reversed and invoice reopened.', 'success');
        setRevAppId(0);
        setRevReason('');
        onClose();
        onReversed();
      } else {
        notify(res?.message || 'Unable to reverse application.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to reverse application.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={Boolean(creditMemo)}
      onClose={() => !busy && onClose()}
      title={`Applications for ${creditMemo?.credit_no || ''}`}
      subtitle={creditMemo?.pharmacy_name || ''}
      icon={<History />}
      tone="amber"
      size="lg"
    >
      {creditMemo && (
        <div className="space-y-4">
          <div className="cust-table-scroll">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>Date</th>
                  <th>Invoice #</th>
                  <th>Type</th>
                  <th className="cust-right">Amount</th>
                  <th>Applied By</th>
                  <th>Status</th>
                  <th className="cust-right">Action</th>
                </tr>
              </thead>
              <tbody>
                {(creditMemo.applications || []).map((a: any) => (
                  <tr key={a.app_id}>
                    <td>{fmtDate(a.applied_at)}</td>
                    <td>
                      <span className="cust-no-chip">{a.invoice_no}</span>
                    </td>
                    <td>{a.application_type}</td>
                    <td className="cust-right cust-num">{fmtMoney(a.applied_amount)}</td>
                    <td>{a.applied_by_name || '—'}</td>
                    <td>
                      {Number(a.is_reversed) === 1 ? (
                        <span
                          className="cust-status-pill cust-status-pill--inactive"
                          title={a.reverse_reason}
                        >
                          Reversed
                        </span>
                      ) : (
                        <span className="cust-status-pill cust-status-pill--active">Applied</span>
                      )}
                    </td>
                    <td className="cust-right">
                      {canManage && Number(a.is_reversed) !== 1 && (
                        <button
                          type="button"
                          onClick={() => setRevAppId(Number(a.app_id))}
                          className="cust-btn cust-btn--danger cust-btn--sm"
                        >
                          <RotateCcw />
                          <span>Reverse</span>
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {canManage && revAppId > 0 && (
            <form onSubmit={handleReverseApp} className="cust-modal-panel space-y-3">
              <div className="cust-warning-banner">
                <AlertTriangle className="w-4 h-4 shrink-0" />
                <span>
                  Reversing will restore this credit amount back to Store Credit and reopen the
                  invoice balance.
                </span>
              </div>
              <label className="cust-label">
                Reversal Reason <span className="cust-req">*</span>
              </label>
              <input
                type="text"
                required
                value={revReason}
                onChange={(e) => setRevReason(e.target.value)}
                placeholder="Why is this Credit Memo application being reversed?"
                className="cust-input"
              />
              <div className="flex justify-end gap-2">
                <button
                  type="button"
                  onClick={() => setRevAppId(0)}
                  className="cust-btn cust-btn--secondary cust-btn--sm"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={busy}
                  className="cust-btn cust-btn--danger cust-btn--sm"
                >
                  Confirm Reversal
                </button>
              </div>
            </form>
          )}
        </div>
      )}
    </Modal>
  );
};
