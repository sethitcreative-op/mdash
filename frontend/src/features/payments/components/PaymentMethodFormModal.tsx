import React, { forwardRef, useEffect, useImperativeHandle, useState } from 'react';
import { CheckCircle2, CreditCard, FileDown, Pencil, Plus, ShieldCheck } from 'lucide-react';
import { paymentService } from '../../../services';
import { todayYmd } from '../../../lib/format';
import { useToast } from '../../../context/ToastContext';
import { Modal } from '../../../components/Modal';
import { CustomerSelect } from '../../../components/CustomerSelect';
import type { CardValidationResult, CustomerRow, PaymentRow } from '../../../types';
import { triggerPaymentGateLockEvent } from '../PaymentSecurityGate';
import { CardValidationCard } from './CardValidationBadge';
import {
  PAYMENT_MOP_OPTIONS,
  PAYMENT_STATUS_OPTIONS,
  PAYMENT_TERMS_OPTIONS,
  detectCardBrandHint,
  formatCardNumberGroups,
  formatExpMmYyInput,
  isExpirationInPast,
  isValidAbaRouting,
  lookupBankNameByRouting,
  parseExpirationMmYy,
  passesLuhnCheck,
  paymentRowToValidationPreview,
  ymToMmYy,
} from '../paymentHelpers';

export interface FixedCustomerContext {
  customer_id: number;
  customer_name: string;
  customer_no?: string;
  customer_email?: string;
  customer_phone?: string;
  defaultTerms?: string;
  defaultBillingAddress?: string;
  defaultShippingAddress?: string;
}

export interface PaymentMethodFormHandle {
  exportFormPdf: () => Promise<void>;
}

export interface PaymentMethodFormContentProps {
  active?: boolean;
  editingPay?: PaymentRow | null;
  customers?: CustomerRow[];
  fixedCustomer?: FixedCustomerContext | null;
  defaultCustomerId?: number;
  formId?: string;
  onSaved: (savedCustomerId?: number) => Promise<void> | void;
  onBusyChange?: (busy: boolean) => void;
  onExportBusyChange?: (busy: boolean) => void;
  onMopChange?: (mop: string) => void;
  onCustomerChange?: (customerId: number) => void;
}

