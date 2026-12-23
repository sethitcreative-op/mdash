import React, { useState } from 'react';
import { Modal } from './Modal';
import { authService } from '../services';
import { useToast } from '../context/ToastContext';
import { useAuth } from '../context/AuthContext';

interface Props {
  open: boolean;
  onClose: () => void;
}

const STRONG_REGEX = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,128}$/;

export const ChangePasswordModal: React.FC<Props> = ({ open, onClose }) => {
  const { notify } = useToast();
  const { refreshSession } = useAuth();
  const [step, setStep] = useState<'verify' | 'update'>('verify');
  const [verifyPwd, setVerifyPwd] = useState('');
  const [newPwd, setNewPwd] = useState('');
  const [confirmPwd, setConfirmPwd] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const reset = () => {
    setStep('verify');
    setVerifyPwd('');
    setNewPwd('');
    setConfirmPwd('');
    setError('');
    setBusy(false);
  };

  const handleClose = () => {
    if (busy) return;
    reset();
    onClose();
  };

  const handleVerify = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    if (!verifyPwd) {
      setError('Please enter your current account password.');
      return;
    }
    setBusy(true);
    try {
      const res = await authService.verifyUniversalPassword(verifyPwd);
      if (!res.success) {
        setError(res.message || 'Verification failed.');
        return;
      }
      setStep('update');
    } catch (err: any) {
      setError(err?.message || 'Verification failed.');
    } finally {
      setBusy(false);
    }
  };

  const handleUpdate = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    if (!STRONG_REGEX.test(newPwd)) {
      setError('Password must be 8–128 non-space chars with uppercase, lowercase, digit, and special character.');
      return;
    }
    if (newPwd !== confirmPwd) {
      setError('Passwords do not match.');
      return;
    }
    setBusy(true);
    try {
      const res = await authService.updateOwnPassword(newPwd);
      if (!res.success) {
        setError(res.message || 'Unable to change password.');
        return;
      }
      await refreshSession();
      notify('Account password updated successfully.', 'success');
      handleClose();
    } catch (err: any) {
      setError(err?.message || 'Unable to change password.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={handleClose}
      title="Change Account Password"
      subtitle={step === 'verify' ? 'Step 1 of 2: Authorize password update' : 'Step 2 of 2: Choose strong new password'}
      size="sm"
    >
      {error && (
        <div className="mb-3 rounded-lg bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-800/70 text-rose-700 dark:text-rose-300 px-3 py-2 text-xs font-medium">
          {error}
        </div>
      )}
      {step === 'verify' ? (
        <form onSubmit={handleVerify} className="space-y-4">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">
              Current Account Password
            </label>
            <input
              type="password"
              value={verifyPwd}
              onChange={(e) => setVerifyPwd(e.target.value)}
              className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
              placeholder="Enter password"
              autoFocus
            />
          </div>
          <div className="flex justify-end gap-2">
            <button type="button" onClick={handleClose} className="px-4 py-2 rounded-lg text-sm font-medium border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">
              Cancel
            </button>
            <button type="submit" disabled={busy} className="px-4 py-2 rounded-lg text-sm font-semibold bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-50">
              {busy ? 'Verifying...' : 'Verify & Continue'}
            </button>
          </div>
        </form>
      ) : (
        <form onSubmit={handleUpdate} className="space-y-4">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">New Password</label>
            <input
              type="password"
              value={newPwd}
              onChange={(e) => setNewPwd(e.target.value)}
              className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
              placeholder="8+ chars, upper/lower/digit/symbol"
              autoFocus
            />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Confirm New Password</label>
            <input
              type="password"
              value={confirmPwd}
              onChange={(e) => setConfirmPwd(e.target.value)}
              className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
            />
          </div>
          <div className="flex justify-end gap-2">
            <button type="button" disabled={busy} onClick={() => setStep('verify')} className="px-4 py-2 rounded-lg text-sm font-medium border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 disabled:opacity-50">
              Back
            </button>
            <button type="submit" disabled={busy} className="px-4 py-2 rounded-lg text-sm font-semibold bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-50">
              {busy ? 'Updating...' : 'Save Password'}
            </button>
          </div>
        </form>
      )}
    </Modal>
  );
};
