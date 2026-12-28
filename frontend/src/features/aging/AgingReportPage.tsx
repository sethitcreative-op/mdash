import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useLocation, useSearchParams } from 'react-router-dom';
import {
  AlertTriangle,
  Building2,
  Calendar,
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
  Loader2,
  Lock,
  Pencil,
  Receipt,
  Search,
  Table2,
  Unlock,
  Wallet,
  X,
} from 'lucide-react';
import { agingService } from '../../services';
import { currentMonthYm, fmtMoney } from '../../lib/format';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { useToast } from '../../context/ToastContext';
import { AppHeaderSlot } from '../../components';
import { StatusBadge } from '../../components/StatusBadge';
import {
  type CustomerOption,
  type DetailTab,
  MONTH_OPTIONS,
  type OverrideModalState,
  type QuickFilter,
  type ReviewTab,
  getRowStatus,
  isMultiBucketRow,
  shiftMonth,
} from './agingHelpers';
import { AgingDetailModal } from './components/AgingDetailModal';
import { AgingPeriodModals } from './components/AgingPeriodModals';
import { AgingReviewModal } from './components/AgingReviewModal';
import './aging.css';

const MONTH_PARAM_RE = /^\d{4}-(0[1-9]|1[0-2])$/;

export const AgingReportPage: React.FC = () => {
  const { notify } = useToast();
  const { settings: siteCompany } = useCompanySettings();
  const companyNameDisplay = (siteCompany.company_name || 'Medical General Products, LLC').trim();
  const agingTitlePrefix = /medical general/i.test(companyNameDisplay) ? 'MGP' : companyNameDisplay;
  const agingSummaryHeader = companyNameDisplay.toUpperCase();
  const location = useLocation();
  const [searchParams, setSearchParams] = useSearchParams();
  const urlMonthParam = searchParams.get('month');
  const [month, setMonth] = useState(() =>
    urlMonthParam && MONTH_PARAM_RE.test(urlMonthParam) ? urlMonthParam : currentMonthYm()
  );
  const [reloadNonce, setReloadNonce] = useState(0);
  const [notifHighlight, setNotifHighlight] = useState<{
    trackerId: number;
    pharmacy: string;
    invNo: string;
    trigger: number;
  } | null>(() => {
    const tid = Number(searchParams.get('highlight_tracker') || 0);
    const pharm = (searchParams.get('pharmacy') || '').trim();
    const inv = (searchParams.get('inv_no') || '').trim();
    return tid > 0 || pharm !== '' || inv !== '' ? { trackerId: tid, pharmacy: pharm, invNo: inv, trigger: Date.now() } : null;
  });
  const lastNotifNavKeyRef = useRef('');
  const scrolledTriggerRef = useRef(0);

  useEffect(() => {
    const hTracker = Number(searchParams.get('highlight_tracker') || 0);
    const hPharm = (searchParams.get('pharmacy') || '').trim();
    const hInv = (searchParams.get('inv_no') || '').trim();
    const notifState = location.state as { notifTrigger?: number } | null;
    const notifTrigger = Number(notifState?.notifTrigger || 0);
    const hasHighlight = hTracker > 0 || hPharm !== '' || hInv !== '';
    const navKey = `${location.key}|${notifTrigger}|${location.search}`;

    if ((notifTrigger > 0 || hasHighlight) && lastNotifNavKeyRef.current !== navKey) {
      lastNotifNavKeyRef.current = navKey;
      setDetailPharmacy(null);
      setDetailLoading(false);
      setReviewModalOpen(false);
      setCloseOpen(false);
      setReopenOpen(false);
      setOverrideModal({ open: false, trackerId: 0, invNo: '', due: '' });
      setSearch('');
      setOnlyNeedsReview(false);
      if (urlMonthParam && MONTH_PARAM_RE.test(urlMonthParam)) {
        setMonth(urlMonthParam);
      }
      setNotifHighlight(
        hasHighlight
          ? { trackerId: hTracker, pharmacy: hPharm, invNo: hInv, trigger: notifTrigger || Date.now() }
          : null
      );
      setReloadNonce((n) => n + 1);
      return;
    }

    if (urlMonthParam && MONTH_PARAM_RE.test(urlMonthParam)) {
      setMonth((prev) => (prev === urlMonthParam ? prev : urlMonthParam));
    }
  }, [urlMonthParam, searchParams, location.key, location.search, location.state]);

  const updateMonth = useCallback(
    (nextOrUpdater: string | ((prev: string) => string)) => {
      const nextMonth = typeof nextOrUpdater === 'function' ? nextOrUpdater(month) : nextOrUpdater;
      setMonth(nextMonth);
      if (searchParams.has('month')) {
        const updated = new URLSearchParams(searchParams);
        updated.set('month', nextMonth);
        setSearchParams(updated, { replace: true });
      }
    },
    [month, searchParams, setSearchParams]
  );
  const [search, setSearch] = useState('');
  const [onlyNeedsReview, setOnlyNeedsReview] = useState(false);
  const [quickFilter, setQuickFilter] = useState<QuickFilter>('all');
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
  const [reopenReason, setReopenReason] = useState('');
  const [busyPeriod, setBusyPeriod] = useState(false);

  const [overrideModal, setOverrideModal] = useState<OverrideModalState>({
    open: false,
    trackerId: 0,
    invNo: '',
    due: '',
  });
  const [overrideReason, setOverrideReason] = useState('');

  const [reviewModalOpen, setReviewModalOpen] = useState(false);
  const [reviewInitialTab, setReviewInitialTab] = useState<ReviewTab>('invoices');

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
  }, [month, reloadNonce, notify]);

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
      const res = await agingService.reopenMonth(month, universalPwd, reopenReason);
      if (res?.success) {
        notify(res.message || 'Month reopened.', 'success');
        setReopenOpen(false);
        setUniversalPwd('');
        setReopenReason('');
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
  const canResolveReview = Boolean(perms.can_resolve_review);
  const canEditTerms = Boolean(perms.can_edit_terms);
  const canEditAnyReview = canResolveReview || canEditTerms;

  const customersList: CustomerOption[] = useMemo(
    () => (Array.isArray(report?.customers) ? report.customers : []),
    [report?.customers]
  );

  const flaggedCount = Number(
    report?.needs_review?.count ?? (Array.isArray(report?.needs_review?.items) ? report.needs_review.items.length : 0)
  );
  const flaggedTotal = Number(report?.needs_review?.total_amount ?? 0);
  const unappliedCount = Number(
    report?.needs_review?.unapplied_count ??
      (Array.isArray(report?.needs_review?.unapplied_payments) ? report.needs_review.unapplied_payments.length : 0)
  );
  const unappliedTotal = Number(report?.needs_review?.unapplied_total ?? 0);
  const termsNotSetCount = Number(
    report?.needs_review?.terms_not_set_count ??
      (Array.isArray(report?.needs_review?.terms_not_set) ? report.needs_review.terms_not_set.length : 0)
  );
  const reviewCount = Number(
    report?.needs_review?.total_attention_count ?? flaggedCount + unappliedCount + termsNotSetCount
  );
  const duplicateSkippedCount = Number(
    report?.duplicate_skipped_count ?? report?.needs_review?.duplicate_count ?? 0
  );

  const allRows: any[] = useMemo(() => report?.rows || [], [report?.rows]);

  const openReviewModal = (preferredTab?: ReviewTab) => {
    const nextTab: ReviewTab =
      preferredTab ?? (flaggedCount > 0 ? 'invoices' : unappliedCount > 0 ? 'unapplied' : 'terms');
    setReviewInitialTab(nextTab);
    setReviewModalOpen(true);
  };

  const quickCounts = useMemo(() => {
    let nonzeroDue = 0;
    let nonzeroBalance = 0;
    let multiBucket = 0;
    let withCm = 0;
    let needsReview = 0;
    for (const r of allRows) {
      if (Number(r.total_due || 0) > 0) nonzeroDue += 1;
      if (Number(r.balance || 0) > 0.004) nonzeroBalance += 1;
      if (isMultiBucketRow(r)) multiBucket += 1;
      if (Number(r.credit_memo_count || 0) > 0) withCm += 1;
      if (
        r.terms_is_set === false ||
        Number(r.needs_review_count || 0) > 0 ||
        Number(r.unapplied_payment_count || 0) > 0
      ) {
        needsReview += 1;
      }
    }
    return {
      all: allRows.length,
      nonzero_due: nonzeroDue,
      nonzero_balance: nonzeroBalance,
      multi_bucket: multiBucket,
      with_cm: withCm,
      needs_review: needsReview,
    };
  }, [allRows]);

  const rows: any[] = useMemo(() => {
    const q = search.trim().toLowerCase();
    const filtered = allRows.filter((r: any) => {
      if (
        onlyNeedsReview &&
        r.terms_is_set !== false &&
        Number(r.needs_review_count || 0) <= 0 &&
        Number(r.unapplied_payment_count || 0) <= 0
      ) {
        return false;
      }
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
    acc.balance = acc.current + acc['1_10'] + acc['11_30'] + acc['31_60'] + acc['61_90'] + acc['90_plus'];
    acc.total_due = acc.balance + acc.collected;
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

  // Summary Report breakdown derived from visible Net GAAP totals (Current + 1-30 + 30+ = AR Balance)
  const sumCurrent = visibleTotals.current;
  const sum1To30 = visibleTotals['1_10'] + visibleTotals['11_30'];
  const sum30Plus = visibleTotals['31_60'] + visibleTotals['61_90'] + visibleTotals['90_plus'];
  const sumArBalance = sumCurrent + sum1To30 + sum30Plus;
  const sumCollections = visibleTotals.collected;
  const sumTotalAr = sumArBalance + sumCollections;
  const sumCollectionPct = sumTotalAr > 0.004 ? (sumCollections / sumTotalAr) * 100 : 0;

  const highlightedPharmacyKey = useMemo(() => {
    if (!notifHighlight || !allRows.length) return '';
    const targetPharm = notifHighlight.pharmacy.trim().toUpperCase();
    if (!targetPharm) return '';
    const exact = allRows.find(
      (r) => String(r.pharmacy_name || '').trim().toUpperCase() === targetPharm
    );
    if (exact) return String(exact.pharmacy_key || '');
    const partial = allRows.find(
      (r) => String(r.pharmacy_name || '').trim().toUpperCase().includes(targetPharm)
    );
    return partial ? String(partial.pharmacy_key || '') : '';
  }, [notifHighlight, allRows]);

  useEffect(() => {
    if (!notifHighlight || loading || !highlightedPharmacyKey) return;
    const isVisible = rows.some((r) => String(r.pharmacy_key || '') === highlightedPharmacyKey);
    if (!isVisible && quickFilter !== 'all') {
      setQuickFilter('all');
      return;
    }
    if (!isVisible || scrolledTriggerRef.current === notifHighlight.trigger) return;
    const triggerVal = notifHighlight.trigger;
    const t = window.setTimeout(() => {
      const el = document.querySelector(`[data-notif-row-id="ar-${CSS.escape(highlightedPharmacyKey)}"]`);
      if (el) {
        scrolledTriggerRef.current = triggerVal;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }, 60);
    return () => window.clearTimeout(t);
  }, [notifHighlight, loading, highlightedPharmacyKey, rows, quickFilter]);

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

  const [exporting, setExporting] = useState(false);
  const [exportMenuOpen, setExportMenuOpen] = useState(false);
  const exportMenuRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    if (!exportMenuOpen) return;
    const onMouseDown = (e: MouseEvent) => {
      if (exportMenuRef.current && !exportMenuRef.current.contains(e.target as Node)) {
        setExportMenuOpen(false);
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setExportMenuOpen(false);
      }
    };
    document.addEventListener('mousedown', onMouseDown);
    document.addEventListener('keydown', onKeyDown);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      document.removeEventListener('keydown', onKeyDown);
    };
  }, [exportMenuOpen]);

  const handleExportAging = async (format: 'xlsx' | 'xls' | 'csv', exportAllUnfiltered = false) => {
    if (exporting) return;
    setExportMenuOpen(false);
    setExporting(true);
    try {
      const { filename } = await agingService.downloadExport({
        month,
        format,
        ...(exportAllUnfiltered
          ? {}
          : {
              search,
              quickFilter,
              onlyNeedsReview,
              sortCol,
              sortDir,
            }),
      });
      notify(`Exported ${filename}`, 'success');
    } catch (err: any) {
      notify(err?.message || 'Unable to export Aging Report.', 'error');
    } finally {
      setExporting(false);
    }
  };

  const renderHeaderActions = (compact: boolean) => {
    const smClass = compact ? 'cust-btn--sm' : '';
    return (
      <>
        <button
          type="button"
          onClick={() => openReviewModal()}
          className={`cust-btn cust-btn--review ${smClass}`}
          title={`${flaggedCount} flagged invoice(s), ${unappliedCount} unapplied payment(s), ${termsNotSetCount} missing payment terms`}
        >
          <AlertTriangle />
          <span>Needs Review</span>
          <span className="ar-pill-badge">{reviewCount.toLocaleString()}</span>
        </button>

        <div className="cust-split-btn" ref={exportMenuRef}>
          <button
            type="button"
            onClick={() => void handleExportAging('xlsx', false)}
            disabled={exporting}
            className={`cust-btn cust-btn--export cust-split-btn__main ${smClass}`}
            title="Export Aging Report to a formatted Excel workbook (.xlsx)"
          >
            {exporting ? <Loader2 className="animate-spin" /> : <FileSpreadsheet />}
            <span>{exporting ? 'Exporting...' : 'Export Excel'}</span>
          </button>
          <button
            type="button"
            onClick={() => setExportMenuOpen((prev) => !prev)}
            disabled={exporting}
            className={`cust-btn cust-btn--export cust-split-btn__caret ${smClass}`}
            aria-haspopup="menu"
            aria-expanded={exportMenuOpen}
            aria-label="Aging Report export options"
            title="Choose Excel (.xlsx / .xls) or CSV format"
          >
            <ChevronDown />
          </button>

          {exportMenuOpen && (
            <div className="cust-dropdown-menu" role="menu">
              <div className="cust-dropdown-menu__label">
                {hasActiveFilters
                  ? `Current View (${loading ? '...' : `${rows.length.toLocaleString()} ${rows.length === 1 ? 'pharmacy' : 'pharmacies'}`})`
                  : 'Export All Pharmacies'}
              </div>
              <button
                type="button"
                role="menuitem"
                className="cust-dropdown-menu__item"
                onClick={() => void handleExportAging('xlsx', false)}
              >
                <span>Excel Workbook (.xlsx)</span>
                <span className="cust-dropdown-menu__badge">Recommended</span>
              </button>
              <button
                type="button"
                role="menuitem"
                className="cust-dropdown-menu__item"
                onClick={() => void handleExportAging('xls', false)}
              >
                <span>Legacy Excel (.xls)</span>
                <span className="cust-dropdown-menu__hint">Styled XML</span>
              </button>
              <button
                type="button"
                role="menuitem"
                className="cust-dropdown-menu__item"
                onClick={() => void handleExportAging('csv', false)}
              >
                <span>CSV File (.csv)</span>
                <span className="cust-dropdown-menu__hint">Clean data</span>
              </button>

              {hasActiveFilters && (
                <>
                  <div className="cust-dropdown-menu__divider" />
                  <div className="cust-dropdown-menu__label">
                    All Pharmacies ({loading ? '...' : allRows.length.toLocaleString()})
                  </div>
                  <button
                    type="button"
                    role="menuitem"
                    className="cust-dropdown-menu__item"
                    onClick={() => void handleExportAging('xlsx', true)}
                  >
                    <span>All Pharmacies Excel (.xlsx)</span>
                  </button>
                  <button
                    type="button"
                    role="menuitem"
                    className="cust-dropdown-menu__item"
                    onClick={() => void handleExportAging('xls', true)}
                  >
                    <span>All Pharmacies Legacy Excel (.xls)</span>
                  </button>
                  <button
                    type="button"
                    role="menuitem"
                    className="cust-dropdown-menu__item"
                    onClick={() => void handleExportAging('csv', true)}
                  >
                    <span>All Pharmacies CSV (.csv)</span>
                  </button>
                </>
              )}
            </div>
          )}
        </div>
      </>
    );
  };

  const renderPeriodControls = () => (
    <div className="ar-period-controls">
      <span className="ar-period-label">Report Period:</span>
      <button
        type="button"
        onClick={() => updateMonth((prev) => shiftMonth(prev, -1))}
        className="cust-btn cust-btn--secondary cust-btn--sm"
        title="Previous Month"
        aria-label="Previous Month"
      >
        <ChevronLeft />
      </button>

      <select
        value={selMonth}
        onChange={(e) => updateMonth(`${selYear}-${e.target.value}`)}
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
        onChange={(e) => updateMonth(`${e.target.value}-${selMonth}`)}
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
        onClick={() => updateMonth((prev) => shiftMonth(prev, 1))}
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
                  {flaggedCount > 0 ? (
                    <>
                      {flaggedCount.toLocaleString()} unreadable/flagged{' '}
                      {flaggedCount === 1 ? 'invoice' : 'invoices'}
                      {flaggedTotal > 0 ? ` totaling ${fmtMoney(flaggedTotal)}` : ''} (excluded from aging)
                    </>
                  ) : unappliedCount > 0 ? (
                    <>
                      {unappliedCount.toLocaleString()} unapplied{' '}
                      {unappliedCount === 1 ? 'payment' : 'payments'} totaling {fmtMoney(unappliedTotal)}
                    </>
                  ) : (
                    <>
                      {termsNotSetCount.toLocaleString()} active{' '}
                      {termsNotSetCount === 1 ? 'customer' : 'customers'} without payment terms
                    </>
                  )}
                </div>
                <div className="ar-review-banner__sub">
                  {flaggedCount > 0 && 'These flagged invoices are excluded from the aging buckets until resolved.'}
                  {unappliedCount > 0 && (
                    <>
                      {flaggedCount > 0 ? ' ' : ''}
                      {flaggedCount > 0 ? 'Also ' : ''}
                      {unappliedCount.toLocaleString()} unapplied payment(s) totaling {fmtMoney(unappliedTotal)}.
                    </>
                  )}
                  {termsNotSetCount > 0 && (
                    <>
                      {flaggedCount > 0 || unappliedCount > 0 ? ' Also ' : ''}
                      {termsNotSetCount.toLocaleString()} active customer(s) currently without payment terms
                      {flaggedCount === 0 && unappliedCount === 0 ? ' (defaulting to NET30).' : '.'}
                    </>
                  )}
                </div>
              </div>
            </div>
            <button
              type="button"
              onClick={() => openReviewModal()}
              className="cust-btn cust-btn--review cust-btn--sm"
            >
              {canEditAnyReview ? <Pencil /> : <Eye />}
              <span>{canEditAnyReview ? 'Inspect & Fix Queue' : 'Inspect Review Queue'}</span>
            </button>
          </div>
        )}

        {/* Duplicate Invoice Alert Banner */}
        {duplicateSkippedCount > 0 && (
          <div className="ar-review-banner" role="alert">
            <div className="ar-review-banner__left">
              <span className="ar-review-banner__icon" aria-hidden="true">
                <AlertTriangle />
              </span>
              <div>
                <div className="ar-review-banner__title">
                  {duplicateSkippedCount.toLocaleString()} duplicate invoice{' '}
                  {duplicateSkippedCount === 1 ? 'row' : 'rows'} detected and skipped in calculation
                </div>
                <div className="ar-review-banner__sub">
                  Duplicate entries sharing the same pharmacy and invoice # were de-duplicated so AR is not double-billed. Inspect Main Tracker if distinct adjustments were intended.
                </div>
              </div>
            </div>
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
                  href={agingService.summaryPdfUrl({
                    month,
                    mode: 'preview',
                    search,
                    quickFilter,
                    onlyNeedsReview,
                    sortCol,
                    sortDir,
                  })}
                  target="_blank"
                  rel="noreferrer"
                  className="cust-btn cust-btn--secondary cust-btn--sm"
                  title="View Summary Report PDF"
                >
                  <FileText className="ar-pdf-icon" />
                  <span>View PDF</span>
                </a>
                <a
                  href={agingService.summaryPdfUrl({
                    month,
                    mode: 'download',
                    search,
                    quickFilter,
                    onlyNeedsReview,
                    sortCol,
                    sortDir,
                  })}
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
                  <tr className="ar-sum-balance">
                    <td>AR Balance</td>
                    <td colSpan={2}>{fmtMoney(sumArBalance)}</td>
                  </tr>
                  <tr className="ar-sum-collections">
                    <td>Collections</td>
                    <td>{fmtMoney(sumCollections)}</td>
                    <td>{sumCollectionPct.toFixed(2)}%</td>
                  </tr>
                  <tr className="ar-sum-total-ar">
                    <td>Total Due ({monthShort})</td>
                    <td colSpan={2}>{fmtMoney(sumTotalAr)}</td>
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
              {notifHighlight && (notifHighlight.pharmacy || notifHighlight.invNo || notifHighlight.trackerId > 0) && (
                <span className="cust-notif-focus-pill">
                  <span>
                    Highlighted: {notifHighlight.pharmacy || notifHighlight.invNo || `Tracker #${notifHighlight.trackerId}`}
                  </span>
                  <button
                    type="button"
                    onClick={() => setNotifHighlight(null)}
                    aria-label="Clear highlight"
                    title="Clear highlight"
                  >
                    <X className="w-3 h-3" />
                  </button>
                </span>
              )}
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
                  <span className="cust-chip__count">{quickCounts.needs_review}</span>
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
                    const availCm = Number(r.available_store_credit_total || 0);
                    const netAfterCm =
                      r.net_balance_after_cm != null ? Number(r.net_balance_after_cm) : bal - availCm;

                    const rowClasses = ['ar-row-clickable'];
                    if (hasPositiveBal) rowClasses.push('cust-row--green');
                    if (multiBucket) rowClasses.push('cust-row--yellow');
                    if (highlightedPharmacyKey && String(r.pharmacy_key || '') === highlightedPharmacyKey) {
                      rowClasses.push('cust-row--notif-highlight');
                    }

                    const balClass =
                      bal > 0.004
                        ? 'ar-cell-balance ar-cell-balance--owed'
                        : bal < -0.004
                          ? 'ar-cell-balance ar-cell-balance--credit'
                          : 'ar-cell-balance';

                    return (
                      <tr
                        key={r.pharmacy_key}
                        data-notif-row-id={`ar-${r.pharmacy_key}`}
                        className={rowClasses.join(' ')}
                        onClick={() => openPharmacy(r.pharmacy_key)}
                        title={`Click to view monthly invoice drilldown for ${r.pharmacy_name}`}
                      >
                        <td>
                          <div className="cust-pharm-name">{r.pharmacy_name}</div>
                          {(r.terms_display || cmCount > 0 || Number(r.needs_review_count || 0) > 0 || Number(r.unapplied_payment_count || 0) > 0) && (
                            <div className="ar-pharm-meta">
                              {r.terms_display && (
                                <span className="cust-no-chip ar-terms-chip">{r.terms_display}</span>
                              )}
                              {Number(r.needs_review_count || 0) > 0 && (
                                <span className="ar-cm-pill" title="Flagged / unreadable invoice(s) excluded from aging">
                                  Flagged ({r.needs_review_count})
                                </span>
                              )}
                              {Number(r.unapplied_payment_count || 0) > 0 && (
                                <span className="ar-cm-pill" title="Unapplied / prepaid payment(s)">
                                  Unapplied ({r.unapplied_payment_count})
                                </span>
                              )}
                              {cmCount > 0 && (
                                <span
                                  className="ar-cm-pill"
                                  title={`${cmCount} credit memo(s) on file (-${fmtMoney(cmTotal)} issued; -${fmtMoney(availCm)} available credit)`}
                                >
                                  CM ({cmCount}): -{fmtMoney(availCm > 0.004 ? availCm : cmTotal)}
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
                          {availCm > 0.004 && (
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

      <AgingDetailModal
        detailLoading={detailLoading}
        detailPharmacy={detailPharmacy}
        detailTab={detailTab}
        onDetailTabChange={setDetailTab}
        monthLabel={report?.month_label || month}
        asOfDate={report?.as_of_date || '--'}
        timezone={report?.timezone || 'America/New_York'}
        canOverrideDueDate={Boolean(perms.can_override_due_date)}
        highlightTrackerId={notifHighlight?.trackerId || 0}
        highlightInvNo={notifHighlight?.invNo || ''}
        onOpenOverride={(trackerId, invNo, due) => {
          setOverrideReason('');
          setOverrideModal({ open: true, trackerId, invNo, due });
        }}
        onClose={() => {
          setDetailPharmacy(null);
          setDetailLoading(false);
        }}
      />

      <AgingPeriodModals
        monthLabel={report?.month_label || month}
        busyPeriod={busyPeriod}
        closeOpen={closeOpen}
        onCloseCloseModal={() => {
          if (!busyPeriod) setCloseOpen(false);
        }}
        onConfirmCloseMonth={handleCloseMonth}
        reopenOpen={reopenOpen}
        universalPwd={universalPwd}
        onUniversalPwdChange={setUniversalPwd}
        reopenReason={reopenReason}
        onReopenReasonChange={setReopenReason}
        onCloseReopenModal={() => {
          if (!busyPeriod) {
            setReopenOpen(false);
            setUniversalPwd('');
            setReopenReason('');
          }
        }}
        onConfirmReopenMonth={handleReopenMonth}
        overrideModal={overrideModal}
        overrideReason={overrideReason}
        onOverrideDueChange={(due) => setOverrideModal((prev) => ({ ...prev, due }))}
        onOverrideReasonChange={setOverrideReason}
        onCloseOverrideModal={() => setOverrideModal({ open: false, trackerId: 0, invNo: '', due: '' })}
        onConfirmOverrideDue={handleOverrideDue}
      />

      <AgingReviewModal
        open={reviewModalOpen}
        initialTab={reviewInitialTab}
        onClose={() => setReviewModalOpen(false)}
        month={month}
        monthLabel={report?.month_label || month}
        isClosed={isClosed}
        canResolveReview={canResolveReview}
        canEditTerms={canEditTerms}
        customersList={customersList}
        needsReview={report?.needs_review}
        allRows={allRows}
        onReloadReport={loadReport}
      />
    </div>
  );
};
