import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  AlertTriangle,
  Banknote,
  Building2,
  Calendar,
  CalendarClock,
  CalendarRange,
  CheckCircle2,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  ChevronUp,
  ChevronsUpDown,
  Eye,
  FileDown,
  FileSpreadsheet,
  FileText,
  Lock,
  Receipt,
  Search,
  Table2,
  Unlock,
  Wallet,
} from 'lucide-react';
import { agingService } from '../../services';
import { currentMonthYm, fmtMoney } from '../../lib/format';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { useToast } from '../../context/ToastContext';
import { AppHeaderSlot } from '../../components';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';
import './aging.css';

type QuickFilter = 'all' | 'nonzero_due' | 'nonzero_balance' | 'multi_bucket' | 'with_cm';
type DetailTab = 'invoices' | 'future' | 'payments' | 'credit_memos';

const MONTH_OPTIONS = [
  { value: '01', label: 'January', short: 'JAN' },
  { value: '02', label: 'February', short: 'FEB' },
  { value: '03', label: 'March', short: 'MAR' },
  { value: '04', label: 'April', short: 'APR' },
  { value: '05', label: 'May', short: 'MAY' },
  { value: '06', label: 'June', short: 'JUN' },
  { value: '07', label: 'July', short: 'JUL' },
  { value: '08', label: 'August', short: 'AUG' },
  { value: '09', label: 'September', short: 'SEP' },
  { value: '10', label: 'October', short: 'OCT' },
  { value: '11', label: 'November', short: 'NOV' },
  { value: '12', label: 'December', short: 'DEC' },
];

const BUCKET_KEYS = ['current', '1_10', '11_30', '31_60', '61_90', '90_plus'] as const;

function shiftMonth(ym: string, delta: number): string {
  const parts = String(ym || currentMonthYm()).split('-');
  let y = parseInt(parts[0], 10) || new Date().getFullYear();
  let m = (parseInt(parts[1], 10) || 1) + delta;
  while (m > 12) {
    m -= 12;
    y += 1;
  }
  while (m < 1) {
    m += 12;
    y -= 1;
  }
  return `${y}-${String(m).padStart(2, '0')}`;
}

function isMultiBucketRow(r: any): boolean {
  if (typeof r?.has_multi_buckets === 'boolean') return r.has_multi_buckets;
  let nonZero = 0;
  for (const key of BUCKET_KEYS) {
    if (Math.abs(Number(r?.[key] || 0)) >= 0.005) nonZero += 1;
  }
  return nonZero > 1;
}

function getRowStatus(r: any): string {
  const bal = Number(r?.balance || 0);
  const due = Number(r?.total_due || 0);
  const overdue = Number(r?.['31_60'] || 0) + Number(r?.['61_90'] || 0) + Number(r?.['90_plus'] || 0);
  if (bal < -0.004) return 'CREDIT';
  if (due > 0.004 && bal <= 0.004) return 'PAID';
  if (bal > 0.004 && overdue > 0.004) return 'PAST DUE';
  if (bal > 0.004) return 'OPEN';
  return 'N/A';
}

