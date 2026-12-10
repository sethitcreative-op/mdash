import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  DollarSign,
  TrendingUp,
  Target,
  FileMinus,
  ShoppingCart,
  Clock,
  Users,
  Edit3,
  ArrowRight,
  BarChart3,
  Building2,
  Calendar,
} from 'lucide-react';
import { dashboardService } from '../../services';
import { currentMonthYm, fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { formatRoleLabel } from '../../types';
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

export const DashboardPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const [filterType, setFilterType] = useState<'today' | 'week' | 'month' | 'year'>('month');
  const [monthValue, setMonthValue] = useState(currentMonthYm());
  const [data, setData] = useState<DashboardData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const [goalOpen, setGoalOpen] = useState(false);
  const [goalInput, setGoalInput] = useState('');
  const [savingGoal, setSavingGoal] = useState(false);
  const [hoveredSlot, setHoveredSlot] = useState<number | null>(null);

  const loadData = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const res = await dashboardService.getDashboard(filterType, monthValue);
      if (res?.success && res.data) {
        setData(res.data);
      }
    } catch (err: any) {
      setError(err?.message || 'Failed to load dashboard metrics.');
    } finally {
      setLoading(false);
    }
  }, [filterType, monthValue]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const handleSaveGoal = async (e: React.FormEvent) => {
    e.preventDefault();
    setSavingGoal(true);
    try {
      const res = await dashboardService.updateGoal(filterType, monthValue, goalInput);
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

  // KPI meter widths
  const goalPctVal = Math.max(0, Number(data?.goal_percent || 0));
  const collPctVal = Math.max(0, Number(data?.collection_percent || 0));
  const cmPctVal = Math.max(0, Number(data?.credit_memo_percent || 0));
  const goalBarPct = Math.min(100, goalPctVal);
  const collBarPct = Math.min(100, collPctVal);
  const cmBarPct = Math.min(100, cmPctVal);

  // Period badge text
  const periodLabel = data
    ? filterType === 'month'
      ? data.selected_month || monthValue
      : `${data.start_date} to ${data.end_date}`
    : 'Loading...';

  // Sales vs Collections SVG Chart geometry
  const chartLabels = data?.chart_labels || [];
  const salesTrend = (data?.sales_trend || []).map((v) => Math.max(0, Number(v) || 0));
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
  for (let i = 0; i < slotCount; i++) {
    const combined = salesTrend[i] + collectionTrend[i];
    if (combined > peakCombined) {
      peakCombined = combined;
      peakIdx = i;
    }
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

  // Dual-ring Radial SVG Gauge geometry (Goal Attainment outer + Collection Ratio inner)
  const outerR = 62;
  const outerCirc = 2 * Math.PI * outerR;
  const outerDashOffset = outerCirc * (1 - Math.min(100, goalPctVal) / 100);
  const innerR = 44;
  const innerCirc = 2 * Math.PI * innerR;
  const innerDashOffset = innerCirc * (1 - Math.min(100, collPctVal) / 100);

  // Credit Memos by Pharmacy ranked proportions
  const cmItems = [...(data?.pharmacy_cm_breakdown || [])].sort((a, b) => (Number(b.amount) || 0) - (Number(a.amount) || 0));
  const maxCmAmount = Math.max(1, ...cmItems.map((item) => Math.max(0, Number(item.amount) || 0)));

  // Active tooltip positioning for Sales vs Collections SVG
  const activeSlot = hoveredSlot !== null && hoveredSlot >= 0 && hoveredSlot < slotCount ? hoveredSlot : null;
  const activeRatio = activeSlot !== null ? (activeSlot + 0.5) / Math.max(1, slotCount) : 0.5;
  const tooltipStyle: React.CSSProperties =
    activeRatio < 0.2
      ? { left: '10px' }
      : activeRatio > 0.8
        ? { right: '10px' }
        : { left: `${(activeRatio * 100).toFixed(2)}%`, transform: 'translateX(-50%)' };

  return (
    <div className="cust-page rec-page">
      <div className="cust-inner">
        {/* Header & Period Controls */}
        <header className="cust-header">
          <div className="cust-header__titles">
            <h1 className="cust-title">Welcome back, {user?.full_name || 'User'}</h1>
            <div className="cust-subtitle dash-subtitle">
              <span className="cust-live-pill rec-live-pill">Live</span>
              <span>
                {user?.role ? `${formatRoleLabel(user.role)} overview` : 'Department overview'} ({data ? `${data.start_date} to ${data.end_date}` : 'loading...'})
              </span>
            </div>
          </div>

          <div className="rec-filter-bar">
            <div className="rec-filter-group">
              <span className="rec-filter-label">
                <Calendar aria-hidden="true" />
                <span>Period</span>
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
            </div>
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
                  Real-time billed sales, processed collections, goal pacing, and credit memos
                </p>
              </div>
            </div>
            <span className="cust-count-pill rec-period-pill">{periodLabel}</span>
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
              <p className="fin-kpi-value">{loading ? '—' : fmtMoney(data?.total_sales)}</p>
              <p className="fin-kpi-caption">{data?.total_orders ?? 0} orders recorded</p>
              <div
                className="fin-progress fin-progress--blue"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(goalBarPct)}
                aria-label="Total sales against period goal"
              >
                <span className="fin-progress__fill fin-progress__fill--blue" style={{ width: `${goalBarPct}%` }} />
              </div>
              <div className="fin-kpi-footer">
                <span>Goal: {fmtMoney(data?.sales_goal)}</span>
                <span className="fin-kpi-pct fin-kpi-pct--blue">{fmtPct(data?.goal_percent)} of goal</span>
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
              <p className="fin-kpi-value dash-kpi-value--teal">{loading ? '—' : fmtMoney(data?.total_collection)}</p>
              <p className="fin-kpi-caption">
                {fmtPct(data?.collection_percent)} collected • Uncollected {fmtMoney(data?.uncollected_amount)}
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
                <span>Uncollected: {fmtMoney(data?.uncollected_amount)}</span>
                <span className="fin-kpi-pct fin-kpi-pct--teal">{fmtPct(data?.collection_percent)} collected</span>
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
              <p className="fin-kpi-value">{loading ? '—' : fmtMoney(data?.sales_goal)}</p>
              <p className="fin-kpi-caption">
                {fmtPct(data?.goal_percent)} achieved • {fmtMoney(data?.goal_remaining)} left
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
                <span className="fin-kpi-pct fin-kpi-pct--hero">{fmtPct(data?.goal_percent)}</span>
                <button
                  type="button"
                  onClick={() => {
                    setGoalInput(String(data?.sales_goal ?? 1350000));
                    setGoalOpen(true);
                  }}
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
              <p className="fin-kpi-value dash-kpi-value--amber">{loading ? '—' : fmtMoney(data?.credit_memo_amount)}</p>
              <p className="fin-kpi-caption">
                {data?.credit_memo_count ?? 0} memos ({fmtPct(data?.credit_memo_percent)} of sales)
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
                  data-has-value={(data?.credit_memo_amount ?? 0) > 0 ? 'true' : 'false'}
                  style={{ width: `${cmBarPct}%` }}
                />
              </div>
              <div className="fin-kpi-footer">
                <span>Issued: {data?.credit_memo_count ?? 0} memos</span>
                <span className="fin-kpi-pct fin-kpi-pct--amber">{fmtPct(data?.credit_memo_percent)} of sales</span>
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
              <span>Open tracker</span>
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
              <span>View queue</span>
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
              <span>Directory</span>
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
                  <p className="rec-card-sub">Billed sales compared against processed collections across the period</p>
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
                <Link to="/erp" className="cust-btn cust-btn--ghost cust-btn--sm">
                  <span>Open OneUp ERP</span>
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
                    <div className="svp-tooltip" style={tooltipStyle} role="tooltip">
                      <div className="svp-tooltip__day">{chartLabels[activeSlot]}</div>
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
                            onClick={() => setHoveredSlot(idx)}
                          />
                        </g>
                      );
                    })}
                  </svg>
                </>
              )}
            </div>
          </article>

          {/* 2. Goal Attainment & Collection Ratio (Emerald Card) */}
          <article className="rec-card rec-card--emerald dash-span-4">
            <div className="rec-card-head">
              <div className="rec-card-head__left">
                <span className="rec-icon-chip rec-icon-chip--emerald" aria-hidden="true">
                  <Target />
                </span>
                <div>
                  <h3>Goal Attainment &amp; Collection Ratio</h3>
                  <p className="rec-card-sub">Target completion &amp; payment recovery</p>
                </div>
              </div>
              <span className="rec-badge rec-badge--emerald">Target</span>
            </div>

            <div className="rec-donut-layout">
              <div className="dash-gauge-box">
                <svg
                  viewBox="0 0 160 160"
                  className="dash-gauge-svg"
                  role="img"
                  aria-label={`Goal attainment ${fmtPct(data?.goal_percent)}, Collection ratio ${fmtPct(data?.collection_percent)}`}
                >
                  <defs>
                    <linearGradient id="dashGoalGaugeGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                      <stop offset="0%" stopColor="#34D399" />
                      <stop offset="100%" stopColor="#0EA5A4" />
                    </linearGradient>
                    <linearGradient id="dashCollGaugeGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                      <stop offset="0%" stopColor="#2DD4BF" />
                      <stop offset="100%" stopColor="#2F6BFF" />
                    </linearGradient>
                  </defs>

                  {/* Outer Ring: Goal Attainment */}
                  <circle cx="80" cy="80" r={outerR} fill="none" stroke="var(--rec-track)" strokeWidth="13" />
                  <circle
                    cx="80"
                    cy="80"
                    r={outerR}
                    fill="none"
                    stroke="url(#dashGoalGaugeGrad)"
                    strokeWidth="13"
                    strokeDasharray={outerCirc}
                    strokeDashoffset={outerDashOffset}
                    strokeLinecap={goalPctVal > 0 ? 'round' : 'butt'}
                    strokeOpacity={goalPctVal > 0 ? 1 : 0}
                    transform="rotate(-90 80 80)"
                  />

                  {/* Inner Ring: Collection Ratio */}
                  <circle cx="80" cy="80" r={innerR} fill="none" stroke="var(--rec-track)" strokeWidth="10" />
                  <circle
                    cx="80"
                    cy="80"
                    r={innerR}
                    fill="none"
                    stroke="url(#dashCollGaugeGrad)"
                    strokeWidth="10"
                    strokeDasharray={innerCirc}
                    strokeDashoffset={innerDashOffset}
                    strokeLinecap={collPctVal > 0 ? 'round' : 'butt'}
                    strokeOpacity={collPctVal > 0 ? 1 : 0}
                    transform="rotate(-90 80 80)"
                  />

                  <text x="80" y="77" textAnchor="middle" className="dash-gauge-pct">
                    {fmtPct(data?.goal_percent)}
                  </text>
                  <text x="80" y="94" textAnchor="middle" className="dash-gauge-sub">
                    of goal
                  </text>
                </svg>
              </div>

              <div className="rec-breakdown">
                <div className="rec-breakdown-tile rec-breakdown-tile--green">
                  <span className="rec-breakdown-label">
                    <span className="rec-dot rec-dot--goal" aria-hidden="true" />
                    Goal Attainment
                  </span>
                  <span className="rec-breakdown-val">{fmtPct(data?.goal_percent)}</span>
                  <span className="dash-breakdown-hint">
                    {fmtMoney(data?.total_sales)} / {fmtMoney(data?.sales_goal)}
                  </span>
                </div>

                <div className="rec-breakdown-tile rec-breakdown-tile--teal">
                  <span className="rec-breakdown-label">
                    <span className="rec-dot rec-dot--net" aria-hidden="true" />
                    Collection Ratio
                  </span>
                  <span className="rec-breakdown-val">{fmtPct(data?.collection_percent)}</span>
                  <span className="dash-breakdown-hint">{fmtMoney(data?.total_collection)} collected</span>
                </div>

                <div className="rec-breakdown-tile rec-breakdown-tile--gray">
                  <span className="rec-breakdown-label">
                    <span className="rec-dot rec-dot--muted" aria-hidden="true" />
                    Remaining / Uncollected
                  </span>
                  <span className="rec-breakdown-val">{fmtMoney(data?.goal_remaining)}</span>
                  <span className="dash-breakdown-hint">Uncollected: {fmtMoney(data?.uncollected_amount)}</span>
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
                  <p className="rec-card-sub">Ranked by credit memo balance</p>
                </div>
              </div>
              <span className="rec-badge rec-badge--amber">{cmItems.length} accounts</span>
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
                </div>
              ) : (
                <ul className="dash-cm-list" aria-label="Credit memos ranked by pharmacy">
                  {cmItems.map((p, idx) => {
                    const amount = Math.max(0, Number(p.amount) || 0);
                    const pctWidth = Math.max(4, Math.min(100, (amount / maxCmAmount) * 100));
                    return (
                      <li key={`${p.name}-${idx}`} className={`dash-cm-row ${idx === 0 ? 'dash-cm-row--top' : ''}`}>
                        <span className="dash-cm-rank" aria-hidden="true">
                          {idx + 1}
                        </span>
                        <div className="dash-cm-main">
                          <div className="dash-cm-top">
                            <span className="dash-cm-name" title={p.name}>
                              {p.name}
                            </span>
                            <span className="dash-cm-val">{fmtMoney(amount)}</span>
                          </div>
                          <div className="dash-cm-track" aria-hidden="true">
                            <span className="dash-cm-bar" style={{ width: `${pctWidth.toFixed(1)}%` }} />
                          </div>
                        </div>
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
                <Link to="/trackers" className="cust-btn cust-btn--ghost cust-btn--sm">
                  <span>View Main Tracker</span>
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
                  </tr>
                </thead>
                <tbody>
                  {!data?.top_pharmacies?.length ? (
                    <tr>
                      <td colSpan={4} className="cust-empty-cell">
                        <div className="cust-empty-box">No tracker activity in the selected period.</div>
                      </td>
                    </tr>
                  ) : (
                    data.top_pharmacies.map((t, idx) => (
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
                              <span className="cust-pharm-name">{t.name}</span>
                              <span className="cust-sub">
                                {t.order_count} {t.order_count === 1 ? 'order' : 'orders'} billed
                              </span>
                            </div>
                          </div>
                        </td>
                        <td className="cust-right cust-num">{t.order_count}</td>
                        <td className="cust-right cust-num dash-sales-cell">{fmtMoney(t.sales)}</td>
                      </tr>
                    ))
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
          subtitle={`Target benchmark for ${filterType === 'month' ? monthValue : filterType}`}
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
  );
};
