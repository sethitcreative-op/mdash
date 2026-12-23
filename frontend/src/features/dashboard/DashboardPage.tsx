import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  Activity,
  ArrowRight,
  BarChart3,
  Building2,
  Calendar,
  ClipboardList,
  Clock,
  DollarSign,
  Edit3,
  FileMinus,
  Plus,
  RefreshCw,
  ShoppingCart,
  Target,
  TrendingUp,
  Upload,
  Users,
  X,
} from 'lucide-react';
import { dashboardService, type DashboardFilterType } from '../../services';
import { currentMonthYm, fmtMoney, todayYmd } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { AppHeaderSlot } from '../../components/AppShell';
import { canManageAccounting, canManageCreditMemos } from '../../types';
import type { DashboardData } from '../../types';
import './dashboard.css';

const PERIOD_OPTIONS: { value: 'today' | 'week' | 'month' | 'year'; label: string }[] = [
  { value: 'today', label: 'Today' },
  { value: 'week', label: 'Week' },
  { value: 'month', label: 'Month' },
  { value: 'year', label: 'Year' },
];

function fmtPct(val: unknown): string {
  const num = Number(val ?? 0);
  const clean = Number.isFinite(num) ? num : 0;
  if (clean === 0) return '0%';
  if (Number.isInteger(clean)) return `${clean}%`;
  return `${Number(clean.toFixed(2))}%`;
}

function fmtCompactMoney(val: number): string {
  const abs = Math.abs(val);
  const sign = val < 0 ? '-' : '';
  if (abs >= 1_000_000) return `${sign}$${Number((abs / 1_000_000).toFixed(2))}M`;
  if (abs >= 1_000) return `${sign}$${Number((abs / 1_000).toFixed(1))}K`;
  if (abs === 0) return '$0';
  return `${sign}$${Math.round(abs)}`;
}

function niceScaleMax(rawMax: number): number {
  if (rawMax <= 0) return 100;
  const exp = Math.pow(10, Math.floor(Math.log10(rawMax)));
  const frac = rawMax / exp;
  let niceFrac = 10;
  if (frac <= 1) niceFrac = 1;
  else if (frac <= 1.2) niceFrac = 1.2;
  else if (frac <= 1.5) niceFrac = 1.5;
  else if (frac <= 2) niceFrac = 2;
  else if (frac <= 2.5) niceFrac = 2.5;
  else if (frac <= 3) niceFrac = 3;
  else if (frac <= 4) niceFrac = 4;
  else if (frac <= 5) niceFrac = 5;
  else if (frac <= 6) niceFrac = 6;
  else if (frac <= 8) niceFrac = 8;
  return niceFrac * exp;
}

function buildSmoothPath(pts: { x: number; y: number }[], minY: number, maxY: number): string {
  if (pts.length === 0) return '';
  if (pts.length === 1) return `M ${pts[0].x.toFixed(1)} ${pts[0].y.toFixed(1)}`;
  const clampY = (y: number) => Math.max(minY, Math.min(maxY, y));
  let d = `M ${pts[0].x.toFixed(1)} ${pts[0].y.toFixed(1)}`;
  for (let i = 0; i < pts.length - 1; i++) {
    const p0 = pts[i === 0 ? i : i - 1];
    const p1 = pts[i];
    const p2 = pts[i + 1];
    const p3 = pts[i + 2 < pts.length ? i + 2 : i + 1];
    const cp1x = p1.x + (p2.x - p0.x) / 6;
    const cp1y = clampY(p1.y + (p2.y - p0.y) / 6);
    const cp2x = p2.x - (p3.x - p1.x) / 6;
    const cp2y = clampY(p2.y - (p3.y - p1.y) / 6);
    d += ` C ${cp1x.toFixed(1)} ${cp1y.toFixed(1)}, ${cp2x.toFixed(1)} ${cp2y.toFixed(1)}, ${p2.x.toFixed(1)} ${p2.y.toFixed(1)}`;
  }
  return d;
}

function getInitials(name: string): string {
  const parts = String(name || '?').trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return '?';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[1][0]).toUpperCase();
}

function getSlotDateRange(
  startDateStr: string | undefined,
  filterType: DashboardFilterType,
  slotIdx: number,
): { start: string; end: string } | null {
  if (!startDateStr || !/^\d{4}-\d{2}-\d{2}$/.test(startDateStr)) return null;
  const [y, m, d] = startDateStr.split('-').map(Number);
  if (filterType === 'year') {
    const monthNum = slotIdx + 1;
    if (monthNum < 1 || monthNum > 12) return null;
    const mm = String(monthNum).padStart(2, '0');
    const lastDay = new Date(Date.UTC(y, monthNum, 0)).getUTCDate();
    return {
      start: `${y}-${mm}-01`,
      end: `${y}-${mm}-${String(lastDay).padStart(2, '0')}`,
    };
  }
  const dt = new Date(Date.UTC(y, m - 1, d + slotIdx));
  const ymd = dt.toISOString().slice(0, 10);
  return { start: ymd, end: ymd };
}

