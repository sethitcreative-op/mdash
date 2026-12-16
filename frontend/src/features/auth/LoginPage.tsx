import React, { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { ShieldCheck, ArrowLeft, Eye, EyeOff, KeyRound } from 'lucide-react';
import { useAuth } from '../../context/AuthContext';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { authService } from '../../services';
import { setCsrfToken } from '../../lib/api';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { ThemeSwitcher } from '../../components/ThemeSwitcher';
import './login.css';

export const LoginPage: React.FC = () => {
  const { authenticated, expired, refreshSession } = useAuth();
  const { settings } = useCompanySettings();
  const { notify } = useToast();
  const navigate = useNavigate();

  const siteTitle = (settings.website_name || '').trim() || 'MDash & OneUp ERP';
  const hasCustomLogo = Boolean(settings.has_custom_logo && settings.logo_url);
  const customLogoSrc = settings.logo_url || '/pics/mgp-clear.png';

  const [mgpActive, setMgpActive] = useState(false);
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

  const handleBackToCredentials = () => {
    setStep('credentials');
    setOtpCode('');
    setError('');
  };

  const renderAlerts = () => (
    <>
      {expired && (
        <div className="lg-alert lg-alert--warn">
          Your previous session timed out. Please sign in again.
        </div>
      )}
      {error && step === 'credentials' && (
        <div className="lg-alert lg-alert--error">{error}</div>
      )}
    </>
  );

  return (
    <div className={`lg-page ${mgpActive ? 'lg-page--mgp' : ''}`}>
      <div className="lg-theme-float">
        <ThemeSwitcher
          variant="menu"
          buttonClassName="p-2.5 rounded-xl bg-white/90 dark:bg-slate-900/90 backdrop-blur border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-white dark:hover:bg-slate-800 shadow-sm transition"
        />
      </div>

      <div className={`lg-container ${mgpActive ? 'lg-active' : ''}`} id="container">
        {/* Mobile portal switcher */}
        <div className="lg-mobile-switch">
          <div className="flex items-center gap-2.5">
            <img
              src={hasCustomLogo ? customLogoSrc : (mgpActive ? '/pics/mgp-clearbg1.png' : '/pics/Acc-clear1.png')}
              onError={(e) => {
                (e.currentTarget as HTMLImageElement).src = '/pics/mgp-clear.png';
              }}
              alt={siteTitle}
              className="w-8 h-8 object-contain rounded bg-white/90 p-0.5"
            />
            <span className="text-xs font-bold tracking-wide">
              {mgpActive ? siteTitle : 'Accounting Portal'}
            </span>
          </div>
          <div className="lg-mobile-pills">
            <button
              type="button"
              onClick={() => setMgpActive(false)}
              className={`lg-mobile-pill ${!mgpActive ? 'lg-mobile-pill--active' : ''}`}
            >
              Accounting
            </button>
            <button
              type="button"
              onClick={() => setMgpActive(true)}
              className={`lg-mobile-pill ${mgpActive ? 'lg-mobile-pill--active' : ''}`}
            >
              MGP
            </button>
          </div>
        </div>

        {/* MGP SIGN IN FORM (Right side when active) */}
        <div className="lg-form-container lg-sign-up">
          <form onSubmit={handleLoginSubmit} className="lg-form">
            <h1>MGP Sign In</h1>
            <span className="lg-form-sub">Use your MGP account</span>
            {renderAlerts()}
            <div className="lg-field">
              <input
                type="email"
                name="email"
                autoComplete="email"
                placeholder="Email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                className="lg-input"
              />
            </div>
            <div className="lg-field">
              <input
                type={showPassword ? 'text' : 'password'}
                name="password"
                autoComplete="current-password"
                placeholder="Password"
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                className="lg-input lg-input--pwd"
              />
              <button
                type="button"
                onClick={() => setShowPassword((prev) => !prev)}
                className="lg-eye-btn"
                aria-label={showPassword ? 'Hide password' : 'Show password'}
              >
                {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
              </button>
            </div>
            <button
              type="button"
              onClick={() => setForgotOpen(true)}
              className="lg-forgot"
            >
              Forget Your Password?
            </button>
            <button type="submit" disabled={busy} className="lg-submit-btn lg-submit-btn--mgp">
              {busy ? 'Checking...' : 'Sign In'}
            </button>
          </form>
        </div>

        {/* ACCOUNTING SIGN IN FORM (Left side default) */}
        <div className="lg-form-container lg-sign-in">
          <form onSubmit={handleLoginSubmit} className="lg-form">
            <h1>Accounting Sign In</h1>
            <span className="lg-form-sub">Use your Accounting account</span>
            {renderAlerts()}
            <div className="lg-field">
              <input
                type="email"
                name="email"
                autoComplete="email"
                placeholder="Email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                className="lg-input"
                autoFocus
              />
            </div>
            <div className="lg-field">
              <input
                type={showPassword ? 'text' : 'password'}
                name="password"
                autoComplete="current-password"
                placeholder="Password"
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                className="lg-input lg-input--pwd"
              />
              <button
                type="button"
                onClick={() => setShowPassword((prev) => !prev)}
                className="lg-eye-btn"
                aria-label={showPassword ? 'Hide password' : 'Show password'}
              >
                {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
              </button>
            </div>
            <button
              type="button"
              onClick={() => setForgotOpen(true)}
              className="lg-forgot"
            >
              Forget Your Password?
            </button>
            <button type="submit" disabled={busy} className="lg-submit-btn lg-submit-btn--acc">
              {busy ? 'Checking...' : 'Sign In'}
            </button>
          </form>
        </div>

        {/* SLIDING OVERLAY PANELS */}
        <div className="lg-toggle-container">
          <div className="lg-toggle">
            <div className="lg-toggle-panel lg-toggle-left">
              <img
                src={hasCustomLogo ? customLogoSrc : '/pics/Acc-clear1.png'}
                onError={(e) => {
                  (e.currentTarget as HTMLImageElement).src = '/pics/mgp-clear.png';
                }}
                alt={hasCustomLogo ? siteTitle : 'Accounting Logo'}
                className={hasCustomLogo ? 'lg-logo-acc rounded-xl bg-white/95 p-2 shadow-md' : 'lg-logo-acc'}
              />
              <h2>Accounting Portal</h2>
              <p>Click here to return to the Accounting sign-in page.</p>
              <button
                type="button"
                className="lg-ghost-btn"
                onClick={() => setMgpActive(false)}
              >
                Sign In
              </button>
            </div>
            <div className="lg-toggle-panel lg-toggle-right">
              <img
                src={hasCustomLogo ? customLogoSrc : '/pics/mgp-clearbg1.png'}
                onError={(e) => {
                  (e.currentTarget as HTMLImageElement).src = '/pics/mgp-clear.png';
                }}
                alt={siteTitle}
                className={hasCustomLogo ? 'lg-logo-mgp rounded-xl bg-white/90 p-1.5 shadow-sm' : 'lg-logo-mgp'}
              />
              <h2>{siteTitle}</h2>
              <p>Click here to access the portal sign-in page.</p>
              <button
                type="button"
                className="lg-ghost-btn"
                onClick={() => setMgpActive(true)}
              >
                Sign In
              </button>
            </div>
          </div>
        </div>
      </div>

      {/* OTP VERIFICATION MODAL */}
      <Modal
        open={step === 'otp'}
        onClose={handleBackToCredentials}
        title="Enter OTP Code"
        subtitle="Two-factor security check"
        size="sm"
        icon={<ShieldCheck />}
        tone="teal"
      >
        <form onSubmit={handleOtpSubmit} className="space-y-4">
          <div className="lg-otp-banner">
            <ShieldCheck className="w-4 h-4 shrink-0 mt-0.5" />
            <div>
              <div className="font-bold">
                {otpStatus === 'otp_existing' ? 'Existing OTP Active' : 'Admin OTP Sent'}
              </div>
              <div className="mt-0.5">{otpNote}</div>
              {email.trim() && (
                <div className="mt-1 font-semibold">Account: {email.trim()}</div>
              )}
            </div>
          </div>

          {error && <div className="lg-alert lg-alert--error">{error}</div>}

          <div>
            <label className="cust-label">6-Digit OTP Code</label>
            <input
              type="text"
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={6}
              required
              value={otpCode}
              onChange={(e) => setOtpCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
              className="lg-otp-input"
              placeholder="••••••"
              autoFocus
            />
          </div>

          <div className="flex flex-col gap-2 pt-1">
            <button
              type="submit"
              disabled={busy}
              className="cust-btn cust-btn--teal w-full"
            >
              {busy ? 'Verifying OTP...' : 'Verify OTP & Open Dashboard'}
            </button>
            <button
              type="button"
              onClick={handleBackToCredentials}
              className="cust-btn cust-btn--secondary w-full"
            >
              <ArrowLeft className="w-4 h-4" /> Back to Sign In
            </button>
          </div>
        </form>
      </Modal>

      {/* FORGOT PASSWORD MODAL */}
      <Modal
        open={forgotOpen}
        onClose={() => setForgotOpen(false)}
        title="Password Recovery"
        subtitle="Administrator-managed credential resets"
        size="sm"
        icon={<KeyRound />}
        tone="indigo"
        footer={
          <button
            type="button"
            onClick={() => setForgotOpen(false)}
            className="cust-btn cust-btn--primary"
          >
            Got it
          </button>
        }
      >
        <p className="text-sm text-slate-600 dark:text-slate-300 leading-relaxed">
          For security compliance, account password resets are managed by your {siteTitle} System Administrator.
          Please contact your Admin to reset your password under <strong>Manage Users</strong>
          {settings.support_email?.trim() ? (
            <>
              {' '}or email{' '}
              <a
                href={`mailto:${settings.support_email.trim()}`}
                className="font-semibold text-brand-600 dark:text-brand-400 underline"
              >
                {settings.support_email.trim()}
              </a>
            </>
          ) : null}
          .
        </p>
      </Modal>
    </div>
  );
};
