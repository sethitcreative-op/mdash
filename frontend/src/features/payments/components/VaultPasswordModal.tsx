import React, { useEffect, useId, useState } from 'react';
import { Eye, EyeOff, ShieldAlert, ShieldCheck } from 'lucide-react';
import { paymentService } from '../../../services';
import { useToast } from '../../../context/ToastContext';
import { Modal } from '../../../components/Modal';
import type { PaymentRow } from '../../../types';
import { triggerPaymentGateLockEvent } from '../PaymentSecurityGate';

export interface RevealedCredentials {
  card?: string;
  card_number?: string;
  account_number?: string;
  decrypted_value?: string;
  has_stored_number?: boolean;
}

interface VaultPasswordModalProps {
  pay: PaymentRow | null;
  onClose: () => void;
  onVerified: (pay: PaymentRow, revealed: RevealedCredentials) => void;
}

/** Audited Vault Password prompt shown before entering the restricted Payment Vault page. */
export const VaultPasswordModal: React.FC<VaultPasswordModalProps> = ({
  pay,
  onClose,
  onVerified,
}) => {
  const { notify } = useToast();
  const formId = useId();
  const pwdInputId = useId();
  const [password, setPassword] = useState('');
  const [showPwd, setShowPwd] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    setPassword('');
    setShowPwd(false);
    setBusy(false);
  }, [pay]);

  const handleClose = () => {
    if (busy) return;
    setPassword('');
    setShowPwd(false);
    onClose();
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!pay || !password) return;
    setBusy(true);
    try {
      const res = await paymentService.reveal(pay.pay_id, password);
      if (res?.status === 'success' || res?.success) {
        const rawVal = String(
          res.card_number || res.ccnum || res.account_number || res.decrypted_value || ''
        ).trim();
        const revealed: RevealedCredentials = {
          card: rawVal,
          card_number: res.card_number || '',
          account_number: res.account_number || '',
          decrypted_value: res.decrypted_value || '',
          has_stored_number: Boolean(rawVal),
        };
        setPassword('');
        setShowPwd(false);
        onVerified(pay, revealed);
      } else {
        notify(res?.message || 'Incorrect verification password.', 'error');
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
        return;
      }
      notify(err?.message || 'Verification failed.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const titleSuffix =
    pay?.customer_name ||
    (pay ? `${pay.customer_mop || ''} •••• ${pay.customer_cc_last4 || ''}`.trim() : '');

  return (
    <Modal
      open={Boolean(pay)}
      onClose={handleClose}
      title={`Unlock Payment Vault — ${titleSuffix}`}
      subtitle="Audited in sensitive_access_logs & log_entries"
      icon={<ShieldCheck />}
      tone="indigo"
      size="sm"
      footer={
        <>
          <button type="button" onClick={handleClose} disabled={busy} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button
            type="submit"
            form={formId}
            disabled={busy || !password}
            className="cust-btn cust-btn--primary"
          >
            <Eye /> {busy ? 'Verifying...' : 'Unlock & Open Vault'}
          </button>
        </>
      }
    >
      <form id={formId} onSubmit={handleSubmit} className="space-y-4">
        <div className="cust-warning-banner">
          <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
          <span>
            Vault password verification is required before entering this restricted payment method vault. Every attempt is recorded in the security audit log.
          </span>
        </div>
        <div className="cust-modal-panel !mt-0">
          <div className="cust-modal-section-label">Vault verification</div>
          <label className="cust-label" htmlFor={pwdInputId}>
            Vault Password <span className="cust-req">*</span>
          </label>
          <div className="usr-pw-wrap">
            <input
              id={pwdInputId}
              type={showPwd ? 'text' : 'password'}
              required
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              placeholder="Enter vault password"
              className="cust-input"
              autoFocus
            />
            <button
              type="button"
              onClick={() => setShowPwd((v) => !v)}
              className="usr-pw-eye"
              aria-label={showPwd ? 'Hide vault password' : 'Show vault password'}
              title={showPwd ? 'Hide password' : 'Show password'}
            >
              {showPwd ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
            </button>
          </div>
          <p className="text-[11px] text-slate-500 dark:text-slate-400 mt-1.5 mb-0">
            5 consecutive failed attempts lock vault reveal for 15 minutes.
          </p>
        </div>
      </form>
    </Modal>
  );
};
