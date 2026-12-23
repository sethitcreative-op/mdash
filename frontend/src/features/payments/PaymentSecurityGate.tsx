import React, { useCallback, useEffect, useState } from 'react';
import { Eye, EyeOff, KeyRound, Lock, ShieldAlert, ShieldCheck, Unlock } from 'lucide-react';
import { paymentService } from '../../services';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import type { PaymentSecurityStatus } from '../../types';

export interface PaymentGateControls {
  lockVault: () => Promise<void>;
  openChangeCode: () => void;
}

export function triggerPaymentGateLockEvent(): void {
  window.dispatchEvent(new CustomEvent('mdash:payment-gate-locked'));
}

export const PaymentSecurityGate: React.FC<{
  embedded?: boolean;
  children: (controls: PaymentGateControls) => React.ReactNode;
}> = ({ embedded = false, children }) => {
  const { user } = useAuth();
  const { notify } = useToast();

  const [checking, setChecking] = useState(true);
  const [status, setStatus] = useState<PaymentSecurityStatus>({
    allowed: false,
    has_code: false,
    unlocked: false,
    updated_at: null,
  });

  // Unlock form
  const [codeInput, setCodeInput] = useState('');
  const [showCode, setShowCode] = useState(false);
  const [busy, setBusy] = useState(false);

  // First-time setup OR Change Code modal
  const [loginPwd, setLoginPwd] = useState('');
  const [newCode, setNewCode] = useState('');
  const [confirmCode, setConfirmCode] = useState('');
  const [showNewCode, setShowNewCode] = useState(false);
  const [changeModalOpen, setChangeModalOpen] = useState(false);

  const loadStatus = useCallback(async () => {
    setChecking(true);
    try {
      const res = await paymentService.securityStatus();
      if (res?.success && res.data) {
        setStatus(res.data);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to check payment security status.', 'error');
    } finally {
      setChecking(false);
    }
  }, [notify]);

  useEffect(() => {
    loadStatus();
  }, [loadStatus]);

  useEffect(() => {
    const onLocked = () => {
      setStatus((prev) => ({ ...prev, unlocked: false }));
      setCodeInput('');
    };
    window.addEventListener('mdash:payment-gate-locked', onLocked);
    return () => window.removeEventListener('mdash:payment-gate-locked', onLocked);
  }, []);

  const handleUnlock = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!codeInput.trim()) return;
    setBusy(true);
    try {
      const res = await paymentService.verifySecurityCode(codeInput.trim());
      if (res?.success && res.unlocked) {
        setCodeInput('');
        setStatus((prev) => ({ ...prev, unlocked: true, has_code: true }));
        notify('Credit Cards vault unlocked.', 'success');
      } else {
        notify(res?.message || 'Incorrect personal security code.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Security code verification failed.', 'error');
    } finally {
      setBusy(false);
    }
  };

const STRONG_SEC_REGEX = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,32}$/;

  const handleSaveCode = async (e: React.FormEvent) => {
    e.preventDefault();
    const trimmed = newCode.trim();
    if (!STRONG_SEC_REGEX.test(trimmed)) {
      notify('Security code must be 8–32 non-space chars with uppercase, lowercase, digit, and special character.', 'warning');
      return;
    }
    if (trimmed !== confirmCode.trim()) {
      notify('Security codes do not match.', 'warning');
      return;
    }
    if (!loginPwd) {
      notify('Please enter your MDash login password.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await paymentService.setOwnSecurityCode(loginPwd, trimmed);
      if (res?.success) {
        setLoginPwd('');
        setNewCode('');
        setConfirmCode('');
        setChangeModalOpen(false);
        setStatus((prev) => ({ ...prev, has_code: true, unlocked: true }));
        notify(res.message || 'Personal security code saved.', 'success');
      } else {
        notify(res?.message || 'Unable to save security code.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to update security code.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const lockVault = useCallback(async () => {
    try {
      await paymentService.lockGate();
    } catch {
      // ignore
    } finally {
      setStatus((prev) => ({ ...prev, unlocked: false }));
      setCodeInput('');
      notify('Credit Cards module locked.', 'info');
    }
  }, [notify]);

  const openChangeCode = useCallback(() => {
    setLoginPwd('');
    setNewCode('');
    setConfirmCode('');
    setShowNewCode(false);
    setChangeModalOpen(true);
  }, []);

  if (checking) {
    const gateCard = (
      <div className={`pay-gate-wrap ${embedded ? 'pay-gate-wrap--embedded' : ''}`}>
        <div className="pay-gate-card">
          <div className="pay-gate-icon">
            <ShieldCheck className="animate-pulse" />
          </div>
          <h1 className="pay-gate-title">Verifying Payment Security Session...</h1>
          <p className="pay-gate-sub">Checking Admin / Accounting vault gate credentials.</p>
        </div>
      </div>
    );
    if (embedded) return <div className="pay-page">{gateCard}</div>;
    return (
      <div className="cust-page pay-page">
        <div className="cust-inner">{gateCard}</div>
      </div>
    );
  }

  if (!status.allowed) {
    const gateCard = (
      <div className={`pay-gate-wrap ${embedded ? 'pay-gate-wrap--embedded' : ''}`}>
        <div className="pay-gate-card">
          <div className="pay-gate-icon pay-gate-icon--danger">
            <ShieldAlert />
          </div>
          <h1 className="pay-gate-title">Restricted Access</h1>
          <p className="pay-gate-sub">
            The Credit Cards module is restricted strictly to <strong>Admin</strong> and <strong>Accounting</strong> staff with personal security codes.
          </p>
        </div>
      </div>
    );
    if (embedded) return <div className="pay-page">{gateCard}</div>;
    return (
      <div className="cust-page pay-page">
        <div className="cust-inner">{gateCard}</div>
      </div>
    );
  }

  if (!status.has_code || !status.unlocked) {
    const gateCard = (
      <div className={`pay-gate-wrap ${embedded ? 'pay-gate-wrap--embedded' : ''}`}>
        <div className="pay-gate-card">
          <div className={`pay-gate-icon ${status.has_code ? '' : 'pay-gate-icon--amber'}`}>
            {status.has_code ? <Lock /> : <KeyRound />}
          </div>

          <div className="pay-gate-badge">
            {user?.role} PERSONAL VAULT GATE · {user?.full_name || user?.username}
          </div>

          <h1 className="pay-gate-title">
            {status.has_code ? 'Enter Your Security Code' : 'Set Your Personal Security Code'}
          </h1>
          <p className="pay-gate-sub">
            {status.has_code
              ? 'Only Admin and Accounting users have individual security codes. Enter your personal code to unlock customer credit card vaults.'
              : 'Before entering Credit Cards for the first time, create your personal security code (or ask an Admin to assign one in Manage Users).'}
          </p>

          {status.has_code ? (
            <form onSubmit={handleUnlock} className="pay-gate-form space-y-4">
              <div>
                <label className="cust-label" htmlFor="pay-gate-code">
                  Personal Security Code <span className="cust-req">*</span>
                </label>
                <div className="usr-pw-wrap">
                  <input
                    id="pay-gate-code"
                    type={showCode ? 'text' : 'password'}
                    required
                    autoFocus
                    value={codeInput}
                    onChange={(e) => setCodeInput(e.target.value)}
                    placeholder="Enter your personal security code"
                    className="cust-input cust-mono"
                  />
                  <button
                    type="button"
                    onClick={() => setShowCode((v) => !v)}
                    className="usr-pw-eye"
                    aria-label={showCode ? 'Hide code' : 'Show code'}
                  >
                    {showCode ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                  </button>
                </div>
              </div>
              <button type="submit" disabled={busy} className="cust-btn cust-btn--primary w-full justify-center">
                <Unlock />
                <span>{busy ? 'Verifying...' : 'Unlock Credit Cards Module'}</span>
              </button>
            </form>
          ) : (
            <form onSubmit={handleSaveCode} className="pay-gate-form space-y-3.5">
              <div>
                <label className="cust-label" htmlFor="pay-setup-login">
                  Your MDash Login Password <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-setup-login"
                  type="password"
                  required
                  autoFocus
                  value={loginPwd}
                  onChange={(e) => setLoginPwd(e.target.value)}
                  placeholder="Confirm your login password"
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-setup-new">
                  New Personal Security Code (8–32 chars, complex) <span className="cust-req">*</span>
                </label>
                <div className="usr-pw-wrap">
                  <input
                    id="pay-setup-new"
                    type={showNewCode ? 'text' : 'password'}
                    required
                    minLength={8}
                    maxLength={32}
                    value={newCode}
                    onChange={(e) => setNewCode(e.target.value)}
                    placeholder="Upper, lower, number &amp; special char"
                    className="cust-input cust-mono"
                  />
                  <button
                    type="button"
                    onClick={() => setShowNewCode((v) => !v)}
                    className="usr-pw-eye"
                    aria-label={showNewCode ? 'Hide code' : 'Show code'}
                  >
                    {showNewCode ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                  </button>
                </div>
              </div>
              <div>
                <label className="cust-label" htmlFor="pay-setup-confirm">
                  Confirm Security Code <span className="cust-req">*</span>
                </label>
                <input
                  id="pay-setup-confirm"
                  type={showNewCode ? 'text' : 'password'}
                  required
                  minLength={8}
                  maxLength={32}
                  value={confirmCode}
                  onChange={(e) => setConfirmCode(e.target.value)}
                  placeholder="Re-enter security code"
                  className="cust-input cust-mono"
                />
              </div>
              <button type="submit" disabled={busy} className="cust-btn cust-btn--primary w-full justify-center">
                <ShieldCheck />
                <span>{busy ? 'Saving...' : 'Save & Unlock Credit Cards'}</span>
              </button>
            </form>
          )}
        </div>
      </div>
    );
    if (embedded) return <div className="pay-page">{gateCard}</div>;
    return (
      <div className="cust-page pay-page">
        <div className="cust-inner">{gateCard}</div>
      </div>
    );
  }

  return (
    <>
      {children({ lockVault, openChangeCode })}

      <Modal
        open={changeModalOpen}
        onClose={() => !busy && setChangeModalOpen(false)}
        title="My Personal Payment Security Code"
        subtitle="Update your individual entry code for the Payments module"
        icon={<KeyRound />}
        tone="indigo"
        size="sm"
        footer={
          <>
            <button type="button" onClick={() => setChangeModalOpen(false)} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button type="submit" form="pay-change-own-code" disabled={busy} className="cust-btn cust-btn--primary">
              <ShieldCheck /> {busy ? 'Saving...' : 'Update Security Code'}
            </button>
          </>
        }
      >
        <form id="pay-change-own-code" onSubmit={handleSaveCode} className="space-y-3.5">
          <div className="cust-modal-panel !mt-0 space-y-3">
            <div className="cust-modal-section-label">Identity confirmation</div>
            <div>
              <label className="cust-label" htmlFor="pay-chg-login">
                MDash Login Password <span className="cust-req">*</span>
              </label>
              <input
                id="pay-chg-login"
                type="password"
                required
                value={loginPwd}
                onChange={(e) => setLoginPwd(e.target.value)}
                placeholder="Confirm your login password"
                className="cust-input"
                autoFocus
              />
            </div>
            <div>
              <label className="cust-label" htmlFor="pay-chg-new">
                New Personal Security Code (8–32 chars, complex) <span className="cust-req">*</span>
              </label>
              <div className="usr-pw-wrap">
                <input
                  id="pay-chg-new"
                  type={showNewCode ? 'text' : 'password'}
                  required
                  minLength={8}
                  maxLength={32}
                  value={newCode}
                  onChange={(e) => setNewCode(e.target.value)}
                  placeholder="Upper, lower, number &amp; special char"
                  className="cust-input cust-mono"
                />
                <button
                  type="button"
                  onClick={() => setShowNewCode((v) => !v)}
                  className="usr-pw-eye"
                  aria-label={showNewCode ? 'Hide code' : 'Show code'}
                >
                  {showNewCode ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                </button>
              </div>
            </div>
            <div>
              <label className="cust-label" htmlFor="pay-chg-confirm">
                Confirm New Security Code <span className="cust-req">*</span>
              </label>
              <input
                id="pay-chg-confirm"
                type={showNewCode ? 'text' : 'password'}
                required
                minLength={8}
                maxLength={32}
                value={confirmCode}
                onChange={(e) => setConfirmCode(e.target.value)}
                placeholder="Re-enter security code"
                className="cust-input cust-mono"
              />
            </div>
          </div>
        </form>
      </Modal>
    </>
  );
};
