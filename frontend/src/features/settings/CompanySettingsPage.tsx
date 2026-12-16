import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { ChevronLeft, Image as ImageIcon, RotateCcw, Trash2, Upload } from 'lucide-react';
import { companySettingsService } from '../../services';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { useToast } from '../../context/ToastContext';
import type { CompanySettings } from '../../types';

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
  };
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

  const [stagedLogoFile, setStagedLogoFile] = useState<File | null>(null);
  const [stagedRemoveLogo, setStagedRemoveLogo] = useState(false);

  const fileInputRef = useRef<HTMLInputElement>(null);

  // Sync latest server values unless user already has unsaved edits
  useEffect(() => {
    if (!dirty) {
      setForm(toFormFields(settings));
    }
  }, [settings, dirty]);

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

  const handleCancel = () => {
    if (dirty || stagedLogoFile || stagedRemoveLogo) {
      setForm(toFormFields(settings));
      setStagedLogoFile(null);
      setStagedRemoveLogo(false);
      setDirty(false);
      if (fileInputRef.current) {
        fileInputRef.current.value = '';
      }
      notify('Unsaved changes discarded.', 'info');
      return;
    }
    if (window.history.length > 1) {
      navigate(-1);
    } else {
      navigate('/dashboard');
    }
  };

  const handleBack = () => {
    if (window.history.length > 1) {
      navigate(-1);
    } else {
      navigate('/dashboard');
    }
  };

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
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
  };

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

  const inputUnderlineClass =
    'w-full bg-transparent border-0 border-b border-slate-300 dark:border-slate-700 focus:border-blue-600 dark:focus:border-blue-400 focus:outline-none px-1 py-1.5 text-sm text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 transition-colors';

  const rowLabelClass =
    'sm:w-44 shrink-0 sm:text-right text-xs font-medium text-slate-500 dark:text-slate-400 pt-2';

  return (
    <div className="min-h-full bg-slate-100/80 dark:bg-slate-950/60">
      {/* Top Bar matching reference Company Settings header */}
      <div className="bg-white dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800 px-4 sm:px-6 h-14 flex items-center justify-between">
        <button
          type="button"
          onClick={handleBack}
          className="inline-flex items-center gap-1 text-sm font-medium text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white transition-colors"
        >
          <ChevronLeft className="w-4 h-4" />
          <span>Back</span>
        </button>
        <h1 className="text-base sm:text-lg font-medium text-slate-800 dark:text-slate-100 tracking-tight">
          Company Settings
        </h1>
        <div className="w-14 flex justify-end">
          {(dirty || stagedLogoFile || stagedRemoveLogo) && (
            <span className="inline-block w-2 h-2 rounded-full bg-blue-600" title="Unsaved changes" />
          )}
        </div>
      </div>

      {/* Centered Settings Card */}
      <div className="max-w-4xl mx-auto px-4 sm:px-6 py-6 sm:py-8">
        <form
          onSubmit={handleSave}
          className="bg-white dark:bg-slate-900 border border-slate-200/90 dark:border-slate-800 rounded-md shadow-sm overflow-hidden"
        >
          <div className="px-6 sm:px-10 pt-6 pb-8 space-y-8">
            <h2 className="text-base font-semibold text-slate-800 dark:text-slate-100">
              Company Information
            </h2>

            {/* Logo Upload & Drag-and-Drop Section */}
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
              className={`rounded-lg p-4 transition-all border ${
                dragging
                  ? 'border-blue-500 bg-blue-50/70 dark:bg-blue-950/30 border-dashed'
                  : 'border-transparent hover:border-slate-200 dark:hover:border-slate-800'
              }`}
            >
              <div className="flex flex-col sm:flex-row items-center sm:items-start gap-6 sm:pl-16">
                <div className="relative w-40 h-32 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-950/60 flex items-center justify-center p-2.5 shrink-0 overflow-hidden">
                  {displayedLogoUrl ? (
                    <img
                      src={displayedLogoUrl}
                      alt={form.company_name || form.website_name || 'Company Logo'}
                      onError={(e) => {
                        (e.currentTarget as HTMLImageElement).src = '/pics/mgp-clear.png';
                      }}
                      className="max-w-full max-h-full object-contain"
                    />
                  ) : (
                    <ImageIcon className="w-10 h-10 text-slate-300 dark:text-slate-600" />
                  )}
                  {stagedLogoFile && (
                    <span className="absolute top-1.5 right-1.5 px-1.5 py-0.5 rounded bg-blue-600 text-white text-[10px] font-semibold">
                      New
                    </span>
                  )}
                </div>

                <div className="space-y-3 text-center sm:text-left max-w-md">
                  <p className="text-xs sm:text-sm text-slate-600 dark:text-slate-300 leading-relaxed">
                    Your company logo will be used across the website and on quotes, invoices, and
                    other printable documents.
                  </p>
                  <p className="text-[11px] text-slate-500 dark:text-slate-400 leading-relaxed">
                    You can also drag and drop a picture from your computer.
                    <br />
                    Recommended file types: .GIF, .PNG, or .JPEG less than 1 MB.
                  </p>

                  <input
                    ref={fileInputRef}
                    type="file"
                    accept=".gif,.png,.jpg,.jpeg,.webp,image/gif,image/png,image/jpeg,image/webp"
                    className="hidden"
                    onChange={(e) => handleSelectLogoFile(e.target.files?.[0])}
                  />

                  <div className="flex flex-wrap items-center justify-center sm:justify-start gap-2.5 pt-1">
                    <button
                      type="button"
                      onClick={() => fileInputRef.current?.click()}
                      className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-medium text-blue-600 dark:text-blue-400 hover:bg-slate-50 dark:hover:bg-slate-700/70 shadow-sm transition-colors"
                    >
                      <Upload className="w-3.5 h-3.5" />
                      <span>Update your logo</span>
                    </button>

                    {stagedLogoFile && (
                      <button
                        type="button"
                        onClick={() => {
                          setStagedLogoFile(null);
                          if (fileInputRef.current) fileInputRef.current.value = '';
                        }}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded border border-slate-200 dark:border-slate-700 text-xs text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                      >
                        <RotateCcw className="w-3.5 h-3.5" />
                        <span>Discard new</span>
                      </button>
                    )}

                    {!stagedLogoFile && settings.has_custom_logo && !stagedRemoveLogo && (
                      <button
                        type="button"
                        onClick={() => {
                          setStagedRemoveLogo(true);
                          setDirty(true);
                        }}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded border border-rose-200 dark:border-rose-900/60 text-xs text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/30 transition-colors"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                        <span>Remove logo</span>
                      </button>
                    )}

                    {stagedRemoveLogo && (
                      <button
                        type="button"
                        onClick={() => setStagedRemoveLogo(false)}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded border border-slate-200 dark:border-slate-700 text-xs text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                      >
                        <RotateCcw className="w-3.5 h-3.5" />
                        <span>Keep current logo</span>
                      </button>
                    )}
                  </div>
                </div>
              </div>
            </div>

            {/* Section 1: Website & Company Identity + Address */}
            <div className="space-y-4 max-w-2xl mx-auto">
              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-website-name" className={rowLabelClass}>
                  Website Name<span className="text-rose-500 ml-0.5">*</span>
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-website-name"
                    type="text"
                    required
                    maxLength={120}
                    value={form.website_name}
                    onChange={(e) => updateField('website_name', e.target.value)}
                    placeholder="e.g., MDash & OneUp ERP"
                    className={inputUnderlineClass}
                  />
                  <p className="mt-1 text-[11px] text-slate-400 dark:text-slate-500">
                    Shown in the browser tab, navigation sidebar, and sign-in screen.
                  </p>
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-company-name" className={rowLabelClass}>
                  Company Name<span className="text-rose-500 ml-0.5">*</span>
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-company-name"
                    type="text"
                    required
                    maxLength={180}
                    value={form.company_name}
                    onChange={(e) => updateField('company_name', e.target.value)}
                    placeholder="Company legal name"
                    className={inputUnderlineClass}
                  />
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-addr1" className={rowLabelClass}>
                  Address
                </label>
                <div className="flex-1 min-w-0 space-y-2.5">
                  <input
                    id="cs-addr1"
                    type="text"
                    maxLength={200}
                    value={form.address_line1}
                    onChange={(e) => updateField('address_line1', e.target.value)}
                    placeholder="Street address"
                    className={inputUnderlineClass}
                  />
                  <input
                    id="cs-addr2"
                    type="text"
                    maxLength={200}
                    value={form.address_line2}
                    onChange={(e) => updateField('address_line2', e.target.value)}
                    aria-label="Address line 2"
                    className={inputUnderlineClass}
                  />
                  <input
                    id="cs-addr3"
                    type="text"
                    maxLength={200}
                    value={form.address_line3}
                    onChange={(e) => updateField('address_line3', e.target.value)}
                    aria-label="Address line 3"
                    className={inputUnderlineClass}
                  />
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-city" className={rowLabelClass}>
                  City
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-city"
                    type="text"
                    maxLength={120}
                    value={form.city}
                    onChange={(e) => updateField('city', e.target.value)}
                    className={inputUnderlineClass}
                  />
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-state" className={rowLabelClass}>
                  State
                </label>
                <div className="flex-1 min-w-0">
                  {form.country === 'United States' ? (
                    <select
                      id="cs-state"
                      value={form.state}
                      onChange={(e) => updateField('state', e.target.value)}
                      className={`${inputUnderlineClass} cursor-pointer`}
                    >
                      <option value="">Select state</option>
                      {stateOptions.map((st) => (
                        <option key={st} value={st} className="bg-white dark:bg-slate-900">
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
                      className={inputUnderlineClass}
                    />
                  )}
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-zip" className={rowLabelClass}>
                  Zip Code
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-zip"
                    type="text"
                    maxLength={40}
                    value={form.zip_code}
                    onChange={(e) => updateField('zip_code', e.target.value)}
                    className={inputUnderlineClass}
                  />
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-country" className={rowLabelClass}>
                  Country<span className="text-rose-500 ml-0.5">*</span>
                </label>
                <div className="flex-1 min-w-0">
                  <select
                    id="cs-country"
                    required
                    value={form.country}
                    onChange={(e) => updateField('country', e.target.value)}
                    className={`${inputUnderlineClass} cursor-pointer`}
                  >
                    {countryOptions.map((c) => (
                      <option key={c} value={c} className="bg-white dark:bg-slate-900">
                        {c}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            </div>

            <hr className="border-slate-200 dark:border-slate-800" />

            {/* Section 2: Contact Details */}
            <div className="space-y-4 max-w-2xl mx-auto">
              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-phone" className={rowLabelClass}>
                  Phone
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-phone"
                    type="text"
                    maxLength={60}
                    value={form.phone}
                    onChange={(e) => updateField('phone', e.target.value)}
                    className={inputUnderlineClass}
                  />
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-fax" className={rowLabelClass}>
                  Fax
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-fax"
                    type="text"
                    maxLength={60}
                    value={form.fax}
                    onChange={(e) => updateField('fax', e.target.value)}
                    className={inputUnderlineClass}
                  />
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-email" className={rowLabelClass}>
                  Company Email
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-email"
                    type="email"
                    maxLength={160}
                    value={form.email}
                    onChange={(e) => updateField('email', e.target.value)}
                    placeholder="contact@company.com"
                    className={inputUnderlineClass}
                  />
                  <p className="mt-1 text-[11px] text-slate-400 dark:text-slate-500">
                    Displayed on invoices, quotes, and customer-facing PDF documents.
                  </p>
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-support-email" className={rowLabelClass}>
                  IT / Support Email
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-support-email"
                    type="email"
                    maxLength={160}
                    value={form.support_email}
                    onChange={(e) => updateField('support_email', e.target.value)}
                    placeholder="support@company.com"
                    className={inputUnderlineClass}
                  />
                  <p className="mt-1 text-[11px] text-slate-400 dark:text-slate-500">
                    Shown on blocked-account alerts and login password help.
                  </p>
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-admin-email" className={rowLabelClass}>
                  Admin / OTP Email
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-admin-email"
                    type="email"
                    maxLength={160}
                    value={form.admin_email}
                    onChange={(e) => updateField('admin_email', e.target.value)}
                    placeholder="admin-security@company.com"
                    className={inputUnderlineClass}
                  />
                  <p className="mt-1 text-[11px] text-slate-400 dark:text-slate-500">
                    Receives login OTP codes and bulk payment-vault reset OTPs (falls back to server config if left blank).
                  </p>
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-website" className={rowLabelClass}>
                  Website
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-website"
                    type="text"
                    maxLength={200}
                    value={form.website}
                    onChange={(e) => updateField('website', e.target.value)}
                    placeholder="www.example.com"
                    className={inputUnderlineClass}
                  />
                </div>
              </div>
            </div>

            <hr className="border-slate-200 dark:border-slate-800" />

            {/* Section 3: Tax & Incorporation Metadata */}
            <div className="space-y-4 max-w-2xl mx-auto">
              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-ein" className={rowLabelClass}>
                  EIN
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-ein"
                    type="text"
                    maxLength={60}
                    value={form.ein}
                    onChange={(e) => updateField('ein', e.target.value)}
                    className={inputUnderlineClass}
                  />
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-sales-tax" className={rowLabelClass}>
                  Sales Tax Number
                </label>
                <div className="flex-1 min-w-0">
                  <input
                    id="cs-sales-tax"
                    type="text"
                    maxLength={80}
                    value={form.sales_tax_number}
                    onChange={(e) => updateField('sales_tax_number', e.target.value)}
                    className={inputUnderlineClass}
                  />
                </div>
              </div>

              <div className="flex flex-col sm:flex-row sm:items-start gap-1.5 sm:gap-5">
                <label htmlFor="cs-inc-status" className={rowLabelClass}>
                  Incorporation Status
                </label>
                <div className="flex-1 min-w-0">
                  <select
                    id="cs-inc-status"
                    value={form.incorporation_status}
                    onChange={(e) => updateField('incorporation_status', e.target.value)}
                    className={`${inputUnderlineClass} cursor-pointer`}
                  >
                    {incorporationOptions.map((st) => (
                      <option key={st} value={st} className="bg-white dark:bg-slate-900">
                        {st}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            </div>
          </div>

          {/* Card Bottom Action Bar */}
          <div className="px-6 py-3.5 bg-slate-50/70 dark:bg-slate-900/80 border-t border-slate-200 dark:border-slate-800 flex items-center justify-between gap-3">
            <div className="text-xs text-slate-400 dark:text-slate-500">
              {dirty || stagedLogoFile || stagedRemoveLogo
                ? 'You have unsaved changes'
                : settings.updated_at
                ? `Last updated: ${settings.updated_at}`
                : 'Ready'}
            </div>
            <div className="flex items-center gap-2.5">
              <button
                type="button"
                disabled={saving}
                onClick={handleCancel}
                className="px-4 py-1.5 rounded border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs font-medium text-blue-600 dark:text-blue-400 hover:bg-slate-50 dark:hover:bg-slate-700/70 transition-colors"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={saving}
                className="px-5 py-1.5 rounded bg-blue-600 hover:bg-blue-700 disabled:opacity-60 text-xs font-semibold text-white shadow-sm transition-colors"
              >
                {saving ? 'Saving...' : 'Done'}
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  );
};
