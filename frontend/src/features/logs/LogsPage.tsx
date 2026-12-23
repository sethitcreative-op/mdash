import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useLocation, useSearchParams } from 'react-router-dom';
import {
  Activity,
  AlertTriangle,
  ArrowRight,
  Building2,
  Calendar,
  CalendarCheck,
  Check,
  Copy,
  CreditCard,
  Eye,
  FileSpreadsheet,
  FileText,
  Globe,
  Kanban,
  List,
  MessageSquareText,
  Receipt,
  RefreshCw,
  Repeat,
  Search,
  ShieldAlert,
  ShieldCheck,
  SquarePen,
  User,
  X,
  XCircle,
} from 'lucide-react';
import { logsService } from '../../services';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { Pagination } from '../../components/Pagination';
import { DatePresetFilter, type DatePresetKey } from '../../components/DatePresetFilter';
import './logs.css';

interface SourceMeta {
  title: string;
  subtitle: string;
  pill: string;
  securityLabel: string;
  securitySub: string;
  failedSub: string;
  chips: Record<string, string>;
}

const SOURCE_META: Record<string, SourceMeta> = {
  activity: {
    title: 'Activity records',
    subtitle: 'All system actions: logins, OTP checks, customers, invoices, payments, and settings',
    pill: 'Activity Trail',
    securityLabel: 'Security & logins',
    securitySub: 'Login, OTP & card checks',
    failedSub: 'Failed logins, OTP & errors',
    chips: {
      '': 'All',
      security: 'Login / Security',
      create: 'Added',
      update: 'Updated',
      delete: 'Deleted',
      failed: 'Failed / Alerts',
    },
  },
  sensitive: {
    title: 'Card access audit',
    subtitle: 'Accounting & Admin banking vault audit: vault unlocks, card reveals, exports, and failed checks',
    pill: 'Card Access',
    securityLabel: 'Authorized reveals',
    securitySub: 'Verified full-card views',
    failedSub: 'Failed & error attempts',
    chips: {
      '': 'All',
      security: 'Authorized',
      failed: 'Failed / Error',
    },
  },
  payment_charges: {
    title: 'Payment charges & vault lifecycle',
    subtitle: 'Accounting & Admin payment audit: card charges, manual authorizations, receipt emails, and method changes',
    pill: 'Payment Charges',
    securityLabel: 'Charges & emails',
    securitySub: 'Authorizations, reveals & receipts',
    failedSub: 'Declined & failed attempts',
    chips: {
      '': 'All',
      security: 'Charges / Auth',
      create: 'Method Added',
      update: 'Method Updated',
      delete: 'Deleted / Voided',
      failed: 'Declined / Failed',
    },
  },
  aging: {
    title: 'Aging report audit trail',
    subtitle: 'Every Aging Report edit: payment terms changes, due date overrides, month close/reopen, and review resolutions',
    pill: 'Aging Audits',
    securityLabel: 'Month closures',
    securitySub: 'Closed billing periods',
    failedSub: 'Not applicable',
    chips: {
      '': 'All',
      security: 'Month Closed',
      create: 'Review Resolved',
      update: 'Terms / Overrides',
      delete: 'Month Reopened',
    },
  },
  main_tracker: {
    title: 'MGP Main Tracker history',
    subtitle: 'Row-level additions, edits, status updates, and deletions recorded in Main Tracker',
    pill: 'Main Tracker',
    securityLabel: 'Security & logins',
    securitySub: 'Not applicable',
    failedSub: 'Not applicable',
    chips: {
      '': 'All',
      create: 'Added',
      update: 'Updated',
      delete: 'Deleted',
    },
  },
  process_tracker: {
    title: 'Process Tracker history',
    subtitle: 'Payment processing audit: card/ACH charges, edits, payment reversals, and cancellations in Process Tracker',
    pill: 'Process Tracker',
    securityLabel: 'Security & logins',
    securitySub: 'Not applicable',
    failedSub: 'Not applicable',
    chips: {
      '': 'All',
      create: 'Added',
      update: 'Updated',
      delete: 'Deleted',
    },
  },
};

const CATEGORY_ORDER = ['', 'security', 'create', 'update', 'delete', 'failed'] as const;
const CLAMP_AT = 180;

function decodeHtmlText(val: string): string {
  if (!val || (!val.includes('&') && !val.includes('<'))) return val;
  return val
    .replace(/<[^>]+>/g, '')
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;/g, "'")
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&amp;/g, '&');
}

