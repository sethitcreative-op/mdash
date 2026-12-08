import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Lock, Mail, ShieldCheck, ArrowLeft, ExternalLink } from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { apiPostFormUrlEncoded } from '../lib/api';
import { useToast } from '../context/ToastContext';
import { Modal } from '../components/Modal';

export const LoginPage: React.FC = () => {
  const { authenticated, expired, refreshSession } = useAuth();
  const { notify } = useToast();
  const navigate = useNavigate();

  const [step, setStep] = useState<'credentials' | 'otp'>('credentials');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [otpCode, setOtpCode] = useState('');
  const [otpNote, setOtpNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [forgotOpen, setForgotOpen] = useState(false);

  useEffect(() => {
    if (authenticated) {
      navigate('/dashboard', { replace: true });
    }
  }, [authenticated, navigate]);

  const handleLoginSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    if (!email.trim() || !password.trim()) {
      setError('Please enter your email and password.');
      return;
    }
    setBusy(true);
    try {
      const res = await apiPostFormUrlEncoded<{ status: string; message?: string; expiry?: string }>(
        '/login.php',
        { email: email.trim(), password }
      );
      if (res.status === 'otp_sent' || res.status === 'otp_existing') {
        setOtpNote(res.expiry ? `OTP valid until ${res.expiry}` : res.message || 'Enter the 6-digit OTP.');
        setStep('otp');
        notify(res.message || 'Verification OTP ready.', 'info');
      } else {
        setError(res.message || 'Invalid email or password.');
      }
    } catch (err: any) {
      setError(err?.message || 'Unable to sign in right now.');
    } finally {
      setBusy(false);
    }
  };

  const handleOtpSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    if (!otpCode.trim()) {
      setError('Please enter the 6-digit verification code.');
      return;
    }
    setBusy(true);
    try {
      const res = await apiPostFormUrlEncoded<{ status: string; message?: string }>(
        '/login.php',
        { otp_code: otpCode.trim() }
      );
      if (res.status === 'success') {
        const u = await refreshSession();
        notify(`Welcome back, ${u?.full_name || 'User'}!`, 'success');
        navigate('/dashboard', { replace: true });
      } else {
        setError(res.message || 'Invalid OTP code.');
      }
    } catch (err: any) {
      setError(err?.message || 'OTP verification failed.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="min-h-screen bg-gradient-to-br from-slate-900 via-brand-900 to-slate-800 flex items-center justify-center p-4">
      <div className="w-full max-w-md bg-white rounded-3xl shadow-2xl border border-slate-200 overflow-hidden">
        <div className="bg-brand-800 text-white px-6 py-6 text-center">
          <img src="/pics/mgp-clear.png" alt="MGP Logo" className="w-14 h-14 mx-auto rounded-xl bg-white p-1.5 shadow mb-3 object-contain" />
          <h1 className="text-xl font-bold tracking-tight">MDash &amp; OneUp ERP</h1>
          <p className="text-xs text-blue-100 mt-1">Medical General Products Portal</p>
        </div>

        <div className="p-6 sm:p-8">
          {expired && (
            <div className="mb-4 rounded-xl bg-amber-50 border border-amber-200 px-3.5 py-2.5 text-xs font-medium text-amber-800">
              Your previous session timed out. Please sign in again.
            </div>
          )}
          {error && (
            <div className="mb-4 rounded-xl bg-rose-50 border border-rose-200 px-3.5 py-2.5 text-xs font-medium text-rose-700">
              {error}
            </div>
          )}

          {step === 'credentials' ? (
            <form onSubmit={handleLoginSubmit} className="space-y-4">
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1.5">Email Address</label>
                <div className="relative">
                  <Mail className="w-4 h-4 text-slate-400 absolute left-3 top-3" />
                  <input
                    type="email"
                    required
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    className="w-full rounded-xl border border-slate-300 pl-9 pr-3 py-2.5 text-sm focus:border-brand-600 focus:ring-2 focus:ring-brand-100 focus:outline-none"
                    placeholder="name@company.com"
                    autoFocus
                  />
                </div>
              </div>
              <div>
                <div className="flex items-center justify-between mb-1.5">
                  <label className="text-xs font-semibold text-slate-700">Password</label>
                  <button
                    type="button"
                    onClick={() => setForgotOpen(true)}
                    className="text-xs font-semibold text-brand-600 hover:underline"
                  >
                    Forgot password?
                  </button>
                </div>
                <div className="relative">
                  <Lock className="w-4 h-4 text-slate-400 absolute left-3 top-3" />
                  <input
                    type="password"
                    required
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    className="w-full rounded-xl border border-slate-300 pl-9 pr-3 py-2.5 text-sm focus:border-brand-600 focus:ring-2 focus:ring-brand-100 focus:outline-none"
                    placeholder="Enter your password"
                  />
                </div>
              </div>
              <button
                type="submit"
                disabled={busy}
                className="w-full py-2.5 px-4 rounded-xl bg-brand-700 hover:bg-brand-800 text-white text-sm font-semibold shadow-sm transition disabled:opacity-60"
              >
                {busy ? 'Checking credentials...' : 'Continue to OTP Verification'}
              </button>
            </form>
          ) : (
            <form onSubmit={handleOtpSubmit} className="space-y-4">
              <div className="rounded-xl bg-blue-50 border border-blue-200 p-3 text-xs text-blue-900 flex items-start gap-2.5">
                <ShieldCheck className="w-4 h-4 text-brand-700 mt-0.5 shrink-0" />
                <div>
                  <div className="font-semibold">Admin OTP Sent</div>
                  <div className="text-blue-700 mt-0.5">{otpNote}</div>
                </div>
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-700 mb-1.5">6-Digit OTP Code</label>
                <input
                  type="text"
                  inputMode="numeric"
                  maxLength={8}
                  required
                  value={otpCode}
                  onChange={(e) => setOtpCode(e.target.value)}
                  className="w-full rounded-xl border border-slate-300 px-3 py-3 text-center text-lg font-mono tracking-widest focus:border-brand-600 focus:ring-2 focus:ring-brand-100 focus:outline-none"
                  placeholder="000000"
                  autoFocus
                />
              </div>
              <button
                type="submit"
                disabled={busy}
                className="w-full py-2.5 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold shadow-sm transition disabled:opacity-60"
              >
                {busy ? 'Verifying OTP...' : 'Verify & Open Dashboard'}
              </button>
              <button
                type="button"
                onClick={() => {
                  setStep('credentials');
                  setOtpCode('');
                  setError('');
                }}
                className="w-full py-2 text-xs font-semibold text-slate-500 hover:text-slate-800 flex items-center justify-center gap-1"
              >
                <ArrowLeft className="w-3.5 h-3.5" /> Back to Sign In
              </button>
            </form>
          )}

          <div className="mt-6 pt-4 border-t border-slate-100 text-center">
            <a
              href="/index.php"
              className="inline-flex items-center gap-1 text-xs font-medium text-slate-500 hover:text-slate-800"
            >
              <ExternalLink className="w-3.5 h-3.5" /> Switch to Legacy Login Page
            </a>
          </div>
        </div>
      </div>

      <Modal open={forgotOpen} onClose={() => setForgotOpen(false)} title="Password Recovery" size="sm">
        <p className="text-sm text-slate-600 leading-relaxed">
          For security compliance, account password resets are managed by your MDash System Administrator.
          Please contact your Admin to reset your password under <strong>Manage Users</strong>.
        </p>
        <div className="mt-4 flex justify-end">
          <button
            type="button"
            onClick={() => setForgotOpen(false)}
            className="px-4 py-2 rounded-lg bg-brand-700 text-white text-sm font-semibold"
          >
            Got it
          </button>
        </div>
      </Modal>
    </div>
  );
};
