import React, { useEffect, useState } from 'react';
import { Check, Eye, EyeOff, KeyRound, ShieldAlert } from 'lucide-react';
import { paymentService } from '../../../services';
import { useToast } from '../../../context/ToastContext';
import { Modal } from '../../../components/Modal';
import { BULK_STEPS } from '../paymentHelpers';

interface PaymentBulkResetModalProps {
  open: boolean;
  onClose: () => void;
}

/** 4-step Admin OTP + password verification wizard for rotating all vault reveal passwords. */
export const PaymentBulkResetModal: React.FC<PaymentBulkResetModalProps> = ({ open, onClose }) => {
  const { notify } = useToast();
  const [bulkStep, setBulkStep] = useState<1 | 2 | 3 | 4>(1);
  const [bulkOtp, setBulkOtp] = useState('');
  const [bulkLoginPwd, setBulkLoginPwd] = useState('');
  const [bulkNewPwd, setBulkNewPwd] = useState('');
  const [showLoginPwd, setShowLoginPwd] = useState(false);
  const [showNewPwd, setShowNewPwd] = useState(false);
  const [bulkBusy, setBulkBusy] = useState(false);

  useEffect(() => {
    if (!open) return;
    setBulkStep(1);
    setBulkOtp('');
    setBulkLoginPwd('');
    setBulkNewPwd('');
    setShowLoginPwd(false);
    setShowNewPwd(false);
    setBulkBusy(false);
  }, [open]);

  const runBulkStep = async (action: string, extra: Record<string, string> = {}) => {
    setBulkBusy(true);
    try {
      const res = await paymentService.runBulkPasswordResetStep(action, extra);
      if (!res?.success) {
        notify(res?.message || 'Step failed.', 'error');
        return;
      }
      if (action === 'send_otp') {
        notify(res.message || 'OTP sent to admin email.', 'info');
        setBulkStep(2);
      } else if (action === 'verify_otp') {
        setBulkStep(3);
      } else if (action === 'verify_login') {
        setBulkStep(4);
      } else if (action === 'reset_password') {
        notify(res.message || 'Payment vault passwords updated.', 'success');
        onClose();
      }
    } catch (err: any) {
      notify(err?.message || 'Bulk reset request failed.', 'error');
    } finally {
      setBulkBusy(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Reset All Vault Passwords"
      subtitle={`Step ${bulkStep} of 4 — Rotate vault reveal password for all payment records`}
      icon={<ShieldAlert />}
      tone={bulkStep === 4 ? 'teal' : 'amber'}
      size="sm"
      footer={
        <>
          <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          {bulkStep === 1 && (
            <button
              type="button"
              disabled={bulkBusy}
              onClick={() => runBulkStep('send_otp')}
              className="cust-btn cust-btn--primary"
            >
              {bulkBusy ? 'Sending...' : 'Send Security OTP'}
            </button>
          )}
          {bulkStep === 2 && (
            <button type="submit" form="pay-bulk-form" disabled={bulkBusy} className="cust-btn cust-btn--primary">
              Verify OTP
            </button>
          )}
          {bulkStep === 3 && (
            <button type="submit" form="pay-bulk-form" disabled={bulkBusy} className="cust-btn cust-btn--primary">
              Confirm Account Password
            </button>
          )}
          {bulkStep === 4 && (
            <button type="submit" form="pay-bulk-form" disabled={bulkBusy} className="cust-btn cust-btn--teal">
              Apply to All Payment Records
            </button>
          )}
        </>
      }
    >
      <div>
        <div className="pay-wizard" aria-label={`Step ${bulkStep} of 4`}>
          <div className="pay-wizard-track">
            <div
              className={`pay-wizard-fill ${bulkStep === 4 ? 'pay-wizard-fill--done' : ''}`}
              style={{ width: `${(bulkStep / 4) * 100}%` }}
            />
          </div>
          <div className="pay-wizard-steps">
            {BULK_STEPS.map(({ step, label }) => {
              const stateClass =
                step < bulkStep
                  ? 'pay-wizard-step--done'
                  : step === bulkStep
                    ? 'pay-wizard-step--active'
                    : 'pay-wizard-step--upcoming';
              return (
                <div key={step} className={`pay-wizard-step ${stateClass}`}>
                  <span className="pay-wizard-step__num">
                    {step < bulkStep ? <Check className="w-3 h-3" aria-hidden="true" /> : step}
                  </span>
                  <span className="pay-wizard-step__label">{label}</span>
                </div>
              );
            })}
          </div>
        </div>

        {bulkStep === 1 && (
          <div className="space-y-3">
            <div className="cust-warning-banner">
              <ShieldAlert className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
              <span>
                Send a 6-digit security verification OTP to the configured Admin email first.
              </span>
            </div>
            <div className="cust-modal-panel !mt-0">
              <div className="cust-modal-section-label">Step 1 · Dispatch verification code</div>
              <p className="pay-wizard-desc">
                This multi-step check ensures only authorized administrators can rotate vault reveal passwords across all payment profiles.
              </p>
            </div>
          </div>
        )}

        {bulkStep === 2 && (
          <form
            id="pay-bulk-form"
            onSubmit={(e) => {
              e.preventDefault();
              runBulkStep('verify_otp', { otp: bulkOtp });
            }}
          >
            <div className="cust-modal-panel !mt-0">
              <div className="cust-modal-section-label">Step 2 · Email OTP verification</div>
              <label className="cust-label" htmlFor="pay-bulk-otp">
                6-Digit OTP <span className="cust-req">*</span>
              </label>
              <input
                id="pay-bulk-otp"
                type="text"
                value={bulkOtp}
                onChange={(e) => setBulkOtp(e.target.value)}
                placeholder="Enter 6-digit OTP"
                className="cust-input cust-mono pay-otp-input"
                autoFocus
              />
            </div>
          </form>
        )}

        {bulkStep === 3 && (
          <form
            id="pay-bulk-form"
            onSubmit={(e) => {
              e.preventDefault();
              runBulkStep('verify_login', { login_password: bulkLoginPwd });
            }}
          >
            <div className="cust-modal-panel !mt-0">
              <div className="cust-modal-section-label">Step 3 · Confirm account password</div>
              <label className="cust-label" htmlFor="pay-bulk-login">
                Login Password <span className="cust-req">*</span>
              </label>
              <div className="usr-pw-wrap">
                <input
                  id="pay-bulk-login"
                  type={showLoginPwd ? 'text' : 'password'}
                  value={bulkLoginPwd}
                  onChange={(e) => setBulkLoginPwd(e.target.value)}
                  placeholder="Confirm your own login password"
                  className="cust-input"
                  autoFocus
                />
                <button
                  type="button"
                  onClick={() => setShowLoginPwd((v) => !v)}
                  className="usr-pw-eye"
                  aria-label={showLoginPwd ? 'Hide login password' : 'Show login password'}
                >
                  {showLoginPwd ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                </button>
              </div>
            </div>
          </form>
        )}

        {bulkStep === 4 && (
          <form
            id="pay-bulk-form"
            onSubmit={(e) => {
              e.preventDefault();
              runBulkStep('reset_password', { password: bulkNewPwd });
            }}
            className="space-y-3"
          >
            <div className="pay-verified-pill">
              <KeyRound className="w-4 h-4" aria-hidden="true" />
              <span>Identity Verified</span>
            </div>
            <div className="cust-modal-panel !mt-0">
              <div className="cust-modal-section-label">Step 4 · Set new vault password</div>
              <label className="cust-label" htmlFor="pay-bulk-new">
                New Vault Reveal Password <span className="cust-req">*</span>
              </label>
              <div className="usr-pw-wrap">
                <input
                  id="pay-bulk-new"
                  type={showNewPwd ? 'text' : 'password'}
                  value={bulkNewPwd}
                  onChange={(e) => setBulkNewPwd(e.target.value)}
                  placeholder="New vault reveal password (8+ chars)"
                  className="cust-input"
                  autoFocus
                />
                <button
                  type="button"
                  onClick={() => setShowNewPwd((v) => !v)}
                  className="usr-pw-eye"
                  aria-label={showNewPwd ? 'Hide new vault password' : 'Show new vault password'}
                >
                  {showNewPwd ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                </button>
              </div>
            </div>
          </form>
        )}
      </div>
    </Modal>
  );
};