function classifyFallback(text: string): [string, string] {
  const t = String(text || '').toLowerCase();
  if (/\b(failed|incorrect|locked out|lockout|otp blocked|denied|invalid|expired)\b/.test(t)) return ['failed', 'Failed'];
  if (/\b(delete[ds]?|soft-deleted|removed?)\b/.test(t)) return ['delete', 'Deleted'];
  if (/\b(added|created?|registered|uploaded?|inserted)\b/.test(t)) return ['create', 'Added'];
  if (/\b(updated?|edited?|changed?|modified|override|resolved?)\b/.test(t)) return ['update', 'Updated'];
  if (/\b(otp|logged|login|logout|authenticated|password|cc information)\b/.test(t)) return ['security', 'Login / Security'];
  return ['other', 'Activity'];
}

function getEasternTodayYmd(): string {
  try {
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: 'America/New_York',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
    }).formatToParts(new Date());
    const map: Record<string, string> = {};
    parts.forEach((p) => {
      map[p.type] = p.value;
    });
    if (map.year && map.month && map.day) {
      return `${map.year}-${map.month}-${map.day}`;
    }
  } catch {
    // fallback below
  }
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

function shiftYmd(ymd: string, deltaDays: number): string {
  const [y, m, d] = ymd.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d + deltaDays));
  return `${dt.getUTCFullYear()}-${String(dt.getUTCMonth() + 1).padStart(2, '0')}-${String(dt.getUTCDate()).padStart(2, '0')}`;
}

function splitDateCell(row: any): { day: string; time: string } {
  if (row?.date_day && row?.date_time) {
    return { day: String(row.date_day), time: String(row.date_time) };
  }
  const raw = String(row?.date || '');
  const m = raw.match(/^(.*\d{4})\s+(\d{1,2}:\d{2}\s?[AP]M)$/i);
  if (m) return { day: m[1], time: m[2] };
  return { day: raw || '—', time: '' };
}

