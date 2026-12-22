import React from 'react';
import {
  AlertTriangle,
  ArrowDownToLine,
  CheckCircle2,
  Mail,
  RotateCcw,
  ShieldCheck,
  Wallet,
  XCircle,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtMoney } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';
import type { SoCreditPlan } from '../../types';
import { ErpCreditPlanSelector, computeCreditPlanPreview, round2 } from './ErpCreditPlanSelector';

interface ErpWorkflowModalsProps {
  busyAction: boolean;
  setBusyAction: (busy: boolean) => void;

  // Verify Sales Order
  verifyModal: { open: boolean; so: any | null };
  verifyNotes: string;
  onCloseVerifyModal: () => void;
  onVerifyNotesChange: (val: string) => void;
  onVerifySoDecision: (decision: 'verify' | 'request_changes') => void;

  // $0.00 Line Item Confirmation
  zeroPriceModal: {
    open: boolean;
    soCode: string;
    targetLabel: string;
    items: { description: string; qty: number }[];
  };
  onCloseZeroPriceModal: () => void;
  onConfirmZeroPriceSubmit: () => void;

  // Receive PO
  receiveModal: { open: boolean; poId: number; poCode: string };
  recSupInv: string;
  recDate: string;
  recNotes: string;
  onCloseReceiveModal: () => void;
  onRecSupInvChange: (val: string) => void;
  onRecDateChange: (val: string) => void;
  onRecNotesChange: (val: string) => void;
  onReceivePo: () => void;

  // Cancel Invoice
  cancelInvModal: { open: boolean; invoiceId: number; invoiceNo: string };
  cancelInvReason: string;
  onCloseCancelInvModal: () => void;
  onCancelInvReasonChange: (val: string) => void;
  onCancelledInvoice: () => void;

  // SO Cancel Request / Respond
  soCancelReqModal: { open: boolean; soId: number; soCode: string; mode: 'request' | 'respond' };
  soCancelReqReason: string;
  onCloseSoCancelReqModal: () => void;
  onSoCancelReqReasonChange: (val: string) => void;
  onSoCancelReqResolved: (reloadSummaryToo: boolean) => void;

  // Apply Store Credit to Invoice
  invId: number;
  invNo: string;
  invTotalAmount: number;
  invAmountPaid: number;
  invCreditApplied: number;
  availableStoreCredits: any[];
  applyCreditModal: { open: boolean; notes: string };
  applyCreditPlan: SoCreditPlan;
  onCloseApplyCreditModal: () => void;
  onApplyCreditNotesChange: (notes: string) => void;
  onApplyCreditPlanChange: (plan: SoCreditPlan) => void;
  onCreditApplied: () => void;

  // Reverse Credit App
  reverseAppModal: { open: boolean; appId: number; creditNo: string; amount: number };
  reverseAppReason: string;
  onCloseReverseAppModal: () => void;
  onReverseAppReasonChange: (reason: string) => void;
  onCreditReversed: () => void;

  // Verify Invoice Paid
  verifyPaidModal: {
    open: boolean;
    invoiceId: number;
    invoiceNo: string;
    totalAmount: number;
    balanceDue: number;
    customerName?: string;
    customerEmail?: string;
  };
  verifyPaidMethod: string;
  verifyPaidNotes: string;
  verifyPaidRef: string;
  verifyPaidSendEmail: boolean;
  verifyPaidToEmail: string;
  verifyPaidCcEmails: string;
  verifyPaidSubject: string;
  verifyPaidMessage: string;
  onCloseVerifyPaidModal: () => void;
  onVerifyPaidMethodChange: (method: string) => void;
  onVerifyPaidNotesChange: (notes: string) => void;
  onVerifyPaidRefChange: (ref: string) => void;
  onVerifyPaidSendEmailChange: (send: boolean) => void;
  onVerifyPaidToEmailChange: (email: string) => void;
  onVerifyPaidCcEmailsChange: (cc: string) => void;
  onVerifyPaidSubjectChange: (subject: string) => void;
  onVerifyPaidMessageChange: (message: string) => void;
  onVerifyInvoicePaid: () => void;
}