/** Shared Add / Edit Payment Method form content (used standalone in modal and embedded inside Add Payment Process modal). */
export const PaymentMethodFormContent = forwardRef<PaymentMethodFormHandle, PaymentMethodFormContentProps>(
  (
    {
      active = true,
      editingPay = null,
      customers = [],
      fixedCustomer = null,
      defaultCustomerId,
      formId = 'pay-method-form',
      onSaved,
      onBusyChange,
      onExportBusyChange,
      onMopChange,
      onCustomerChange,
    },
    ref
  ) => {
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
  const [bankAutoMatched, setBankAutoMatched] = useState(false);
  const [accNum, setAccNum] = useState('');
  const [routing, setRouting] = useState('');
  const [nameOnBank, setNameOnBank] = useState('');
  const [billAddr, setBillAddr] = useState('');
  const [sameAsShipping, setSameAsShipping] = useState(false);
  const [busy, setBusy] = useState(false);
  const [exportBusy, setExportBusy] = useState(false);
  const [validating, setValidating] = useState(false);
  const [validationResult, setValidationResult] = useState<CardValidationResult | null>(null);

  const resolvedCustObj = customers.find(
    (c) => Number(c.customer_id) === Number(editingPay?.customer_id || fixedCustomer?.customer_id || custId || 0)
  );
  const customerShippingAddr = (
    fixedCustomer?.defaultShippingAddress ||
    resolvedCustObj?.shipping_address ||
    ''
  ).trim();

  useEffect(() => {
    onBusyChange?.(busy);
  }, [busy, onBusyChange]);

  useEffect(() => {
    onExportBusyChange?.(exportBusy);
  }, [exportBusy, onExportBusyChange]);

  useEffect(() => {
    onMopChange?.(mop);
  }, [mop, onMopChange]);

  const prevInitKeyRef = React.useRef<string>('');

  useEffect(() => {
    if (!active) {
      prevInitKeyRef.current = '';
      return;
    }
    const initKey = `${editingPay?.pay_id ?? 'new'}|${fixedCustomer?.customer_id ?? 'free'}`;
    if (prevInitKeyRef.current === initKey) {
      return;
    }
    prevInitKeyRef.current = initKey;

    if (editingPay) {
      const existingBill = (editingPay.cc_billing_address || editingPay.bank_billing_address || '').trim();
      const shipForCust = (
        fixedCustomer?.defaultShippingAddress ||
        customers.find((c) => c.customer_id === editingPay.customer_id)?.shipping_address ||
        ''
      ).trim();
      setCustId(String(editingPay.customer_id));
      setMop(editingPay.customer_mop || 'CREDIT CARD');
      setTerms(editingPay.payment_terms || 'NET 30');
      setStatus(editingPay.customer_status || 'AVAILABLE');
      setCardNum('');
      setAccNum('');
      setExp(ymToMmYy(editingPay.exp_ym || editingPay.expiration || ''));
      setCardName(editingPay.card_name || '');
      setBankName(editingPay.bank_name || '');
      setBankAutoMatched(false);
      setRouting(editingPay.routing_number || '');
      setNameOnBank(editingPay.name_on_bank || '');
      setBillAddr(existingBill);
      setSameAsShipping(Boolean(shipForCust && existingBill && shipForCust.toUpperCase() === existingBill.toUpperCase()));
      setValidationResult(
        String(editingPay.customer_mop || '').toUpperCase() === 'CREDIT CARD'
          ? paymentRowToValidationPreview(editingPay)
          : null
      );
    } else if (fixedCustomer) {
      const ship = (fixedCustomer.defaultShippingAddress || '').trim();
      setCustId(String(fixedCustomer.customer_id));
      setMop('CREDIT CARD');
      setTerms(fixedCustomer.defaultTerms || 'NET 30');
      setStatus('AVAILABLE');
      setCardNum('');
      setAccNum('');
      setExp('');
      setCardName(fixedCustomer.customer_name || '');
      setBankName('');
      setBankAutoMatched(false);
      setRouting('');
      setNameOnBank(fixedCustomer.customer_name || '');
      setBillAddr(ship || fixedCustomer.defaultBillingAddress || '');
      setSameAsShipping(Boolean(ship));
      setValidationResult(null);
    } else if (defaultCustomerId && defaultCustomerId > 0) {
      const matchedCust = customers.find((c) => Number(c.customer_id) === Number(defaultCustomerId));
      const ship = (matchedCust?.shipping_address || '').trim();
      setCustId(String(defaultCustomerId));
      setMop('CREDIT CARD');
      setTerms(matchedCust?.payment_terms_label || 'NET 30');
      setStatus('AVAILABLE');
      setCardNum('');
      setAccNum('');
      setExp('');
      setCardName(matchedCust?.customer_name || '');
      setBankName('');
      setBankAutoMatched(false);
      setRouting('');
      setNameOnBank(matchedCust?.customer_name || '');
      setBillAddr(ship || matchedCust?.billing_address || '');
      setSameAsShipping(Boolean(ship));
      setValidationResult(null);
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
      setBankAutoMatched(false);
      setRouting('');
      setNameOnBank('');
      setBillAddr('');
      setSameAsShipping(false);
      setValidationResult(null);
    }
    setValidating(false);
    setBusy(false);
  }, [active, editingPay, fixedCustomer, defaultCustomerId, customers]);

  const handleToggleSameAsShipping = (checked: boolean) => {
    setSameAsShipping(checked);
    if (checked) {
      if (customerShippingAddr) {
        setBillAddr(customerShippingAddr);
      } else {
        notify('Selected customer does not have a Shipping Address on file yet.', 'warning');
        setSameAsShipping(false);
      }
    }
  };

  const handleRoutingChange = (rawVal: string) => {
    const digits = rawVal.replace(/\D+/g, '').slice(0, 9);
    setRouting(digits);
    const matchedBank = lookupBankNameByRouting(digits);
    if (matchedBank) {
      setBankName(matchedBank);
      setBankAutoMatched(true);
    } else {
      setBankAutoMatched(false);
    }
  };

  const handleValidateCard = async () => {
    const cleanDigits = cardNum.replace(/\D+/g, '');
    if (!isEdit && (cleanDigits.length < 12 || cleanDigits.length > 19)) {
      notify('Enter a 12 to 19 digit card number before validating.', 'warning');
      return;
    }
    if (isEdit && cleanDigits !== '' && (cleanDigits.length < 12 || cleanDigits.length > 19)) {
      notify('Enter a 12 to 19 digit card number before validating.', 'warning');
      return;
    }
    const parsedExp = exp.trim() ? parseExpirationMmYy(exp) : null;
    if (exp.trim() && !parsedExp) {
      notify('Enter a valid expiration date in MM/YY format before validating.', 'warning');
      return;
    }

    setValidating(true);
    try {
      const res = await paymentService.validateCard({
        ...(cleanDigits !== '' ? { ccnum: cleanDigits } : {}),
        ...(editingPay?.pay_id ? { pay_id: editingPay.pay_id } : {}),
        ...(parsedExp ? { expiration: parsedExp.ym } : {}),
        force_refresh: true,
      });
      if (res?.success && res.data) {
        setValidationResult(res.data);
        if (!res.data.is_valid) {
          notify(res.data.error || 'Card number failed validation.', 'error');
        } else if (res.data.expired || res.data.expiry_valid === false) {
          notify('Card number is valid, but the expiration date is expired or invalid.', 'warning');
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
      setValidating(false);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const resolvedCustId = editingPay?.customer_id || fixedCustomer?.customer_id || Number(custId || 0);
    if (!isEdit && !resolvedCustId) {
      notify('Please select a customer.', 'warning');
      return;
    }

    const isCard = mop === 'CREDIT CARD';
    const isAchLike = !isCard && mop !== 'COD';
    const cleanCardDigits = cardNum.replace(/\D+/g, '');
    const cleanAccDigits = (accNum || cardNum).replace(/\D+/g, '');
    const cleanRouting = routing.replace(/\D+/g, '');
    const parsedExp = exp.trim() ? parseExpirationMmYy(exp) : null;

    if (isCard) {
      if (!isEdit || cleanCardDigits !== '') {
        if (cleanCardDigits.length < 12 || cleanCardDigits.length > 19) {
          notify('Card number must be 12 to 19 digits (e.g. 15 digits for Amex or 16 for Visa/MC).', 'warning');
          return;
        }
      }
      if (!isEdit && !exp.trim()) {
        notify('Expiration date (MM/YY) is required.', 'warning');
        return;
      }
      if (exp.trim() && !parsedExp) {
        notify('Enter a valid expiration date in MM/YY format (e.g. 12/27).', 'warning');
        return;
      }
      if (parsedExp && isExpirationInPast(parsedExp.year, parsedExp.month)) {
        const origYm = editingPay ? (parseExpirationMmYy(editingPay.exp_ym || editingPay.expiration || '')?.ym || '') : '';
        const isActiveStatus = ['AVAILABLE', 'TEMPORARY', 'ONE-TIME PAYMENT'].includes(status.toUpperCase());
        if (!isEdit || parsedExp.ym !== origYm || isActiveStatus) {
          notify(`Card expiration ${exp.trim()} is expired. Please enter a current or future MM/YY date.`, 'error');
          return;
        }
      }
    } else if (isAchLike) {
      if (!nameOnBank.trim() && !(isEdit && cardName.trim())) {
        notify('Name on Bank is required.', 'warning');
        return;
      }
      if (!cleanRouting || !isValidAbaRouting(cleanRouting)) {
        notify('Please enter a valid 9-digit US ABA Routing Number.', 'warning');
        return;
      }
      if (!bankName.trim()) {
        notify('Bank Name is required.', 'warning');
        return;
      }
      if (!isEdit && cleanAccDigits.length < 4) {
        notify('Account Number is required (at least 4 digits).', 'warning');
        return;
      }
      if (isEdit && cleanAccDigits !== '' && cleanAccDigits.length < 4) {
        notify('Account Number must be at least 4 digits.', 'warning');
        return;
      }
    }

    if (mop !== 'COD' && !billAddr.trim()) {
      notify('Billing Address is required (you can check "Same as Shipping Address").', 'warning');
      return;
    }

    const expYm = parsedExp ? parsedExp.ym : '';

    setBusy(true);
    try {
      if (editingPay) {
        const res = await paymentService.updatePayment({
          pay_id: editingPay.pay_id,
          modeofpayment: mop,
          payment_terms: terms,
          status,
          ccnum: isCard ? cleanCardDigits : cleanAccDigits,
          expiration: isCard ? expYm : '',
          card_name: cardName.trim(),
          cc_billing_address: billAddr.trim(),
          bank_name: bankName.trim(),
          routing_number: cleanRouting,
          name_on_bank: nameOnBank.trim(),
          bank_billing_address: billAddr.trim(),
        });
        if (res?.success || res?.status === 'success') {
          notify(res?.message || 'Payment record updated.', 'success');
          await onSaved(resolvedCustId);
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
          fields['ccnum[]'] = cleanCardDigits;
          fields['expiration[]'] = expYm;
          fields['card_name[]'] = cardName.trim();
          fields['cc_billing_address[]'] = billAddr.trim();
        } else {
          fields['acc_num[]'] = cleanAccDigits;
          fields['bank_name[]'] = bankName.trim();
          fields['routing_number[]'] = cleanRouting;
          fields['ach_date[]'] = todayYmd();
          fields['name_on_bank[]'] = nameOnBank.trim();
          fields['bank_billing_address[]'] = billAddr.trim();
        }
        const res = await paymentService.addPayment(fields);
        if (res?.success || res?.status === 'success') {
          notify(res?.message || 'Payment method saved.', 'success');
          await onSaved(resolvedCustId);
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
      const numberInput = isCard
        ? cardNum.replace(/\D+/g, '')
        : (accNum || cardNum).replace(/\D+/g, '');
      const parsedExp = exp.trim() ? parseExpirationMmYy(exp) : null;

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
        expiration: parsedExp ? parsedExp.ym : exp.trim(),
        card_name: cardName.trim(),
        bank_name: bankName.trim(),
        routing_number: routing.replace(/\D+/g, ''),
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

  useImperativeHandle(ref, () => ({
    exportFormPdf: handleExportFormFromInput,
  }));

  const isCardMode = mop === 'CREDIT CARD';
  const showCustomerPicker = !isEdit && !fixedCustomer;
  const parsedExpPreview = exp.trim() ? parseExpirationMmYy(exp) : null;
  const isExpExpired = Boolean(parsedExpPreview && isExpirationInPast(parsedExpPreview.year, parsedExpPreview.month));
  const isExpMalformed = Boolean(exp.trim().length >= 4 && !parsedExpPreview);
  const routingDigits = routing.replace(/\D+/g, '');
  const isRoutingFormatInvalid = Boolean(routingDigits.length === 9 && !isValidAbaRouting(routingDigits));
  const typedCardDigits = cardNum.replace(/\D+/g, '');
  const typedBrandHint = isCardMode ? detectCardBrandHint(typedCardDigits) : '';
  const typedLuhnValid = isCardMode && typedCardDigits.length >= 12 ? passesLuhnCheck(typedCardDigits) : null;
  const identifiedCardType = isCardMode
    ? validationResult?.brand || typedBrandHint || (isEdit && typedCardDigits === '' ? editingPay?.card_brand || '' : '')
    : '';

  const isSectionOneComplete =
    (!showCustomerPicker || Boolean(custId.trim())) &&
    Boolean(mop.trim()) &&
    Boolean(terms.trim()) &&
    Boolean(status.trim());

  const hasAccountNumber = Boolean(
    cardNum.replace(/\D+/g, '') || accNum.replace(/\D+/g, '') || (isEdit && editingPay?.customer_cc_last4)
  );
  const isSectionTwoComplete = (() => {
    if (mop === 'COD') {
      return true;
    }
    if (isCardMode) {
      return Boolean(
        cardName.trim() &&
          hasAccountNumber &&
          parsedExpPreview &&
          !isExpExpired &&
          billAddr.trim()
      );
    }
    const resolvedBankHolder = isEdit ? nameOnBank.trim() || cardName.trim() : nameOnBank.trim();
    return Boolean(
      bankName.trim() &&
        hasAccountNumber &&
        isValidAbaRouting(routingDigits) &&
        resolvedBankHolder &&
        billAddr.trim()
    );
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
      <form id={formId} onSubmit={handleSubmit} className="grid grid-cols-1 md:grid-cols-12 gap-4 items-stretch">
        <div className="cust-modal-panel !mt-0 md:col-span-5 flex flex-col">
          <div className="flex items-center justify-between gap-2 mb-3">
            <div className="cust-modal-section-label !mb-0">
              {isEdit ? 'Method configuration' : 'Account & method rules'}
            </div>
            {renderStatusBadge(isSectionOneComplete)}
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-1 gap-3">
            {showCustomerPicker && (
              <div>
                <label className="cust-label" htmlFor="pay-form-customer">
                  Customer <span className="cust-req">*</span>
                </label>
                <CustomerSelect
                  id="pay-form-customer"
                  customers={customers}
                  required
                  value={custId}
                  onChange={(nextCid) => {
                    setCustId(nextCid);
                    onCustomerChange?.(Number(nextCid || 0));
                    const nextCust = customers.find((c) => String(c.customer_id) === nextCid);
                    if (sameAsShipping) {
                      const nextShip = (nextCust?.shipping_address || '').trim();
                      setBillAddr(nextShip);
                      if (!nextShip) setSameAsShipping(false);
                    }
                  }}
                />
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
                Card/ACH Billing Rule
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
              <span className="text-[11px] text-slate-400 mt-0.5 block">
                Method-level billing rule (distinct from Customer Aging Terms).
              </span>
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
                <div className="flex items-center justify-between gap-2 mb-1">
                  <label className="cust-label !mb-0" htmlFor="pay-form-ccnum">
                    Card Number <span className="cust-req">*</span>
                  </label>
                  <button
                    type="button"
                    onClick={handleValidateCard}
                    disabled={validating || typedCardDigits.length < 12}
                    className="inline-flex items-center gap-1 text-[11px] font-semibold text-indigo-600 dark:text-indigo-300 hover:underline disabled:opacity-45 disabled:no-underline"
                  >
                    <ShieldCheck className="w-3.5 h-3.5" />
                    <span>{validating ? 'Validating...' : 'Validate Card'}</span>
                  </button>
                </div>
                <input
                  id="pay-form-ccnum"
                  type="text"
                  inputMode="numeric"
                  required
                  maxLength={23}
                  placeholder="1234 5678 9012 3456"
                  value={cardNum}
                  onChange={(e) => {
                    setCardNum(formatCardNumberGroups(e.target.value));
                    setValidationResult(null);
                  }}
                  className={`cust-input cust-mono ${typedLuhnValid === false ? 'border-rose-500 focus:border-rose-500' : ''}`}
                />
                <span className="text-[11px] text-slate-400 mt-0.5 block">
                  {typedCardDigits.length >= 12 ? (
                    <span className={typedLuhnValid ? 'text-emerald-600 dark:text-emerald-400 font-semibold' : 'text-rose-600 dark:text-rose-400 font-semibold'}>
                      {typedBrandHint ? `${typedBrandHint} · ` : ''}
                      {typedLuhnValid ? 'Checksum OK — verified locally on save or Validate' : 'Invalid card checksum'}
                    </span>
                  ) : (
                    <>
                      {typedBrandHint ? `${typedBrandHint} detected · ` : ''}
                      Auto-spaced by 4s · 15 digits (Amex) or 16–19 digits
                    </>
                  )}
                </span>
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-exp">
                  Expiration (MM/YY) <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-form-exp"
                  type="text"
                  inputMode="numeric"
                  maxLength={5}
                  required
                  placeholder="MM/YY (e.g. 12/27)"
                  value={exp}
                  onChange={(e) => setExp(formatExpMmYyInput(e.target.value))}
                  className={`cust-input cust-mono ${isExpExpired || isExpMalformed ? 'border-rose-500 focus:border-rose-500' : ''}`}
                />
                {isExpExpired && (
                  <span className="text-[11px] font-semibold text-rose-600 dark:text-rose-400 mt-0.5 block">
                    Expired card date cannot be saved.
                  </span>
                )}
                {!isExpExpired && isExpMalformed && (
                  <span className="text-[11px] font-semibold text-rose-600 dark:text-rose-400 mt-0.5 block">
                    Use MM/YY format (e.g. 12/27).
                  </span>
                )}
              </div>
              {identifiedCardType && (
                <div>
                  <label className="cust-label" htmlFor={`${formId}-cardtype`}>
                    Card Type
                  </label>
                  <div className="flex items-center gap-2 h-[35px] px-3 rounded-[11px] border border-indigo-200 dark:border-indigo-700/70 bg-indigo-50/75 dark:bg-indigo-950/35 text-indigo-800 dark:text-indigo-200 text-[13px] font-semibold">
                    <CreditCard className="w-4 h-4 text-indigo-600 dark:text-indigo-300 shrink-0" />
                    <input
                      id={`${formId}-cardtype`}
                      type="text"
                      readOnly
                      value={identifiedCardType}
                      aria-label="Card Type"
                      className="w-full bg-transparent border-0 p-0 text-[13px] font-semibold text-indigo-800 dark:text-indigo-200 focus:outline-none cursor-default"
                    />
                  </div>
                  <span className="text-[11px] text-indigo-600/80 dark:text-indigo-300/80 mt-0.5 block">
                    Auto-identified from card number
                  </span>
                </div>
              )}
              {(validationResult || validating) && (
                <div className="sm:col-span-2">
                  <CardValidationCard
                    result={validationResult}
                    loading={validating}
                    onRevalidate={typedCardDigits.length >= 12 ? handleValidateCard : undefined}
                    revalidateLabel="Re-check"
                  />
                </div>
              )}
              <div className="sm:col-span-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50 px-3 py-2 text-[11px] text-slate-600 dark:text-slate-300">
                For PCI security, CVV/CVC is never stored in the Payment Vault or sent to the Card Validator.
              </div>
            </div>
          )}

          {!isEdit && !isCardMode && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className="cust-label" htmlFor="pay-form-routing">
                  Routing Number {mop !== 'COD' && <span className="cust-req">*</span>}
                </label>
                <input
                  id="pay-form-routing"
                  type="text"
                  inputMode="numeric"
                  maxLength={9}
                  required={mop !== 'COD'}
                  placeholder="9-digit ABA Routing #"
                  value={routing}
                  onChange={(e) => handleRoutingChange(e.target.value)}
                  className={`cust-input cust-mono ${isRoutingFormatInvalid ? 'border-rose-500' : ''}`}
                />
                {isRoutingFormatInvalid && (
                  <span className="text-[11px] font-semibold text-rose-600 dark:text-rose-400 mt-0.5 block">
                    Invalid 9-digit ABA routing checksum.
                  </span>
                )}
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-bank">
                  Bank Name {mop !== 'COD' && <span className="cust-req">*</span>}
                </label>
                <input
                  id="pay-form-bank"
                  type="text"
                  required={mop !== 'COD'}
                  placeholder="Auto-fills from routing or type bank"
                  value={bankName}
                  onChange={(e) => {
                    setBankName(e.target.value);
                    setBankAutoMatched(false);
                  }}
                  className="cust-input"
                />
                {bankAutoMatched && (
                  <span className="text-[11px] text-emerald-600 dark:text-emerald-400 mt-0.5 block">
                    Auto-detected from ABA routing number
                  </span>
                )}
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-acc">
                  Account Number {mop !== 'COD' && <span className="cust-req">*</span>}
                </label>
                <input
                  id="pay-form-acc"
                  type="text"
                  inputMode="numeric"
                  required={mop !== 'COD'}
                  placeholder="Account Number"
                  value={accNum}
                  onChange={(e) => setAccNum(e.target.value.replace(/\D+/g, '').slice(0, 20))}
                  className="cust-input cust-mono"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-form-bankholder">
                  Name on Bank {mop !== 'COD' && <span className="cust-req">*</span>}
                </label>
                <input
                  id="pay-form-bankholder"
                  type="text"
                  required={mop !== 'COD'}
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
                  <div className="flex items-center justify-between gap-2 mb-1">
                    <label className="cust-label !mb-0" htmlFor="pay-edit-ccnum">
                      New Card/Acc #
                    </label>
                    {isCardMode && (
                      <button
                        type="button"
                        onClick={handleValidateCard}
                        disabled={validating || (typedCardDigits !== '' && typedCardDigits.length < 12)}
                        className="inline-flex items-center gap-1 text-[11px] font-semibold text-indigo-600 dark:text-indigo-300 hover:underline disabled:opacity-45 disabled:no-underline"
                      >
                        <ShieldCheck className="w-3.5 h-3.5" />
                        <span>{validating ? 'Validating...' : 'Validate Card'}</span>
                      </button>
                    )}
                  </div>
                  <input
                    id="pay-edit-ccnum"
                    type="text"
                    inputMode="numeric"
                    maxLength={isCardMode ? 23 : 20}
                    placeholder={
                      editingPay?.customer_cc_last4
                        ? `•••• ${editingPay.customer_cc_last4} (optional)`
                        : 'New Card/Acc # (optional)'
                    }
                    value={cardNum}
                    onChange={(e) => {
                      const nextVal = isCardMode
                        ? formatCardNumberGroups(e.target.value)
                        : e.target.value.replace(/\D+/g, '').slice(0, 20);
                      setCardNum(nextVal);
                      if (isCardMode) {
                        const cleanNext = nextVal.replace(/\D+/g, '');
                        setValidationResult(cleanNext === '' ? paymentRowToValidationPreview(editingPay) : null);
                      }
                    }}
                    className={`cust-input cust-mono ${isCardMode && typedLuhnValid === false ? 'border-rose-500' : ''}`}
                  />
                  {isCardMode && typedCardDigits.length >= 12 && (
                    <span className={`text-[11px] font-semibold mt-0.5 block ${typedLuhnValid ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'}`}>
                      {typedBrandHint ? `${typedBrandHint} · ` : ''}
                      {typedLuhnValid ? 'Checksum OK' : 'Invalid card checksum'}
                    </span>
                  )}
                </div>
                <div>
                  <label className="cust-label" htmlFor="pay-edit-exp">
                    Expiration (MM/YY)
                  </label>
                  <input
                    id="pay-edit-exp"
                    type="text"
                    inputMode="numeric"
                    maxLength={5}
                    placeholder="MM/YY (e.g. 12/27)"
                    value={exp}
                    onChange={(e) => setExp(formatExpMmYyInput(e.target.value))}
                    className={`cust-input cust-mono ${isExpExpired || isExpMalformed ? 'border-rose-500' : ''}`}
                  />
                  {isExpExpired && (
                    <span className="text-[11px] font-semibold text-rose-600 dark:text-rose-400 mt-0.5 block">
                      Card expiration is in the past.
                    </span>
                  )}
                </div>
              </div>
              {isCardMode && identifiedCardType && (
                <div className="mt-3">
                  <label className="cust-label" htmlFor={`${formId}-edit-cardtype`}>
                    Card Type
                  </label>
                  <div className="flex items-center gap-2 h-[35px] px-3 rounded-[11px] border border-indigo-200 dark:border-indigo-700/70 bg-indigo-50/75 dark:bg-indigo-950/35 text-indigo-800 dark:text-indigo-200 text-[13px] font-semibold">
                    <CreditCard className="w-4 h-4 text-indigo-600 dark:text-indigo-300 shrink-0" />
                    <input
                      id={`${formId}-edit-cardtype`}
                      type="text"
                      readOnly
                      value={identifiedCardType}
                      aria-label="Card Type"
                      className="w-full bg-transparent border-0 p-0 text-[13px] font-semibold text-indigo-800 dark:text-indigo-200 focus:outline-none cursor-default"
                    />
                  </div>
                  <span className="text-[11px] text-indigo-600/80 dark:text-indigo-300/80 mt-0.5 block">
                    Auto-identified from card number
                  </span>
                </div>
              )}
              {isCardMode && (validationResult || validating) && (
                <div className="mt-2.5">
                  <CardValidationCard
                    result={validationResult}
                    loading={validating}
                    onRevalidate={handleValidateCard}
                    revalidateLabel="Re-validate"
                  />
                </div>
              )}
              <div className="mt-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50 px-3 py-2 text-[11px] text-slate-600 dark:text-slate-300">
                For PCI security, CVV/CVC is not retained in the vault and is cleared on update.
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-3">
                <div>
                  <label className="cust-label" htmlFor="pay-edit-routing">
                    Routing Number {(!isCardMode && mop !== 'COD') && <span className="cust-req">*</span>}
                  </label>
                  <input
                    id="pay-edit-routing"
                    type="text"
                    inputMode="numeric"
                    maxLength={9}
                    required={!isCardMode && mop !== 'COD'}
                    placeholder="9-digit ABA Routing #"
                    value={routing}
                    onChange={(e) => handleRoutingChange(e.target.value)}
                    className={`cust-input cust-mono ${isRoutingFormatInvalid ? 'border-rose-500' : ''}`}
                  />
                </div>
                <div>
                  <label className="cust-label" htmlFor="pay-edit-bankname">
                    Bank Name {(!isCardMode && mop !== 'COD') && <span className="cust-req">*</span>}
                  </label>
                  <input
                    id="pay-edit-bankname"
                    type="text"
                    required={!isCardMode && mop !== 'COD'}
                    placeholder="Bank Name"
                    value={bankName}
                    onChange={(e) => {
                      setBankName(e.target.value);
                      setBankAutoMatched(false);
                    }}
                    className="cust-input"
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
            <div className="flex flex-wrap items-center justify-between gap-2 mb-1">
              <label className="cust-label !mb-0" htmlFor="pay-form-billaddr">
                Billing Address {mop !== 'COD' && <span className="cust-req">*</span>}
              </label>
              {customerShippingAddr && (
                <label className="inline-flex items-center gap-1.5 text-xs font-medium text-indigo-600 dark:text-indigo-300 cursor-pointer select-none">
                  <input
                    type="checkbox"
                    checked={sameAsShipping}
                    onChange={(e) => handleToggleSameAsShipping(e.target.checked)}
                    className="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                  />
                  <span>Same as Shipping Address</span>
                </label>
              )}
            </div>
            <input
              id="pay-form-billaddr"
              type="text"
              required={mop !== 'COD'}
              placeholder="Billing Address"
              value={billAddr}
              onChange={(e) => {
                const next = e.target.value;
                setBillAddr(next);
                if (sameAsShipping && next.trim().toUpperCase() !== customerShippingAddr.toUpperCase()) {
                  setSameAsShipping(false);
                }
              }}
              className="cust-input"
            />
          </div>
        </div>
      </form>
  );
  }
);

PaymentMethodFormContent.displayName = 'PaymentMethodFormContent';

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
  const isEdit = Boolean(editingPay);
  const contentRef = React.useRef<PaymentMethodFormHandle | null>(null);
  const [busy, setBusy] = useState(false);
  const [exportBusy, setExportBusy] = useState(false);
  const [mop, setMop] = useState('CREDIT CARD');
  const isCardMode = mop === 'CREDIT CARD';

  return (
    <Modal
      open={open}
      onClose={() => {
        if (!busy && !exportBusy) onClose();
      }}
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
            onClick={() => void contentRef.current?.exportFormPdf()}
            disabled={exportBusy}
            className="cust-btn cust-btn--secondary"
          >
            <FileDown className="w-4 h-4" />
            {exportBusy
              ? 'Generating PDF…'
              : `Export ${isCardMode ? 'CC' : mop === 'ACH' ? 'ACH' : mop} Form PDF`}
          </button>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={onClose}
              disabled={busy || exportBusy}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button type="submit" form="pay-method-form" disabled={busy} className="cust-btn cust-btn--primary">
              <CheckCircle2 /> {busy ? 'Saving...' : isEdit ? 'Save' : 'Save Payment Method'}
            </button>
          </div>
        </div>
      }
    >
      <PaymentMethodFormContent
        ref={contentRef}
        active={open}
        editingPay={editingPay}
        customers={customers}
        fixedCustomer={fixedCustomer}
        formId="pay-method-form"
        onBusyChange={setBusy}
        onExportBusyChange={setExportBusy}
        onMopChange={setMop}
        onSaved={async () => {
          onClose();
          await onSaved();
        }}
      />
    </Modal>
  );
};
