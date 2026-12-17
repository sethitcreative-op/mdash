import React, { useEffect, useState } from 'react';
import { CheckCircle2, FileDown, Pencil, Plus } from 'lucide-react';
import { paymentService } from '../../../services';
import { todayYmd } from '../../../lib/format';
import { useToast } from '../../../context/ToastContext';
import { Modal } from '../../../components/Modal';
import type { CustomerRow, PaymentRow } from '../../../types';
import { triggerPaymentGateLockEvent } from '../PaymentSecurityGate';
import {
  PAYMENT_MOP_OPTIONS,
  PAYMENT_STATUS_OPTIONS,
  PAYMENT_TERMS_OPTIONS,
} from '../paymentHelpers';

export interface FixedCustomerContext {
  customer_id: number;
  customer_name: string;
  customer_no?: string;
  customer_email?: string;
  customer_phone?: string;
  defaultTerms?: string;
  defaultBillingAddress?: string;
}

interface PaymentMethodFormModalProps {
  open: boolean;
  editingPay: PaymentRow | null;
  customers?: CustomerRow[];
  fixedCustomer?: FixedCustomerContext | null;
  onClose: () => void;
  onSaved: () => Promise<void> | void;
}

/** Shared Add / Edit Payment Method modal used across Payment Vault and Customer Payment Detail pages. */
export const PaymentMethodFormModal: React.FC<PaymentMethodFormModalProps> = ({
  open,
  editingPay,
  customers = [],
  fixedCustomer = null,
  onClose,
  onSaved,
}) => {
  const { notify } = useToast();
  const isEdit = Boolean(editingPay);

  const [custId, setCustId] = useState('');
  const [mop, setMop] = useState('CREDIT CARD');
  const [terms, setTerms] = useState('NET 30');
  const [status, setStatus] = useState('AVAILABLE');
  const [cardNum, setCardNum] = useState('');
  const [exp, setExp] = useState('');
  const [cardName, setCardName] = useState('');
  const [bankName, setBankName] = useState('');
  const [accNum, setAccNum] = useState('');
  const [routing, setRouting] = useState('');
  const [nameOnBank, setNameOnBank] = useState('');
  const [billAddr, setBillAddr] = useState('');
  const [busy, setBusy] = useState(false);
  const [exportBusy, setExportBusy] = useState(false);

  useEffect(() => {
    if (!open) return;
    if (editingPay) {
      setCustId(String(editingPay.customer_id));
      setMop(editingPay.customer_mop || 'CREDIT CARD');
      setTerms(editingPay.payment_terms || 'NET 30');
      setStatus(editingPay.customer_status || 'AVAILABLE');
      setCardNum('');
      setAccNum('');
      setExp(editingPay.exp_ym || '');
      setCardName(editingPay.card_name || '');
      setBankName(editingPay.bank_name || '');
      setRouting(editingPay.routing_number || '');
      setNameOnBank(editingPay.name_on_bank || '');
      setBillAddr(editingPay.cc_billing_address || editingPay.bank_billing_address || '');
    } else if (fixedCustomer) {
      setCustId(String(fixedCustomer.customer_id));
      setMop('CREDIT CARD');
      setTerms(fixedCustomer.defaultTerms || 'NET 30');
      setStatus('AVAILABLE');
      setCardNum('');
      setAccNum('');
      setExp('');
      setCardName(fixedCustomer.customer_name || '');
      setBankName('');
      setRouting('');
      setNameOnBank(fixedCustomer.customer_name || '');
      setBillAddr(fixedCustomer.defaultBillingAddress || '');
    } else {
      setCustId('');
      setMop('CREDIT CARD');
      setTerms('NET 30');
      setStatus('AVAILABLE');
      setCardNum('');
      setAccNum('');
      setExp('');
      setCardName('');
      setBankName('');
      setRouting('');
      setNameOnBank('');
      setBillAddr('');
    }
    setBusy(false);
  }, [open, editingPay, fixedCustomer]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const resolvedCustId = editingPay?.customer_id || fixedCustomer?.customer_id || Number(custId || 0);
    if (!isEdit && !resolvedCustId) {
      notify('Please select a customer.', 'warning');
      return;
    }

    setBusy(true);
    try {
      const isCard = mop === 'CREDIT CARD';
      if (editingPay) {
        const res = await paymentService.updatePayment({
          pay_id: editingPay.pay_id,
          modeofpayment: mop,
          payment_terms: terms,
          status,
          ccnum: (cardNum || accNum).trim(),
          expiration: exp.trim(),
          card_name: cardName.trim(),
          cc_billing_address: billAddr.trim(),
          bank_name: bankName.trim(),
          routing_number: routing.trim(),
          name_on_bank: nameOnBank.trim(),
          bank_billing_address: billAddr.trim(),
        });
        if (res?.success || res?.status === 'success') {
          notify(res?.message || 'Payment record updated.', 'success');
          onClose();
          await onSaved();
        } else {
          notify(res?.message || 'Failed to update payment.', 'error');
        }
      } else {
        const fields: Record<string, string> = {
          customer_pay_id: String(resolvedCustId),
          modeofpayment: mop,
          payment_terms: terms,
          status,
          'cc_date[]': todayYmd(),
        };
        if (isCard) {
          fields['ccnum[]'] = cardNum.trim();
          fields['expiration[]'] = exp.trim();
          fields['card_name[]'] = cardName.trim();
          fields['cc_billing_address[]'] = billAddr.trim();
        } else {
          fields['acc_num[]'] = (accNum || cardNum).trim();
          fields['bank_name[]'] = bankName.trim();
          fields['routing_number[]'] = routing.trim();
          fields['ach_date[]'] = todayYmd();
          fields['name_on_bank[]'] = nameOnBank.trim();
          fields['bank_billing_address[]'] = billAddr.trim();
        }
        const res = await paymentService.addPayment(fields);
        if (res?.success || res?.status === 'success') {
          notify(res?.message || 'Payment method saved.', 'success');
          onClose();
          await onSaved();
        } else {
          notify(res?.message || 'Failed to save payment method.', 'error');
        }
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Failed to save payment method.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const handleExportFormFromInput = async () => {
    setExportBusy(true);
    try {
      const targetCustId = editingPay?.customer_id || fixedCustomer?.customer_id || Number(custId || 0);
      const custObj = customers.find((c) => c.customer_id === targetCustId);
      const isCard = mop === 'CREDIT CARD';
      const numberInput = isCard ? cardNum.trim() : (accNum || cardNum).trim();

      await paymentService.exportAuthFormFromInput({
        ...(editingPay?.pay_id ? { pay_id: editingPay.pay_id } : {}),
        ...(targetCustId > 0 ? { customer_id: targetCustId } : {}),
        customer_name: editingPay?.customer_name || fixedCustomer?.customer_name || custObj?.customer_name || '',
        customer_no: editingPay?.customer_no || fixedCustomer?.customer_no || custObj?.customer_no || '',
        customer_email:
          editingPay?.customer_email || fixedCustomer?.customer_email || custObj?.customer_email || '',
        customer_phone: fixedCustomer?.customer_phone || custObj?.customer_phone || '',
        modeofpayment: mop,
        payment_terms: terms,
        status,
        payment_date: todayYmd(),
        ...(isCard ? { ccnum: numberInput } : { acc_num: numberInput }),
        expiration: exp.trim(),
        card_name: cardName.trim(),
        bank_name: bankName.trim(),
        routing_number: routing.trim(),
        name_on_bank: nameOnBank.trim(),
        cc_billing_address: isCard ? billAddr.trim() : '',
        bank_billing_address: !isCard ? billAddr.trim() : '',
        billing_address: billAddr.trim(),
      });
      const exportLabel = isCard ? 'Credit Card' : mop;
      notify(`${exportLabel} Authorization Form PDF exported.`, 'success');
    } catch (err: any) {
      notify(err?.message || 'Failed to export Authorization Form.', 'error');
    } finally {
      setExportBusy(false);
    }
  };

  const isCardMode = mop === 'CREDIT CARD';
  const showCustomerPicker = !isEdit && !fixedCustomer;

  const isSectionOneComplete =
    (!showCustomerPicker || Boolean(custId.trim())) &&
    Boolean(mop.trim()) &&
    Boolean(terms.trim()) &&
    Boolean(status.trim());

  const hasAccountNumber = Boolean(
    cardNum.trim() || accNum.trim() || (isEdit && editingPay?.customer_cc_last4)
  );
  const isSectionTwoComplete = (() => {
    if (mop === 'COD') {
      return true;
    }
    if (isCardMode) {
      return Boolean(cardName.trim() && hasAccountNumber && exp.trim());
    }
    const resolvedBankHolder = isEdit ? nameOnBank.trim() || cardName.trim() : nameOnBank.trim();
    return Boolean(bankName.trim() && hasAccountNumber && routing.trim() && resolvedBankHolder);
  })();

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
  const mopChoices = PAYMENT_MOP_OPTIONS.includes(mop as any)
    ? [...PAYMENT_MOP_OPTIONS]
    : [mop, ...PAYMENT_MOP_OPTIONS];
  const termsChoices = PAYMENT_TERMS_OPTIONS.includes(terms as any)
    ? [...PAYMENT_TERMS_OPTIONS]
    : [terms, ...PAYMENT_TERMS_OPTIONS];
  const statusChoices = PAYMENT_STATUS_OPTIONS.includes(status as any)
    ? [...PAYMENT_STATUS_OPTIONS]
    : [status, ...PAYMENT_STATUS_OPTIONS];

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={
        isEdit
          ? `Edit Payment${editingPay?.customer_name ? ` — ${editingPay.customer_name}` : ''}`
          : 'Add Payment Method'
      }
      subtitle={
        isEdit
          ? 'Update payment terms, encrypted credentials, or status'
          : 'Register an encrypted card, ACH, or cheque profile'
      }
      icon={isEdit ? <Pencil /> : <Plus />}
      tone={isEdit ? 'amber' : 'indigo'}
      size="xl"
      footer={
        <div className="w-full flex flex-wrap items-center justify-between gap-2">
          <button
            type="button"
            onClick={handleExportFormFromInput}
            disabled={exportBusy}
            className="cust-btn cust-btn--secondary"
          >
            <FileDown className="w-4 h-4" />
            {exportBusy
              ? 'Generating PDF…'
              : `Export ${isCardMode ? 'CC' : mop === 'ACH' ? 'ACH' : mop} Form PDF`}
          </button>
          <div className="flex items-center gap-2">
            <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button type="submit" form="pay-method-form" disabled={busy} className="cust-btn cust-btn--primary">
              <CheckCircle2 /> {busy ? 'Saving...' : isEdit ? 'Save' : 'Save Payment Method'}
            </button>
          </div>
        </div>
      }
    >
      <form id="pay-method-form" onSubmit={handleSubmit} className="grid grid-cols-1 md:grid-cols-12 gap-4 items-stretch">
        <div className="cust-modal-panel !mt-0 md:col-span-5 flex flex-col">
          <div className="flex items-center justify-between gap-2 mb-3">
            <div className="cust-modal-section-label !mb-0">
              {isEdit ? 'Method configuration' : 'Account & billing terms'}
            </div>
            {renderStatusBadge(isSectionOneComplete)}
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-1 gap-3">
            {showCustomerPicker && (
              <div>
                <label className="cust-label" htmlFor="pay-form-customer">
                  Customer <span className="cust-req">*</span>
                </label>
                <select
                  id="pay-form-customer"
                  required
                  value={custId}
                  onChange={(e) => setCustId(e.target.value)}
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
            )}
            <div>
              <label className="cust-label" htmlFor="pay-form-mop">
                Mode of Payment
              </label>
              <select
                id="pay-form-mop"
                value={mop}
                onChange={(e) => setMop(e.target.value)}
                className="cust-select pay-select-full"
              >
                {mopChoices.map((opt) => (
                  <option key={opt} value={opt}>
                    {opt}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className="cust-label" htmlFor="pay-form-terms">
                Payment Terms
              </label>
              <select
                id="pay-form-terms"
                value={terms}
                onChange={(e) => setTerms(e.target.value)}
                className="cust-select pay-select-full"
              >
                {termsChoices.map((opt) => (
                  <option key={opt} value={opt}>
                    {opt}
                  </option>
                ))}
              </select>
            </div>
            <div>
              <label className="cust-label" htmlFor="pay-form-status">
                Status
              </label>
              <select
                id="pay-form-status"
                value={status}
                onChange={(e) => setStatus(e.target.value)}
                className="cust-select pay-select-full"
              >
                {statusChoices.map((opt) => (
                  <option key={opt} value={opt}>
                    {opt}
                  </option>
                ))}
              </select>
            </div>
          </div>
        </div>

        <div className="cust-modal-panel !mt-0 md:col-span-7 flex flex-col">
          <div className="flex items-center justify-between gap-2 mb-3">
            <div className="cust-modal-section-label !mb-0">
              {isEdit
                ? 'Card & bank credentials'
                : isCardMode
                  ? 'Card details'
                  : 'Bank & ACH details'}
            </div>
            {renderStatusBadge(isSectionTwoComplete)}
          </div>

          {!isEdit && isCardMode && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className="cust-label" htmlFor="pay-form-cardname">
                  Cardholder Name <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-form-cardname"
                  type="text"
                  required
                  placeholder="Cardholder Name"
                  value={cardName}
                  onChange={(e) => setCardName(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-ccnum">
                  Card Number <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-form-ccnum"
                  type="text"
                  required
                  placeholder="Card Number"
                  value={cardNum}
                  onChange={(e) => setCardNum(e.target.value)}
                  className="cust-input cust-mono"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-exp">
                  Expiration <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-form-exp"
                  type="month"
                  required
                  value={exp}
                  onChange={(e) => setExp(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div className="sm:col-span-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50 px-3 py-2 text-[11px] text-slate-600 dark:text-slate-300">
                For PCI security, CVV/CVC is never stored in the Payment Vault.
              </div>
            </div>
          )}

          {!isEdit && !isCardMode && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className="cust-label" htmlFor="pay-form-bank">
                  Bank Name
                </label>
                <input
                  id="pay-form-bank"
                  type="text"
                  placeholder="Bank Name"
                  value={bankName}
                  onChange={(e) => setBankName(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-acc">
                  Account Number {fixedCustomer && mop === 'ACH' && <span className="cust-req">*</span>}
                </label>
                <input
                  id="pay-form-acc"
                  type="text"
                  required={Boolean(fixedCustomer && mop === 'ACH')}
                  placeholder="Account Number"
                  value={accNum}
                  onChange={(e) => setAccNum(e.target.value)}
                  className="cust-input cust-mono"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-routing">
                  Routing Number
                </label>
                <input
                  id="pay-form-routing"
                  type="text"
                  placeholder="Routing Number"
                  value={routing}
                  onChange={(e) => setRouting(e.target.value)}
                  className="cust-input cust-mono"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-bankholder">
                  Name on Bank
                </label>
                <input
                  id="pay-form-bankholder"
                  type="text"
                  placeholder="Name on Bank"
                  value={nameOnBank}
                  onChange={(e) => setNameOnBank(e.target.value)}
                  className="cust-input"
                />
              </div>
            </div>
          )}

          {isEdit && (
            <>
              <div>
                <label className="cust-label" htmlFor="pay-edit-cardname">
                  Cardholder / Name on Bank
                </label>
                <input
                  id="pay-edit-cardname"
                  type="text"
                  placeholder="Cardholder / Name on Bank"
                  value={cardName}
                  onChange={(e) => setCardName(e.target.value)}
                  className="cust-input"
                />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-3">
                <div>
                  <label className="cust-label" htmlFor="pay-edit-ccnum">
                    New Card/Acc #
                  </label>
                  <input
                    id="pay-edit-ccnum"
                    type="text"
                    placeholder={
                      editingPay?.customer_cc_last4
                        ? `•••• ${editingPay.customer_cc_last4} (optional)`
                        : 'New Card/Acc # (optional)'
                    }
                    value={cardNum}
                    onChange={(e) => setCardNum(e.target.value)}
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
                    value={exp}
                    onChange={(e) => setExp(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
              <div className="mt-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50 px-3 py-2 text-[11px] text-slate-600 dark:text-slate-300">
                For PCI security, CVV/CVC is not retained in the vault and is cleared on update.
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
                    value={bankName}
                    onChange={(e) => setBankName(e.target.value)}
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
                    value={routing}
                    onChange={(e) => setRouting(e.target.value)}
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
                  value={nameOnBank}
                  onChange={(e) => setNameOnBank(e.target.value)}
                  className="cust-input"
                />
              </div>
            </>
          )}

          <div className="mt-3">
            <label className="cust-label" htmlFor="pay-form-billaddr">
              Billing Address
            </label>
            <input
              id="pay-form-billaddr"
              type="text"
              placeholder="Billing Address"
              value={billAddr}
              onChange={(e) => setBillAddr(e.target.value)}
              className="cust-input"
            />
          </div>
        </div>
      </form>
    </Modal>
  );
};
