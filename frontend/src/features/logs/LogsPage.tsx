import React, { useCallback, useEffect, useState } from 'react';
import { Download } from 'lucide-react';
import { logsService } from '../../services';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';

export const LogsPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const canViewSensitive = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const [source, setSource] = useState('activity');
  const [category, setCategory] = useState('');
  const [q, setQ] = useState('');
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');
  const [page, setPage] = useState(1);
  const limit = 25;

  const [rows, setRows] = useState<any[]>([]);
  const [total, setTotal] = useState(0);
  const [summary, setSummary] = useState<any>({});
  const [loading, setLoading] = useState(true);

  const loadLogs = useCallback(async () => {
    setLoading(true);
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
      setRows(res?.data || []);
      setTotal(res?.recordsFiltered || 0);
      setSummary(res?.summary || {});
    } catch (err: any) {
      notify(err?.message || 'Unable to load system logs.', 'error');
    } finally {
      setLoading(false);
    }
  }, [source, category, q, startDate, endDate, page, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadLogs, 160);
    return () => window.clearTimeout(t);
  }, [loadLogs]);

  const sources = [
    { key: 'activity', label: 'Activity Logs', show: true },
    { key: 'sensitive', label: 'Sensitive Card Vault', show: canViewSensitive },
    { key: 'aging', label: 'Aging Report Audit', show: true },
    { key: 'main_tracker', label: 'Main Tracker History', show: true },
    { key: 'process_tracker', label: 'Process Tracker History', show: true },
  ].filter((s) => s.show);

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">System &amp; Security Audit Logs</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">US Eastern time • Role-filtered audit trails across MDash</p>
        </div>
        <a
          href={logsService.exportCsvUrl({ source, category, q, startDate, endDate })}
          className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700"
        >
          <Download className="w-4 h-4" /> Export CSV
        </a>
      </div>

      {/* Source Tabs */}
      <div className="flex flex-wrap gap-1.5">
        {sources.map((s) => (
          <button
            key={s.key}
            type="button"
            onClick={() => {
              setPage(1);
              setSource(s.key);
            }}
            className={`px-3.5 py-1.5 rounded-full text-xs font-semibold border transition ${
              source === s.key
                ? 'bg-brand-800 border-brand-800 text-white'
                : 'bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:border-brand-600 dark:hover:border-brand-500'
            }`}
          >
            {s.label}
          </button>
        ))}
      </div>

      {/* Filters */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 shadow-sm flex flex-wrap gap-3 items-center">
        <input
          type="text"
          value={q}
          onChange={(e) => {
            setPage(1);
            setQ(e.target.value);
          }}
          placeholder="Search log descriptions..."
          className="flex-1 min-w-[220px] rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
        />
        <select value={category} onChange={(e) => { setPage(1); setCategory(e.target.value); }} className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs font-semibold bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
          <option value="">All Categories ({summary?.counts?.all ?? 0})</option>
          <option value="security">Security ({summary?.counts?.security ?? 0})</option>
          <option value="create">Created ({summary?.counts?.create ?? 0})</option>
          <option value="update">Updated ({summary?.counts?.update ?? 0})</option>
          <option value="delete">Deleted ({summary?.counts?.delete ?? 0})</option>
          <option value="failed">Failed ({summary?.counts?.failed ?? 0})</option>
        </select>
        <input type="date" value={startDate} onChange={(e) => { setPage(1); setStartDate(e.target.value); }} className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100" />
        <input type="date" value={endDate} onChange={(e) => { setPage(1); setEndDate(e.target.value); }} className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100" />
      </div>

      {/* Table */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
              <tr>
                <th className="px-4 py-3 whitespace-nowrap">Timestamp (ET)</th>
                <th className="px-4 py-3">Category</th>
                <th className="px-4 py-3">Description</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
              {loading ? (
                <tr><td colSpan={3} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading audit logs...</td></tr>
              ) : !rows.length ? (
                <tr><td colSpan={3} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No log entries found.</td></tr>
              ) : (
                rows.map((r, i) => (
                  <tr key={`${r.id}-${i}`} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                    <td className="px-4 py-3 text-xs text-slate-500 dark:text-slate-400 whitespace-nowrap">{r.date}</td>
                    <td className="px-4 py-3"><StatusBadge status={r.category_label || r.log_type || 'LOG'} /></td>
                    <td className="px-4 py-3 text-xs text-slate-800 dark:text-slate-200">{r.raw_description || r.description}</td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
        <Pagination page={page} limit={limit} total={total} onPageChange={setPage} />
      </div>
    </div>
  );
};