export const ErpWorkflowModals: React.FC<ErpWorkflowModalsProps> = ({
  busyAction,
  setBusyAction,
  verifyModal,
  verifyNotes,
  onCloseVerifyModal,
  onVerifyNotesChange,
  onVerifySoDecision,
  zeroPriceModal,
  onCloseZeroPriceModal,
  onConfirmZeroPriceSubmit,
  receiveModal,
  recSupInv,
  recDate,
  recNotes,
  onCloseReceiveModal,
  onRecSupInvChange,
  onRecDateChange,
  onRecNotesChange,
  onReceivePo,
  cancelInvModal,
  cancelInvReason,
  onCloseCancelInvModal,
  onCancelInvReasonChange,
  onCancelledInvoice,
  soCancelReqModal,
  soCancelReqReason,
  onCloseSoCancelReqModal,
  onSoCancelReqReasonChange,
  onSoCancelReqResolved,
  invId,
  invNo,
  invTotalAmount,
  invAmountPaid,
  invCreditApplied,
  availableStoreCredits,
  applyCreditModal,
  applyCreditPlan,
  onCloseApplyCreditModal,
  onApplyCreditNotesChange,
  onApplyCreditPlanChange,
  onCreditApplied,
  reverseAppModal,
  reverseAppReason,
  onCloseReverseAppModal,
  onReverseAppReasonChange,
  onCreditReversed,
  verifyPaidModal,
  verifyPaidMethod,
  verifyPaidNotes,
  verifyPaidRef,
  verifyPaidSendEmail,
  verifyPaidToEmail,
  verifyPaidCcEmails,
  verifyPaidSubject,
  verifyPaidMessage,
  onCloseVerifyPaidModal,
  onVerifyPaidMethodChange,
  onVerifyPaidNotesChange,
  onVerifyPaidRefChange,
  onVerifyPaidSendEmailChange,
  onVerifyPaidToEmailChange,
  onVerifyPaidCcEmailsChange,
  onVerifyPaidSubjectChange,
  onVerifyPaidMessageChange,
  onVerifyInvoicePaid,
}) => {
  const { notify } = useToast();
  const invBalanceDue = Math.max(0, round2(invTotalAmount - invAmountPaid - invCreditApplied));

  return (
    <>
      <Modal
        open={verifyModal.open}
        onClose={onCloseVerifyModal}
        title={`Review & Verify ${verifyModal.so?.so_code || 'Sales Order'}`}
        subtitle="Approve this Sales Order before it can be converted to an Invoice, or request changes"
        icon={<ShieldCheck />}
        tone="teal"
        size="md"
        footer={
          <>
            <button type="button" onClick={onCloseVerifyModal} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button
              type="button"
              disabled={busyAction}
              onClick={() => onVerifySoDecision('request_changes')}
              className="cust-btn cust-btn--amber"
            >
              <XCircle /> Request Changes
            </button>
            <button
              type="button"
              disabled={busyAction}
              onClick={() => onVerifySoDecision('verify')}
              className="cust-btn cust-btn--primary"
            >
              <ShieldCheck /> {busyAction ? 'Saving...' : 'Verify Sales Order'}
            </button>
          </>
        }
      >
        <div className="cust-modal-panel erp-modal-panel--flush">
          <div className="cust-modal-section-label">Verification Decision</div>
          <div className="space-y-3 text-sm">
            {verifyModal.so?.status && (
              <div className="flex items-center justify-between gap-2">
                <span className="cust-label" style={{ marginBottom: 0 }}>
                  Current Status
                </span>
                <StatusBadge status={verifyModal.so.status} />
              </div>
            )}
            {Number(verifyModal.so?.zero_price_count || 0) > 0 && (
              <div className="cust-info-banner" role="alert">
                <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                <div>
                  <strong>
                    {Number(verifyModal.so.zero_price_count)} line{' '}
                    {Number(verifyModal.so.zero_price_count) === 1 ? 'item has' : 'items have'} a $0.00 unit price.
                  </strong>{' '}
                  Confirm this is intentional before verifying, or request changes from the Sales Rep.
                </div>
              </div>
            )}
            <div>
              <label className="cust-label">Verification / Review Notes</label>
              <textarea
                rows={3}
                placeholder="Optional approval notes, or specific adjustments requested from Sales Agent..."
                value={verifyNotes}
                onChange={(e) => onVerifyNotesChange(e.target.value)}
                className="cust-input erp-textarea"
              />
            </div>
          </div>
        </div>
      </Modal>

      <Modal
        open={zeroPriceModal.open}
        onClose={() => !busyAction && onCloseZeroPriceModal()}
        title={`Confirm $0.00 Line Item Pricing${zeroPriceModal.soCode ? ` (${zeroPriceModal.soCode})` : ''}`}
        subtitle={`${zeroPriceModal.items.length} line ${zeroPriceModal.items.length === 1 ? 'item still has' : 'items still have'} a $0.00 unit price`}
        icon={<AlertTriangle />}
        tone="amber"
        size="md"
        footer={
          <>
            <button
              type="button"
              disabled={busyAction}
              onClick={onCloseZeroPriceModal}
              className="cust-btn cust-btn--secondary"
            >
              Go Back &amp; Edit Prices
            </button>
            <button
              type="button"
              disabled={busyAction}
              onClick={onConfirmZeroPriceSubmit}
              className="cust-btn cust-btn--amber"
            >
              <AlertTriangle /> {busyAction ? 'Submitting...' : zeroPriceModal.targetLabel || 'Proceed Anyway ($0.00)'}
            </button>
          </>
        }
      >
        <div className="space-y-3 text-sm">
          <div className="cust-info-banner">
            <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
            <div>
              Unless these items are free samples or promotional units, go back and enter the customer’s price so they are not billed at <strong>$0.00</strong>.
            </div>
          </div>
          <div className="cust-modal-panel erp-modal-panel--flush">
            <div className="cust-modal-section-label">Items Priced at $0.00</div>
            <ul className="space-y-1.5 max-h-48 overflow-y-auto pr-1">
              {zeroPriceModal.items.slice(0, 8).map((it, i) => (
                <li
                  key={i}
                  className="flex items-center justify-between gap-3 py-1.5 px-2.5 rounded-lg bg-amber-50/70 dark:bg-amber-950/30 border border-amber-200/70 dark:border-amber-700/40 text-xs"
                >
                  <span className="font-medium text-slate-800 dark:text-slate-100 truncate">
                    {it.description || 'Unnamed line item'}
                  </span>
                  <span className="cust-num shrink-0 font-semibold text-amber-800 dark:text-amber-300">
                    Qty {it.qty} · $0.00
                  </span>
                </li>
              ))}
              {zeroPriceModal.items.length > 8 && (
                <li className="text-xs text-slate-500 dark:text-slate-400 px-1">
                  + {zeroPriceModal.items.length - 8} more item(s) at $0.00
                </li>
              )}
            </ul>
          </div>
        </div>
      </Modal>

      <Modal
        open={receiveModal.open}
        onClose={onCloseReceiveModal}
        title={`Receive PO ${receiveModal.poCode} into Inventory`}
        subtitle="Record supplier invoice reference and inventory arrival date"
        icon={<ArrowDownToLine />}
        tone="amber"
        size="sm"
        footer={
          <>
            <button type="button" onClick={onCloseReceiveModal} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button
              type="button"
              disabled={busyAction}
              onClick={onReceivePo}
              className="cust-btn cust-btn--amber"
            >
              {busyAction ? 'Creating...' : 'Create Receiving Note'}
            </button>
          </>
        }
      >
        <div className="cust-modal-panel erp-modal-panel--flush">
          <div className="cust-modal-section-label">Receiving Details</div>
          <div className="space-y-3 text-sm">
            <div>
              <label className="cust-label">
                Supplier Invoice / Reference # <span className="cust-req">*</span>
              </label>
              <input
                type="text"
                value={recSupInv}
                onChange={(e) => onRecSupInvChange(e.target.value)}
                className="cust-input"
                autoFocus
              />
            </div>
            <div>
              <label className="cust-label">Receive Date</label>
              <input
                type="date"
                value={recDate}
                onChange={(e) => onRecDateChange(e.target.value)}
                className="cust-input"
              />
            </div>
            <div>
              <label className="cust-label">Notes</label>
              <textarea
                rows={2}
                value={recNotes}
                onChange={(e) => onRecNotesChange(e.target.value)}
                className="cust-input erp-textarea"
              />
            </div>
          </div>
        </div>
      </Modal>

      {/* Cancel Invoice Modal */}
      <Modal
        open={cancelInvModal.open}
        onClose={() => !busyAction && onCloseCancelInvModal()}
        title={`Cancel Invoice ${cancelInvModal.invoiceNo}`}
        subtitle="Cancels this Invoice and automatically marks its linked Sales Order and Tracker entry Cancelled"
        icon={<XCircle />}
        tone="rose"
        size="sm"
        footer={
          <>
            <button
              type="button"
              disabled={busyAction}
              onClick={onCloseCancelInvModal}
              className="cust-btn cust-btn--secondary"
            >
              Close
            </button>
            <button
              type="button"
              disabled={busyAction}
              onClick={async () => {
                if (!cancelInvReason.trim()) {
                  notify('Cancellation reason is required.', 'warning');
                  return;
                }
                setBusyAction(true);
                try {
                  const res = await erpService.cancelInvoice(cancelInvModal.invoiceId, cancelInvReason.trim());
                  if (res?.success) {
                    notify('Invoice, source Sales Order, and Tracker cancelled.', 'success');
                    onCloseCancelInvModal();
                    onCancelledInvoice();
                  }
                } catch (err: any) {
                  notify(err?.message || 'Unable to cancel invoice.', 'error');
                } finally {
                  setBusyAction(false);
                }
              }}
              className="cust-btn cust-btn--danger"
            >
              {busyAction ? 'Cancelling...' : 'Confirm Cancellation'}
            </button>
          </>
        }
      >
        <div className="space-y-3">
          <label className="cust-label">
            Cancellation Reason <span className="cust-req">*</span>
          </label>
          <textarea
            rows={3}
            required
            placeholder="Explain why this invoice and Sales Order are being cancelled..."
            value={cancelInvReason}
            onChange={(e) => onCancelInvReasonChange(e.target.value)}
            className="cust-input"
          />
        </div>
      </Modal>

      {/* Sales Order Cancellation Request / Review Modal */}
      <Modal
        open={soCancelReqModal.open}
        onClose={() => !busyAction && onCloseSoCancelReqModal()}
        title={
          soCancelReqModal.mode === 'respond'
            ? `Review Cancel Request · ${soCancelReqModal.soCode}`
            : `Request Cancellation · ${soCancelReqModal.soCode}`
        }
        subtitle={
          soCancelReqModal.mode === 'respond'
            ? 'Approve to cancel the replicated Invoice, Sales Order, and Tracker entry'
            : 'Notify Accounting & Admin Sales to cancel this converted order and its invoice'
        }
        icon={<XCircle />}
        tone="amber"
        size="sm"
        footer={
          soCancelReqModal.mode === 'respond' ? (
            <>
              <button
                type="button"
                disabled={busyAction}
                onClick={async () => {
                  setBusyAction(true);
                  try {
                    const res = await erpService.respondCancelRequest(
                      soCancelReqModal.soId,
                      'reject',
                      soCancelReqReason
                    );
                    if (res?.success) {
                      notify('Cancellation request declined.', 'info');
                      onCloseSoCancelReqModal();
                      onSoCancelReqResolved(false);
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Failed to decline request.', 'error');
                  } finally {
                    setBusyAction(false);
                  }
                }}
                className="cust-btn cust-btn--secondary"
              >
                Decline Request
              </button>
              <button
                type="button"
                disabled={busyAction}
                onClick={async () => {
                  setBusyAction(true);
                  try {
                    const res = await erpService.respondCancelRequest(
                      soCancelReqModal.soId,
                      'approve',
                      soCancelReqReason
                    );
                    if (res?.success) {
                      notify('Approved! Invoice, Sales Order & Tracker cancelled.', 'success');
                      onCloseSoCancelReqModal();
                      onSoCancelReqResolved(true);
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to approve cancellation.', 'error');
                  } finally {
                    setBusyAction(false);
                  }
                }}
                className="cust-btn cust-btn--danger"
              >
                Approve &amp; Cancel Both
              </button>
            </>
          ) : (
            <>
              <button
                type="button"
                disabled={busyAction}
                onClick={onCloseSoCancelReqModal}
                className="cust-btn cust-btn--secondary"
              >
                Close
              </button>
              <button
                type="button"
                disabled={busyAction}
                onClick={async () => {
                  if (!soCancelReqReason.trim()) {
                    notify('Reason is required.', 'warning');
                    return;
                  }
                  setBusyAction(true);
                  try {
                    const res = await erpService.requestSalesOrderCancel(
                      soCancelReqModal.soId,
                      soCancelReqReason.trim()
                    );
                    if (res?.success) {
                      notify('Cancellation request sent to Accounting & Admin Sales.', 'success');
                      onCloseSoCancelReqModal();
                      onSoCancelReqResolved(true);
                    }
                  } catch (err: any) {
                    notify(err?.message || 'Unable to submit request.', 'error');
                  } finally {
                    setBusyAction(false);
                  }
                }}
                className="cust-btn cust-btn--danger"
              >
                Submit Cancel Request
              </button>
            </>
          )
        }
      >
        <div className="space-y-3">
          <label className="cust-label">
            Reason / Notes <span className="cust-req">*</span>
          </label>
          <textarea
            rows={3}
            value={soCancelReqReason}
            onChange={(e) => onSoCancelReqReasonChange(e.target.value)}
            placeholder="Enter reason for cancelling this replicated order..."
            className="cust-input"
          />
        </div>
      </Modal>

      {/* Apply Store Credit to Open Invoice Modal */}
      <Modal
        open={applyCreditModal.open}
        onClose={() => !busyAction && onCloseApplyCreditModal()}
        title={`Apply Customer Store Credit -> ${invNo}`}
        subtitle="Apply combined Store Credit oldest-first or pick specific Credit Memo(s) and custom partial amounts"
        icon={<Wallet />}
        tone="teal"
        size="lg"
        footer={
          <>
            <button
              type="button"
              disabled={busyAction}
              onClick={onCloseApplyCreditModal}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={busyAction}
              onClick={async () => {
                const prev = computeCreditPlanPreview(availableStoreCredits, invBalanceDue, applyCreditPlan);
                if (prev.appliedAmount <= 0.004) {
                  notify('Select at least one Credit Memo or enter a valid amount to apply.', 'warning');
                  return;
                }
                setBusyAction(true);
                try {
                  const res = await erpService.applyCreditPlan({
                    target_type: 'ERP_INVOICE',
                    target_id: invId,
                    plan: {
                      allocation: applyCreditPlan.allocation,
                      requested_amount: prev.appliedAmount,
                      items: applyCreditPlan.items,
                    },
                    notes: applyCreditModal.notes,
                    application_type: 'Store Credit Applied',
                  });
                  if (res?.success) {
                    notify(
                      `Applied ${fmtMoney(res?.data?.applied_total ?? prev.appliedAmount)} in Store Credit to ${invNo}.`,
                      'success'
                    );
                    onCloseApplyCreditModal();
                    onCreditApplied();
                  }
                } catch (err: any) {
                  notify(err?.message || 'Unable to apply Store Credit.', 'error');
                } finally {
                  setBusyAction(false);
                }
              }}
              className="cust-btn cust-btn--primary"
            >
              <Wallet />
              <span>{busyAction ? 'Applying...' : 'Apply Store Credit'}</span>
            </button>
          </>
        }
      >
        <div className="space-y-3">
          <ErpCreditPlanSelector
            credits={availableStoreCredits}
            orderTotal={invBalanceDue}
            plan={applyCreditPlan}
            onChange={onApplyCreditPlanChange}
            modeVariant="apply"
          />
          <div>
            <label className="cust-label">Application Notes</label>
            <input
              type="text"
              value={applyCreditModal.notes}
              onChange={(e) => onApplyCreditNotesChange(e.target.value)}
              className="cust-input"
            />
          </div>
        </div>
      </Modal>

      {/* Reverse Applied Credit Memo on Invoice Modal */}
      <Modal
        open={reverseAppModal.open}
        onClose={() => !busyAction && onCloseReverseAppModal()}
        title={`Reverse ${reverseAppModal.creditNo} from ${invNo}`}
        subtitle="Restores the applied credit back to Available Store Credit and reopens the Invoice balance"
        icon={<RotateCcw />}
        tone="amber"
        size="sm"
        footer={
          <>
            <button
              type="button"
              disabled={busyAction}
              onClick={onCloseReverseAppModal}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={busyAction}
              onClick={async () => {
                if (!reverseAppReason.trim()) {
                  notify('Reversal reason is required.', 'warning');
                  return;
                }
                setBusyAction(true);
                try {
                  const res = await erpService.reverseCreditApp(
                    reverseAppModal.appId,
                    reverseAppReason.trim()
                  );
                  if (res?.success) {
                    notify(
                      `Reversed ${fmtMoney(reverseAppModal.amount)} back to ${reverseAppModal.creditNo}.`,
                      'success'
                    );
                    onCloseReverseAppModal();
                    onCreditReversed();
                  }
                } catch (err: any) {
                  notify(err?.message || 'Unable to reverse Credit Memo.', 'error');
                } finally {
                  setBusyAction(false);
                }
              }}
              className="cust-btn cust-btn--amber"
            >
              <RotateCcw />
              <span>{busyAction ? 'Reversing...' : `Reverse ${fmtMoney(reverseAppModal.amount)}`}</span>
            </button>
          </>
        }
      >
        <div className="space-y-3">
          <label className="cust-label">
            Reversal Reason <span className="cust-req">*</span>
          </label>
          <textarea
            rows={3}
            value={reverseAppReason}
            onChange={(e) => onReverseAppReasonChange(e.target.value)}
            placeholder="e.g., Customer prefers to hold store credit for next month's order..."
            className="cust-input"
          />
        </div>
      </Modal>

      {/* Verify Invoice Paid Modal (Accounting & Admin Only) */}
      <Modal
        open={verifyPaidModal.open}
        onClose={() => !busyAction && onCloseVerifyPaidModal()}
        title={`Verify Invoice Paid — ${verifyPaidModal.invoiceNo}`}
        subtitle="Confirm payment verification, auto-sync Main Tracker, and send email confirmation"
        icon={<CheckCircle2 />}
        tone="teal"
        size="lg"
        footer={
          <>
            <button
              type="button"
              disabled={busyAction}
              onClick={onCloseVerifyPaidModal}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={busyAction}
              onClick={onVerifyInvoicePaid}
              className="cust-btn cust-btn--teal"
            >
              {verifyPaidSendEmail ? <Mail /> : <CheckCircle2 />}
              <span>
                {busyAction
                  ? verifyPaidSendEmail
                    ? 'Verifying & Sending...'
                    : 'Verifying...'
                  : verifyPaidSendEmail
                    ? 'Confirm & Send Email'
                    : 'Confirm & Mark Paid'}
              </span>
            </button>
          </>
        }
      >
        <div className="space-y-4">
          <div className="cust-info-banner">
            <ShieldCheck className="w-4 h-4 shrink-0" />
            <div className="text-sm flex flex-wrap items-center justify-between gap-x-3 gap-y-1 w-full">
              {verifyPaidModal.customerName ? (
                <strong>{verifyPaidModal.customerName}</strong>
              ) : (
                <span>Invoice Payment Verification</span>
              )}
              <span className="flex flex-wrap items-center gap-x-2">
                <span>
                  Total: <strong>{fmtMoney(verifyPaidModal.totalAmount)}</strong>
                </span>
                <span aria-hidden="true">•</span>
                <span>
                  Balance Due: <strong>{fmtMoney(verifyPaidModal.balanceDue)}</strong>
                </span>
              </span>
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
            <div>
              <label className="cust-label" htmlFor="erp-verify-paid-method">
                Payment Method
              </label>
              <select
                id="erp-verify-paid-method"
                value={verifyPaidMethod}
                onChange={(e) => onVerifyPaidMethodChange(e.target.value)}
                className="cust-select erp-select-full"
              >
                <option value="Verified Paid">Verified Paid</option>
                <option value="ACH">ACH</option>
                <option value="CREDIT CARD">CREDIT CARD</option>
                <option value="CHEQUE">CHEQUE</option>
                <option value="ACH CHEQUE">ACH CHEQUE</option>
                <option value="COD">COD</option>
                <option value="WEBSITE">WEBSITE</option>
                <option value="PAYLINK">PAYLINK</option>
              </select>
            </div>
            <div>
              <label className="cust-label" htmlFor="erp-verify-paid-ref">
                Payment / Reference # (Optional)
              </label>
              <input
                id="erp-verify-paid-ref"
                type="text"
                value={verifyPaidRef}
                onChange={(e) => onVerifyPaidRefChange(e.target.value)}
                placeholder="e.g., CHK-4410, ACH ref, or TXN #"
                className="cust-input"
              />
            </div>
            <div className="sm:col-span-2">
              <label className="cust-label" htmlFor="erp-verify-paid-notes">
                Verification Notes (Optional)
              </label>
              <textarea
                id="erp-verify-paid-notes"
                rows={2}
                value={verifyPaidNotes}
                onChange={(e) => onVerifyPaidNotesChange(e.target.value)}
                placeholder="e.g., Cleared bank deposit / check # verified"
                className="cust-input"
              />
            </div>
          </div>

          <div className="cust-modal-panel erp-modal-panel--flush space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="cust-modal-section-label !mb-0">Payment Confirmation Email</p>
              {verifyPaidModal.customerEmail ? (
                <span className="cust-status-pill cust-status-pill--active">Email on file</span>
              ) : (
                <span className="cust-status-pill cust-status-pill--pending">No email on file</span>
              )}
            </div>

            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
              <label className="flex items-center gap-2.5 text-sm font-medium text-slate-700 dark:text-slate-200 cursor-pointer select-none">
                <input
                  type="checkbox"
                  checked={verifyPaidSendEmail}
                  disabled={busyAction}
                  onChange={(e) => onVerifyPaidSendEmailChange(e.target.checked)}
                  className="h-4 w-4 rounded border-slate-300 text-teal-600 focus:ring-teal-500"
                />
                <span>Send payment confirmation email to customer</span>
              </label>
              {verifyPaidSendEmail && (
                <span className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200/80 dark:border-indigo-800/50 bg-indigo-50/70 dark:bg-indigo-950/30 px-2.5 py-1 text-[11px] text-indigo-700 dark:text-indigo-200">
                  <Mail className="w-3.5 h-3.5 shrink-0" />
                  <span>
                    Auto-attaches <strong>{verifyPaidModal.invoiceNo}.pdf</strong> &amp; receipt PDF
                  </span>
                </span>
              )}
            </div>

            {verifyPaidSendEmail && (
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5 pt-1">
                <div>
                  <label className="cust-label" htmlFor="erp-verify-paid-to">
                    Recipient Email(s) <span className="cust-req">*</span>
                  </label>
                  <input
                    id="erp-verify-paid-to"
                    type="text"
                    required={verifyPaidSendEmail}
                    disabled={busyAction}
                    value={verifyPaidToEmail}
                    onChange={(e) => onVerifyPaidToEmailChange(e.target.value)}
                    placeholder="billing@pharmacy.com (comma-separated)"
                    className="cust-input"
                  />
                </div>

                <div>
                  <label className="cust-label" htmlFor="erp-verify-paid-cc">
                    CC Emails (Optional)
                  </label>
                  <input
                    id="erp-verify-paid-cc"
                    type="text"
                    disabled={busyAction}
                    value={verifyPaidCcEmails}
                    onChange={(e) => onVerifyPaidCcEmailsChange(e.target.value)}
                    placeholder="accounting@mgpwholesale.com, manager@pharmacy.com"
                    className="cust-input"
                  />
                </div>

                <div className="sm:col-span-2">
                  <label className="cust-label" htmlFor="erp-verify-paid-subject">
                    Subject (Optional)
                  </label>
                  <input
                    id="erp-verify-paid-subject"
                    type="text"
                    disabled={busyAction}
                    value={verifyPaidSubject}
                    onChange={(e) => onVerifyPaidSubjectChange(e.target.value)}
                    placeholder={`Payment Confirmation: Invoice ${verifyPaidModal.invoiceNo} Paid`}
                    className="cust-input"
                  />
                </div>

                <div className="sm:col-span-2">
                  <label className="cust-label" htmlFor="erp-verify-paid-message">
                    Custom Message (Optional)
                  </label>
                  <textarea
                    id="erp-verify-paid-message"
                    rows={2}
                    disabled={busyAction}
                    value={verifyPaidMessage}
                    onChange={(e) => onVerifyPaidMessageChange(e.target.value)}
                    placeholder="Leave blank to send the standard payment confirmation email with amount, method, date, and reference #."
                    className="cust-input erp-textarea"
                  />
                </div>
              </div>
            )}
          </div>
        </div>
      </Modal>
    </>
  );
};
