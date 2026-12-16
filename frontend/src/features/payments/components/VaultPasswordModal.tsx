import React, { useEffect, useState } from 'react';
import { Eye, ShieldAlert, ShieldCheck } from 'lucide-react';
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
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    setPassword('');
    setBusy(false);
  }, [pay]);

  const handleClose = () => {
    if (busy) return;
    setPassword('');
    onClose();
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!pay || !password) return;
    setBusy(true);
    try {
      const res = await paymentService.reveal(pay.pay_id, password);
      if (res?.status === 'success' || res?.success) {
        const revealed: RevealedCredentials = {
          card: res.card_number || res.ccnum || res.account_number || res.decrypted_value || 'Verified',
          card_number: res.card_number,
          account_number: res.account_number,
          decrypted_value: res.decrypted_value,
        };
        setPassword('');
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
            form="vault-password-gate-form"
            disabled={busy || !password}
            className="cust-btn cust-btn--primary"
          >
            <Eye /> {busy ? 'Verifying...' : 'Unlock & Open Vault'}
          </button>
        </>
      }
    >
      <form id="vault-password-gate-form" onSubmit={handleSubmit} className="space-y-4">
        <div className="cust-warning-banner">
          <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
          <span>
            Vault password verification is required before entering this restricted payment method vault. Every attempt is recorded in the security audit log.
          </span>
        </div>
        <div className="cust-modal-panel !mt-0">
          <div className="cust-modal-section-label">Vault verification</div>
          <label className="cust-label" htmlFor="vault-modal-pwd">
            Vault Password <span className="cust-req">*</span>
          </label>
          <input
            id="vault-modal-pwd"
            type="password"
            required
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            placeholder="Enter vault password"
            className="cust-input"
            autoFocus
          />
        </div>
      </form>
    </Modal>
  );
};