export const DashboardPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const role = user?.role || 'EMPLOYEE';
  const canAccounting = canManageAccounting(role);
  const canPayments = role === 'ADMIN' || role === 'ACCOUNTING';

  const [filterType, setFilterType] = useState<DashboardFilterType>('month');
  const [monthValue, setMonthValue] = useState(currentMonthYm());
  const [yearValue, setYearValue] = useState(() => String(new Date().getFullYear()));
  const [dateValue, setDateValue] = useState(todayYmd);
  const [data, setData] = useState<DashboardData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const [goalOpen, setGoalOpen] = useState(false);
  const [goalInput, setGoalInput] = useState('');
  const [savingGoal, setSavingGoal] = useState(false);
  const [hoveredSlot, setHoveredSlot] = useState<number | null>(null);
  const [pinnedSlot, setPinnedSlot] = useState<number | null>(null);
  const [hoveredOrderSlot, setHoveredOrderSlot] = useState<number | null>(null);

  useEffect(() => {
    setPinnedSlot(null);
    setHoveredSlot(null);
    setHoveredOrderSlot(null);
  }, [filterType, monthValue, yearValue, dateValue]);

  useEffect(() => {
    if (pinnedSlot === null) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setPinnedSlot(null);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [pinnedSlot]);

  const loadData = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const res = await dashboardService.getDashboard(filterType, monthValue, yearValue, dateValue);
      if (res?.success && res.data) {
        setData(res.data);
      }
    } catch (err: any) {
      setError(err?.message || 'Failed to load dashboard metrics.');
    } finally {
      setLoading(false);
    }
  }, [filterType, monthValue, yearValue, dateValue]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const handleSaveGoal = async (e: React.FormEvent) => {
    e.preventDefault();
    setSavingGoal(true);
    try {
      const res = await dashboardService.updateGoal(filterType, monthValue, goalInput, yearValue, dateValue);
      if (res?.success) {
        notify(res.message || 'Goal updated.', 'success');
        setGoalOpen(false);
        loadData();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save goal.', 'error');
    } finally {
      setSavingGoal(false);
    }
  };

  // Normalized metrics & derived non-duplicate KPIs
  const totalSales = Math.max(0, Number(data?.total_sales || 0));
  const totalOrders = Math.max(0, Number(data?.total_orders || 0));
  const totalCollection = Math.max(0, Number(data?.total_collection || 0));
  const uncollectedAmount = Math.max(0, Number(data?.uncollected_amount || 0));
  const salesGoal = Math.max(0, Number(data?.sales_goal || 0));
  const goalRemaining = Math.max(0, Number(data?.goal_remaining || 0));
  const cmAmount = Math.max(0, Number(data?.credit_memo_amount || 0));
  const cmCount = Math.max(0, Number(data?.credit_memo_count || 0));

  const netRealizedSales = totalSales - cmAmount;
  const netRetentionPct = totalSales > 0 ? Math.min(100, Math.max(0, (netRealizedSales / totalSales) * 100)) : 0;
  const avgOrderValue = totalOrders > 0 ? totalSales / totalOrders : 0;
  const goalExceededBy = salesGoal > 0 && totalSales > salesGoal ? totalSales - salesGoal : 0;

  // KPI meter widths
  const goalPctVal = Math.max(0, Number(data?.goal_percent || 0));
  const collPctVal = Math.max(0, Number(data?.collection_percent || 0));
  const cmPctVal = Math.max(0, Number(data?.credit_memo_percent || 0));
  const goalBarPct = Math.min(100, goalPctVal);
  const collBarPct = Math.min(100, collPctVal);
  const cmBarPct = Math.min(100, cmPctVal);

  // Period badge text (exact query window)
  const periodLabel = data
    ? data.start_date === data.end_date
      ? data.start_date
      : `${data.start_date} to ${data.end_date}`
    : 'Loading...';

  // Sales vs Collections SVG Chart geometry
  const chartLabels = data?.chart_labels || [];
  const salesTrend = (data?.sales_trend || []).map((v) => Math.max(0, Number(v) || 0));
  const ordersTrend = (data?.orders_trend || []).map((v) => Math.max(0, Number(v) || 0));
  const collectionTrend = (data?.collection_trend || []).map((v) => Math.max(0, Number(v) || 0));
  const rawMaxChart = Math.max(0, ...salesTrend, ...collectionTrend);
  const yMax = niceScaleMax(rawMaxChart);
  const svgW = 720;
  const svgH = 224;
  const padLeft = 58;
  const padRight = 16;
  const padTop = 18;
  const padBottom = 30;
  const plotW = svgW - padLeft - padRight;
  const plotH = svgH - padTop - padBottom;
  const baselineY = padTop + plotH;
  const slotCount = chartLabels.length;
  const slotW = slotCount > 0 ? plotW / slotCount : plotW;
  const barW = Math.min(14, Math.max(3.5, slotW * 0.28));
  const barGap = Math.min(4, Math.max(1.5, slotW * 0.08));

  let peakIdx = -1;
  let peakCombined = 0;
  let peakSalesIdx = -1;
  let peakSalesVal = 0;
  let peakOrderIdx = -1;
  let maxOrdersCount = 0;
  let activeOrderBuckets = 0;
  for (let i = 0; i < slotCount; i++) {
    const sVal = salesTrend[i] || 0;
    const cVal = collectionTrend[i] || 0;
    const oVal = ordersTrend[i] || 0;
    if (sVal + cVal > peakCombined) {
      peakCombined = sVal + cVal;
      peakIdx = i;
    }
    if (sVal > peakSalesVal) {
      peakSalesVal = sVal;
      peakSalesIdx = i;
    }
    if (oVal > maxOrdersCount) {
      maxOrdersCount = oVal;
      peakOrderIdx = i;
    }
    if (oVal > 0 || sVal > 0) {
      activeOrderBuckets += 1;
    }
  }
  if (peakSalesIdx === -1 && peakOrderIdx >= 0) {
    peakSalesIdx = peakOrderIdx;
  }

  const salesPoints = chartLabels.map((_, idx) => {
    const sVal = salesTrend[idx] || 0;
    const cx = padLeft + (idx + 0.5) * slotW;
    const y = baselineY - (sVal / yMax) * plotH;
    return { x: cx, y };
  });

  const salesCurvePath = slotCount >= 2 && rawMaxChart > 0 ? buildSmoothPath(salesPoints, padTop, baselineY) : '';
  const salesAreaPath =
    salesCurvePath && salesPoints.length >= 2
      ? `${salesCurvePath} L ${salesPoints[salesPoints.length - 1].x.toFixed(1)} ${baselineY.toFixed(1)} L ${salesPoints[0].x.toFixed(1)} ${baselineY.toFixed(1)} Z`
      : '';

  const maxLabelLen = chartLabels.reduce((m, s) => Math.max(m, String(s).length), 0);
  const minLabelPx = Math.max(36, maxLabelLen * 7.2 + 12);
  const labelStep = Math.max(1, Math.ceil(minLabelPx / Math.max(1, slotW)));

  // Order Activity mini-chart geometry & top account concentration
  const ordersSvgW = 320;
  const ordersSvgH = 74;
  const ordersPadX = 4;
  const ordersPadTop = 8;
  const ordersPadBottom = 6;
  const ordersPlotW = ordersSvgW - ordersPadX * 2;
  const ordersPlotH = ordersSvgH - ordersPadTop - ordersPadBottom;
  const ordersBaseY = ordersPadTop + ordersPlotH;
  const ordersSlotW = slotCount > 0 ? ordersPlotW / slotCount : ordersPlotW;
  const ordersBarW = Math.min(18, Math.max(4, ordersSlotW * 0.62));
  const activeOrderSlot =
    hoveredOrderSlot !== null && hoveredOrderSlot >= 0 && hoveredOrderSlot < slotCount ? hoveredOrderSlot : null;

  const topPharmacies = data?.top_pharmacies || [];
  const top3Pharmacies = topPharmacies.slice(0, 3);
  const top3Sales = top3Pharmacies.reduce((sum, item) => sum + Math.max(0, Number(item.sales) || 0), 0);
  const top3SharePct = totalSales > 0 ? Math.min(100, (top3Sales / totalSales) * 100) : 0;

  // Credit Memos by Pharmacy ranked proportions
  const cmItems = [...(data?.pharmacy_cm_breakdown || [])].sort((a, b) => (Number(b.amount) || 0) - (Number(a.amount) || 0));
  const maxCmAmount = Math.max(1, ...cmItems.map((item) => Math.max(0, Number(item.amount) || 0)));

  // Active tooltip positioning for Sales vs Collections SVG
  const rawActiveSlot = pinnedSlot !== null ? pinnedSlot : hoveredSlot;
  const activeSlot = rawActiveSlot !== null && rawActiveSlot >= 0 && rawActiveSlot < slotCount ? rawActiveSlot : null;
  const activeSlotRange = activeSlot !== null ? getSlotDateRange(data?.start_date, filterType, activeSlot) : null;
  const activeRatio = activeSlot !== null ? (activeSlot + 0.5) / Math.max(1, slotCount) : 0.5;
  const tooltipStyle: React.CSSProperties =
    activeRatio < 0.2
      ? { left: '10px' }
      : activeRatio > 0.8
        ? { right: '10px' }
        : { left: `${(activeRatio * 100).toFixed(2)}%`, transform: 'translateX(-50%)' };

  const openGoalModal = () => {
    setGoalInput(String(data?.sales_goal ?? 1350000));
    setGoalOpen(true);
  };

  const yearOptions = (() => {
    const currentYr = new Date().getFullYear();
    const set = new Set<number>(data?.available_years || []);
    for (let y = 2023; y <= currentYr; y += 1) {
      set.add(y);
    }
    const selYr = Number(yearValue);
    if (Number.isFinite(selYr) && selYr >= 2000) {
      set.add(selYr);
    }
    return Array.from(set).sort((a, b) => b - a);
  })();

  return (
    <>
      <AppHeaderSlot>
        <div className="rec-filter-bar erp-scroll-thin">
          <div className="rec-filter-group">
            <span className="rec-filter-label">
              <Calendar aria-hidden="true" />
              <span className="hidden sm:inline">Period</span>
            </span>
            <div className="dash-period-pills" role="group" aria-label="Dashboard period filter">
              {PERIOD_OPTIONS.map((opt) => (
                <button
                  key={opt.value}
                  type="button"
                  onClick={() => setFilterType(opt.value)}
                  aria-pressed={filterType === opt.value}
                  className={`dash-period-btn ${filterType === opt.value ? 'dash-period-btn--active' : ''}`}
                >
                  {opt.label}
                </button>
              ))}
            </div>
            {filterType === 'month' && (
              <input
                type="month"
                value={monthValue}
                onChange={(e) => setMonthValue(e.target.value)}
                className="rec-month-input"
                aria-label="Select month"
              />
            )}
            {filterType === 'year' && (
              <select
                value={yearValue}
                onChange={(e) => setYearValue(e.target.value)}
                className="rec-month-input"
                aria-label="Select year"
              >
                {yearOptions.map((yr) => (
                  <option key={yr} value={String(yr)}>
                    {yr}
                  </option>
                ))}
              </select>
            )}
          </div>

          <div
            className={`dash-date-pill ${filterType === 'date' ? 'dash-date-pill--active' : ''}`}
          >
            <button
              type="button"
              onClick={() => {
                if (!dateValue) setDateValue(todayYmd());
                setFilterType('date');
              }}
              className="dash-date-pill__btn"
              aria-pressed={filterType === 'date'}
              title="Filter dashboard by this date"
            >
              Date
            </button>
            <input
              type="date"
              value={dateValue}
              onChange={(e) => {
                const next = e.target.value;
                if (next) {
                  setDateValue(next);
                  setFilterType('date');
                } else {
                  setDateValue(todayYmd());
                  setFilterType('month');
                }
              }}
              className="dash-date-pill__input"
              aria-label="Filter dashboard by date"
            />
          </div>
        </div>
      </AppHeaderSlot>

      <div className="cust-page rec-page">
        <div className="cust-inner">
          <header className="cust-header">
            <div className="cust-header__titles">
              <div className="dash-title-row">
                <h1 className="cust-title">Dashboard</h1>
                <span className="cust-count-pill rec-period-pill">{periodLabel}</span>
              </div>
              <p className="cust-subtitle">
                Real-time billed sales, processed collections, credit memos &amp; live work queues
              </p>
            </div>
            <div className="cust-header__actions">
              <button
                type="button"
                onClick={loadData}
                disabled={loading}
                className="cust-btn cust-btn--secondary"
              >
                <RefreshCw className={loading ? 'animate-spin' : ''} aria-hidden="true" />
                <span>Refresh</span>
              </button>
              <Link to="/aging" className="cust-btn cust-btn--secondary">
                <BarChart3 aria-hidden="true" />
                <span>Aging Report</span>
              </Link>
              <Link to="/erp?view=new_sales_order" className="cust-btn cust-btn--primary">
                <Plus aria-hidden="true" />
                <span>New Sales Order</span>
              </Link>
            </div>
          </header>

          {error && (
            <div className="cust-error-banner dash-error-banner" role="alert">
              {error}
            </div>
          )}

        {/* Financial & Operations Overview Summary Card */}
        <section className="cust-card rec-section-card" aria-labelledby="dashOverviewTitle">
          <div className="rec-section-head">
            <div className="rec-section-head__left">
              <span className="cust-card-icon rec-section-icon" aria-hidden="true">
                <TrendingUp />
              </span>
              <div>
                <h2 id="dashOverviewTitle" className="cust-card-title rec-section-title">
                  Financial &amp; Operations Overview
                </h2>
                <p className="cust-card-sub rec-section-sub">
                  Period performance, recovery pacing, target progress &amp; credit impact
                </p>
              </div>
            </div>
            <div className="rec-section-head__actions">
              <button
                type="button"
                onClick={openGoalModal}
                className="cust-btn cust-btn--secondary cust-btn--sm"
              >
                <Edit3 aria-hidden="true" />
                <span>Edit Period Goal</span>
              </button>
              {canPayments && (
                <Link to="/trackers?tab=cards" className="cust-btn cust-btn--secondary cust-btn--sm">
                  <span>Credit Cards Vault</span>
                  <ArrowRight aria-hidden="true" />
                </Link>
              )}
            </div>
          </div>

          <div className="fin-kpi-grid">
            {/* 1. Total Sales */}
            <article className="fin-kpi-card fin-kpi-card--sales">
              <div className="fin-kpi-top">
                <span className="fin-pill fin-pill--blue">
                  <span className="fin-pill__dot" aria-hidden="true" />
                  Total Sales (USD)
                </span>
                <span className="dash-kpi-chip dash-kpi-chip--blue" aria-hidden="true">
                  <DollarSign />
                </span>
              </div>
              <p className="fin-kpi-value">{loading ? '—' : fmtMoney(totalSales)}</p>
              <p className="fin-kpi-caption">
                {totalOrders} {totalOrders === 1 ? 'order' : 'orders'} recorded
              </p>
              <div
                className="fin-progress fin-progress--blue"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(netRetentionPct)}
                aria-label="Net sales retention after credit memos"
              >
                <span className="fin-progress__fill fin-progress__fill--blue" style={{ width: `${netRetentionPct}%` }} />
              </div>
              <div className="fin-kpi-footer">
                <span>
                  Net: <strong className="dash-kpi-strong">{loading ? '—' : fmtMoney(netRealizedSales)}</strong>
                </span>
                <Link to="/trackers" className="dash-kpi-action dash-kpi-action--blue">
                  <span>View orders</span>
                  <ArrowRight aria-hidden="true" />
                </Link>
              </div>
            </article>

            {/* 2. Collections */}
            <article className="fin-kpi-card fin-kpi-card--collection">
              <div className="fin-kpi-top">
                <span className="fin-pill fin-pill--teal">
                  <span className="fin-pill__dot" aria-hidden="true" />
                  Collections
                </span>
                <span className="dash-kpi-chip dash-kpi-chip--teal" aria-hidden="true">
                  <TrendingUp />
                </span>
              </div>
              <p className="fin-kpi-value dash-kpi-value--teal">{loading ? '—' : fmtMoney(totalCollection)}</p>
              <p
                className="fin-kpi-caption"
                title="Collections received during this period divided by sales billed in the same period (payment-term aging & carry-over balances are tracked in Aging Report)."
              >
                {fmtPct(data?.collection_percent)} of period sales collected
              </p>
              <div
                className="fin-progress fin-progress--teal"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(collBarPct)}
                aria-label="Collections percentage of sales"
              >
                <span className="fin-progress__fill fin-progress__fill--teal" style={{ width: `${collBarPct}%` }} />
              </div>
              <div className="fin-kpi-footer">
                <span>
                  Uncollected: <strong className="dash-kpi-strong">{loading ? '—' : fmtMoney(uncollectedAmount)}</strong>
                </span>
                <Link to="/trackers?tab=open" className="dash-kpi-action dash-kpi-action--teal">
                  <span>Follow up</span>
                  <ArrowRight aria-hidden="true" />
                </Link>
              </div>
            </article>

            {/* 3. Hero Sales Goal Progress */}
            <article className="fin-kpi-card fin-kpi-card--goal">
              <div className="fin-kpi-top">
                <span className="fin-pill fin-pill--hero">
                  <span className="fin-pill__dot" aria-hidden="true" />
                  Sales Goal
                </span>
                <span className="dash-kpi-chip dash-kpi-chip--hero" aria-hidden="true">
                  <Target />
                </span>
              </div>
              <p className="fin-kpi-value">{loading ? '—' : fmtMoney(salesGoal)}</p>
              <p className="fin-kpi-caption">
                {loading
                  ? 'Loading target progress...'
                  : goalExceededBy > 0
                    ? `Target exceeded by ${fmtMoney(goalExceededBy)}`
                    : `${fmtMoney(goalRemaining)} remaining to target`}
              </p>
              <div
                className="fin-progress fin-progress--hero"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(goalBarPct)}
                aria-label="Sales goal completion progress"
              >
                <span className="fin-progress__fill fin-progress__fill--hero" style={{ width: `${goalBarPct}%` }} />
              </div>
              <div className="fin-kpi-footer">
                <span className="fin-kpi-pct fin-kpi-pct--hero">{fmtPct(data?.goal_percent)} achieved</span>
                <button
                  type="button"
                  onClick={openGoalModal}
                  className="rec-goal-edit-btn"
                  title="Edit Goal"
                >
                  <Edit3 aria-hidden="true" />
                  <span>Edit goal</span>
                </button>
              </div>
            </article>

            {/* 4. Credit Memos */}
            <article className="fin-kpi-card fin-kpi-card--cm">
              <div className="fin-kpi-top">
                <span className="fin-pill fin-pill--amber">
                  <span className="fin-pill__dot" aria-hidden="true" />
                  Credit Memos
                </span>
                <span className="dash-kpi-chip dash-kpi-chip--amber" aria-hidden="true">
                  <FileMinus />
                </span>
              </div>
              <p className="fin-kpi-value dash-kpi-value--amber">{loading ? '—' : fmtMoney(cmAmount)}</p>
              <p className="fin-kpi-caption">
                {cmCount} {cmCount === 1 ? 'memo' : 'memos'} issued in period
              </p>
              <div
                className="fin-progress fin-progress--amber"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(cmBarPct)}
                aria-label="Credit memos share of sales"
              >
                <span
                  className="fin-progress__fill fin-progress__fill--amber"
                  data-has-value={cmAmount > 0 ? 'true' : 'false'}
                  style={{ width: `${cmBarPct}%` }}
                />
              </div>
              <div className="fin-kpi-footer">
                <span>
                  Share: <strong className="dash-kpi-strong">{fmtPct(data?.credit_memo_percent)}</strong>
                </span>
                {canManageCreditMemos(role) && (
                  <Link to="/credit-memos" className="dash-kpi-action dash-kpi-action--amber">
                    <span>Manage</span>
                    <ArrowRight aria-hidden="true" />
                  </Link>
                )}
              </div>
            </article>
          </div>
        </section>

        {/* Live Queue / Operations Shortcut Cards */}
        <section className="dash-ops-grid" aria-label="Live queue shortcuts">
          <Link to="/trackers?tab=open" className="dash-ops-card ops-kpi-card--compact dash-ops-card--amber">
            <div className="dash-ops-card__row">
              <div className="dash-ops-card__left">
                <span className="dash-ops-icon dash-ops-icon--amber" aria-hidden="true">
                  <Clock />
                </span>
                <div className="min-w-0">
                  <div className="dash-ops-label">Open Invoices</div>
                  <div className="dash-ops-val">{data?.counters?.open_invoices ?? 0}</div>
                </div>
              </div>
              <span className="dash-ops-arrow" aria-hidden="true">
                <ArrowRight className="w-4 h-4" />
              </span>
            </div>
            <div className="dash-ops-card__meta">
              <span>Awaiting payment settlement</span>
              <span className="dash-ops-cta dash-ops-cta--amber">Open tracker →</span>
            </div>
          </Link>

          <Link to="/trackers?tab=process" className="dash-ops-card ops-kpi-card--compact dash-ops-card--blue">
            <div className="dash-ops-card__row">
              <div className="dash-ops-card__left">
                <span className="dash-ops-icon dash-ops-icon--blue" aria-hidden="true">
                  <ShoppingCart />
                </span>
                <div className="min-w-0">
                  <div className="dash-ops-label">Pending Process Queue</div>
                  <div className="dash-ops-val">{data?.counters?.pending_process ?? 0}</div>
                </div>
              </div>
              <span className="dash-ops-arrow" aria-hidden="true">
                <ArrowRight className="w-4 h-4" />
              </span>
            </div>
            <div className="dash-ops-card__meta">
              <span>Orders queued for processing</span>
              <span className="dash-ops-cta dash-ops-cta--blue">Process queue →</span>
            </div>
          </Link>

          <Link to="/customers" className="dash-ops-card ops-kpi-card--compact dash-ops-card--teal">
            <div className="dash-ops-card__row">
              <div className="dash-ops-card__left">
                <span className="dash-ops-icon dash-ops-icon--teal" aria-hidden="true">
                  <Users />
                </span>
                <div className="min-w-0">
                  <div className="dash-ops-label">Active Pharmacies</div>
                  <div className="dash-ops-val">{data?.counters?.active_customers ?? 0}</div>
                </div>
              </div>
              <span className="dash-ops-arrow" aria-hidden="true">
                <ArrowRight className="w-4 h-4" />
              </span>
            </div>
            <div className="dash-ops-card__meta">
              <span>Active customer accounts</span>
              <span className="dash-ops-cta dash-ops-cta--teal">View directory →</span>
            </div>
          </Link>
        </section>

        {/* Charts & Analytics Grid */}
        <section className="rec-analytics-grid fin-charts-grid" aria-label="Sales and account analytics">
          {/* 1. Sales vs Collections Trend (Indigo Card) */}
          <article className="rec-card rec-card--indigo dash-span-8">
            <div className="rec-card-head">
              <div className="rec-card-head__left">
                <span className="rec-icon-chip rec-icon-chip--indigo" aria-hidden="true">
                  <BarChart3 />
                </span>
                <div>
                  <h3>Sales vs Collections Trend</h3>
                  <p className="rec-card-sub">Billed sales compared against processed collections (click a bar to pin &amp; inspect)</p>
                </div>
              </div>
              <div className="rec-card-head__right">
                <div className="rec-legend-group" aria-label="Chart legend">
                  <span className="rec-legend-item">
                    <span className="rec-dot rec-dot--sales" aria-hidden="true" />
                    Sales
                  </span>
                  <span className="rec-legend-item">
                    <span className="rec-dot rec-dot--processed" aria-hidden="true" />
                    Collections
                  </span>
                </div>
                <Link
                  to={canAccounting ? '/erp?view=payment_breakdown' : '/trackers'}
                  className="cust-btn cust-btn--secondary cust-btn--sm"
                >
                  <span>{canAccounting ? 'Payment Breakdown' : 'View Tracker'}</span>
                  <ArrowRight aria-hidden="true" />
                </Link>
              </div>
            </div>

            <div className="dash-svg-wrap" onMouseLeave={() => setHoveredSlot(null)}>
              {chartLabels.length === 0 ? (
                <div className="dash-chart-empty">
                  {loading ? 'Loading sales and collection trend...' : 'No trend data recorded for this period.'}
                </div>
              ) : (
                <>
                  {activeSlot !== null && (
                    <div
                      className={`svp-tooltip ${pinnedSlot !== null ? 'svp-tooltip--pinned' : ''}`}
                      style={tooltipStyle}
                      role="dialog"
                      aria-label={`Details for ${chartLabels[activeSlot]}`}
                    >
                      <div className="svp-tooltip__day">
                        <span>{chartLabels[activeSlot]}</span>
                        {pinnedSlot !== null && (
                          <button
                            type="button"
                            onClick={() => setPinnedSlot(null)}
                            className="svp-tooltip__close"
                            aria-label="Close chart tooltip"
                          >
                            <X className="w-3 h-3" />
                          </button>
                        )}
                      </div>
                      <div className="svp-tooltip__row">
                        <span className="svp-tooltip__left">
                          <span className="svp-tooltip__dot svp-tooltip__dot--sales" aria-hidden="true" />
                          Sales
                        </span>
                        <span className="svp-tooltip__val">{fmtMoney(salesTrend[activeSlot] || 0)}</span>
                      </div>
                      <div className="svp-tooltip__row">
                        <span className="svp-tooltip__left">
                          <span className="svp-tooltip__dot svp-tooltip__dot--processed" aria-hidden="true" />
                          Collections
                        </span>
                        <span className="svp-tooltip__val">{fmtMoney(collectionTrend[activeSlot] || 0)}</span>
                      </div>
                      <div className="svp-tooltip__row">
                        <span className="svp-tooltip__left">
                          <span className="svp-tooltip__dot svp-tooltip__dot--orders" aria-hidden="true" />
                          Orders
                        </span>
                        <span className="svp-tooltip__val">{ordersTrend[activeSlot] || 0}</span>
                      </div>
                      {activeSlotRange && (
                        <Link
                          to={`/trackers?start_date=${activeSlotRange.start}&end_date=${activeSlotRange.end}`}
                          className="svp-tooltip__action"
                        >
                          <span>Inspect tracker entries</span>
                          <ArrowRight className="w-3 h-3" aria-hidden="true" />
                        </Link>
                      )}
                    </div>
                  )}

                  <svg
                    viewBox={`0 0 ${svgW} ${svgH}`}
                    className="dash-trend-svg"
                    role="img"
                    aria-label="Sales versus collections trend chart"
                  >
                    <defs>
                      <linearGradient id="dashSalesBarGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="#8B6CFF" />
                        <stop offset="100%" stopColor="#2F6BFF" />
                      </linearGradient>
                      <linearGradient id="dashCollBarGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="#2DD4BF" />
                        <stop offset="100%" stopColor="#10B981" />
                      </linearGradient>
                      <linearGradient id="dashSalesAreaGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="#7C5CFF" stopOpacity="0.16" />
                        <stop offset="100%" stopColor="#2F6BFF" stopOpacity="0.01" />
                      </linearGradient>
                      <linearGradient id="dashHoverGlowGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="#8B6CFF" stopOpacity="0.14" />
                        <stop offset="100%" stopColor="#2DD4BF" stopOpacity="0.03" />
                      </linearGradient>
                    </defs>

                    {/* Horizontal Gridlines & Y-axis ticks */}
                    {[0, 0.25, 0.5, 0.75, 1].map((frac) => {
                      const yPos = baselineY - frac * plotH;
                      const tickVal = yMax * frac;
                      const isZero = frac === 0;
                      return (
                        <g key={frac}>
                          <line
                            x1={padLeft}
                            y1={yPos}
                            x2={svgW - padRight}
                            y2={yPos}
                            stroke={isZero ? 'var(--rec-baseline)' : 'var(--rec-grid-line)'}
                            strokeWidth={isZero ? 1.2 : 1}
                            strokeDasharray={isZero ? '2 4' : undefined}
                          />
                          <text
                            x={padLeft - 10}
                            y={yPos + 4}
                            textAnchor="end"
                            className="dash-axis-tick"
                          >
                            {fmtCompactMoney(tickVal)}
                          </text>
                        </g>
                      );
                    })}

                    {/* Subtle Sales Area & Trend Curve */}
                    {salesAreaPath && <path d={salesAreaPath} fill="url(#dashSalesAreaGrad)" />}
                    {salesCurvePath && (
                      <path
                        d={salesCurvePath}
                        fill="none"
                        stroke="#6366F1"
                        strokeOpacity="0.48"
                        strokeWidth="1.75"
                        strokeLinecap="round"
                      />
                    )}

                    {/* Highlight Column Glow */}
                    {(() => {
                      const focusIdx = activeSlot !== null ? activeSlot : peakIdx;
                      if (focusIdx < 0 || focusIdx >= slotCount) return null;
                      const cx = padLeft + (focusIdx + 0.5) * slotW;
                      const glowW = Math.min(44, Math.max(22, slotW * 0.9));
                      return (
                        <rect
                          x={Math.max(padLeft, cx - glowW / 2)}
                          y={padTop}
                          width={glowW}
                          height={plotH}
                          rx="8"
                          fill="url(#dashHoverGlowGrad)"
                        />
                      );
                    })()}

                    {/* Paired Gradient Bars & Interactive Hit Zones */}
                    {chartLabels.map((lbl, idx) => {
                      const sVal = Math.max(0, Number(salesTrend[idx]) || 0);
                      const cVal = Math.max(0, Number(collectionTrend[idx]) || 0);
                      const sRawH = (sVal / yMax) * plotH;
                      const cRawH = (cVal / yMax) * plotH;
                      const sH = sVal > 0 ? Math.max(4, sRawH) : 0;
                      const cH = cVal > 0 ? Math.max(4, cRawH) : 0;

                      const cx = padLeft + (idx + 0.5) * slotW;
                      const sX = cx - barGap / 2 - barW;
                      const cX = cx + barGap / 2;
                      const sY = baselineY - sH;
                      const cY = baselineY - cH;
                      const rx = Math.min(barW / 2, 4.5);

                      const isActive = activeSlot === idx;
                      const isPeak = idx === peakIdx;
                      const showLabel = slotCount <= 12 || idx % labelStep === 0;

                      return (
                        <g key={lbl + idx}>
                          {sH > 0 && (
                            <rect
                              x={sX}
                              y={sY}
                              width={barW}
                              height={sH}
                              rx={rx}
                              fill="url(#dashSalesBarGrad)"
                              opacity={activeSlot !== null && !isActive ? 0.55 : 0.95}
                            />
                          )}
                          {cH > 0 && (
                            <rect
                              x={cX}
                              y={cY}
                              width={barW}
                              height={cH}
                              rx={rx}
                              fill="url(#dashCollBarGrad)"
                              opacity={activeSlot !== null && !isActive ? 0.55 : 0.95}
                            />
                          )}

                          {/* Active / Peak Indicator Ring */}
                          {(isActive || (activeSlot === null && isPeak && (sVal > 0 || cVal > 0))) && (
                            <>
                              {sVal > 0 && (
                                <circle
                                  cx={sX + barW / 2}
                                  cy={sY}
                                  r={isActive ? 4.2 : 3.6}
                                  fill="var(--rec-surface)"
                                  stroke="#2F6BFF"
                                  strokeWidth="2.4"
                                />
                              )}
                              {cVal > 0 && isActive && (
                                <circle
                                  cx={cX + barW / 2}
                                  cy={cY}
                                  r={4.2}
                                  fill="var(--rec-surface)"
                                  stroke="#10B981"
                                  strokeWidth="2.4"
                                />
                              )}
                            </>
                          )}

                          {showLabel && (
                            <text
                              x={cx}
                              y={svgH - 8}
                              textAnchor="middle"
                              className={`dash-axis-tick ${isActive || isPeak ? 'dash-axis-tick--peak' : ''}`}
                            >
                              {lbl}
                            </text>
                          )}

                          <rect
                            x={padLeft + idx * slotW}
                            y={padTop}
                            width={slotW}
                            height={plotH + padBottom}
                            className="dash-svg-hit"
                            tabIndex={0}
                            aria-label={`${lbl}: Sales ${fmtMoney(sVal)}, Collections ${fmtMoney(cVal)}`}
                            onMouseEnter={() => setHoveredSlot(idx)}
                            onFocus={() => setHoveredSlot(idx)}
                            onBlur={() => setHoveredSlot(null)}
                            onClick={() => setPinnedSlot((prev) => (prev === idx ? null : idx))}
                          />
                        </g>
                      );
                    })}
                  </svg>
                </>
              )}
            </div>
          </article>

          {/* 2. Order Activity & Pace (Emerald Card — non-duplicate benchmarks) */}
          <article className="rec-card rec-card--emerald dash-span-4">
            <div className="rec-card-head">
              <div className="rec-card-head__left">
                <span className="rec-icon-chip rec-icon-chip--emerald" aria-hidden="true">
                  <Activity />
                </span>
                <div>
                  <h3>Order Activity &amp; Pace</h3>
                  <p className="rec-card-sub">Order volume distribution &amp; unit benchmarks</p>
                </div>
              </div>
              <div className="rec-card-head__right">
                <span className="rec-badge rec-badge--emerald">
                  {activeOrderBuckets} active {filterType === 'year' ? (activeOrderBuckets === 1 ? 'mo' : 'mos') : (activeOrderBuckets === 1 ? 'day' : 'days')}
                </span>
                <Link to="/erp?view=sales_orders" className="cust-btn cust-btn--secondary cust-btn--sm">
                  <span>Sales Orders</span>
                  <ArrowRight aria-hidden="true" />
                </Link>
              </div>
            </div>

            <div className="dash-activity-layout">
              <div className="dash-orders-chart-box" onMouseLeave={() => setHoveredOrderSlot(null)}>
                <div className="dash-orders-chart-head">
                  <span className="dash-orders-chart-title">Order volume trend</span>
                  <span className="dash-orders-chart-readout">
                    {activeOrderSlot !== null
                      ? `${chartLabels[activeOrderSlot]} · ${ordersTrend[activeOrderSlot] || 0} ${(ordersTrend[activeOrderSlot] || 0) === 1 ? 'order' : 'orders'}`
                      : peakOrderIdx >= 0
                        ? `Peak: ${chartLabels[peakOrderIdx]} (${maxOrdersCount})`
                        : 'No orders'}
                  </span>
                </div>

                {slotCount === 0 || maxOrdersCount === 0 ? (
                  <div className="dash-orders-empty">
                    {loading ? 'Loading order volume...' : 'No order volume recorded for this period.'}
                  </div>
                ) : (
                  <svg
                    viewBox={`0 0 ${ordersSvgW} ${ordersSvgH}`}
                    className="dash-orders-svg"
                    role="img"
                    aria-label="Order volume distribution across the period"
                  >
                    <defs>
                      <linearGradient id="dashOrdersBarGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="#34D399" />
                        <stop offset="100%" stopColor="#0EA5A4" />
                      </linearGradient>
                    </defs>
                    <line
                      x1={ordersPadX}
                      y1={ordersBaseY}
                      x2={ordersSvgW - ordersPadX}
                      y2={ordersBaseY}
                      stroke="var(--rec-baseline)"
                      strokeWidth="1"
                      strokeDasharray="2 3"
                    />
                    {chartLabels.map((lbl, idx) => {
                      const cnt = ordersTrend[idx] || 0;
                      const barH = cnt > 0 ? Math.max(4, (cnt / maxOrdersCount) * ordersPlotH) : 0;
                      const cx = ordersPadX + (idx + 0.5) * ordersSlotW;
                      const bx = cx - ordersBarW / 2;
                      const by = ordersBaseY - barH;
                      const isActive = activeOrderSlot === idx;
                      const isPeak = idx === peakOrderIdx;
                      return (
                        <g key={`${lbl}-ord-${idx}`}>
                          {barH > 0 && (
                            <rect
                              x={bx}
                              y={by}
                              width={ordersBarW}
                              height={barH}
                              rx={Math.min(4, ordersBarW / 2)}
                              fill="url(#dashOrdersBarGrad)"
                              opacity={
                                activeOrderSlot !== null
                                  ? isActive
                                    ? 1
                                    : 0.42
                                  : isPeak
                                    ? 1
                                    : 0.78
                              }
                            />
                          )}
                          <rect
                            x={ordersPadX + idx * ordersSlotW}
                            y={0}
                            width={ordersSlotW}
                            height={ordersSvgH}
                            className="dash-orders-hit"
                            tabIndex={0}
                            aria-label={`${lbl}: ${cnt} ${cnt === 1 ? 'order' : 'orders'}`}
                            onMouseEnter={() => setHoveredOrderSlot(idx)}
                            onFocus={() => setHoveredOrderSlot(idx)}
                            onBlur={() => setHoveredOrderSlot(null)}
                            onClick={() => setHoveredOrderSlot((prev) => (prev === idx ? null : idx))}
                          />
                        </g>
                      );
                    })}
                  </svg>
                )}
              </div>

              <div className="rec-breakdown">
                <div className="rec-breakdown-tile rec-breakdown-tile--green">
                  <span className="rec-breakdown-label">
                    <span className="rec-dot rec-dot--goal" aria-hidden="true" />
                    Avg Order Value
                  </span>
                  <span className="rec-breakdown-val">{loading ? '—' : fmtMoney(avgOrderValue)}</span>
                  <span className="dash-breakdown-hint">Mean billed amount per order</span>
                </div>

                <div className="rec-breakdown-tile rec-breakdown-tile--teal">
                  <span className="rec-breakdown-label">
                    <span className="rec-dot rec-dot--net" aria-hidden="true" />
                    Peak Sales {filterType === 'year' ? 'Month' : 'Day'}
                  </span>
                  <span className="rec-breakdown-val">
                    {loading ? '—' : peakSalesIdx >= 0 ? chartLabels[peakSalesIdx] : '—'}
                  </span>
                  <span className="dash-breakdown-hint">
                    {peakSalesIdx >= 0
                      ? `${fmtMoney(salesTrend[peakSalesIdx] || 0)} · ${ordersTrend[peakSalesIdx] || 0} ${(ordersTrend[peakSalesIdx] || 0) === 1 ? 'order' : 'orders'}`
                      : 'No sales recorded in period'}
                  </span>
                </div>

                <div className="rec-breakdown-tile rec-breakdown-tile--gray">
                  <span className="rec-breakdown-label">
                    <span className="rec-dot rec-dot--muted" aria-hidden="true" />
                    Top 3 Account Share
                  </span>
                  <span className="rec-breakdown-val">{loading ? '—' : fmtPct(top3SharePct)}</span>
                  <span className="dash-breakdown-hint">
                    {top3Pharmacies.length > 0
                      ? `${fmtMoney(top3Sales)} across top ${top3Pharmacies.length} ${top3Pharmacies.length === 1 ? 'account' : 'accounts'}`
                      : 'No account activity'}
                  </span>
                </div>
              </div>
            </div>
          </article>

          {/* 3. Credit Memos by Pharmacy (Amber Card) */}
          <article className="rec-card rec-card--amber dash-span-5">
            <div className="rec-card-head">
              <div className="rec-card-head__left">
                <span className="rec-icon-chip rec-icon-chip--amber" aria-hidden="true">
                  <FileMinus />
                </span>
                <div>
                  <h3>Credit Memos by Pharmacy</h3>
                  <p className="rec-card-sub">Top 5 accounts ranked by credit memo balance</p>
                </div>
              </div>
              {canManageCreditMemos(role) && (
                <div className="rec-card-head__right">
                  {cmItems.length > 0 && (
                    <span className="rec-badge rec-badge--amber">{cmItems.length} shown</span>
                  )}
                  <Link to="/credit-memos" className="cust-btn cust-btn--secondary cust-btn--sm">
                    <span>View All</span>
                    <ArrowRight aria-hidden="true" />
                  </Link>
                </div>
              )}
            </div>

            <div className="dash-cm-body">
              {!cmItems.length ? (
                <div className="dash-cm-empty">
                  <div className="rec-ghost-rows" aria-hidden="true">
                    <div className="rec-ghost-row">
                      <span className="rec-ghost-sq" />
                      <span className="rec-ghost-pill rec-ghost-pill--1" />
                    </div>
                    <div className="rec-ghost-row">
                      <span className="rec-ghost-sq" />
                      <span className="rec-ghost-pill rec-ghost-pill--2" />
                    </div>
                    <div className="rec-ghost-row">
                      <span className="rec-ghost-sq" />
                      <span className="rec-ghost-pill rec-ghost-pill--3" />
                    </div>
                  </div>
                  <p className="rec-pharm-empty__title">No credit memos recorded in this period.</p>
                  <p className="rec-pharm-empty__sub">Pharmacies with issued credit memos will rank here.</p>
                  {canManageCreditMemos(role) && (
                    <Link to="/credit-memos?action=upload" className="cust-btn cust-btn--amber cust-btn--sm mt-3">
                      <Upload aria-hidden="true" />
                      <span>Upload Credit Memo</span>
                    </Link>
                  )}
                </div>
              ) : (
                <ul className="dash-cm-list" aria-label="Credit memos ranked by pharmacy">
                  {cmItems.map((p, idx) => {
                    const amount = Math.max(0, Number(p.amount) || 0);
                    const pctWidth = Math.max(4, Math.min(100, (amount / maxCmAmount) * 100));
                    return (
                      <li key={`${p.name}-${idx}`}>
                        <Link
                          to={`/credit-memos?q=${encodeURIComponent(p.name)}`}
                          className={`dash-cm-row ${idx === 0 ? 'dash-cm-row--top' : ''}`}
                          title={`Open credit memos for ${p.name}`}
                        >
                          <span className="dash-cm-rank" aria-hidden="true">
                            {idx + 1}
                          </span>
                          <div className="dash-cm-main">
                            <div className="dash-cm-top">
                              <span className="dash-cm-name">{p.name}</span>
                              <span className="dash-cm-val">{fmtMoney(amount)}</span>
                            </div>
                            <div className="dash-cm-track" aria-hidden="true">
                              <span className="dash-cm-bar" style={{ width: `${pctWidth.toFixed(1)}%` }} />
                            </div>
                          </div>
                          <ArrowRight className="dash-cm-arrow" aria-hidden="true" />
                        </Link>
                      </li>
                    );
                  })}
                </ul>
              )}
            </div>
          </article>

          {/* 4. Top Accounts This Period (Lavender cust-card Table) */}
          <article className="cust-card rec-card--lavender dash-top-accounts-card dash-span-7">
            <div className="cust-card-head">
              <div className="cust-card-head__left">
                <span className="cust-card-icon cust-card-icon--sm cust-card-icon--pink" aria-hidden="true">
                  <Building2 />
                </span>
                <div>
                  <h3 className="cust-card-title">Top Accounts This Period</h3>
                  <p className="cust-card-sub">Highest billing pharmacy accounts in selected range</p>
                </div>
              </div>
              <div className="cust-card-head__right">
                <Link to="/customers" className="cust-btn cust-btn--secondary cust-btn--sm">
                  <span>All Customers</span>
                  <ArrowRight aria-hidden="true" />
                </Link>
              </div>
            </div>

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th className="w-14">#</th>
                    <th>Account / Pharmacy</th>
                    <th className="cust-right">Orders</th>
                    <th className="cust-right">Total Sales</th>
                    <th className="cust-center">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!data?.top_pharmacies?.length ? (
                    <tr>
                      <td colSpan={5} className="cust-empty-cell">
                        <div className="cust-empty-box">No tracker activity in the selected period.</div>
                      </td>
                    </tr>
                  ) : (
                    data.top_pharmacies.map((t, idx) => {
                      const acctSharePct = totalSales > 0 ? (Math.max(0, Number(t.sales) || 0) / totalSales) * 100 : 0;
                      return (
                        <tr key={`${t.name}-${idx}`}>
                          <td className="cust-num">
                            <span className="cust-no-chip">{idx + 1}</span>
                          </td>
                          <td>
                            <div className="cust-pharm-cell">
                              <span className={`cust-avatar cust-avatar--${idx % 7}`} aria-hidden="true">
                                {getInitials(t.name)}
                              </span>
                              <div className="min-w-0">
                                <Link
                                  to={`/trackers?q=${encodeURIComponent(t.name)}`}
                                  className="cust-pharm-name dash-account-link"
                                  title={`View tracker entries for ${t.name}`}
                                >
                                  {t.name}
                                </Link>
                                <span className="cust-sub">
                                  {fmtPct(acctSharePct)} of period sales
                                </span>
                              </div>
                            </div>
                          </td>
                          <td className="cust-right cust-num">{t.order_count}</td>
                          <td className="cust-right cust-num dash-sales-cell">{fmtMoney(t.sales)}</td>
                          <td className="cust-center">
                            <div className="cust-row-actions">
                              <Link
                                to={`/trackers?q=${encodeURIComponent(t.name)}`}
                                className="cust-icon-btn"
                                title={`View tracker entries for ${t.name}`}
                                aria-label={`View tracker entries for ${t.name}`}
                              >
                                <ClipboardList />
                              </Link>
                              <Link
                                to={`/customers?q=${encodeURIComponent(t.name)}`}
                                className="cust-icon-btn cust-icon-btn--teal"
                                title={`Open ${t.name} in Customer Directory`}
                                aria-label={`Open ${t.name} in Customer Directory`}
                              >
                                <Users />
                              </Link>
                            </div>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
          </article>
        </section>

        {/* Set Period Sales Goal Modal */}
        <Modal
          open={goalOpen}
          onClose={() => setGoalOpen(false)}
          title="Set Period Sales Goal"
          subtitle={`Target benchmark for ${
            filterType === 'month'
              ? monthValue
              : filterType === 'year'
                ? yearValue
                : filterType === 'date'
                  ? dateValue
                  : filterType
          }`}
          size="sm"
          icon={<Target />}
          tone="teal"
          footer={
            <>
              <button
                type="button"
                onClick={() => setGoalOpen(false)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="dash-goal-form"
                disabled={savingGoal}
                className="cust-btn cust-btn--teal"
              >
                {savingGoal ? 'Saving...' : 'Save Goal'}
              </button>
            </>
          }
        >
          <form id="dash-goal-form" onSubmit={handleSaveGoal} className="space-y-3">
            <div>
              <label htmlFor="dashGoalInput" className="cust-label">
                Target Amount (USD) <span className="cust-req">*</span>
              </label>
              <div className="cust-input-group">
                <span className="cust-input-group__text">$</span>
                <input
                  id="dashGoalInput"
                  type="number"
                  step="0.01"
                  min="0"
                  required
                  value={goalInput}
                  onChange={(e) => setGoalInput(e.target.value)}
                  className="cust-input"
                  placeholder="1350000.00"
                />
              </div>
              <p className="dash-modal-hint">
                Updates the sales target for the currently selected period filter.
              </p>
            </div>
          </form>
        </Modal>
        </div>
      </div>
    </>
  );
};