export const AgingReportPage: React.FC = () => {
  const { notify } = useToast();
  const { settings: siteCompany } = useCompanySettings();
  const companyNameDisplay = (siteCompany.company_name || 'Medical General Products, LLC').trim();
  const agingTitlePrefix = /medical general/i.test(companyNameDisplay) ? 'MGP' : companyNameDisplay;
  const agingSummaryHeader = companyNameDisplay.toUpperCase();
  const [month, setMonth] = useState(currentMonthYm());
  const [search, setSearch] = useState('');
  const [onlyNeedsReview, setOnlyNeedsReview] = useState(false);
  const [quickFilter, setQuickFilter] = useState<QuickFilter>('nonzero_balance');
  const [sortCol, setSortCol] = useState<string>('pharmacy_name');
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>('asc');

  const [report, setReport] = useState<any>(null);
  const [loading, setLoading] = useState(true);

  const [detailPharmacy, setDetailPharmacy] = useState<any>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [detailTab, setDetailTab] = useState<DetailTab>('invoices');

  const [closeOpen, setCloseOpen] = useState(false);
  const [reopenOpen, setReopenOpen] = useState(false);
  const [universalPwd, setUniversalPwd] = useState('');
  const [busyPeriod, setBusyPeriod] = useState(false);

  const [overrideModal, setOverrideModal] = useState<{ open: boolean; trackerId: number; invNo: string; due: string }>({
    open: false,
    trackerId: 0,
    invNo: '',
    due: '',
  });
  const [overrideReason, setOverrideReason] = useState('');

  const [reviewModalOpen, setReviewModalOpen] = useState(false);
  const [termsEdit, setTermsEdit] = useState<{ customerId: number; name: string; label: string; days: string; reason: string } | null>(null);
  const [revEdit, setRevEdit] = useState<{ trackerId: number; customerId: number; accountName: string; invNo: string; date: string; amount: string } | null>(null);

  const loadReport = useCallback(async () => {
    setLoading(true);
    try {
      const res = await agingService.fetchReport(month);
      if (res?.success) {
        setReport(res);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load Aging Report.', 'error');
    } finally {
      setLoading(false);
    }
  }, [month, notify]);

  useEffect(() => {
    loadReport();
  }, [loadReport]);

  const openPharmacy = async (pharmacyKey: string) => {
    setDetailLoading(true);
    setDetailPharmacy(null);
    setDetailTab('invoices');
    try {
      const res = await agingService.fetchPharmacyDetails(month, pharmacyKey);
      if (res?.success && res.pharmacy) {
        setDetailPharmacy(res.pharmacy);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load pharmacy breakdown.', 'error');
    } finally {
      setDetailLoading(false);
    }
  };

  const handleCloseMonth = async () => {
    setBusyPeriod(true);
    try {
      const res = await agingService.closeMonth(month);
      if (res?.success) {
        notify(res.message || 'Month closed.', 'success');
        setCloseOpen(false);
        loadReport();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to close period.', 'error');
    } finally {
      setBusyPeriod(false);
    }
  };

  const handleReopenMonth = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusyPeriod(true);
    try {
      const res = await agingService.reopenMonth(month, universalPwd);
      if (res?.success) {
        notify(res.message || 'Month reopened.', 'success');
        setReopenOpen(false);
        setUniversalPwd('');
        loadReport();
      }
    } catch (err: any) {
      notify(err?.message || 'Incorrect Universal Password.', 'error');
    } finally {
      setBusyPeriod(false);
    }
  };

  const handleOverrideDue = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusyPeriod(true);
    try {
      const res = await agingService.overrideDueDate(overrideModal.trackerId, overrideModal.due, overrideReason);
      if (res?.success) {
        notify(res.message || 'Due date overridden.', 'success');
        setOverrideModal({ open: false, trackerId: 0, invNo: '', due: '' });
        if (detailPharmacy) openPharmacy(detailPharmacy.pharmacy_key);
        loadReport();
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to update due date.', 'error');
    } finally {
      setBusyPeriod(false);
    }
  };

  const isClosed = report?.period?.status === 'closed';
  const perms = report?.permissions || {};
  const reviewCount = report?.needs_review?.total_attention_count || report?.needs_review?.count || 0;
  const allRows: any[] = report?.rows || [];

  const quickCounts = useMemo(() => {
    let nonzeroDue = 0;
    let nonzeroBalance = 0;
    let multiBucket = 0;
    let withCm = 0;
    for (const r of allRows) {
      if (Number(r.total_due || 0) > 0) nonzeroDue += 1;
      if (Number(r.balance || 0) > 0.004) nonzeroBalance += 1;
      if (isMultiBucketRow(r)) multiBucket += 1;
      if (Number(r.credit_memo_count || 0) > 0) withCm += 1;
    }
    return {
      all: allRows.length,
      nonzero_due: nonzeroDue,
      nonzero_balance: nonzeroBalance,
      multi_bucket: multiBucket,
      with_cm: withCm,
    };
  }, [allRows]);

  const rows: any[] = useMemo(() => {
    const q = search.trim().toLowerCase();
    const filtered = allRows.filter((r: any) => {
      if (onlyNeedsReview && Number(r.terms_is_set === false ? 1 : 0) === 0 && !r.needs_review_count) return false;
      if (q && !String(r.pharmacy_name || '').toLowerCase().includes(q)) return false;
      if (quickFilter === 'nonzero_due' && Number(r.total_due || 0) <= 0) return false;
      if (quickFilter === 'nonzero_balance' && Number(r.balance || 0) <= 0.004) return false;
      if (quickFilter === 'multi_bucket' && !isMultiBucketRow(r)) return false;
      if (quickFilter === 'with_cm' && Number(r.credit_memo_count || 0) <= 0) return false;
      return true;
    });

    const dir = sortDir === 'desc' ? -1 : 1;
    return [...filtered].sort((a, b) => {
      if (sortCol === 'pharmacy_name') {
        return dir * String(a.pharmacy_name || '').localeCompare(String(b.pharmacy_name || ''));
      }
      const va = Number(a[sortCol] || 0);
      const vb = Number(b[sortCol] || 0);
      if (va !== vb) return dir * (va - vb);
      return String(a.pharmacy_name || '').localeCompare(String(b.pharmacy_name || ''));
    });
  }, [allRows, onlyNeedsReview, search, quickFilter, sortCol, sortDir]);

  const hasActiveFilters =
    search.trim() !== '' ||
    onlyNeedsReview ||
    quickFilter !== 'all' ||
    sortCol !== 'pharmacy_name' ||
    sortDir !== 'asc';

  const toggleSort = (col: string) => {
    if (sortCol === col) {
      setSortDir((d) => (d === 'asc' ? 'desc' : 'asc'));
    } else {
      setSortCol(col);
      setSortDir(col === 'pharmacy_name' ? 'asc' : 'desc');
    }
  };

  const renderSortIcon = (col: string) => {
    if (sortCol !== col) return <ChevronsUpDown aria-hidden="true" />;
    return sortDir === 'asc' ? <ChevronUp aria-hidden="true" /> : <ChevronDown aria-hidden="true" />;
  };

  const visibleTotals = useMemo(() => {
    if (!hasActiveFilters && report?.grand_totals && (!allRows.length || rows.length === allRows.length)) {
      const gt = report.grand_totals;
      const cur = Number(gt.current || 0);
      const d110 = Number(gt['1_10'] || 0);
      const d1130 = Number(gt['11_30'] || 0);
      const d3160 = Number(gt['31_60'] || 0);
      const d6190 = Number(gt['61_90'] || 0);
      const d90p = Number(gt['90_plus'] || 0);
      const due = Number(gt.total_due ?? cur + d110 + d1130 + d3160 + d6190 + d90p);
      const col = Number(gt.collected || 0);
      return {
        current: cur,
        '1_10': d110,
        '11_30': d1130,
        '31_60': d3160,
        '61_90': d6190,
        '90_plus': d90p,
        total_due: due,
        collected: col,
        balance: Number(gt.balance ?? due - col),
      };
    }

    const acc = {
      current: 0,
      '1_10': 0,
      '11_30': 0,
      '31_60': 0,
      '61_90': 0,
      '90_plus': 0,
      total_due: 0,
      collected: 0,
      balance: 0,
    };
    for (const r of rows) {
      acc.current += Number(r.current || 0);
      acc['1_10'] += Number(r['1_10'] || 0);
      acc['11_30'] += Number(r['11_30'] || 0);
      acc['31_60'] += Number(r['31_60'] || 0);
      acc['61_90'] += Number(r['61_90'] || 0);
      acc['90_plus'] += Number(r['90_plus'] || 0);
      acc.total_due += Number(r.total_due || 0);
      acc.collected += Number(r.collected || 0);
    }
    acc.balance = acc.total_due - acc.collected;
    return acc;
  }, [hasActiveFilters, report?.grand_totals, allRows.length, rows]);

  const [selYearStr, selMonthStr] = (month || currentMonthYm()).split('-');
  const selYear = parseInt(selYearStr, 10) || new Date().getFullYear();
  const selMonth = selMonthStr || '01';
  const monthShort = MONTH_OPTIONS.find((m) => m.value === selMonth)?.short || '--';

  const yearOptions = useMemo(() => {
    const minYear = Math.min(2023, selYear - 1);
    const maxYear = Math.max(2028, selYear + 2);
    const list: number[] = [];
    for (let y = maxYear; y >= minYear; y -= 1) list.push(y);
    return list;
  }, [selYear]);

  // Summary Report breakdown derived from visible totals
  const sumCurrent = visibleTotals.current;
  const sum1To30 = visibleTotals['1_10'] + visibleTotals['11_30'];
  const sum30Plus = visibleTotals['31_60'] + visibleTotals['61_90'] + visibleTotals['90_plus'];
  const sumTotalAr = sumCurrent + sum1To30 + sum30Plus;
  const sumCollections = visibleTotals.collected;
  const sumCollectionPct = sumTotalAr > 0.004 ? (sumCollections / sumTotalAr) * 100 : 0;
  const sumArBalance = sumTotalAr - sumCollections;

  const countPillText =
    rows.length < allRows.length
      ? `${rows.length.toLocaleString()} of ${allRows.length.toLocaleString()} pharmacies`
      : `${allRows.length.toLocaleString()} ${allRows.length === 1 ? 'pharmacy' : 'pharmacies'}`;

  const closedTitleInfo = [
    report?.period?.closed_at ? String(report.period.closed_at).slice(0, 10) : '',
    report?.period?.closed_by ? `by ${report.period.closed_by}` : '',
  ]
    .filter(Boolean)
    .join(', ');

  const detailCmCount = Number(detailPharmacy?.credit_memo_count || 0);
  const detailCmTotal = Number(detailPharmacy?.credit_memo_total || 0);
  const detailNetAfterCm =
    detailPharmacy?.net_balance_after_cm != null
      ? Number(detailPharmacy.net_balance_after_cm)
      : Number(detailPharmacy?.balance || 0) - detailCmTotal;
  const hasExtraDetailTabs = Boolean(
    detailPharmacy &&
    (Array.isArray(detailPharmacy.future_invoices) ||
      Array.isArray(detailPharmacy.payments) ||
      Array.isArray(detailPharmacy.credit_memos))
  );

  const renderHeaderActions = (compact: boolean) => {
    const smClass = compact ? 'cust-btn--sm' : '';
    return (
      <>
        <button
          type="button"
          onClick={() => setReviewModalOpen(true)}
          className={`cust-btn cust-btn--review ${smClass} ${onlyNeedsReview ? 'ar-btn--review-active' : ''}`}
          title="Review excluded invoices, unapplied payments, and missing customer terms"
        >
          <AlertTriangle />
          <span>Needs Review</span>
          <span className="ar-pill-badge">{reviewCount.toLocaleString()}</span>
        </button>

        <a
          href={agingService.exportCsvUrl(month)}
          className={`cust-btn cust-btn--export ${smClass}`}
        >
          <FileSpreadsheet />
          <span>Export Excel / CSV</span>
        </a>
      </>
    );
  };

  const renderPeriodControls = () => (
    <div className="ar-period-controls">
      <span className="ar-period-label">Report Period:</span>
      <button
        type="button"
        onClick={() => setMonth((prev) => shiftMonth(prev, -1))}
        className="cust-btn cust-btn--secondary cust-btn--sm"
        title="Previous Month"
        aria-label="Previous Month"
      >
        <ChevronLeft />
      </button>

      <select
        value={selMonth}
        onChange={(e) => setMonth(`${selYear}-${e.target.value}`)}
        className="ar-select"
        aria-label="Select Month"
      >
        {MONTH_OPTIONS.map((m) => (
          <option key={m.value} value={m.value}>
            {m.label}
          </option>
        ))}
      </select>

      <select
        value={String(selYear)}
        onChange={(e) => setMonth(`${e.target.value}-${selMonth}`)}
        className="ar-select"
        aria-label="Select Year"
      >
        {yearOptions.map((y) => (
          <option key={y} value={String(y)}>
            {y}
          </option>
        ))}
      </select>

      <button
        type="button"
        onClick={() => setMonth((prev) => shiftMonth(prev, 1))}
        className="cust-btn cust-btn--secondary cust-btn--sm"
        title="Next Month"
        aria-label="Next Month"
      >
        <ChevronRight />
      </button>
    </div>
  );

  const renderPeriodMeta = () => (
    <div className="ar-period-meta">
      <span
        className={`ar-status-pill ${isClosed ? 'ar-status-pill--closed' : 'ar-status-pill--open'}`}
        title={isClosed && closedTitleInfo ? `Closed (${closedTitleInfo})` : undefined}
      >
        {isClosed ? <Lock /> : <Unlock />}
        <span>{isClosed ? 'Closed & Frozen' : 'Open Period'}</span>
      </span>

      <span className="ar-asof-pill">
        <Calendar />
        <span>
          As of {report?.as_of_date || '--'} ({report?.timezone || 'America/New_York'})
        </span>
      </span>

      {!isClosed && perms.can_close_month && (
        <button
          type="button"
          disabled={busyPeriod}
          onClick={() => setCloseOpen(true)}
          className="cust-btn cust-btn--sm ar-btn--dark"
        >
          <Lock />
          <span>Close Month</span>
        </button>
      )}

      {isClosed && perms.can_reopen_month && (
        <button
          type="button"
          onClick={() => setReopenOpen(true)}
          className="cust-btn cust-btn--danger cust-btn--sm"
        >
          <Unlock />
          <span>Reopen Month</span>
        </button>
      )}
    </div>
  );

  return (
    <div className="cust-page ar-page">
      <AppHeaderSlot>
        <div className="cust-scope ar-page ar-header-topbar-wrap flex items-center">
          <div className="ar-topbar">
            <div className="ar-topbar__left erp-scroll-thin" aria-label="Monthly Period Switcher">
              <div className="ar-topbar__period">
                {renderPeriodControls()}
              </div>
            </div>
          </div>
        </div>
      </AppHeaderSlot>

      <div className="cust-inner">
        {/* Header */}
        <header className="ar-header">
          <div className="ar-header__titles">
            <div className="ar-kicker cust-allow-upper">AGING REPORT</div>
            <h1 className="ar-title">{agingTitlePrefix} — Accounts Receivable / Aging</h1>
            <div className="ar-month-heading">
              <span className="cust-count-pill">{report?.month_label || month}</span>
            </div>
          </div>

          <div className="ar-header__actions">
            {renderHeaderActions(false)}
          </div>
        </header>

        {/* Period Status & Lock Bar */}
        <section className="ar-period-bar" aria-label="Period status and controls">
          {renderPeriodMeta()}
        </section>

        {/* Needs Review Exclusion Banner */}
        {reviewCount > 0 && (
          <div className="ar-review-banner" role="status">
            <div className="ar-review-banner__left">
              <span className="ar-review-banner__icon" aria-hidden="true">
                <AlertTriangle />
              </span>
              <div>
                <div className="ar-review-banner__title">
                  {reviewCount.toLocaleString()} unreadable/flagged {reviewCount === 1 ? 'invoice' : 'invoices'}
                  {report?.needs_review?.total_amount
                    ? ` totaling ${fmtMoney(report.needs_review.total_amount)}`
                    : ''}{' '}
                  (excluded from aging)
                </div>
                <div className="ar-review-banner__sub">
                  These items are excluded from the aging buckets until reviewed.
                  {typeof report?.needs_review?.terms_not_set_count === 'number' &&
                    report.needs_review.terms_not_set_count > 0
                    ? ` Also ${report.needs_review.terms_not_set_count.toLocaleString()} active customer(s) currently without payment terms.`
                    : ''}
                </div>
              </div>
            </div>
            <button
              type="button"
              onClick={() => setReviewModalOpen(true)}
              className="cust-btn cust-btn--review cust-btn--sm"
            >
              <Eye />
              <span>Inspect Review Queue</span>
            </button>
          </div>
        )}

        {/* Overview Row: Summary Report + 2x2 KPI Grid */}
        <section className="ar-overview-row" aria-label="Aging Summary Report and Totals">
          <div className="ar-summary-card">
            <div className="ar-summary-card__head">
              <span className="ar-summary-card__title">
                <span className="ar-summary-icon" aria-hidden="true">
                  <Table2 />
                </span>
                <span>Summary Report</span>
                {hasActiveFilters && <span className="ar-summary-filtered-pill">Filtered</span>}
              </span>

              <div style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                <a
                  href={agingService.summaryPdfUrl(month, 'preview')}
                  target="_blank"
                  rel="noreferrer"
                  className="cust-btn cust-btn--secondary cust-btn--sm"
                  title="View Summary Report PDF"
                >
                  <FileText className="ar-pdf-icon" />
                  <span>View PDF</span>
                </a>
                <a
                  href={agingService.summaryPdfUrl(month, 'download')}
                  download={`aging_summary_report_${month}.pdf`}
                  className="cust-icon-btn cust-icon-btn--teal"
                  title="Download Summary Report PDF"
                  aria-label="Download Summary Report PDF"
                >
                  <FileDown />
                </a>
              </div>
            </div>

            <div className="ar-summary-table-wrap">
              <table className="ar-summary-table" aria-label={`${companyNameDisplay} AR Summary`}>
                <thead>
                  <tr className="ar-sum-header">
                    <th colSpan={3} className="cust-allow-upper">
                      {agingSummaryHeader}
                    </th>
                  </tr>
                  <tr className="ar-sum-subhead">
                    <th />
                    <th colSpan={2}>Amount</th>
                  </tr>
                </thead>
                <tbody>
                  <tr className="ar-sum-bucket">
                    <td>Current</td>
                    <td colSpan={2}>{fmtMoney(sumCurrent)}</td>
                  </tr>
                  <tr className="ar-sum-bucket">
                    <td>1-30</td>
                    <td colSpan={2}>{fmtMoney(sum1To30)}</td>
                  </tr>
                  <tr className="ar-sum-bucket">
                    <td>30 +</td>
                    <td colSpan={2}>{fmtMoney(sum30Plus)}</td>
                  </tr>
                  <tr className="ar-sum-total-ar">
                    <td>Total AR ({monthShort})</td>
                    <td colSpan={2}>{fmtMoney(sumTotalAr)}</td>
                  </tr>
                  <tr className="ar-sum-collections">
                    <td>Collections</td>
                    <td>{fmtMoney(sumCollections)}</td>
                    <td>{sumCollectionPct.toFixed(2)}%</td>
                  </tr>
                  <tr className="ar-sum-balance">
                    <td>AR Balance</td>
                    <td colSpan={2}>{fmtMoney(sumArBalance)}</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div className="ar-kpi-grid" aria-label="Aging summary totals">
            <div className="ar-kpi-card ar-kpi-card--pharmacies">
              <div className="ar-kpi-head">
                <span className="ar-kpi-label">Pharmacies Shown</span>
                <span className="ar-kpi-icon ar-kpi-icon--indigo" aria-hidden="true">
                  <Building2 />
                </span>
              </div>
              <span className="ar-kpi-val ar-kpi-val--blue">{rows.length.toLocaleString()}</span>
            </div>

            <div className="ar-kpi-card ar-kpi-card--due">
              <div className="ar-kpi-head">
                <span className="ar-kpi-label">Total Due</span>
                <span className="ar-kpi-icon ar-kpi-icon--blue" aria-hidden="true">
                  <Receipt />
                </span>
              </div>
              <span className="ar-kpi-val">{fmtMoney(visibleTotals.total_due)}</span>
            </div>

            <div className="ar-kpi-card ar-kpi-card--collected">
              <div className="ar-kpi-head">
                <span className="ar-kpi-label">Collected</span>
                <span className="ar-kpi-icon ar-kpi-icon--emerald" aria-hidden="true">
                  <CheckCircle2 />
                </span>
              </div>
              <span className="ar-kpi-val ar-kpi-val--green">{fmtMoney(visibleTotals.collected)}</span>
            </div>

            <div className="ar-kpi-card ar-kpi-card--balance">
              <div className="ar-kpi-head">
                <span className="ar-kpi-label">Balance</span>
                <span className="ar-kpi-icon ar-kpi-icon--rose" aria-hidden="true">
                  <Wallet />
                </span>
              </div>
              <span className="ar-kpi-val ar-kpi-val--red">{fmtMoney(visibleTotals.balance)}</span>
            </div>
          </div>
        </section>

        {/* Main Aging Schedule Card */}
        <section className="cust-card ar-card" aria-labelledby="arScheduleTitle">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon" aria-hidden="true">
                <CalendarRange />
              </span>
              <div>
                <h2 id="arScheduleTitle" className="cust-card-title">
                  Monthly Pharmacy Aging Schedule (Terms-Based)
                </h2>
              </div>
              <span className="cust-count-pill">{loading ? 'Loading...' : countPillText}</span>
            </div>

            <div className="cust-card-head__right">
              <div className="ar-legend" aria-label="Row Highlight Legend">
                <span className="ar-legend-item">
                  <span className="ar-legend-swatch ar-legend-swatch--green" /> Balance &gt; $0
                </span>
                <span className="ar-legend-item">
                  <span className="ar-legend-swatch ar-legend-swatch--yellow" /> Multiple Buckets
                </span>
              </div>
            </div>
          </div>

          <div className="cust-toolbar">
            <div className="cust-search">
              <Search />
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Search pharmacy name..."
                aria-label="Search pharmacy name"
                className="cust-input"
              />
            </div>

            <div className="ar-quick-pills" role="group" aria-label="Quick filters">
              <button
                type="button"
                onClick={() => setQuickFilter('all')}
                className={`cust-chip ${quickFilter === 'all' ? 'cust-chip--active' : ''}`}
              >
                <span>All Pharmacies</span>
                <span className="cust-chip__count">{quickCounts.all}</span>
              </button>
              <button
                type="button"
                onClick={() => setQuickFilter('nonzero_balance')}
                className={`cust-chip ${quickFilter === 'nonzero_balance' ? 'cust-chip--active' : ''}`}
              >
                <span className="cust-chip__dot" style={{ background: '#22c55e' }} />
                <span>Balance &gt; $0</span>
                <span className="cust-chip__count">{quickCounts.nonzero_balance}</span>
              </button>
              <button
                type="button"
                onClick={() => setQuickFilter('multi_bucket')}
                className={`cust-chip ${quickFilter === 'multi_bucket' ? 'cust-chip--active' : ''}`}
              >
                <span className="cust-chip__dot" style={{ background: '#eab308' }} />
                <span>Multiple Buckets</span>
                <span className="cust-chip__count">{quickCounts.multi_bucket}</span>
              </button>
              <button
                type="button"
                onClick={() => setQuickFilter('nonzero_due')}
                className={`cust-chip ${quickFilter === 'nonzero_due' ? 'cust-chip--active' : ''}`}
              >
                <span>With Invoices (&gt; $0)</span>
                <span className="cust-chip__count">{quickCounts.nonzero_due}</span>
              </button>
              {quickCounts.with_cm > 0 && (
                <button
                  type="button"
                  onClick={() => setQuickFilter('with_cm')}
                  className={`cust-chip ${quickFilter === 'with_cm' ? 'cust-chip--active' : ''}`}
                >
                  <span>With Credit Memo</span>
                  <span className="cust-chip__count">{quickCounts.with_cm}</span>
                </button>
              )}
              {(reviewCount > 0 || onlyNeedsReview) && (
                <button
                  type="button"
                  onClick={() => setOnlyNeedsReview((prev) => !prev)}
                  className={`cust-chip ${onlyNeedsReview ? 'cust-chip--active' : ''}`}
                >
                  <span className="cust-chip__dot" style={{ background: '#f59e0b' }} />
                  <span>Needs Review Only</span>
                </button>
              )}
            </div>
          </div>

          <div className="cust-table-scroll ar-table-scroll">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>
                    <button
                      type="button"
                      onClick={() => toggleSort('pharmacy_name')}
                      className={`ar-sort-btn ${sortCol === 'pharmacy_name' ? 'ar-sort-btn--active' : ''}`}
                    >
                      <span>Pharmacy</span>
                      {renderSortIcon('pharmacy_name')}
                    </button>
                  </th>
                  {[
                    { key: 'current', label: 'Current' },
                    { key: '1_10', label: '1–10' },
                    { key: '11_30', label: '11–30' },
                    { key: '31_60', label: '31–60' },
                    { key: '61_90', label: '61–90' },
                    { key: '90_plus', label: '90+' },
                    { key: 'total_due', label: 'Total Due' },
                    { key: 'collected', label: 'Collected' },
                    { key: 'balance', label: 'Balance' },
                  ].map((col) => (
                    <th key={col.key} className="cust-right">
                      <button
                        type="button"
                        onClick={() => toggleSort(col.key)}
                        className={`ar-sort-btn ${sortCol === col.key ? 'ar-sort-btn--active' : ''}`}
                      >
                        <span>{col.label}</span>
                        {renderSortIcon(col.key)}
                      </button>
                    </th>
                  ))}
                  <th className="cust-center">Status</th>
                  <th className="cust-right">Actions</th>
                </tr>
              </thead>

              <tbody>
                {loading ? (
                  <>
                    {Array.from({ length: 5 }).map((_, idx) => (
                      <tr key={`skel-${idx}`}>
                        <td><span className="cust-skel-bar" style={{ width: '72%' }} /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" /></td>
                        <td><span className="cust-skel-bar" style={{ width: 32, marginLeft: 'auto' }} /></td>
                      </tr>
                    ))}
                    <tr>
                      <td colSpan={12} className="cust-empty-cell">
                        <div className="cust-empty-box">Computing monthly aging matrix...</div>
                      </td>
                    </tr>
                  </>
                ) : !rows.length ? (
                  <tr>
                    <td colSpan={12} className="cust-empty-cell">
                      <div className="cust-empty-box">No matching pharmacies for this period.</div>
                    </td>
                  </tr>
                ) : (
                  rows.map((r) => {
                    const bal = Number(r.balance || 0);
                    const hasPositiveBal = bal > 0.004;
                    const multiBucket = isMultiBucketRow(r);
                    const cmCount = Number(r.credit_memo_count || 0);
                    const cmTotal = Number(r.credit_memo_total || 0);
                    const netAfterCm =
                      r.net_balance_after_cm != null ? Number(r.net_balance_after_cm) : bal - cmTotal;

                    const rowClasses = ['ar-row-clickable'];
                    if (hasPositiveBal) rowClasses.push('cust-row--green');
                    if (multiBucket) rowClasses.push('cust-row--yellow');

                    const balClass =
                      bal > 0.004
                        ? 'ar-cell-balance ar-cell-balance--owed'
                        : bal < -0.004
                          ? 'ar-cell-balance ar-cell-balance--credit'
                          : 'ar-cell-balance';

                    return (
                      <tr
                        key={r.pharmacy_key}
                        className={rowClasses.join(' ')}
                        onClick={() => openPharmacy(r.pharmacy_key)}
                        title={`Click to view monthly invoice drilldown for ${r.pharmacy_name}`}
                      >
                        <td>
                          <div className="cust-pharm-name">{r.pharmacy_name}</div>
                          {(r.terms_display || cmCount > 0) && (
                            <div className="ar-pharm-meta">
                              {r.terms_display && (
                                <span className="cust-no-chip ar-terms-chip">{r.terms_display}</span>
                              )}
                              {cmCount > 0 && (
                                <span
                                  className="ar-cm-pill"
                                  title={`${cmCount} credit memo(s) on file as of report date`}
                                >
                                  CM ({cmCount}): -{fmtMoney(cmTotal)}
                                </span>
                              )}
                            </div>
                          )}
                          {r.row_notes_text && <span className="ar-row-note">{r.row_notes_text}</span>}
                        </td>

                        <td className="cust-right cust-num">
                          {r.current ? fmtMoney(r.current) : <span className="cust-empty-dash">—</span>}
                        </td>
                        <td className="cust-right cust-num">
                          {r['1_10'] ? fmtMoney(r['1_10']) : <span className="cust-empty-dash">—</span>}
                        </td>
                        <td className="cust-right cust-num">
                          {r['11_30'] ? fmtMoney(r['11_30']) : <span className="cust-empty-dash">—</span>}
                        </td>
                        <td className="cust-right cust-num">
                          {r['31_60'] ? fmtMoney(r['31_60']) : <span className="cust-empty-dash">—</span>}
                        </td>
                        <td className="cust-right cust-num">
                          {r['61_90'] ? fmtMoney(r['61_90']) : <span className="cust-empty-dash">—</span>}
                        </td>
                        <td className="cust-right cust-num ar-cell-overdue">
                          {r['90_plus'] ? fmtMoney(r['90_plus']) : <span className="cust-empty-dash">—</span>}
                        </td>
                        <td className="cust-right cust-num ar-cell-due">{fmtMoney(r.total_due)}</td>
                        <td className="cust-right cust-num ar-cell-collected">{fmtMoney(r.collected)}</td>
                        <td className={`cust-right cust-num ${balClass}`}>
                          {fmtMoney(r.balance)}
                          {cmTotal > 0.004 && (
                            <span className="ar-cm-net">Net after CM: {fmtMoney(netAfterCm)}</span>
                          )}
                        </td>
                        <td className="cust-center">
                          <StatusBadge status={getRowStatus(r)} />
                        </td>
                        <td className="cust-right" onClick={(e) => e.stopPropagation()}>
                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => openPharmacy(r.pharmacy_key)}
                              className="cust-icon-btn"
                              title={`View invoices for ${r.pharmacy_name}`}
                              aria-label={`View invoices for ${r.pharmacy_name}`}
                            >
                              <Eye />
                            </button>
                          </div>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>

              {!loading && rows.length > 0 && (
                <tfoot>
                  <tr>
                    <td>GRAND TOTAL</td>
                    <td className="cust-right cust-num">{fmtMoney(visibleTotals.current)}</td>
                    <td className="cust-right cust-num">{fmtMoney(visibleTotals['1_10'])}</td>
                    <td className="cust-right cust-num">{fmtMoney(visibleTotals['11_30'])}</td>
                    <td className="cust-right cust-num">{fmtMoney(visibleTotals['31_60'])}</td>
                    <td className="cust-right cust-num">{fmtMoney(visibleTotals['61_90'])}</td>
                    <td className="cust-right cust-num ar-cell-overdue">{fmtMoney(visibleTotals['90_plus'])}</td>
                    <td className="cust-right cust-num">{fmtMoney(visibleTotals.total_due)}</td>
                    <td className="cust-right cust-num ar-cell-collected">{fmtMoney(visibleTotals.collected)}</td>
                    <td className="cust-right cust-num">{fmtMoney(visibleTotals.balance)}</td>
                    <td />
                    <td />
                  </tr>
                </tfoot>
              )}
            </table>
          </div>
        </section>
      </div>

      {/* Pharmacy Invoice Breakdown Modal */}
      <Modal
        open={detailLoading || Boolean(detailPharmacy)}
        onClose={() => {
          setDetailPharmacy(null);
          setDetailLoading(false);
        }}
        title={detailPharmacy?.pharmacy_name || 'Pharmacy Breakdown'}
        subtitle={
          detailPharmacy
            ? `${report?.month_label || month} • As of ${report?.as_of_date || '--'} (${report?.timezone || 'America/New_York'})`
            : 'Loading invoice allocations...'
        }
        size="xl"
        icon={<Building2 />}
        tone="indigo"
        footer={
          <button
            type="button"
            onClick={() => {
              setDetailPharmacy(null);
              setDetailLoading(false);
            }}
            className="cust-btn cust-btn--secondary"
          >
            Close
          </button>
        }
      >
        {detailLoading ? (
          <div className="space-y-3 py-4">
            <span className="cust-skel-bar" style={{ width: '48%' }} />
            <span className="cust-skel-bar" />
            <span className="cust-skel-bar" />
            <div className="cust-empty-box">Loading invoice allocations...</div>
          </div>
        ) : (
          <div>
            {detailPharmacy && detailPharmacy.total_due != null && (
              <div className="ar-mini-grid">
                <div className="ar-mini-stat">
                  <span>Current</span>
                  <strong>{fmtMoney(detailPharmacy.current)}</strong>
                </div>
                <div className="ar-mini-stat">
                  <span>1–10 Days</span>
                  <strong>{fmtMoney(detailPharmacy['1_10'])}</strong>
                </div>
                <div className="ar-mini-stat">
                  <span>11–30 Days</span>
                  <strong>{fmtMoney(detailPharmacy['11_30'])}</strong>
                </div>
                <div className="ar-mini-stat">
                  <span>31–60 Days</span>
                  <strong>{fmtMoney(detailPharmacy['31_60'])}</strong>
                </div>
                <div className="ar-mini-stat">
                  <span>61–90 Days</span>
                  <strong>{fmtMoney(detailPharmacy['61_90'])}</strong>
                </div>
                <div className="ar-mini-stat">
                  <span>90+ Days</span>
                  <strong>{fmtMoney(detailPharmacy['90_plus'])}</strong>
                </div>
                <div className="ar-mini-stat">
                  <span>Total Due</span>
                  <strong>{fmtMoney(detailPharmacy.total_due)}</strong>
                </div>
                <div className="ar-mini-stat">
                  <span>Collected</span>
                  <strong>{fmtMoney(detailPharmacy.collected)}</strong>
                </div>
                <div className="ar-mini-stat">
                  <span>Balance</span>
                  <strong>{fmtMoney(detailPharmacy.balance)}</strong>
                </div>
                {detailCmCount > 0 && (
                  <>
                    <div className="ar-mini-stat ar-mini-stat--cm">
                      <span>Credit Memos</span>
                      <strong>-{fmtMoney(detailCmTotal)}</strong>
                    </div>
                    <div className="ar-mini-stat ar-mini-stat--net">
                      <span>Net After CM</span>
                      <strong>{fmtMoney(detailNetAfterCm)}</strong>
                    </div>
                  </>
                )}
              </div>
            )}

            {detailCmCount > 0 && (
              <div className="ar-cm-banner">
                <div className="ar-cm-banner__left">
                  <span className="ar-cm-banner__icon" aria-hidden="true">
                    <Banknote />
                  </span>
                  <div>
                    <div className="ar-cm-banner__title">
                      {detailCmCount} Credit {detailCmCount === 1 ? 'Memo' : 'Memos'} on file totaling -
                      {fmtMoney(detailCmTotal)}
                    </div>
                    <div className="ar-cm-banner__sub">
                      AR Balance ({fmtMoney(detailPharmacy?.balance)}) minus Credit Memos (-
                      {fmtMoney(detailCmTotal)}) = Net Balance {fmtMoney(detailNetAfterCm)}
                    </div>
                  </div>
                </div>
                {hasExtraDetailTabs && (
                  <button
                    type="button"
                    onClick={() => setDetailTab('credit_memos')}
                    className="cust-btn cust-btn--review cust-btn--sm"
                  >
                    <span>View Credit Memos</span>
                  </button>
                )}
              </div>
            )}

            {hasExtraDetailTabs && (
              <div className="cust-tabs ar-modal-tabs-bar" role="tablist">
                <button
                  type="button"
                  role="tab"
                  aria-selected={detailTab === 'invoices'}
                  onClick={() => setDetailTab('invoices')}
                  className={`cust-tab ${detailTab === 'invoices' ? 'cust-tab--active' : ''}`}
                >
                  <span>Invoices in Report</span>
                  <span className="cust-tab__count">{(detailPharmacy?.invoices || []).length}</span>
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={detailTab === 'future'}
                  onClick={() => setDetailTab('future')}
                  className={`cust-tab ${detailTab === 'future' ? 'cust-tab--active' : ''}`}
                >
                  <span>Not Yet Due</span>
                  <span className="cust-tab__count">{(detailPharmacy?.future_invoices || []).length}</span>
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={detailTab === 'payments'}
                  onClick={() => setDetailTab('payments')}
                  className={`cust-tab ${detailTab === 'payments' ? 'cust-tab--active' : ''}`}
                >
                  <span>Collected Payments</span>
                  <span className="cust-tab__count">{(detailPharmacy?.payments || []).length}</span>
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={detailTab === 'credit_memos'}
                  onClick={() => setDetailTab('credit_memos')}
                  className={`cust-tab ${detailTab === 'credit_memos' ? 'cust-tab--active' : ''}`}
                >
                  <span>Credit Memos</span>
                  <span className="cust-tab__count">{(detailPharmacy?.credit_memos || []).length}</span>
                </button>
              </div>
            )}

            {detailTab === 'invoices' && (
              <div className="cust-table-scroll">
                <table className="cust-table">
                  <thead>
                    <tr className="cust-col-row">
                      <th>Invoice #</th>
                      <th>Date</th>
                      <th>Due Date</th>
                      <th className="cust-right">Age (d)</th>
                      <th className="cust-right">Invoice Amt</th>
                      <th className="cust-right">Paid</th>
                      <th className="cust-right">Balance</th>
                      <th className="cust-center">Status</th>
                      <th className="cust-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {!(detailPharmacy?.invoices || []).length ? (
                      <tr>
                        <td colSpan={9} className="cust-empty-cell">
                          <div className="cust-empty-box">No invoices active in this month&apos;s report.</div>
                        </td>
                      </tr>
                    ) : (
                      (detailPharmacy?.invoices || []).map((inv: any) => {
                        const invAmt = inv.total_amount ?? inv.open_amount ?? inv.amount ?? 0;
                        const invPaid = inv.collected_amount ?? inv.paid_in_month ?? 0;
                        const invBal = inv.balance ?? inv.remaining_balance ?? 0;
                        const invStatus =
                          inv.paid_status ||
                          (Number(invBal) <= 0.004 && Number(invAmt) > 0 ? 'PAID' : 'UNPAID');

                        return (
                          <tr key={inv.mgptracker_id || inv.inv_no}>
                            <td>
                              <span className="cust-no-chip cust-mono">{inv.inv_no || '—'}</span>
                            </td>
                            <td>{inv.invoice_date ?? inv.date ?? '—'}</td>
                            <td>
                              {inv.due_date || '—'}
                              {inv.is_due_overridden && inv.base_due_date && (
                                <span className="ar-override-note">Orig: {inv.base_due_date}</span>
                              )}
                            </td>
                            <td className="cust-right cust-num">{inv.age_days ?? '—'}</td>
                            <td className="cust-right cust-num">{fmtMoney(invAmt)}</td>
                            <td className="cust-right cust-num ar-cell-collected">{fmtMoney(invPaid)}</td>
                            <td className="cust-right cust-num ar-cell-balance">{fmtMoney(invBal)}</td>
                            <td className="cust-center">
                              <StatusBadge status={invStatus} />
                            </td>
                            <td className="cust-right">
                              {perms.can_override_due_date && inv.mgptracker_id ? (
                                <div className="cust-row-actions">
                                  <button
                                    type="button"
                                    onClick={() => {
                                      setOverrideReason('');
                                      setOverrideModal({
                                        open: true,
                                        trackerId: inv.mgptracker_id,
                                        invNo: inv.inv_no,
                                        due: inv.due_date || '',
                                      });
                                    }}
                                    className="cust-icon-btn cust-icon-btn--warning"
                                    title="Override Due Date"
                                    aria-label={`Override due date for ${inv.inv_no}`}
                                  >
                                    <CalendarClock />
                                  </button>
                                </div>
                              ) : (
                                <span className="cust-empty-dash">—</span>
                              )}
                            </td>
                          </tr>
                        );
                      })
                    )}
                  </tbody>
                </table>
              </div>
            )}

            {detailTab === 'future' && (
              <div className="cust-table-scroll">
                <table className="cust-table">
                  <thead>
                    <tr className="cust-col-row">
                      <th>Invoice #</th>
                      <th>Date</th>
                      <th>Terms</th>
                      <th>Due Date</th>
                      <th className="cust-right">Amount</th>
                      <th>Appears In</th>
                    </tr>
                  </thead>
                  <tbody>
                    {!(detailPharmacy?.future_invoices || []).length ? (
                      <tr>
                        <td colSpan={6} className="cust-empty-cell">
                          <div className="cust-empty-box">No future-dated invoices pending entry.</div>
                        </td>
                      </tr>
                    ) : (
                      (detailPharmacy?.future_invoices || []).map((finv: any) => (
                        <tr key={finv.mgptracker_id || finv.inv_no}>
                          <td>
                            <span className="cust-no-chip cust-mono">{finv.inv_no || '—'}</span>
                          </td>
                          <td>{finv.date ?? finv.invoice_date ?? '—'}</td>
                          <td>{finv.terms_display || finv.terms_label || 'NET30'}</td>
                          <td>{finv.due_date || '—'}</td>
                          <td className="cust-right cust-num">{fmtMoney(finv.amount ?? finv.total_amount ?? 0)}</td>
                          <td>
                            <StatusBadge status="OPEN" />
                            <span className="cust-sub">
                              {(finv.tags && finv.tags[0]) ||
                                (finv.orig_month_label || finv.orig_month
                                  ? `Appears in ${finv.orig_month_label || finv.orig_month}`
                                  : '')}
                            </span>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            )}

            {detailTab === 'payments' && (
              <div className="cust-table-scroll">
                <table className="cust-table">
                  <thead>
                    <tr className="cust-col-row">
                      <th>Payment Date</th>
                      <th>Invoice #</th>
                      <th className="cust-right">Amount</th>
                      <th>Card / Digits</th>
                      <th>Transaction #</th>
                      <th className="cust-center">Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {!(detailPharmacy?.payments || []).length ? (
                      <tr>
                        <td colSpan={6} className="cust-empty-cell">
                          <div className="cust-empty-box">No collected payments applied in this month.</div>
                        </td>
                      </tr>
                    ) : (
                      (detailPharmacy?.payments || []).map((pay: any, idx: number) => (
                        <tr key={pay.proc_trackerid || `${pay.trans_number}-${idx}`}>
                          <td>{pay.date || '—'}</td>
                          <td>
                            <span className="cust-no-chip cust-mono">{pay.inv_number || '—'}</span>
                          </td>
                          <td className="cust-right cust-num ar-cell-collected">{fmtMoney(pay.amount)}</td>
                          <td>{pay.ccdigit || '—'}</td>
                          <td className="cust-mono">{pay.trans_number || '—'}</td>
                          <td className="cust-center">
                            <StatusBadge status={pay.status || 'PAID'} />
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            )}

            {detailTab === 'credit_memos' && (
              <div className="cust-table-scroll">
                <table className="cust-table">
                  <thead>
                    <tr className="cust-col-row">
                      <th>Credit No.</th>
                      <th>Date</th>
                      <th>Recorded Pharmacy</th>
                      <th className="cust-right">Credit Amount</th>
                      <th>Uploaded By</th>
                    </tr>
                  </thead>
                  <tbody>
                    {!(detailPharmacy?.credit_memos || []).length ? (
                      <tr>
                        <td colSpan={5} className="cust-empty-cell">
                          <div className="cust-empty-box">No credit memos recorded for this period.</div>
                        </td>
                      </tr>
                    ) : (
                      (detailPharmacy?.credit_memos || []).map((cm: any) => (
                        <tr key={cm.creditmemo_id || cm.credit_no}>
                          <td>
                            <span className="cust-no-chip cust-mono">
                              {cm.credit_no || `CM-${cm.creditmemo_id}`}
                            </span>
                          </td>
                          <td>{cm.date || '—'}</td>
                          <td>{cm.pharmacy_name || detailPharmacy?.pharmacy_name || '—'}</td>
                          <td className="cust-right cust-num">-{fmtMoney(cm.balance_credit)}</td>
                          <td>{cm.uploaded_by || '—'}</td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        )}
      </Modal>

      {/* Close Month Warning Confirmation Modal */}
      <Modal
        open={closeOpen}
        onClose={() => {
          if (!busyPeriod) setCloseOpen(false);
        }}
        title={`Close & Freeze ${report?.month_label || month}`}
        subtitle="Confirm locking this accounting period"
        size="sm"
        icon={<AlertTriangle />}
        tone="amber"
        footer={
          <>
            <button
              type="button"
              disabled={busyPeriod}
              onClick={() => setCloseOpen(false)}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={busyPeriod}
              onClick={handleCloseMonth}
              className="cust-btn cust-btn--amber"
            >
              <Lock />
              <span>{busyPeriod ? 'Closing...' : 'Close & Freeze'}</span>
            </button>
          </>
        }
      >
        <div className="cust-warning-banner">
          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>
            Closing and freezing <strong>{report?.month_label || month}</strong> locks its aging balances as a
            snapshot. Reopening later requires the Universal Password.
          </span>
        </div>
      </Modal>

      {/* Reopen Month Universal Password Modal */}
      <Modal
        open={reopenOpen}
        onClose={() => setReopenOpen(false)}
        title={`Reopen ${report?.month_label || month}`}
        subtitle="Enter Universal Password to unlock this closed accounting period"
        size="sm"
        icon={<Unlock />}
        tone="amber"
        footer={
          <>
            <button
              type="button"
              onClick={() => setReopenOpen(false)}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="submit"
              form="reopen-month-form"
              disabled={busyPeriod}
              className="cust-btn cust-btn--amber"
            >
              Reopen Month
            </button>
          </>
        }
      >
        <form id="reopen-month-form" onSubmit={handleReopenMonth} className="space-y-4">
          <div className="cust-warning-banner">
            <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
            <span>
              Reopening unlocks the frozen snapshot for <strong>{report?.month_label || month}</strong> and
              allows live recalculations.
            </span>
          </div>

          <div>
            <label htmlFor="ar-universal-pwd" className="cust-label">
              Universal Password <span className="cust-req">*</span>
            </label>
            <input
              id="ar-universal-pwd"
              type="password"
              required
              placeholder="Universal Password"
              value={universalPwd}
              onChange={(e) => setUniversalPwd(e.target.value)}
              className="cust-input"
              autoFocus
            />
          </div>
        </form>
      </Modal>

      {/* Override Due Date Modal */}
      <Modal
        open={overrideModal.open}
        onClose={() => setOverrideModal({ open: false, trackerId: 0, invNo: '', due: '' })}
        title={`Override Due Date (${overrideModal.invNo})`}
        subtitle="Adjust invoice due date with a mandatory audit log reason"
        size="sm"
        icon={<CalendarClock />}
        tone="indigo"
        footer={
          <>
            <button
              type="button"
              onClick={() => setOverrideModal({ open: false, trackerId: 0, invNo: '', due: '' })}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="submit"
              form="override-due-form"
              disabled={busyPeriod}
              className="cust-btn cust-btn--primary"
            >
              Save Override
            </button>
          </>
        }
      >
        <form id="override-due-form" onSubmit={handleOverrideDue} className="space-y-4">
          <div>
            <label htmlFor="ar-override-due" className="cust-label">
              New Due Date
            </label>
            <input
              id="ar-override-due"
              type="date"
              value={overrideModal.due}
              onChange={(e) => setOverrideModal((p) => ({ ...p, due: e.target.value }))}
              className="cust-input"
            />
          </div>

          <div>
            <label htmlFor="ar-override-reason" className="cust-label">
              Reason for Audit Log <span className="cust-req">*</span>
            </label>
            <input
              id="ar-override-reason"
              type="text"
              required
              placeholder="Reason for audit log *"
              value={overrideReason}
              onChange={(e) => setOverrideReason(e.target.value)}
              className="cust-input"
            />
          </div>
        </form>
      </Modal>

      {/* Needs Review, Unapplied Payments & Missing Customer Terms Modal */}
      <Modal
        open={reviewModalOpen}
        onClose={() => setReviewModalOpen(false)}
        title="Needs Review, Unapplied Payments & Terms Queue"
        subtitle="Resolve missing invoice metadata, inspect prepayments, or set customer payment terms"
        icon={<AlertTriangle />}
        tone="amber"
        size="xl"
      >
        <div className="space-y-5">
          <div>
            <h3 className="cust-card-title mb-2">Excluded / Flagged Invoices ({report?.needs_review?.items?.length || 0})</h3>
            <div className="cust-table-scroll max-h-56 overflow-y-auto">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Pharmacy</th>
                    <th>Invoice #</th>
                    <th>Date</th>
                    <th className="cust-right">Amount</th>
                    <th>Reasons</th>
                    <th className="cust-right">Action</th>
                  </tr>
                </thead>
                <tbody>
                  {!(report?.needs_review?.items || []).length ? (
                    <tr><td colSpan={6} className="cust-empty-cell"><div className="cust-empty-box">No excluded invoices.</div></td></tr>
                  ) : (report.needs_review.items as any[]).map((item) => (
                    <tr key={item.mgptracker_id}>
                      <td className="font-semibold">{item.account_name || '—'}</td>
                      <td><span className="cust-no-chip">{item.inv_no || '—'}</span></td>
                      <td>{item.date || '—'}</td>
                      <td className="cust-right cust-num">{fmtMoney(item.amount)}</td>
                      <td>{(item.reasons || []).join('; ') || item.review_reason || 'Needs review'}</td>
                      <td className="cust-right">
                        {perms.can_edit_accounting && (
                          <button
                            type="button"
                            onClick={() => setRevEdit({
                              trackerId: Number(item.mgptracker_id),
                              customerId: Number(item.customer_id || 0),
                              accountName: String(item.account_name || ''),
                              invNo: String(item.inv_no || ''),
                              date: String(item.date || ''),
                              amount: String(item.amount || '0'),
                            })}
                            className="cust-btn cust-btn--secondary cust-btn--sm"
                          >
                            Resolve
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>

          {revEdit && (
            <form
              onSubmit={async (e) => {
                e.preventDefault();
                setBusyPeriod(true);
                try {
                  const res = await agingService.resolveReview(revEdit.trackerId, {
                    customer_id: revEdit.customerId,
                    account_name: revEdit.accountName,
                    inv_no: revEdit.invNo,
                    date: revEdit.date,
                    total_amount: parseFloat(revEdit.amount) || 0,
                  });
                  if (res?.success) {
                    notify('Review item resolved.', 'success');
                    setRevEdit(null);
                    loadReport();
                  }
                } catch (err: any) {
                  notify(err?.message || 'Unable to resolve item.', 'error');
                } finally {
                  setBusyPeriod(false);
                }
              }}
              className="cust-modal-panel grid grid-cols-1 sm:grid-cols-4 gap-3 items-end"
            >
              <div>
                <label className="cust-label">Pharmacy Name</label>
                <input type="text" required value={revEdit.accountName} onChange={(e) => setRevEdit({ ...revEdit, accountName: e.target.value })} className="cust-input" />
              </div>
              <div>
                <label className="cust-label">Invoice #</label>
                <input type="text" required value={revEdit.invNo} onChange={(e) => setRevEdit({ ...revEdit, invNo: e.target.value })} className="cust-input" />
              </div>
              <div>
                <label className="cust-label">Date</label>
                <input type="date" required value={revEdit.date} onChange={(e) => setRevEdit({ ...revEdit, date: e.target.value })} className="cust-input" />
              </div>
              <div className="flex gap-2 items-end">
                <div className="flex-1">
                  <label className="cust-label">Amount</label>
                  <input type="number" step="0.01" required value={revEdit.amount} onChange={(e) => setRevEdit({ ...revEdit, amount: e.target.value })} className="cust-input" />
                </div>
                <button type="submit" disabled={busyPeriod} className="cust-btn cust-btn--primary cust-btn--sm">Save</button>
              </div>
            </form>
          )}

          <div>
            <h3 className="cust-card-title mb-2">Customers Without Payment Terms ({report?.needs_review?.terms_not_set?.length || 0})</h3>
            <div className="cust-table-scroll max-h-48 overflow-y-auto">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Pharmacy</th>
                    <th>Current Fallback</th>
                    <th className="cust-right">Action</th>
                  </tr>
                </thead>
                <tbody>
                  {!(report?.needs_review?.terms_not_set || []).length ? (
                    <tr><td colSpan={3} className="cust-empty-cell"><div className="cust-empty-box">All active customers have payment terms set.</div></td></tr>
                  ) : (report.needs_review.terms_not_set as any[]).map((tc) => (
                    <tr key={tc.customer_id}>
                      <td className="font-semibold">{tc.pharmacy_name}</td>
                      <td>{tc.default_label} ({tc.default_days}d)</td>
                      <td className="cust-right">
                        {perms.can_edit_accounting && (
                          <button
                            type="button"
                            onClick={() => setTermsEdit({ customerId: Number(tc.customer_id), name: tc.pharmacy_name, label: 'NET30', days: '30', reason: 'Set customer aging payment terms' })}
                            className="cust-btn cust-btn--secondary cust-btn--sm"
                          >
                            Set Terms
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>

          {termsEdit && (
            <form
              onSubmit={async (e) => {
                e.preventDefault();
                setBusyPeriod(true);
                try {
                  const res = await agingService.updateCustomerTerms(termsEdit.customerId, termsEdit.label, parseInt(termsEdit.days, 10) || 0, termsEdit.reason);
                  if (res?.success) {
                    notify(res.message || 'Customer terms updated.', 'success');
                    setTermsEdit(null);
                    loadReport();
                  }
                } catch (err: any) {
                  notify(err?.message || 'Unable to save customer terms.', 'error');
                } finally {
                  setBusyPeriod(false);
                }
              }}
              className="cust-modal-panel grid grid-cols-1 sm:grid-cols-4 gap-3 items-end"
            >
              <div>
                <label className="cust-label">Terms ({termsEdit.name})</label>
                <select
                  value={termsEdit.label}
                  onChange={(e) => {
                    const lbl = e.target.value;
                    const defDays = lbl === 'NET15' ? '15' : lbl === 'AUTOPAY' ? '8' : lbl === 'NET30' ? '30' : '0';
                    setTermsEdit({ ...termsEdit, label: lbl, days: defDays });
                  }}
                  className="cust-select !w-full"
                >
                  <option value="NET30">NET30</option>
                  <option value="NET15">NET15</option>
                  <option value="AUTOPAY">AUTOPAY</option>
                  <option value="CUSTOM">CUSTOM (Days)</option>
                </select>
              </div>
              <div>
                <label className="cust-label">Days</label>
                <input type="number" min="0" value={termsEdit.days} onChange={(e) => setTermsEdit({ ...termsEdit, days: e.target.value })} className="cust-input" />
              </div>
              <div>
                <label className="cust-label">Audit Reason</label>
                <input type="text" required value={termsEdit.reason} onChange={(e) => setTermsEdit({ ...termsEdit, reason: e.target.value })} className="cust-input" />
              </div>
              <button type="submit" disabled={busyPeriod} className="cust-btn cust-btn--primary cust-btn--sm">Update Terms</button>
            </form>
          )}
        </div>
      </Modal>
    </div>
  );
};
