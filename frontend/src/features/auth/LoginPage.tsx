import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Lock, Mail, ShieldCheck, ArrowLeft, Eye, EyeOff } from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import { authService } from '../../services';
import { setCsrfToken } from '../../lib/api';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { ThemeSwitcher } from '../../components/ThemeSwitcher';

export const LoginPage: React.FC = () => {
  const { authenticated, expired, refreshSession } = useAuth();
  const { notify } = useToast();
  const navigate = useNavigate();

  const [step, setStep] = useState<'credentials' | 'otp'>('credentials');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [otpCode, setOtpCode] = useState('');
  const [otpStatus, setOtpStatus] = useState<'otp_sent' | 'otp_existing'>('otp_sent');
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
      const res = await authService.loginWithCredentials(email.trim(), password);
      if (res && (res.status === 'otp_sent' || res.status === 'otp_existing')) {
        setOtpStatus(res.status);
        setOtpNote(res.expiry ? `OTP valid until ${res.expiry}` : res.message || 'Enter the 6-digit OTP.');
        setStep('otp');
        notify(res.message || 'Verification OTP ready.', 'info');
      } else if (res && typeof res === 'object' && res.message) {
        setError(res.message);
      } else {
        setError('Unexpected response from login service.');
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
    const normalizedOtp = otpCode.replace(/\D/g, '').slice(0, 6);
    if (normalizedOtp.length !== 6) {
      setError('Please enter a valid 6-digit OTP code.');
      return;
    }
    setBusy(true);
    try {
      const res = await authService.verifyOtp(normalizedOtp);
      if (res.status === 'success') {
        if (res.csrf_token) {
          setCsrfToken(res.csrf_token);
        }
        const u = await refreshSession();
        if (!u) {
          setError('Session could not be established. Please ensure cookies are enabled and try again.');
          return;
        }
        notify(`Welcome back, ${u.full_name || 'User'}!`, 'success');
        navigate('/dashboard', { replace: true });
      } else {
        const msg = res.message || 'Invalid OTP code.';
        setError(msg);
        if (msg.toLowerCase().includes('session expired')) {
          setStep('credentials');
          setOtpCode('');
        }
      }
    } catch (err: any) {
      setError(err?.message || 'OTP verification failed.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="relative min-h-screen bg-gradient-to-br from-slate-100 via-blue-50 to-slate-200 dark:from-slate-950 dark:via-brand-950 dark:to-slate-900 flex items-center justify-center p-4 transition-colors duration-150">
      <div className="absolute top-4 right-4">
        <ThemeSwitcher
          variant="menu"
          buttonClassName="p-2.5 rounded-xl bg-white/90 dark:bg-slate-900/90 backdrop-blur border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-white dark:hover:bg-slate-800 shadow-sm transition"
        />
      </div>

      <div className="w-full max-w-md bg-white dark:bg-slate-900 rounded-3xl shadow-2xl border border-slate-200 dark:border-slate-800 overflow-hidden">
        <div className="bg-brand-800 dark:bg-brand-900 text-white px-6 py-6 text-center">
          <img src="/pics/mgp-clear.png" alt="MGP Logo" className="w-14 h-14 mx-auto rounded-xl bg-white p-1.5 shadow mb-3 object-contain" />
          <h1 className="text-xl font-bold tracking-tight">MDash &amp; OneUp ERP</h1>
          <p className="text-xs text-blue-100 mt-1">Medical General Products Portal</p>
        </div>

        <div className="p-6 sm:p-8">
          {expired && (
            <div className="mb-4 rounded-xl bg-amber-50 dark:bg-amber-950/50 border border-amber-200 dark:border-amber-800/70 px-3.5 py-2.5 text-xs font-medium text-amber-800 dark:text-amber-300">
              Your previous session timed out. Please sign in again.
            </div>
          )}
          {error && (
            <div className="mb-4 rounded-xl bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-800/70 px-3.5 py-2.5 text-xs font-medium text-rose-700 dark:text-rose-300">
              {error}
            </div>
          )}

          {step === 'credentials' ? (
            <form onSubmit={handleLoginSubmit} className="space-y-4">
              <div>
                <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Email Address</label>
                <div className="relative">
                  <Mail className="w-4 h-4 text-slate-400 dark:text-slate-500 absolute left-3 top-3" />
                  <input
                    type="email"
                    autoComplete="email"
                    required
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 pl-9 pr-3 py-2.5 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:ring-2 focus:ring-brand-100 dark:focus:ring-brand-900/40 focus:outline-none"
                    placeholder="name@company.com"
                    autoFocus
                  />
                </div>
              </div>
              <div>
                <div className="flex items-center justify-between mb-1.5">
                  <label className="text-xs font-semibold text-slate-700 dark:text-slate-300">Password</label>
                  <button
                    type="button"
                    onClick={() => setForgotOpen(true)}
                    className="text-xs font-semibold text-brand-600 dark:text-brand-400 hover:underline"
                  >
                    Forgot password?
                  </button>
                </div>
                <div className="relative">
                  <Lock className="w-4 h-4 text-slate-400 dark:text-slate-500 absolute left-3 top-3" />
                  <input
                    type={showPassword ? 'text' : 'password'}
                    autoComplete="current-password"
                    required
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 pl-9 pr-10 py-2.5 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:ring-2 focus:ring-brand-100 dark:focus:ring-brand-900/40 focus:outline-none"
                    placeholder="Enter your password"
                  />
                  <button
                    type="button"
                    onClick={() => setShowPassword((prev) => !prev)}
                    className="absolute right-3 top-2.5 text-slate-400 dark:text-slate-500 hover:text-slate-600 dark:hover:text-slate-300"
                    aria-label={showPassword ? 'Hide password' : 'Show password'}
                  >
                    {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                  </button>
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
              <div className="rounded-xl bg-blue-50 dark:bg-brand-950/50 border border-blue-200 dark:border-brand-800/70 p-3 text-xs text-blue-900 dark:text-blue-200 flex items-start gap-2.5">
                <ShieldCheck className="w-4 h-4 text-brand-700 dark:text-brand-400 mt-0.5 shrink-0" />
                <div>
                  <div className="font-semibold">
                    {otpStatus === 'otp_existing' ? 'Existing OTP Active' : 'Admin OTP Sent'}
                  </div>
                  <div className="text-blue-700 dark:text-blue-300 mt-0.5">{otpNote}</div>
                  {email.trim() && (
                    <div className="text-blue-600 dark:text-blue-400 mt-1 font-medium">Account: {email.trim()}</div>
                  )}
                </div>
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1.5">6-Digit OTP Code</label>
                <input
                  type="text"
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  maxLength={6}
                  required
                  value={otpCode}
                  onChange={(e) => setOtpCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
                  className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-3 text-center text-lg font-mono tracking-widest focus:border-brand-600 dark:focus:border-brand-500 focus:ring-2 focus:ring-brand-100 dark:focus:ring-brand-900/40 focus:outline-none"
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
                className="w-full py-2 text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200 flex items-center justify-center gap-1"
              >
                <ArrowLeft className="w-3.5 h-3.5" /> Back to Sign In
              </button>
            </form>
          )}
        </div>
      </div>

      <Modal open={forgotOpen} onClose={() => setForgotOpen(false)} title="Password Recovery" size="sm">
        <p className="text-sm text-slate-600 dark:text-slate-300 leading-relaxed">
          For security compliance, account password resets are managed by your MDash System Administrator.
          Please contact your Admin to reset your password under <strong>Manage Users</strong>.
        </p>
        <div className="mt-4 flex justify-end">
          <button
            type="button"
            onClick={() => setForgotOpen(false)}
            className="px-4 py-2 rounded-lg bg-brand-700 text-white text-sm font-semibold hover:bg-brand-800"
          >
            Got it
          </button>
        </div>
      </Modal>
    </div>
  );
};
