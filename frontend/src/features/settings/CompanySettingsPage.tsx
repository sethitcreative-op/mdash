import React, { useCallback, useEffect, useId, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
  ArrowLeft,
  Building2,
  CheckCircle2,
  Clock,
  FileText,
  Globe,
  Image as ImageIcon,
  Landmark,
  Mail,
  MapPin,
  Phone,
  Printer,
  RotateCcw,
  Save,
  ShieldCheck,
  Trash2,
  Upload,
} from 'lucide-react';
import { Modal } from '../../components/Modal';
import { companySettingsService } from '../../services';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { useToast } from '../../context/ToastContext';
import type { CompanySettings } from '../../types';
import './company-settings.css';

const US_STATES = [
  'Alabama', 'Alaska', 'Arizona', 'Arkansas', 'California', 'Colorado', 'Connecticut',
  'Delaware', 'District of Columbia', 'Florida', 'Georgia', 'Hawaii', 'Idaho', 'Illinois',
  'Indiana', 'Iowa', 'Kansas', 'Kentucky', 'Louisiana', 'Maine', 'Maryland', 'Massachusetts',
  'Michigan', 'Minnesota', 'Mississippi', 'Missouri', 'Montana', 'Nebraska', 'Nevada',
  'New Hampshire', 'New Jersey', 'New Mexico', 'New York', 'North Carolina', 'North Dakota',
  'Ohio', 'Oklahoma', 'Oregon', 'Pennsylvania', 'Puerto Rico', 'Rhode Island', 'South Carolina',
  'South Dakota', 'Tennessee', 'Texas', 'Utah', 'Vermont', 'Virginia', 'Washington',
  'West Virginia', 'Wisconsin', 'Wyoming',
];

const COUNTRIES = [
  'United States',
  'Canada',
  'United Kingdom',
  'Philippines',
  'Australia',
  'Mexico',
  'Germany',
  'France',
  'Japan',
  'Singapore',
];

const INCORPORATION_STATUSES = [
  'None',
  'Sole Proprietorship',
  'Partnership',
  'Limited Liability Company (LLC)',
  'S Corporation',
  'C Corporation',
  'Non-Profit Corporation',
];

const RETENTION_OPTIONS: Array<{ value: number; label: string }> = [
  { value: 7, label: '7 days' },
  { value: 14, label: '14 days' },
  { value: 30, label: '30 days (Recommended)' },
  { value: 60, label: '60 days' },
  { value: 90, label: '90 days' },
  { value: 180, label: '180 days' },
  { value: 365, label: '1 year (365 days)' },
  { value: 0, label: 'Never auto-delete' },
];

type FormFields = {
  website_name: string;
  company_name: string;
  address_line1: string;
  address_line2: string;
  address_line3: string;
  city: string;
  state: string;
  zip_code: string;
  country: string;
  phone: string;
  fax: string;
  email: string;
  support_email: string;
  admin_email: string;
  website: string;
  ein: string;
  sales_tax_number: string;
  incorporation_status: string;
  recycle_bin_retention_days: number;
};

function toFormFields(s: CompanySettings): FormFields {
  return {
    website_name: s.website_name || '',
    company_name: s.company_name || '',
    address_line1: s.address_line1 || '',
    address_line2: s.address_line2 || '',
    address_line3: s.address_line3 || '',
    city: s.city || '',
    state: s.state || '',
    zip_code: s.zip_code || '',
    country: s.country || 'United States',
    phone: s.phone || '',
    fax: s.fax || '',
    email: s.email || '',
    support_email: s.support_email || '',
    admin_email: s.admin_email || '',
    website: s.website || '',
    ein: s.ein || '',
    sales_tax_number: s.sales_tax_number || '',
    incorporation_status: s.incorporation_status || 'None',
    recycle_bin_retention_days: Number.isFinite(Number(s.recycle_bin_retention_days))
      ? Number(s.recycle_bin_retention_days)
      : 30,
  };
}

function formatFileSize(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes <= 0) return '0 KB';
  if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

const ALLOWED_IMAGE_TYPES = new Set(['image/png', 'image/jpeg', 'image/jpg', 'image/gif', 'image/webp']);
const MAX_LOGO_BYTES = 5 * 1024 * 1024;

