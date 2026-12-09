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
} from 'lucide-react';
import { dashboardService } from '../../services';
import { currentMonthYm, fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import type { DashboardData } from '../../types';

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

  const maxChartVal = Math.max(
    1,
    ...(data?.sales_trend || [0]),
    ...(data?.collection_trend || [0])
  );

  return (
    <div className="space-y-6">
      {/* Header & Period Controls */}
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">
            Welcome back, {user?.full_name || 'User'}
          </h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">
            Live {user?.role} overview ({data ? `${data.start_date} to ${data.end_date}` : 'loading...'})
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <div className="inline-flex rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 p-1 shadow-sm">
            {(['today', 'week', 'month', 'year'] as const).map((ft) => (
              <button
                key={ft}
                type="button"
                onClick={() => setFilterType(ft)}
                className={`px-3 py-1.5 rounded-lg text-xs font-semibold capitalize transition ${
                  filterType === ft ? 'bg-brand-800 text-white' : 'text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800'
                }`}
              >
                {ft}
              </button>
            ))}
          </div>
          {filterType === 'month' && (
            <input
              type="month"
              value={monthValue}
              onChange={(e) => setMonthValue(e.target.value)}
              className="rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 px-3 py-1.5 text-xs font-semibold text-slate-800 dark:text-slate-100"
            />
          )}
        </div>
      </div>

      {error && (
        <div className="rounded-xl bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-800/70 p-4 text-sm text-rose-700 dark:text-rose-300">{error}</div>
      )}

      {/* Primary KPI Grid */}
      <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 shadow-sm">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Total Sales (USD)</span>
            <span className="p-2 rounded-xl bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-400"><DollarSign className="w-4 h-4" /></span>
          </div>
          <div className="text-2xl font-bold text-slate-900 dark:text-slate-100 mt-2">
            {loading ? '—' : fmtMoney(data?.total_sales)}
          </div>
          <div className="text-xs text-slate-500 dark:text-slate-400 mt-1">{data?.total_orders ?? 0} orders recorded</div>
        </div>

        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 shadow-sm">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Collections</span>
            <span className="p-2 rounded-xl bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-400"><TrendingUp className="w-4 h-4" /></span>
          </div>
          <div className="text-2xl font-bold text-emerald-700 dark:text-emerald-400 mt-2">
            {loading ? '—' : fmtMoney(data?.total_collection)}
          </div>
          <div className="mt-2 h-1.5 w-full rounded-full bg-slate-100 dark:bg-slate-800 overflow-hidden">
            <div className="h-full bg-emerald-500" style={{ width: `${Math.min(100, data?.collection_percent || 0)}%` }} />
          </div>
          <div className="text-xs text-slate-500 dark:text-slate-400 mt-1">
            {data?.collection_percent ?? 0}% collected • Uncollected {fmtMoney(data?.uncollected_amount)}
          </div>
        </div>

        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 shadow-sm">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Sales Goal</span>
            <button
              type="button"
              onClick={() => {
                setGoalInput(String(data?.sales_goal ?? 1350000));
                setGoalOpen(true);
              }}
              className="p-2 rounded-xl bg-violet-50 dark:bg-violet-950/60 text-violet-700 dark:text-violet-300 hover:bg-violet-100 dark:hover:bg-violet-900/60"
              title="Edit Goal"
            >
              <Edit3 className="w-4 h-4" />
            </button>
          </div>
          <div className="text-2xl font-bold text-slate-900 dark:text-slate-100 mt-2">
            {loading ? '—' : fmtMoney(data?.sales_goal)}
          </div>
          <div className="mt-2 h-1.5 w-full rounded-full bg-slate-100 dark:bg-slate-800 overflow-hidden">
            <div className="h-full bg-violet-600 dark:bg-violet-500" style={{ width: `${Math.min(100, data?.goal_percent || 0)}%` }} />
          </div>
          <div className="text-xs text-slate-500 dark:text-slate-400 mt-1">
            {data?.goal_percent ?? 0}% achieved • {fmtMoney(data?.goal_remaining)} left
          </div>
        </div>

        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 shadow-sm">
          <div className="flex items-center justify-between">
            <span className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">Credit Memos</span>
            <span className="p-2 rounded-xl bg-amber-50 dark:bg-amber-950/60 text-amber-700 dark:text-amber-400"><FileMinus className="w-4 h-4" /></span>
          </div>
          <div className="text-2xl font-bold text-amber-700 dark:text-amber-400 mt-2">
            {loading ? '—' : fmtMoney(data?.credit_memo_amount)}
          </div>
          <div className="text-xs text-slate-500 dark:text-slate-400 mt-1">
            {data?.credit_memo_count ?? 0} memos ({data?.credit_memo_percent ?? 0}% of sales)
          </div>
        </div>
      </div>

      {/* Live Queue Shortcuts */}
      <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
        <Link to="/trackers?tab=open" className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 flex items-center justify-between hover:border-brand-600 dark:hover:border-brand-500 transition">
          <div className="flex items-center gap-3">
            <span className="p-2.5 rounded-xl bg-amber-50 dark:bg-amber-950/60 text-amber-700 dark:text-amber-400"><Clock className="w-5 h-5" /></span>
            <div>
              <div className="text-xs text-slate-500 dark:text-slate-400 font-semibold">Open Invoices</div>
              <div className="text-xl font-bold text-slate-900 dark:text-slate-100">{data?.counters?.open_invoices ?? 0}</div>
            </div>
          </div>
          <ArrowRight className="w-4 h-4 text-slate-400 dark:text-slate-500" />
        </Link>
        <Link to="/trackers?tab=process" className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 flex items-center justify-between hover:border-brand-600 dark:hover:border-brand-500 transition">
          <div className="flex items-center gap-3">
            <span className="p-2.5 rounded-xl bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-400"><ShoppingCart className="w-5 h-5" /></span>
            <div>
              <div className="text-xs text-slate-500 dark:text-slate-400 font-semibold">Pending Process Queue</div>
              <div className="text-xl font-bold text-slate-900 dark:text-slate-100">{data?.counters?.pending_process ?? 0}</div>
            </div>
          </div>
          <ArrowRight className="w-4 h-4 text-slate-400 dark:text-slate-500" />
        </Link>
        <Link to="/customers" className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 flex items-center justify-between hover:border-brand-600 dark:hover:border-brand-500 transition">
          <div className="flex items-center gap-3">
            <span className="p-2.5 rounded-xl bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-400"><Users className="w-5 h-5" /></span>
            <div>
              <div className="text-xs text-slate-500 dark:text-slate-400 font-semibold">Active Pharmacies</div>
              <div className="text-xl font-bold text-slate-900 dark:text-slate-100">{data?.counters?.active_customers ?? 0}</div>
            </div>
          </div>
          <ArrowRight className="w-4 h-4 text-slate-400 dark:text-slate-500" />
        </Link>
      </div>

      {/* Sales vs Collections Bar Visualization + Credit Memo Breakdown */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2 bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 shadow-sm">
          <div className="flex items-center justify-between mb-4">
            <div>
              <h2 className="text-base font-bold text-slate-900 dark:text-slate-100">Sales vs Collections Trend</h2>
              <p className="text-xs text-slate-500 dark:text-slate-400">Blue = Sales • Emerald = Collections</p>
            </div>
            <Link to="/erp" className="text-xs font-semibold text-brand-700 dark:text-brand-400 hover:underline flex items-center gap-1">
              Open OneUp ERP <Target className="w-3.5 h-3.5" />
            </Link>
          </div>
          <div className="h-56 flex items-end gap-1.5 overflow-x-auto pb-2 erp-scroll-thin">
            {(data?.chart_labels || []).map((lbl, idx) => {
              const sVal = data?.sales_trend[idx] || 0;
              const cVal = data?.collection_trend[idx] || 0;
              const sPct = Math.round((sVal / maxChartVal) * 100);
              const cPct = Math.round((cVal / maxChartVal) * 100);
              return (
                <div key={lbl + idx} className="flex-1 min-w-[26px] flex flex-col items-center gap-1 group">
                  <div className="w-full h-44 flex items-end justify-center gap-0.5">
                    <div
                      className="w-2.5 rounded-t bg-brand-600 dark:bg-brand-500 transition-all group-hover:bg-brand-800 dark:group-hover:bg-brand-400"
                      style={{ height: `${Math.max(sVal > 0 ? 4 : 0, sPct)}%` }}
                      title={`${lbl} Sales: ${fmtMoney(sVal)}`}
                    />
                    <div
                      className="w-2.5 rounded-t bg-emerald-500 transition-all group-hover:bg-emerald-700 dark:group-hover:bg-emerald-400"
                      style={{ height: `${Math.max(cVal > 0 ? 4 : 0, cPct)}%` }}
                      title={`${lbl} Collected: ${fmtMoney(cVal)}`}
                    />
                  </div>
                  <span className="text-[10px] text-slate-400 dark:text-slate-500 truncate max-w-[36px]">{lbl}</span>
                </div>
              );
            })}
          </div>
        </div>

        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-5 shadow-sm">
          <h2 className="text-base font-bold text-slate-900 dark:text-slate-100 mb-3">Credit Memos by Pharmacy</h2>
          {!data?.pharmacy_cm_breakdown?.length ? (
            <div className="text-xs text-slate-500 dark:text-slate-400 py-8 text-center">No credit memos recorded in this period.</div>
          ) : (
            <div className="space-y-3">
              {data.pharmacy_cm_breakdown.map((p) => (
                <div key={p.name} className="flex items-center justify-between text-xs border-b border-slate-100 dark:border-slate-800 pb-2">
                  <span className="font-medium text-slate-700 dark:text-slate-300 truncate pr-2">{p.name}</span>
                  <span className="font-bold text-amber-700 dark:text-amber-400 whitespace-nowrap">{fmtMoney(p.amount)}</span>
                </div>
              ))}
            </div>
          )}
        </div>
      </div>

      {/* Top Pharmacies */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
        <div className="px-5 py-4 border-b border-slate-200 dark:border-slate-800 flex items-center justify-between">
          <h2 className="text-base font-bold text-slate-900 dark:text-slate-100">Top Accounts This Period</h2>
          <Link to="/trackers" className="text-xs font-semibold text-brand-700 dark:text-brand-400 hover:underline">View Main Tracker →</Link>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
              <tr>
                <th className="px-4 py-3">Account / Pharmacy</th>
                <th className="px-4 py-3 text-right">Orders</th>
                <th className="px-4 py-3 text-right">Total Sales</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
              {!data?.top_pharmacies?.length ? (
                <tr>
                  <td colSpan={3} className="px-4 py-8 text-center text-slate-500 dark:text-slate-400 text-xs">
                    No tracker activity in the selected period.
                  </td>
                </tr>
              ) : (
                data.top_pharmacies.map((t) => (
                  <tr key={t.name} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                    <td className="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">{t.name}</td>
                    <td className="px-4 py-3 text-right text-slate-600 dark:text-slate-300">{t.order_count}</td>
                    <td className="px-4 py-3 text-right font-semibold text-slate-900 dark:text-slate-100">{fmtMoney(t.sales)}</td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>

      <Modal open={goalOpen} onClose={() => setGoalOpen(false)} title="Set Period Sales Goal" size="sm">
        <form onSubmit={handleSaveGoal} className="space-y-4">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Target Amount (USD)</label>
            <input
              type="number"
              step="0.01"
              min="0"
              required
              value={goalInput}
              onChange={(e) => setGoalInput(e.target.value)}
              className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
            />
          </div>
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setGoalOpen(false)} className="px-4 py-2 rounded-lg text-sm border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">
              Cancel
            </button>
            <button type="submit" disabled={savingGoal} className="px-4 py-2 rounded-lg text-sm font-semibold bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-50">
              {savingGoal ? 'Saving...' : 'Save Goal'}
            </button>
          </div>
        </form>
      </Modal>
    </div>
  );
};