export const LogsPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const location = useLocation();
  const [searchParams] = useSearchParams();
  const canViewSensitive = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const resolveAllowedSource = (raw: string): string => {
    const sp = raw.toLowerCase();
    const valid = canViewSensitive
      ? ['activity', 'sensitive', 'payment_charges', 'aging', 'main_tracker', 'process_tracker']
      : ['aging', 'main_tracker', 'process_tracker'];
    return valid.includes(sp) ? sp : (canViewSensitive ? 'activity' : 'main_tracker');
  };

  const [source, setSource] = useState(() => resolveAllowedSource(searchParams.get('source') || ''));
  const [category, setCategory] = useState(() => searchParams.get('category') || '');
  const [q, setQ] = useState(() => searchParams.get('q') || '');
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');
  const [page, setPage] = useState(1);
  const [reloadNonce, setReloadNonce] = useState(0);
  const [highlightQ, setHighlightQ] = useState(() => (searchParams.get('highlight_q') || '').trim());
  const [highlightTrigger, setHighlightTrigger] = useState(() =>
    (searchParams.get('highlight_q') || '').trim() ? Date.now() : 0
  );
  const lastNotifNavKeyRef = useRef('');
  const scrolledTriggerRef = useRef(0);
  const limit = 25;

  const [rows, setRows] = useState<any[]>([]);
  const [total, setTotal] = useState(0);
  const [recordsTotal, setRecordsTotal] = useState(0);
  const [summary, setSummary] = useState<any>({});
  const [loading, setLoading] = useState(true);
  const [errorMsg, setErrorMsg] = useState('');
  const [expandedRows, setExpandedRows] = useState<Record<string, boolean>>({});
  const [detailRow, setDetailRow] = useState<any | null>(null);
  const [copiedDetail, setCopiedDetail] = useState(false);

  const loadLogs = useCallback(async () => {
    setLoading(true);
    setErrorMsg('');
    try {
      const start = (page - 1) * limit;
      const res = await logsService.list({
        source,
        category,
        q,
        start_date: startDate,
        end_date: endDate,
        start,
        length: limit,
      });
      if (res?.error) {
        setErrorMsg(String(res.error));
      }
      const filtered = Number(res?.recordsFiltered ?? 0);
      setRows(res?.data || []);
      setTotal(filtered);
      setRecordsTotal(Number(res?.recordsTotal ?? filtered));
      setSummary(res?.summary || {});
    } catch (err: any) {
      const msg = err?.message || 'Unable to load system logs.';
      setErrorMsg(msg);
      notify(msg, 'error');
    } finally {
      setLoading(false);
    }
  }, [source, category, q, startDate, endDate, page, reloadNonce, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadLogs, 160);
    return () => window.clearTimeout(t);
  }, [loadLogs]);

  useEffect(() => {
    const spSource = (searchParams.get('source') || '').toLowerCase();
    const spCategory = searchParams.get('category');
    const spQ = searchParams.get('q');
    const spHighlightQ = (searchParams.get('highlight_q') || '').trim();
    const notifState = location.state as { notifTrigger?: number } | null;
    const notifTrigger = Number(notifState?.notifTrigger || 0);
    const navKey = `${location.key}|${notifTrigger}|${location.search}`;

    if ((notifTrigger > 0 || spHighlightQ !== '' || spSource !== '' || spCategory !== null) && lastNotifNavKeyRef.current !== navKey) {
      lastNotifNavKeyRef.current = navKey;
      setDetailRow(null);
      const validSources = canViewSensitive
        ? ['activity', 'sensitive', 'payment_charges', 'aging', 'main_tracker', 'process_tracker']
        : ['aging', 'main_tracker', 'process_tracker'];
      const nextSource = validSources.includes(spSource) ? spSource : (canViewSensitive ? 'activity' : 'main_tracker');
      setSource(nextSource);
      setCategory(spCategory ?? '');
      setQ(spQ ?? '');
      setStartDate('');
      setEndDate('');
      setPage(1);
      setHighlightQ(spHighlightQ);
      setHighlightTrigger(spHighlightQ !== '' || notifTrigger > 0 ? (notifTrigger || Date.now()) : 0);
      setReloadNonce((n) => n + 1);
    }
  }, [searchParams, location.key, location.search, location.state]);

  useEffect(() => {
    if (!highlightQ || !highlightTrigger || loading || !rows.length) return;
    if (scrolledTriggerRef.current === highlightTrigger) return;
    const t = window.setTimeout(() => {
      const el = document.querySelector('[data-notif-log-match="1"]');
      if (el) {
        scrolledTriggerRef.current = highlightTrigger;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }, 60);
    return () => window.clearTimeout(t);
  }, [highlightQ, highlightTrigger, loading, rows]);

  const sources = [
    { key: 'activity', label: 'Activity Trail', icon: Activity, show: canViewSensitive },
    { key: 'sensitive', label: 'Card Access', icon: ShieldAlert, show: canViewSensitive },
    { key: 'payment_charges', label: 'Payment Charges', icon: CreditCard, show: canViewSensitive },
    { key: 'aging', label: 'Aging Audits', icon: CalendarCheck, show: true },
    { key: 'main_tracker', label: 'Main Tracker', icon: Kanban, show: true },
    { key: 'process_tracker', label: 'Process Tracker', icon: Repeat, show: true },
  ].filter((s) => s.show);

  const meta = SOURCE_META[source] || SOURCE_META.activity;
  const securitySupported = Object.prototype.hasOwnProperty.call(meta.chips, 'security');
  const failedSupported = Object.prototype.hasOwnProperty.call(meta.chips, 'failed');
  const hasActiveFilter = Boolean(q.trim() || category !== '' || startDate !== '' || endDate !== '');

  const today = getEasternTodayYmd();
  const weekStart = shiftYmd(today, -6);
  const monthStart = `${today.slice(0, 8)}01`;
  let activePreset: DatePresetKey = '';
  if (startDate === '' && endDate === '') activePreset = 'all';
  else if (startDate === today && endDate === today) activePreset = 'today';
  else if (startDate === weekStart && endDate === today) activePreset = '7d';
  else if (startDate === monthStart && endDate === today) activePreset = 'month';

  const applyPreset = (preset: 'all' | 'today' | '7d' | 'month') => {
    setPage(1);
    if (preset === 'all') {
      setStartDate('');
      setEndDate('');
    } else if (preset === 'today') {
      setStartDate(today);
      setEndDate(today);
    } else if (preset === '7d') {
      setStartDate(weekStart);
      setEndDate(today);
    } else if (preset === 'month') {
      setStartDate(monthStart);
      setEndDate(today);
    }
  };

  const handleSourceChange = (nextSource: string) => {
    const nextMeta = SOURCE_META[nextSource] || SOURCE_META.activity;
    setPage(1);
    setSource(nextSource);
    setExpandedRows({});
    if (category !== '' && !Object.prototype.hasOwnProperty.call(nextMeta.chips, category)) {
      setCategory('');
    }
  };

  const handleClearFilters = () => {
    setPage(1);
    setQ('');
    setCategory('');
    setStartDate('');
    setEndDate('');
  };

  const handleCopyDetail = async () => {
    if (!detailRow) return;
    const rowMeta = SOURCE_META[detailRow.source || source] || SOURCE_META.activity;
    const fullDesc = detailRow.raw_description || decodeHtmlText(detailRow.description || '');
    const [, fallbackLabel] = classifyFallback(fullDesc);
    const catLabel = detailRow.category_label || detailRow.log_type || fallbackLabel;
    const detailText = [
      `[${detailRow.date || ''} ET]`,
      `Source: ${rowMeta.pill}`,
      `Type: ${catLabel}`,
      detailRow.actor ? `Actor: ${detailRow.actor}` : '',
      `Description: ${fullDesc}`,
    ]
      .filter(Boolean)
      .join('\n');

    try {
      await navigator.clipboard.writeText(detailText);
      setCopiedDetail(true);
      window.setTimeout(() => setCopiedDetail(false), 1500);
    } catch {
      notify('Unable to copy to clipboard.', 'error');
    }
  };

  const countPillText = loading && !rows.length
    ? 'Loading...'
    : total < recordsTotal
      ? `${total.toLocaleString()} of ${recordsTotal.toLocaleString()} logs`
      : `${recordsTotal.toLocaleString()} ${recordsTotal === 1 ? 'log' : 'logs'}`;

  const chipCounts = summary?.counts || {};

  const detailMeta = detailRow?.meta || {};
  const detailSourceMeta = detailRow ? SOURCE_META[detailRow.source || source] || SOURCE_META.activity : meta;
  const detailFullDesc = detailRow ? detailRow.raw_description || decodeHtmlText(detailRow.description || '') : '';
  const [detailFallbackKey, detailFallbackLabel] = classifyFallback(detailFullDesc);
  const detailCatKey = detailRow?.category || detailFallbackKey;
  const detailCatLabel = detailRow?.category_label || detailRow?.log_type || detailFallbackLabel;

  const detailGridItems = detailRow
    ? [
      { label: 'Entry ID', value: detailRow.id ? `#${detailRow.id}` : '' },
      { label: 'Actor / User', value: detailMeta.actor || detailMeta.user_email || detailRow.actor || '' },
      { label: 'Role', value: detailMeta.actor_role || detailMeta.user_role || '' },
      { label: 'Action', value: detailMeta.action || detailRow.log_type || '' },
      { label: 'Pharmacy / Customer', value: detailMeta.pharmacy || detailMeta.customer || '' },
      { label: 'Invoice #', value: detailMeta.invoice || '' },
      { label: 'Record', value: detailMeta.record_id || detailMeta.target || detailMeta.reference || '' },
      { label: 'Period', value: detailMeta.period || '' },
      { label: 'IP Address', value: detailMeta.ip_address || '' },
      { label: 'Device', value: detailMeta.device || '' },
      { label: 'Reason / Status', value: detailMeta.reason || detailMeta.status || '' },
    ].filter((item) => String(item.value || '').trim() !== '')
    : [];

  return (
    <div className="cust-page log-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <h1 className="cust-title">System &amp; Security Audit Logs</h1>
            <p className="cust-subtitle">
              Audit trail of user activity, security events, and tracker changes
              <span className="log-tz-pill">US Eastern Time (ET)</span>
            </p>
          </div>

          <div className="cust-header__actions">
            <button
              type="button"
              onClick={loadLogs}
              disabled={loading}
              className="cust-btn cust-btn--secondary"
              title="Reload current logs"
            >
              <RefreshCw className={loading ? 'animate-spin' : undefined} />
              <span>Refresh</span>
            </button>
            <a
              href={logsService.exportCsvUrl({ source, category, q, startDate, endDate })}
              className="cust-btn cust-btn--export"
              title="Export matching logs to CSV"
            >
              <FileSpreadsheet />
              <span>Export CSV</span>
            </a>
          </div>
        </header>

        {/* Summary KPI Strip */}
        <section className="log-kpi-grid" aria-label="Log activity summary">
          <article className="log-kpi-card log-kpi-card--total">
            <div className="log-kpi-top">
              <span className="log-kpi-label">Matching entries</span>
              <span className="log-kpi-icon log-kpi-icon--indigo" aria-hidden="true">
                <List />
              </span>
            </div>
            <p className="log-kpi-val">{Number(summary?.total ?? total ?? 0).toLocaleString()}</p>
            <p className="log-kpi-sub">Within active search &amp; dates</p>
          </article>

          <button
            type="button"
            disabled={!securitySupported}
            onClick={() => {
              if (!securitySupported) return;
              setPage(1);
              setCategory(category === 'security' ? '' : 'security');
            }}
            className={`log-kpi-card log-kpi-card--security log-kpi-card--btn${securitySupported && category === 'security' ? ' is-active' : ''}`}
            title="Filter by Security / Auth events"
          >
            <div className="log-kpi-top">
              <span className="log-kpi-label">{meta.securityLabel}</span>
              <span className="log-kpi-icon log-kpi-icon--violet" aria-hidden="true">
                <ShieldCheck />
              </span>
            </div>
            <p className="log-kpi-val">{Number(summary?.security ?? 0).toLocaleString()}</p>
            <p className="log-kpi-sub">{meta.securitySub}</p>
          </button>

          <article className="log-kpi-card log-kpi-card--changes">
            <div className="log-kpi-top">
              <span className="log-kpi-label">Record changes</span>
              <span className="log-kpi-icon log-kpi-icon--teal" aria-hidden="true">
                <SquarePen />
              </span>
            </div>
            <p className="log-kpi-val">{Number(summary?.changes ?? 0).toLocaleString()}</p>
            <p className="log-kpi-sub">Added, updated &amp; deleted</p>
          </article>

          <button
            type="button"
            disabled={!failedSupported}
            onClick={() => {
              if (!failedSupported) return;
              setPage(1);
              setCategory(category === 'failed' ? '' : 'failed');
            }}
            className={`log-kpi-card log-kpi-card--failed log-kpi-card--btn${failedSupported && category === 'failed' ? ' is-active' : ''}`}
            title="Filter by failed attempts and alerts"
          >
            <div className="log-kpi-top">
              <span className="log-kpi-label">Alerts &amp; failures</span>
              <span className="log-kpi-icon log-kpi-icon--rose" aria-hidden="true">
                <AlertTriangle />
              </span>
            </div>
            <p className="log-kpi-val">{Number(summary?.failed ?? 0).toLocaleString()}</p>
            <p className="log-kpi-sub">{meta.failedSub}</p>
          </button>
        </section>

        <section className="cust-card" aria-labelledby="logDirectoryTitle">
          {/* Audit Source Tabs */}
          <div className="log-sources" role="tablist" aria-label="Audit log sources">
            {sources.map((s) => {
              const Icon = s.icon;
              const isActive = source === s.key;
              return (
                <button
                  key={s.key}
                  type="button"
                  role="tab"
                  aria-selected={isActive}
                  onClick={() => handleSourceChange(s.key)}
                  className={`log-source-tab${isActive ? ' is-active' : ''}`}
                >
                  <Icon aria-hidden="true" />
                  <span>{s.label}</span>
                </button>
              );
            })}
          </div>

          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon" aria-hidden="true">
                <Activity />
              </span>
              <div className="min-w-0">
                <h2 id="logDirectoryTitle" className="cust-card-title">{meta.title}</h2>
                <p className="cust-card-sub">{meta.subtitle}</p>
              </div>
              <span className="cust-count-pill">{countPillText}</span>
              {highlightQ && (
                <span className="cust-notif-focus-pill">
                  <span>Highlighted: {highlightQ}</span>
                  <button
                    type="button"
                    onClick={() => setHighlightQ('')}
                    aria-label="Clear highlight"
                    title="Clear highlight"
                  >
                    <X className="w-3 h-3" />
                  </button>
                </span>
              )}
            </div>

            <div className="cust-card-head__right">
              {hasActiveFilter && (
                <button type="button" onClick={handleClearFilters} className="cust-btn cust-btn--ghost">
                  <XCircle aria-hidden="true" />
                  <span>Clear filters</span>
                </button>
              )}
              <label className="cust-search log-search-field">
                <Search aria-hidden="true" />
                <input
                  type="search"
                  value={q}
                  onChange={(e) => {
                    setPage(1);
                    setQ(e.target.value);
                  }}
                  placeholder="Search logs, user, invoice..."
                  aria-label="Search logs"
                  className="cust-input"
                />
              </label>
            </div>
          </div>

          {/* Category Chips & Date Range Bar */}
          <div className="log-toolbar">
            <div className="log-chips" role="group" aria-label="Filter by activity type">
              {CATEGORY_ORDER.filter((catKey) => Object.prototype.hasOwnProperty.call(meta.chips, catKey)).map((catKey) => {
                const countVal = Number(chipCounts[catKey === '' ? 'all' : catKey] ?? 0).toLocaleString();
                const isActive = category === catKey;
                return (
                  <button
                    key={catKey || 'all'}
                    type="button"
                    data-category={catKey}
                    onClick={() => {
                      setPage(1);
                      setCategory(catKey);
                    }}
                    className={`log-chip${isActive ? ' is-active' : ''}`}
                  >
                    <span className="log-chip__label">{meta.chips[catKey]}</span>
                    <span className="log-chip__count">{countVal}</span>
                  </button>
                );
              })}
            </div>

            <DatePresetFilter
              startDate={startDate}
              endDate={endDate}
              activePreset={activePreset}
              onApplyPreset={applyPreset}
              onStartDateChange={(val) => {
                setPage(1);
                setStartDate(val);
              }}
              onEndDateChange={(val) => {
                setPage(1);
                setEndDate(val);
              }}
              ariaLabel="Filter logs by Eastern Time date range"
            />
          </div>

          {errorMsg && (
            <div className="cust-error-banner" role="alert">
              {errorMsg}
            </div>
          )}

          {/* Table */}
          <div className="cust-table-scroll">
            <table className="cust-table log-table">
              <thead>
                <tr className="cust-col-row">
                  <th scope="col">Date &amp; time</th>
                  <th scope="col">Type</th>
                  <th scope="col">Description &amp; context</th>
                  <th scope="col" className="cust-center">Inspect</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  Array.from({ length: 6 }).map((_, idx) => (
                    <tr key={`skel-${idx}`}>
                      <td><span className="cust-skel-bar" style={{ width: '110px' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '90px' }} /></td>
                      <td><span className="cust-skel-bar" style={{ width: '85%' }} /></td>
                      <td className="cust-center"><span className="cust-skel-bar" style={{ width: '32px', margin: '0 auto' }} /></td>
                    </tr>
                  ))
                ) : !rows.length ? (
                  <tr>
                    <td colSpan={4} className="cust-empty-cell">
                      <div className="cust-empty-box">No matching log entries found.</div>
                    </td>
                  </tr>
                ) : (
                  rows.map((r, i) => {
                    const rowKey = `${r.id ?? 'row'}-${i}`;
                    const { day, time } = splitDateCell(r);
                    const fullDesc = r.raw_description || decodeHtmlText(r.description || '');
                    const [fallbackKey, fallbackLabel] = classifyFallback(fullDesc);
                    const catKey = r.category || fallbackKey;
                    const catLabel = r.category_label || r.log_type || fallbackLabel;
                    const isLong = fullDesc.length > CLAMP_AT;
                    const isExpanded = Boolean(expandedRows[rowKey]);
                    const rowMeta = r.meta || {};
                    const pharm = rowMeta.pharmacy || rowMeta.customer;
                    const hqLower = highlightQ.trim().toLowerCase();
                    const isHighlighted = Boolean(
                      hqLower &&
                        `${fullDesc} ${r.actor || ''} ${catLabel}`.toLowerCase().includes(hqLower)
                    );

                    return (
                      <tr
                        key={rowKey}
                        data-notif-log-match={isHighlighted ? '1' : undefined}
                        className={isHighlighted ? 'cust-row--notif-highlight' : undefined}
                      >
                        <td>
                          <div className="log-date">
                            <span className="log-date__day">{day}</span>
                            {time && <span className="log-date__time">{time}</span>}
                          </div>
                        </td>
                        <td>
                          <span className={`log-type-pill log-type-pill--${catKey}`}>{catLabel}</span>
                        </td>
                        <td>
                          <div className={`log-desc${isLong && !isExpanded ? ' is-clamped' : ''}`}>
                            {fullDesc || <span className="cust-empty-dash">—</span>}
                          </div>
                          {isLong && (
                            <button
                              type="button"
                              onClick={() => setExpandedRows((prev) => ({ ...prev, [rowKey]: !prev[rowKey] }))}
                              className="log-more"
                            >
                              {isExpanded ? 'Show less' : 'Show more'}
                            </button>
                          )}
                          {(r.actor || pharm || rowMeta.invoice || rowMeta.period || rowMeta.ip_address || rowMeta.reason) && (
                            <div className="log-meta-row">
                              {r.actor && (
                                <span className="log-meta-chip">
                                  <User aria-hidden="true" />
                                  {r.actor}
                                </span>
                              )}
                              {pharm && (
                                <span className="log-meta-chip">
                                  <Building2 aria-hidden="true" />
                                  {pharm}
                                </span>
                              )}
                              {rowMeta.invoice && (
                                <span className="log-meta-chip log-meta-chip--muted">
                                  <Receipt aria-hidden="true" />
                                  {rowMeta.invoice}
                                </span>
                              )}
                              {rowMeta.period && (
                                <span className="log-meta-chip log-meta-chip--muted">
                                  <Calendar aria-hidden="true" />
                                  {rowMeta.period}
                                </span>
                              )}
                              {rowMeta.ip_address && (
                                <span className="log-meta-chip log-meta-chip--muted">
                                  <Globe aria-hidden="true" />
                                  {rowMeta.ip_address}
                                </span>
                              )}
                              {rowMeta.reason && (
                                <span className="log-meta-chip log-meta-chip--muted">
                                  <MessageSquareText aria-hidden="true" />
                                  Reason: {rowMeta.reason}
                                </span>
                              )}
                            </div>
                          )}
                        </td>
                        <td className="cust-center">
                          <button
                            type="button"
                            onClick={() => {
                              setCopiedDetail(false);
                              setDetailRow(r);
                            }}
                            className="cust-icon-btn"
                            title="View full details"
                            aria-label="View log details"
                          >
                            <Eye />
                          </button>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>

          <Pagination page={page} limit={limit} total={total} onPageChange={setPage} />
        </section>
      </div>

      {/* Log Entry Detail Modal */}
      <Modal
        open={Boolean(detailRow)}
        onClose={() => setDetailRow(null)}
        title="Log Entry Details"
        subtitle="Audit record metadata"
        size="lg"
        icon={<FileText />}
        tone="indigo"
        footer={
          <>
            <button type="button" onClick={handleCopyDetail} className="cust-btn cust-btn--secondary">
              {copiedDetail ? <Check /> : <Copy />}
              <span>{copiedDetail ? 'Copied!' : 'Copy Entry'}</span>
            </button>
            <button type="button" onClick={() => setDetailRow(null)} className="cust-btn cust-btn--primary">
              Close
            </button>
          </>
        }
      >
        {detailRow && (
          <div>
            <div className="log-detail-top">
              <span className={`log-type-pill log-type-pill--${detailCatKey}`}>{detailCatLabel}</span>
              <span className="log-source-pill">{detailSourceMeta.pill}</span>
              <span className="log-detail-time">
                {detailRow.date || ''}
                {detailRow.date_iso ? ` (${detailRow.date_iso} ET)` : ''}
              </span>
            </div>

            {detailGridItems.length > 0 && (
              <div className="log-detail-grid">
                {detailGridItems.map((item) => (
                  <div key={item.label} className="log-detail-item">
                    <span className="log-detail-item__label">{item.label}</span>
                    <span className="log-detail-item__val">{item.value}</span>
                  </div>
                ))}
              </div>
            )}

            {(detailMeta.old_value || detailMeta.new_value) && (
              <div className="log-detail-diff">
                <div>
                  <span className="log-detail-diff__label">Previous Value</span>
                  <pre className="log-detail-diff__val">{detailMeta.old_value || '—'}</pre>
                </div>
                <div className="log-detail-diff__arrow" aria-hidden="true">
                  <ArrowRight className="w-4 h-4" />
                </div>
                <div>
                  <span className="log-detail-diff__label">New Value</span>
                  <pre className="log-detail-diff__val">{detailMeta.new_value || '—'}</pre>
                </div>
              </div>
            )}

            <div className="log-detail-message-wrap">
              <span className="log-detail-message-label">Full Description</span>
              <div className="log-detail-message">{detailFullDesc || '—'}</div>
            </div>
          </div>
        )}
      </Modal>
    </div>
  );
};