export const CompanySettingsPage: React.FC = () => {
  const navigate = useNavigate();
  const { settings, applySettings, refreshSettings } = useCompanySettings();
  const { notify } = useToast();

  const [form, setForm] = useState<FormFields>(() => toFormFields(settings));
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [dragging, setDragging] = useState(false);
  const [submitted, setSubmitted] = useState(false);

  const [stagedLogoFile, setStagedLogoFile] = useState<File | null>(null);
  const [stagedRemoveLogo, setStagedRemoveLogo] = useState(false);

  const [stepUpOpen, setStepUpOpen] = useState(false);
  const [stepUpPwd, setStepUpPwd] = useState('');
  const [stepUpOtp, setStepUpOtp] = useState('');
  const [stepUpOtpSent, setStepUpOtpSent] = useState(false);
  const [stepUpHint, setStepUpHint] = useState('');
  const [stepUpBusy, setStepUpBusy] = useState(false);
  const stepUpFormId = useId();

  const fileInputRef = useRef<HTMLInputElement>(null);
  const formRef = useRef<HTMLFormElement>(null);

  const hasChanges = dirty || Boolean(stagedLogoFile) || stagedRemoveLogo;

  // Sync latest server values unless user already has unsaved edits
  useEffect(() => {
    if (!dirty && !stagedLogoFile && !stagedRemoveLogo) {
      setForm(toFormFields(settings));
    }
  }, [settings, dirty, stagedLogoFile, stagedRemoveLogo]);

  useEffect(() => {
    refreshSettings();
  }, [refreshSettings]);

  const stagedPreviewUrl = useMemo(() => {
    if (!stagedLogoFile) return '';
    return URL.createObjectURL(stagedLogoFile);
  }, [stagedLogoFile]);

  useEffect(() => {
    return () => {
      if (stagedPreviewUrl) {
        URL.revokeObjectURL(stagedPreviewUrl);
      }
    };
  }, [stagedPreviewUrl]);

  const displayedLogoUrl = useMemo(() => {
    if (stagedPreviewUrl) return stagedPreviewUrl;
    if (stagedRemoveLogo) return '/pics/mgp-clear.png';
    return settings.logo_url || '/pics/mgp-clear.png';
  }, [stagedPreviewUrl, stagedRemoveLogo, settings.logo_url]);

  const updateField = <K extends keyof FormFields>(key: K, value: FormFields[K]) => {
    setForm((prev) => ({ ...prev, [key]: value }));
    setDirty(true);
  };

  const handleSelectLogoFile = (file: File | null | undefined) => {
    if (!file) return;
    const ext = file.name.split('.').pop()?.toLowerCase() || '';
    const validExt = ['png', 'jpg', 'jpeg', 'gif', 'webp'].includes(ext);
    if (!ALLOWED_IMAGE_TYPES.has(file.type.toLowerCase()) && !validExt) {
      notify('Please upload a .GIF, .PNG, .JPEG, or .WEBP image.', 'error');
      return;
    }
    if (file.size <= 0 || file.size > MAX_LOGO_BYTES) {
      notify('Logo image must be less than 5 MB.', 'error');
      return;
    }
    setStagedLogoFile(file);
    setStagedRemoveLogo(false);
    setDirty(true);
  };

  const handleDrop = (e: React.DragEvent<HTMLDivElement>) => {
    e.preventDefault();
    e.stopPropagation();
    setDragging(false);
    const file = e.dataTransfer?.files?.[0];
    if (file) {
      handleSelectLogoFile(file);
    }
  };

  const handleDiscard = useCallback(() => {
    setForm(toFormFields(settings));
    setStagedLogoFile(null);
    setStagedRemoveLogo(false);
    setDirty(false);
    setSubmitted(false);
    if (fileInputRef.current) {
      fileInputRef.current.value = '';
    }
    notify('Unsaved changes discarded.', 'info');
  }, [settings, notify]);

  const handleBack = () => {
    if (window.history.length > 1) {
      navigate(-1);
    } else {
      navigate('/dashboard');
    }
  };

  const submitSettingsSave = useCallback(
    async (currentPassword?: string, adminEmailOtp?: string) => {
      setSubmitted(true);
      if (!form.website_name.trim()) {
        notify('Website Name is required.', 'warning');
        return;
      }
      if (!form.company_name.trim()) {
        notify('Company Name is required.', 'warning');
        return;
      }
      if (!form.country.trim()) {
        notify('Country is required.', 'warning');
        return;
      }

      setSaving(true);
      try {
        const fd = new FormData();
        fd.append('website_name', form.website_name.trim());
        fd.append('company_name', form.company_name.trim());
        fd.append('address_line1', form.address_line1.trim());
        fd.append('address_line2', form.address_line2.trim());
        fd.append('address_line3', form.address_line3.trim());
        fd.append('city', form.city.trim());
        fd.append('state', form.state.trim());
        fd.append('zip_code', form.zip_code.trim());
        fd.append('country', form.country.trim());
        fd.append('phone', form.phone.trim());
        fd.append('fax', form.fax.trim());
        fd.append('email', form.email.trim());
        fd.append('support_email', form.support_email.trim());
        fd.append('admin_email', form.admin_email.trim());
        fd.append('website', form.website.trim());
        fd.append('ein', form.ein.trim());
        fd.append('sales_tax_number', form.sales_tax_number.trim());
        fd.append('incorporation_status', form.incorporation_status || 'None');
        fd.append('recycle_bin_retention_days', String(form.recycle_bin_retention_days));
        if (currentPassword) {
          fd.append('current_password', currentPassword);
        }
        if (adminEmailOtp) {
          fd.append('admin_email_otp', adminEmailOtp);
        }

        if (stagedLogoFile) {
          fd.append('logo', stagedLogoFile);
        } else if (stagedRemoveLogo) {
          fd.append('remove_logo', '1');
        }

        const res = await companySettingsService.save(fd);
        if (res?.success && res.data) {
          applySettings(res.data);
          setForm(toFormFields(res.data));
          setStagedLogoFile(null);
          setStagedRemoveLogo(false);
          setDirty(false);
          setSubmitted(false);
          setStepUpOpen(false);
          setStepUpPwd('');
          setStepUpOtp('');
          setStepUpOtpSent(false);
          if (fileInputRef.current) {
            fileInputRef.current.value = '';
          }
          notify(res.message || 'Company & website settings saved.', 'success');
        }
      } catch (err: any) {
        notify(err?.message || 'Unable to save company settings.', 'error');
      } finally {
        setSaving(false);
      }
    },
    [form, stagedLogoFile, stagedRemoveLogo, applySettings, notify],
  );

  const handleRequestAdminEmailOtp = async () => {
    if (!stepUpPwd) {
      notify('Please enter your current Admin password first.', 'warning');
      return;
    }
    setStepUpBusy(true);
    try {
      const res = await companySettingsService.requestAdminEmailOtp(stepUpPwd);
      if (res?.success) {
        const hint = res.data?.target_email_hint ? ` (${res.data.target_email_hint})` : '';
        setStepUpHint(hint);
        setStepUpOtpSent(Boolean(res.data?.otp_required ?? true));
        notify(res.message || `Verification code sent${hint}.`, 'success');
      } else {
        notify(res?.message || 'Unable to verify password.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to verify password.', 'error');
    } finally {
      setStepUpBusy(false);
    }
  };

  const handleConfirmAdminEmailStepUp = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!stepUpPwd) {
      notify('Current password is required.', 'warning');
      return;
    }
    if (stepUpOtpSent && !stepUpOtp.trim()) {
      notify('Enter the OTP sent to the current Admin / OTP email.', 'warning');
      return;
    }
    await submitSettingsSave(stepUpPwd, stepUpOtp.trim());
  };

  const handleSave = (e: React.FormEvent) => {
    e.preventDefault();
    setSubmitted(true);
    if (!form.website_name.trim()) {
      notify('Website Name is required.', 'warning');
      return;
    }
    if (!form.company_name.trim()) {
      notify('Company Name is required.', 'warning');
      return;
    }
    if (!form.country.trim()) {
      notify('Country is required.', 'warning');
      return;
    }

    const oldAdminEmail = (settings.admin_email || '').trim().toLowerCase();
    const newAdminEmail = form.admin_email.trim().toLowerCase();
    if (oldAdminEmail !== newAdminEmail) {
      setStepUpPwd('');
      setStepUpOtp('');
      setStepUpOtpSent(false);
      setStepUpHint('');
      setStepUpOpen(true);
      return;
    }

    void submitSettingsSave();
  };

  // Support Ctrl+S / Cmd+S shortcut for power users
  useEffect(() => {
    const onKeyDown = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        e.preventDefault();
        if (!saving) {
          formRef.current?.requestSubmit();
        }
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [saving]);

  const stateOptions = useMemo(() => {
    const cur = form.state.trim();
    if (cur && !US_STATES.includes(cur)) {
      return [cur, ...US_STATES];
    }
    return US_STATES;
  }, [form.state]);

  const countryOptions = useMemo(() => {
    const cur = form.country.trim();
    if (cur && !COUNTRIES.includes(cur)) {
      return [cur, ...COUNTRIES];
    }
    return COUNTRIES;
  }, [form.country]);

  const incorporationOptions = useMemo(() => {
    const cur = form.incorporation_status.trim();
    if (cur && !INCORPORATION_STATUSES.includes(cur)) {
      return [cur, ...INCORPORATION_STATUSES];
    }
    return INCORPORATION_STATUSES;
  }, [form.incorporation_status]);

  const previewAddressLines = useMemo(() => {
    const lines = [
      form.address_line1.trim(),
      form.address_line2.trim(),
      form.address_line3.trim(),
    ].filter(Boolean);
    const cityStateZip = [
      [form.city.trim(), form.state.trim()].filter(Boolean).join(', '),
      form.zip_code.trim(),
    ]
      .filter(Boolean)
      .join(' ');
    if (cityStateZip) lines.push(cityStateZip);
    if (form.country.trim() && form.country.trim() !== 'United States') {
      lines.push(form.country.trim());
    }
    return lines;
  }, [form]);

  const readinessItems = useMemo(
    () => [
      {
        label: 'Brand Logo',
        ready: Boolean(stagedLogoFile || (settings.has_custom_logo && !stagedRemoveLogo)),
        readyText: stagedLogoFile ? 'New upload staged' : 'Custom logo',
        fallbackText: 'Default MGP logo',
      },
      {
        label: 'Street & City Address',
        ready: Boolean(form.address_line1.trim() && form.city.trim()),
        readyText: 'Complete',
        fallbackText: 'Incomplete',
      },
      {
        label: 'Customer PDF Email',
        ready: Boolean(form.email.trim()),
        readyText: 'Configured',
        fallbackText: 'Optional',
      },
      {
        label: 'IT / Support Email',
        ready: Boolean(form.support_email.trim()),
        readyText: 'Configured',
        fallbackText: 'Optional',
      },
      {
        label: 'Admin / OTP Email',
        ready: Boolean(form.admin_email.trim()),
        readyText: 'Custom recipient',
        fallbackText: 'Server fallback',
      },
      {
        label: 'Federal EIN',
        ready: Boolean(form.ein.trim()),
        readyText: 'On file',
        fallbackText: 'Not set',
      },
    ],
    [form, settings.has_custom_logo, stagedLogoFile, stagedRemoveLogo]
  );

  const missingWebsiteName = submitted && !form.website_name.trim();
  const missingCompanyName = submitted && !form.company_name.trim();
  const missingCountry = submitted && !form.country.trim();

  return (
    <div className="cust-page">
      <div className="cust-inner cs-inner">
        {/* Page Header */}
        <header className="cust-header">
          <div className="cust-header__titles">
            <div className="flex flex-wrap items-center gap-2 mb-2">
              <button
                type="button"
                onClick={handleBack}
                className="cust-btn cust-btn--secondary cs-back-btn"
              >
                <ArrowLeft />
                <span>Back</span>
              </button>
              <span className="cust-kicker" style={{ marginBottom: 0 }}>
                Organization Profile
              </span>
            </div>
            <h1 className="cust-title">Company Settings</h1>
            <p className="cust-subtitle">
              Configure portal branding, business address, email routing, and tax identifiers used across MDash and printable documents.
            </p>
          </div>

          <div className="cust-header__actions">
            <span
              className={`cs-status-pill ${hasChanges ? 'cs-status-pill--dirty' : 'cs-status-pill--clean'}`}
            >
              {hasChanges ? 'Unsaved changes' : 'All changes saved'}
            </span>

            {hasChanges && (
              <button
                type="button"
                disabled={saving}
                onClick={handleDiscard}
                className="cust-btn cust-btn--secondary"
              >
                <RotateCcw />
                <span>Discard</span>
              </button>
            )}

            <button
              type="button"
              disabled={saving || !hasChanges}
              onClick={() => formRef.current?.requestSubmit()}
              className="cust-btn cust-btn--primary"
            >
              <Save />
              <span>{saving ? 'Saving...' : 'Save Changes'}</span>
            </button>
          </div>
        </header>

        <form ref={formRef} onSubmit={handleSave} noValidate className="cs-layout">
          {/* Left Column: Structured Settings Cards */}
          <div className="cs-main-stack">
            {/* Card 1: Brand Identity & Logo */}
            <section className="cust-card" aria-labelledby="cs-brand-heading">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon">
                    <ImageIcon />
                  </span>
                  <div>
                    <h2 id="cs-brand-heading" className="cust-card-title">
                      Brand Identity &amp; Logo
                    </h2>
                    <p className="cust-card-sub">
                      Controls your browser tab, sidebar header, sign-in page, and PDF letterheads
                    </p>
                  </div>
                </div>
              </div>

              <div className="cs-card-section">
                {/* Interactive Logo Dropzone */}
                <div
                  onDragEnter={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    setDragging(true);
                  }}
                  onDragOver={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    if (!dragging) setDragging(true);
                  }}
                  onDragLeave={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    setDragging(false);
                  }}
                  onDrop={handleDrop}
                  className={`cs-logo-zone ${dragging ? 'cs-logo-zone--dragging' : ''}`}
                >
                  <div className="cs-logo-frame">
                    {displayedLogoUrl ? (
                      <img
                        src={displayedLogoUrl}
                        alt={form.company_name || form.website_name || 'Company Logo'}
                        onError={(e) => {
                          const img = e.currentTarget;
                          if (img.getAttribute('src') === '/pics/mgp-clear.png') return;
                          img.src = '/pics/mgp-clear.png';
                        }}
                        className="max-w-full max-h-full object-contain"
                      />
                    ) : (
                      <ImageIcon className="w-10 h-10 text-slate-300" />
                    )}

                    {stagedLogoFile && (
                      <span className="cs-logo-badge cs-logo-badge--new">New</span>
                    )}
                    {stagedRemoveLogo && (
                      <span className="cs-logo-badge cs-logo-badge--removed">Removing</span>
                    )}
                  </div>

                  <div className="cs-logo-meta">
                    <h3 className="cs-logo-title">
                      {dragging ? 'Drop your image to stage logo' : 'Company Logo'}
                    </h3>
                    <p className="cs-logo-desc">
                      Displayed across the navigation sidebar, sign-in screen, quotes, invoices, and credit memos. Drag and drop an image here or browse from your computer.
                    </p>

                    <div className="cs-logo-specs">
                      <span>Formats: PNG, JPG, GIF, WEBP</span>
                      <span>·</span>
                      <span>Max size: 5 MB</span>
                      {stagedLogoFile && (
                        <>
                          <span>·</span>
                          <span className="font-semibold text-indigo-600 dark:text-indigo-300">
                            Selected: {stagedLogoFile.name} ({formatFileSize(stagedLogoFile.size)})
                          </span>
                        </>
                      )}
                    </div>

                    <input
                      ref={fileInputRef}
                      type="file"
                      accept=".gif,.png,.jpg,.jpeg,.webp,image/gif,image/png,image/jpeg,image/webp"
                      className="hidden"
                      onChange={(e) => handleSelectLogoFile(e.target.files?.[0])}
                    />

                    <div className="cs-logo-actions">
                      <button
                        type="button"
                        onClick={() => fileInputRef.current?.click()}
                        className="cust-btn cust-btn--secondary cust-btn--sm"
                      >
                        <Upload />
                        <span>{stagedLogoFile ? 'Choose Different Logo' : 'Upload Logo'}</span>
                      </button>

                      {stagedLogoFile && (
                        <button
                          type="button"
                          onClick={() => {
                            setStagedLogoFile(null);
                            if (fileInputRef.current) fileInputRef.current.value = '';
                          }}
                          className="cust-btn cust-btn--ghost cust-btn--sm"
                        >
                          <RotateCcw />
                          <span>Discard New</span>
                        </button>
                      )}

                      {!stagedLogoFile && settings.has_custom_logo && !stagedRemoveLogo && (
                        <button
                          type="button"
                          onClick={() => {
                            setStagedRemoveLogo(true);
                            setDirty(true);
                          }}
                          className="cust-btn cust-btn--sm cs-btn-danger-outline"
                        >
                          <Trash2 />
                          <span>Remove Logo</span>
                        </button>
                      )}

                      {stagedRemoveLogo && (
                        <button
                          type="button"
                          onClick={() => setStagedRemoveLogo(false)}
                          className="cust-btn cust-btn--ghost cust-btn--sm"
                        >
                          <RotateCcw />
                          <span>Keep Current Logo</span>
                        </button>
                      )}
                    </div>
                  </div>
                </div>

                {/* Portal Name & Company Legal Name */}
                <div className="cs-grid-2">
                  <div className="cs-field">
                    <label htmlFor="cs-website-name" className="cs-label">
                      Website / Portal Name <span className="cs-req">*</span>
                    </label>
                    <input
                      id="cs-website-name"
                      type="text"
                      required
                      maxLength={120}
                      value={form.website_name}
                      onChange={(e) => updateField('website_name', e.target.value)}
                      placeholder="e.g., MDash & Operations Hub"
                      className={`cust-input ${missingWebsiteName ? 'cs-input--invalid' : ''}`}
                    />
                    <span className="cs-hint">
                      Shown in the browser tab, sidebar header, and sign-in screen.
                    </span>
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-company-name" className="cs-label">
                      Company Legal Name <span className="cs-req">*</span>
                    </label>
                    <input
                      id="cs-company-name"
                      type="text"
                      required
                      maxLength={180}
                      value={form.company_name}
                      onChange={(e) => updateField('company_name', e.target.value)}
                      placeholder="e.g., Medical General Products, LLC"
                      className={`cust-input ${missingCompanyName ? 'cs-input--invalid' : ''}`}
                    />
                    <span className="cs-hint">
                      Printed on official invoices, quotes, statements, and tax documents.
                    </span>
                  </div>
                </div>
              </div>
            </section>

            {/* Card 2: Business Address */}
            <section className="cust-card" aria-labelledby="cs-address-heading">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--teal">
                    <MapPin />
                  </span>
                  <div>
                    <h2 id="cs-address-heading" className="cust-card-title">
                      Business Address
                    </h2>
                    <p className="cust-card-sub">
                      Primary headquarters and remit-to address for ERP documents
                    </p>
                  </div>
                </div>
              </div>

              <div className="cs-card-section">
                <div className="cs-field">
                  <label htmlFor="cs-addr1" className="cs-label">
                    Street Address (Line 1)
                  </label>
                  <input
                    id="cs-addr1"
                    type="text"
                    maxLength={200}
                    value={form.address_line1}
                    onChange={(e) => updateField('address_line1', e.target.value)}
                    placeholder="Street number and name (e.g., 7211 Austin Street)"
                    className="cust-input"
                  />
                </div>

                <div className="cs-grid-2">
                  <div className="cs-field">
                    <label htmlFor="cs-addr2" className="cs-label">
                      Suite / Unit / Floor (Line 2)
                    </label>
                    <input
                      id="cs-addr2"
                      type="text"
                      maxLength={200}
                      value={form.address_line2}
                      onChange={(e) => updateField('address_line2', e.target.value)}
                      placeholder="Optional suite, floor, or building"
                      className="cust-input"
                    />
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-addr3" className="cs-label">
                      Additional Address (Line 3)
                    </label>
                    <input
                      id="cs-addr3"
                      type="text"
                      maxLength={200}
                      value={form.address_line3}
                      onChange={(e) => updateField('address_line3', e.target.value)}
                      placeholder="Optional mail stop or attention line"
                      className="cust-input"
                    />
                  </div>
                </div>

                <div className="cs-grid-geo">
                  <div className="cs-field">
                    <label htmlFor="cs-city" className="cs-label">
                      City
                    </label>
                    <input
                      id="cs-city"
                      type="text"
                      maxLength={120}
                      value={form.city}
                      onChange={(e) => updateField('city', e.target.value)}
                      placeholder="City"
                      className="cust-input"
                    />
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-state" className="cs-label">
                      State / Province
                    </label>
                    {form.country === 'United States' ? (
                      <select
                        id="cs-state"
                        value={form.state}
                        onChange={(e) => updateField('state', e.target.value)}
                        className="cust-select cs-select-full"
                      >
                        <option value="">Select state</option>
                        {stateOptions.map((st) => (
                          <option key={st} value={st}>
                            {st}
                          </option>
                        ))}
                      </select>
                    ) : (
                      <input
                        id="cs-state"
                        type="text"
                        maxLength={120}
                        value={form.state}
                        onChange={(e) => updateField('state', e.target.value)}
                        placeholder="State / Province / Region"
                        className="cust-input"
                      />
                    )}
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-zip" className="cs-label">
                      ZIP / Postal Code
                    </label>
                    <input
                      id="cs-zip"
                      type="text"
                      maxLength={40}
                      value={form.zip_code}
                      onChange={(e) => updateField('zip_code', e.target.value)}
                      placeholder="11375"
                      className="cust-input"
                    />
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-country" className="cs-label">
                      Country <span className="cs-req">*</span>
                    </label>
                    <select
                      id="cs-country"
                      required
                      value={form.country}
                      onChange={(e) => updateField('country', e.target.value)}
                      className={`cust-select cs-select-full ${missingCountry ? 'cs-input--invalid' : ''}`}
                    >
                      {countryOptions.map((c) => (
                        <option key={c} value={c}>
                          {c}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>
              </div>
            </section>

            {/* Card 3: Contact & Email Routing */}
            <section className="cust-card" aria-labelledby="cs-contact-heading">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--sky">
                    <Phone />
                  </span>
                  <div>
                    <h2 id="cs-contact-heading" className="cust-card-title">
                      Contact &amp; Email Routing
                    </h2>
                    <p className="cust-card-sub">
                      Public phone lines, website URL, and system email destinations
                    </p>
                  </div>
                </div>
              </div>

              <div className="cs-card-section">
                <div className="cs-grid-3">
                  <div className="cs-field">
                    <label htmlFor="cs-phone" className="cs-label">
                      Phone
                    </label>
                    <div className="cs-input-wrap">
                      <Phone className="cs-input-icon" />
                      <input
                        id="cs-phone"
                        type="text"
                        maxLength={60}
                        value={form.phone}
                        onChange={(e) => updateField('phone', e.target.value)}
                        placeholder="(888) 803-6975"
                        className="cust-input cs-input--with-icon"
                      />
                    </div>
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-fax" className="cs-label">
                      Fax
                    </label>
                    <div className="cs-input-wrap">
                      <Printer className="cs-input-icon" />
                      <input
                        id="cs-fax"
                        type="text"
                        maxLength={60}
                        value={form.fax}
                        onChange={(e) => updateField('fax', e.target.value)}
                        placeholder="(917) 512-6124"
                        className="cust-input cs-input--with-icon"
                      />
                    </div>
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-website" className="cs-label">
                      Website
                    </label>
                    <div className="cs-input-wrap">
                      <Globe className="cs-input-icon" />
                      <input
                        id="cs-website"
                        type="text"
                        maxLength={200}
                        value={form.website}
                        onChange={(e) => updateField('website', e.target.value)}
                        placeholder="www.example.com"
                        className="cust-input cs-input--with-icon"
                      />
                    </div>
                  </div>
                </div>

                {/* Email Routing Sub-panel */}
                <div className="cs-email-panel">
                  <div className="cs-subsection-title">
                    <Mail className="w-4 h-4" />
                    <span>Email Routing</span>
                  </div>

                  <div className="cs-email-grid">
                    <div className="cs-email-box">
                      <div className="cs-field-label-row">
                        <label htmlFor="cs-email" className="cs-label">
                          Company Email
                        </label>
                        <span className="cs-role-tag cs-role-tag--blue">Customer PDFs</span>
                      </div>
                      <input
                        id="cs-email"
                        type="email"
                        maxLength={160}
                        value={form.email}
                        onChange={(e) => updateField('email', e.target.value)}
                        placeholder="contact@company.com"
                        className="cust-input"
                      />
                      <span className="cs-hint">
                        Displayed on invoices, quotes, and customer-facing PDF documents.
                      </span>
                    </div>

                    <div className="cs-email-box">
                      <div className="cs-field-label-row">
                        <label htmlFor="cs-support-email" className="cs-label">
                          IT / Support Email
                        </label>
                        <span className="cs-role-tag cs-role-tag--teal">Login Help</span>
                      </div>
                      <input
                        id="cs-support-email"
                        type="email"
                        maxLength={160}
                        value={form.support_email}
                        onChange={(e) => updateField('support_email', e.target.value)}
                        placeholder="support@company.com"
                        className="cust-input"
                      />
                      <span className="cs-hint">
                        Shown on blocked-account alerts and login password assistance.
                      </span>
                    </div>

                    <div className="cs-email-box">
                      <div className="cs-field-label-row">
                        <label htmlFor="cs-admin-email" className="cs-label">
                          Admin / OTP Email
                        </label>
                        <span className="cs-role-tag cs-role-tag--amber">2FA &amp; Vault OTP</span>
                      </div>
                      <input
                        id="cs-admin-email"
                        type="email"
                        maxLength={160}
                        value={form.admin_email}
                        onChange={(e) => updateField('admin_email', e.target.value)}
                        placeholder="admin-security@company.com"
                        className="cust-input"
                      />
                      <span className="cs-hint">
                        Receives login OTP codes and bulk payment-vault reset OTPs (uses server config if blank).
                      </span>
                    </div>
                  </div>
                </div>
              </div>
            </section>

            {/* Card 4: Tax & Incorporation */}
            <section className="cust-card" aria-labelledby="cs-tax-heading">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--amber">
                    <Landmark />
                  </span>
                  <div>
                    <h2 id="cs-tax-heading" className="cust-card-title">
                      Tax &amp; Incorporation
                    </h2>
                    <p className="cust-card-sub">
                      Federal, state sales tax, and legal entity classification metadata
                    </p>
                  </div>
                </div>
              </div>

              <div className="cs-card-section">
                <div className="cs-grid-3">
                  <div className="cs-field">
                    <label htmlFor="cs-ein" className="cs-label">
                      EIN (Federal Tax ID)
                    </label>
                    <input
                      id="cs-ein"
                      type="text"
                      maxLength={60}
                      value={form.ein}
                      onChange={(e) => updateField('ein', e.target.value)}
                      placeholder="XX-XXXXXXX"
                      className="cust-input"
                    />
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-sales-tax" className="cs-label">
                      Sales Tax Number
                    </label>
                    <input
                      id="cs-sales-tax"
                      type="text"
                      maxLength={80}
                      value={form.sales_tax_number}
                      onChange={(e) => updateField('sales_tax_number', e.target.value)}
                      placeholder="Optional state resale / tax ID"
                      className="cust-input"
                    />
                  </div>

                  <div className="cs-field">
                    <label htmlFor="cs-inc-status" className="cs-label">
                      Incorporation Status
                    </label>
                    <select
                      id="cs-inc-status"
                      value={form.incorporation_status}
                      onChange={(e) => updateField('incorporation_status', e.target.value)}
                      className="cust-select cs-select-full"
                    >
                      {incorporationOptions.map((st) => (
                        <option key={st} value={st}>
                          {st}
                        </option>
                      ))}
                    </select>
                  </div>
                </div>
              </div>
            </section>

            {/* Card 5: Recycle Bin Retention Policy */}
            <section className="cust-card" aria-labelledby="cs-rb-heading">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--rose">
                    <Trash2 />
                  </span>
                  <div>
                    <h2 id="cs-rb-heading" className="cust-card-title">
                      Recycle Bin Retention Policy
                    </h2>
                    <p className="cust-card-sub">
                      Control how long deleted items remain recoverable before automatic permanent deletion
                    </p>
                  </div>
                </div>
              </div>

              <div className="cs-card-section">
                <div className="cs-grid-2">
                  <div className="cs-field">
                    <label htmlFor="cs-rb-retention" className="cs-label">
                      Auto-Purge After
                    </label>
                    <select
                      id="cs-rb-retention"
                      value={form.recycle_bin_retention_days}
                      onChange={(e) =>
                        updateField('recycle_bin_retention_days', Number(e.target.value))
                      }
                      className="cust-select cs-select-full"
                    >
                      {RETENTION_OPTIONS.map((opt) => (
                        <option key={opt.value} value={opt.value}>
                          {opt.label}
                        </option>
                      ))}
                    </select>
                    <span className="cs-hint">
                      Updating this recalculates expiration dates for all items currently in the Recycle Bin.
                    </span>
                  </div>
                </div>
              </div>
            </section>

            {/* Bottom Action Bar */}
            <div className="cs-save-bar">
              <div className="cs-save-meta">
                <Clock className="w-4 h-4 shrink-0" />
                <span>
                  {hasChanges
                    ? 'You have unsaved changes (tip: press Ctrl + S to save)'
                    : settings.updated_at
                    ? `Last saved: ${settings.updated_at}`
                    : 'Settings are up to date'}
                </span>
              </div>

              <div className="cs-save-actions">
                <button
                  type="button"
                  disabled={saving || !hasChanges}
                  onClick={handleDiscard}
                  className="cust-btn cust-btn--secondary"
                >
                  <RotateCcw />
                  <span>Discard Changes</span>
                </button>
                <button
                  type="submit"
                  disabled={saving || !hasChanges}
                  className="cust-btn cust-btn--primary"
                >
                  <Save />
                  <span>{saving ? 'Saving...' : 'Save Changes'}</span>
                </button>
              </div>
            </div>
          </div>

          {/* Right Column: Live Previews & Readiness */}
          <aside className="cs-preview-rail" aria-label="Live brand and document previews">
            {/* Portal & Browser Tab Preview */}
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--sm cust-card-icon--pink">
                    <Building2 />
                  </span>
                  <div>
                    <h2 className="cust-card-title" style={{ fontSize: '0.95rem' }}>
                      Live Portal Preview
                    </h2>
                    <p className="cust-card-sub">Browser tab &amp; sidebar header</p>
                  </div>
                </div>
              </div>

              <div className="cs-preview-block">
                <div className="cs-browser-mock">
                  <div className="cs-browser-top">
                    <div className="cs-browser-dots" aria-hidden="true">
                      <span />
                      <span />
                      <span />
                    </div>
                    <div className="cs-browser-tab">
                      <img
                        src={displayedLogoUrl}
                        alt=""
                        onError={(e) => {
                          const img = e.currentTarget;
                          if (img.getAttribute('src') === '/pics/mgp-clear.png') return;
                          img.src = '/pics/mgp-clear.png';
                        }}
                        className="w-3.5 h-3.5 rounded-sm object-contain shrink-0"
                      />
                      <span className="truncate">
                        {form.website_name.trim() || 'MDash & Operations Hub'}
                      </span>
                    </div>
                  </div>

                  <div className="cs-sidebar-mock">
                    <img
                      src={displayedLogoUrl}
                      alt=""
                      onError={(e) => {
                        const img = e.currentTarget;
                        if (img.getAttribute('src') === '/pics/mgp-clear.png') return;
                        img.src = '/pics/mgp-clear.png';
                      }}
                      className="cs-sidebar-mock__logo"
                    />
                    <div className="min-w-0">
                      <div className="text-xs font-bold text-slate-900 dark:text-slate-100 truncate">
                        {form.website_name.trim() || 'MDash & Operations Hub'}
                      </div>
                      <div className="cust-allow-upper text-[10px] font-semibold tracking-wider text-blue-600 dark:text-blue-400">
                        ADMIN PORTAL
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </section>

            {/* Invoice / Quote Letterhead Preview */}
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--sm cust-card-icon--teal">
                    <FileText />
                  </span>
                  <div>
                    <h2 className="cust-card-title" style={{ fontSize: '0.95rem' }}>
                      Document Letterhead
                    </h2>
                    <p className="cust-card-sub">Preview on quotes &amp; invoices</p>
                  </div>
                </div>
              </div>

              <div className="cs-preview-block">
                <div className="cs-paper-mock">
                  <div className="cs-paper-head">
                    <img
                      src={displayedLogoUrl}
                      alt=""
                      onError={(e) => {
                        const img = e.currentTarget;
                        if (img.getAttribute('src') === '/pics/mgp-clear.png') return;
                        img.src = '/pics/mgp-clear.png';
                      }}
                      className="cs-paper-logo"
                    />
                    <span className="cust-allow-upper cs-paper-doc-tag">INVOICE HEADER</span>
                  </div>

                  <div className="cs-paper-body">
                    <div className="cs-paper-company">
                      {form.company_name.trim() || 'Company Legal Name'}
                    </div>
                    {previewAddressLines.length > 0 ? (
                      previewAddressLines.map((line, i) => <div key={i}>{line}</div>)
                    ) : (
                      <div className="text-slate-400 italic">No street address configured</div>
                    )}

                    {(form.phone.trim() || form.fax.trim() || form.email.trim() || form.website.trim()) && (
                      <div className="mt-2 space-y-0.5 text-slate-600">
                        {form.phone.trim() && <div>Phone: {form.phone.trim()}</div>}
                        {form.fax.trim() && <div>Fax: {form.fax.trim()}</div>}
                        {form.email.trim() && <div>Email: {form.email.trim()}</div>}
                        {form.website.trim() && <div>Web: {form.website.trim()}</div>}
                      </div>
                    )}

                    {(form.ein.trim() ||
                      form.sales_tax_number.trim() ||
                      (form.incorporation_status && form.incorporation_status !== 'None')) && (
                      <div className="cs-paper-meta">
                        {form.ein.trim() && <span>EIN: {form.ein.trim()}</span>}
                        {form.sales_tax_number.trim() && (
                          <span>Tax ID: {form.sales_tax_number.trim()}</span>
                        )}
                        {form.incorporation_status && form.incorporation_status !== 'None' && (
                          <span>{form.incorporation_status}</span>
                        )}
                      </div>
                    )}
                  </div>
                </div>
              </div>
            </section>

            {/* Configuration Checklist */}
            <section className="cust-card">
              <div className="cust-card-head">
                <div className="cust-card-head__left">
                  <span className="cust-card-icon cust-card-icon--sm">
                    <ShieldCheck />
                  </span>
                  <div>
                    <h2 className="cust-card-title" style={{ fontSize: '0.95rem' }}>
                      Configuration Status
                    </h2>
                    <p className="cust-card-sub">Operational readiness overview</p>
                  </div>
                </div>
              </div>

              <div className="cs-preview-block">
                <div className="cs-checklist">
                  {readinessItems.map((item) => (
                    <div key={item.label} className="cs-check-row">
                      <span className="cs-check-left">
                        <CheckCircle2
                          className={`w-4 h-4 shrink-0 ${
                            item.ready
                              ? 'text-emerald-500'
                              : 'text-slate-300 dark:text-slate-600'
                          }`}
                        />
                        <span className="truncate">{item.label}</span>
                      </span>
                      <span
                        className={`cs-check-badge ${
                          item.ready ? 'cs-check-badge--ok' : 'cs-check-badge--opt'
                        }`}
                      >
                        {item.ready ? item.readyText : item.fallbackText}
                      </span>
                    </div>
                  ))}
                </div>
              </div>
            </section>
          </aside>
        </form>
      </div>

      <Modal
        open={stepUpOpen}
        onClose={() => {
          if (!saving && !stepUpBusy) {
            setStepUpOpen(false);
          }
        }}
        title="Verify Admin / OTP Email Change"
        subtitle="Confirm your current password and prior OTP mailbox verification"
        icon={<ShieldCheck />}
        tone="amber"
        size="sm"
        footer={
          <>
            <button
              type="button"
              onClick={() => setStepUpOpen(false)}
              disabled={saving || stepUpBusy}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            {stepUpOtpSent ? (
              <button
                type="submit"
                form={stepUpFormId}
                disabled={saving || !stepUpPwd || !stepUpOtp.trim()}
                className="cust-btn cust-btn--primary"
              >
                {saving ? 'Saving...' : 'Verify OTP & Save'}
              </button>
            ) : (
              <button
                type="button"
                onClick={handleRequestAdminEmailOtp}
                disabled={stepUpBusy || !stepUpPwd}
                className="cust-btn cust-btn--primary"
              >
                {stepUpBusy ? 'Sending OTP...' : 'Send Verification OTP'}
              </button>
            )}
          </>
        }
      >
        <form id={stepUpFormId} onSubmit={handleConfirmAdminEmailStepUp} className="space-y-4">
          <div className="cust-warning-banner">
            <span>
              Changing the <strong>Admin / OTP Email</strong> affects where authentication OTPs are delivered. Confirm your Admin password first{stepUpHint ? ` (OTP sent to${stepUpHint})` : ''}.
            </span>
          </div>
          <div>
            <label className="cust-label" htmlFor="cs-stepup-pwd">
              Current Admin Password <span className="cust-req">*</span>
            </label>
            <input
              id="cs-stepup-pwd"
              type="password"
              required
              value={stepUpPwd}
              onChange={(e) => setStepUpPwd(e.target.value)}
              placeholder="Enter current Admin password"
              className="cust-input"
              autoFocus
            />
          </div>
          {stepUpOtpSent && (
            <div>
              <label className="cust-label" htmlFor="cs-stepup-otp">
                Verification OTP Code <span className="cust-req">*</span>
              </label>
              <input
                id="cs-stepup-otp"
                type="text"
                required
                value={stepUpOtp}
                onChange={(e) => setStepUpOtp(e.target.value)}
                placeholder="Enter OTP sent to prior Admin email"
                className="cust-input cust-mono"
                autoFocus
              />
            </div>
          )}
        </form>
      </Modal>
    </div>
  );
};
