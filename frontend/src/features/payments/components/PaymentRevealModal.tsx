import React, { useEffect, useState } from 'react';
import { AlertTriangle, Clock, Download, Eye, EyeOff, ShieldAlert, ShieldCheck } from 'lucide-react';
import { paymentService } from '../../../services';
import { useToast } from '../../../context/ToastContext';
import { Modal } from '../../../components/Modal';
import type { PaymentRow } from '../../../types';
import { triggerPaymentGateLockEvent } from '../PaymentSecurityGate';
import { ChargeHistoryPanel } from '../ChargeHistoryPanel';

interface PaymentRevealModalProps {
  pay: PaymentRow | null;
  onClose: () => void;
}

interface RevealedCredentials {
  card?: string;
  card_number?: string;
  account_number?: string;
  decrypted_value?: string;
}

/** Audited modal that verifies the vault password and shows decrypted payment credentials & charge history. */
export const PaymentRevealModal: React.FC<PaymentRevealModalProps> = ({ pay, onClose }) => {
  const { notify } = useToast();
  const [revealPwd, setRevealPwd] = useState('');
  const [showRevealPwd, setShowRevealPwd] = useState(false);
  const [revealBusy, setRevealBusy] = useState(false);
  const [revealedData, setRevealedData] = useState<RevealedCredentials | null>(null);
  const [revealTab, setRevealTab] = useState<'credentials' | 'history'>('credentials');

  useEffect(() => {
    setRevealPwd('');
    setShowRevealPwd(false);
    setRevealedData(null);
    setRevealBusy(false);
    setRevealTab('credentials');
  }, [pay]);

  const handleClose = () => {
    setRevealPwd('');
    setShowRevealPwd(false);
    setRevealedData(null);
    setRevealTab('credentials');
    onClose();
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!pay || !revealPwd) return;
    setRevealBusy(true);
    try {
      const res = await paymentService.reveal(pay.pay_id, revealPwd);
      if (res?.status === 'success' || res?.success) {
        const rawVal = String(
          res.card_number || res.ccnum || res.account_number || res.decrypted_value || ''
        ).trim();
        setRevealedData({
          card: rawVal,
          card_number: res.card_number,
          account_number: res.account_number,
          decrypted_value: res.decrypted_value,
        });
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
      setRevealBusy(false);
    }
  };

  const revealedNumber =
    revealedData?.card ||
    revealedData?.card_number ||
    revealedData?.account_number ||
    revealedData?.decrypted_value ||
    'Not stored (Legacy record)';
  const titleSuffix =
    pay?.customer_name ||
    (pay ? `${pay.customer_mop || ''} •••• ${pay.customer_cc_last4 || ''}`.trim() : '');
  const isAch = String(pay?.customer_mop || '').toUpperCase() === 'ACH';

  return (
    <Modal
      open={Boolean(pay)}
      onClose={handleClose}
      title={`Reveal Payment Vault — ${titleSuffix}`}
      subtitle="Audited in sensitive_access_logs & log_entries"
      icon={<ShieldCheck />}
      tone={revealedData ? 'teal' : 'indigo'}
      size="md"
      footer={
        !revealedData ? (
          <>
            <button type="button" onClick={handleClose} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button
              type="submit"
              form="pay-reveal-form"
              disabled={revealBusy}
              className="cust-btn cust-btn--primary"
            >
              <Eye /> {revealBusy ? 'Unlocking...' : 'Reveal'}
            </button>
          </>
        ) : (
          <div className="w-full flex flex-wrap items-center justify-between gap-2">
            {pay ? (
              <a
                href={paymentService.exportAuthFormUrl(pay.pay_id, true)}
                target="_blank"
                rel="noreferrer"
                className="cust-btn cust-btn--secondary"
              >
                <Download className="w-4 h-4" /> Export Full CC/ACH Form PDF
              </a>
            ) : (
              <span />
            )}
            <button type="button" onClick={handleClose} className="cust-btn cust-btn--primary">
              Close &amp; Clear Screen
            </button>
          </div>
        )
      }
    >
      {!revealedData ? (
        <form id="pay-reveal-form" onSubmit={handleSubmit} className="space-y-4">
          <div className="cust-warning-banner">
            <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
            <span>
              Verification required to decrypt this vault entry. Every reveal attempt is recorded in the security audit log.
            </span>
          </div>
          <div className="cust-modal-panel !mt-0">
            <div className="cust-modal-section-label">Vault verification</div>
            <label className="cust-label" htmlFor="pay-reveal-pwd">
              Vault Password <span className="cust-req">*</span>
            </label>
            <div className="usr-pw-wrap">
              <input
                id="pay-reveal-pwd"
                type={showRevealPwd ? 'text' : 'password'}
                required
                value={revealPwd}
                onChange={(e) => setRevealPwd(e.target.value)}
                placeholder="Enter vault password"
                className="cust-input"
                autoFocus
              />
              <button
                type="button"
                onClick={() => setShowRevealPwd((v) => !v)}
                className="usr-pw-eye"
                aria-label={showRevealPwd ? 'Hide vault password' : 'Show vault password'}
              >
                {showRevealPwd ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
              </button>
            </div>
          </div>
        </form>
      ) : (
        <div className="space-y-4">
          <div className="cust-tabs">
            <button
              type="button"
              onClick={() => setRevealTab('credentials')}
              className={`cust-tab ${revealTab === 'credentials' ? 'cust-tab--active' : ''}`}
            >
              <ShieldAlert className="w-3.5 h-3.5" />
              <span>Credentials</span>
            </button>
            <button
              type="button"
              onClick={() => setRevealTab('history')}
              className={`cust-tab ${revealTab === 'history' ? 'cust-tab--active' : ''}`}
            >
              <Clock className="w-3.5 h-3.5" />
              <span>Credit Statement</span>
            </button>
          </div>

          {revealTab === 'credentials' && (
            <>
              <div className="pay-reveal-card">
                <div className="cust-modal-section-label">Decrypted credentials</div>
                <div className="pay-reveal-row">
                  <span className="pay-reveal-label">{isAch ? 'Account #' : 'Card / Account #'}</span>
                  <span className="cust-mono pay-reveal-value">{revealedNumber}</span>
                </div>
                {isAch && pay?.routing_number && (
                  <div className="pay-reveal-row">
                    <span className="pay-reveal-label">Routing #</span>
                    <span className="cust-mono pay-reveal-value">{pay.routing_number}</span>
                  </div>
                )}
                {!isAch && (pay?.expiration || pay?.exp_ym) && (
                  <div className="pay-reveal-row">
                    <span className="pay-reveal-label">Expiration</span>
                    <span className="cust-mono pay-reveal-value">{pay.expiration || pay.exp_ym}</span>
                  </div>
                )}
                {(pay?.card_name || pay?.name_on_bank) && (
                  <div className="pay-reveal-row">
                    <span className="pay-reveal-label">Name</span>
                    <span className="pay-reveal-value">{pay.card_name || pay.name_on_bank}</span>
                  </div>
                )}
                {(pay?.cc_billing_address || pay?.bank_billing_address) && (
                  <div className="pay-reveal-row">
                    <span className="pay-reveal-label">Billing Address</span>
                    <span className="pay-reveal-value">{pay.cc_billing_address || pay.bank_billing_address}</span>
                  </div>
                )}
              </div>
              <div className="cust-warning-banner">
                <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
                <span>
                  CVV/CVC is never stored in the vault per PCI compliance. Close this window right after use to clear decrypted values from memory.
                </span>
              </div>
            </>
          )}

          {revealTab === 'history' && pay && (
            <ChargeHistoryPanel
              customerId={pay.customer_id}
              payId={pay.pay_id}
              last4={pay.customer_cc_last4 || ''}
              customerEmail={pay.customer_email || ''}
              compact
            />
          )}
        </div>
      )}
    </Modal>
  );
};
