import React, { useCallback, useEffect, useState } from 'react';
import { Download, FileText, Lock, Unlock, AlertTriangle, Eye } from 'lucide-react';
import { agingService } from '../../services';
import { currentMonthYm, fmtMoney } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';

export const AgingReportPage: React.FC = () => {
  const { notify } = useToast();
  const [month, setMonth] = useState(currentMonthYm());
  const [search, setSearch] = useState('');
  const [onlyNeedsReview, setOnlyNeedsReview] = useState(false);

  const [report, setReport] = useState<any>(null);
  const [loading, setLoading] = useState(true);

  const [detailPharmacy, setDetailPharmacy] = useState<any>(null);
  const [detailLoading, setDetailLoading] = useState(false);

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
    if (!window.confirm(`Close and freeze ${report?.month_label || month}?`)) return;
    setBusyPeriod(true);
    try {
      const res = await agingService.closeMonth(month);
      if (res?.success) {
        notify(res.message || 'Month closed.', 'success');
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
  const reviewCount = report?.needs_review?.count || 0;
  const rows: any[] = (report?.rows || []).filter((r: any) => {
    if (onlyNeedsReview && !r.needs_review_count) return false;
    if (search.trim() && !String(r.pharmacy_name || '').toLowerCase().includes(search.toLowerCase())) return false;
    return true;
  });
  const totals = report?.grand_totals || {};

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">MGP — Accounts Receivable / Aging</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">
            {report?.month_label || month} • As of {report?.as_of_date || '--'} (America/New_York)
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <input
            type="month"
            value={month}
            onChange={(e) => setMonth(e.target.value)}
            className="rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-1.5 text-xs font-semibold"
          />
          <span className={`inline-flex items-center gap-1 px-3 py-1.5 rounded-full text-xs font-bold ${isClosed ? 'bg-rose-50 dark:bg-rose-950/60 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-800/70' : 'bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800/70'}`}>
            {isClosed ? <Lock className="w-3.5 h-3.5" /> : <Unlock className="w-3.5 h-3.5" />}
            {isClosed ? 'Closed & Frozen' : 'Open Period'}
          </span>
          {!isClosed && perms.can_close_month && (
            <button type="button" disabled={busyPeriod} onClick={handleCloseMonth} className="px-3 py-1.5 rounded-xl bg-slate-800 dark:bg-slate-700 text-white text-xs font-semibold hover:bg-slate-700 dark:hover:bg-slate-600">
              Close Month
            </button>
          )}
          {isClosed && perms.can_reopen_month && (
            <button type="button" onClick={() => setReopenOpen(true)} className="px-3 py-1.5 rounded-xl bg-amber-600 text-white text-xs font-semibold hover:bg-amber-700">
              Reopen Month
            </button>
          )}
          <a
            href={agingService.exportCsvUrl(month)}
            className="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700"
          >
            <Download className="w-3.5 h-3.5" /> CSV
          </a>
          <a
            href={agingService.summaryPdfUrl(month)}
            target="_blank"
            rel="noreferrer"
            className="inline-flex items-center gap-1 px-3 py-1.5 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800"
          >
            <FileText className="w-3.5 h-3.5" /> Summary PDF
          </a>
        </div>
      </div>

      {/* Summary KPIs */}
      <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3">
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
          <div className="text-[11px] font-semibold text-slate-500 dark:text-slate-400 uppercase">Current</div>
          <div className="text-base font-bold text-slate-900 dark:text-slate-100 mt-0.5">{fmtMoney(totals.current)}</div>
        </div>
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
          <div className="text-[11px] font-semibold text-slate-500 dark:text-slate-400 uppercase">1–10 Days</div>
          <div className="text-base font-bold text-slate-900 dark:text-slate-100 mt-0.5">{fmtMoney(totals['1_10'])}</div>
        </div>
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
          <div className="text-[11px] font-semibold text-slate-500 dark:text-slate-400 uppercase">11–30 Days</div>
          <div className="text-base font-bold text-slate-900 dark:text-slate-100 mt-0.5">{fmtMoney(totals['11_30'])}</div>
        </div>
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
          <div className="text-[11px] font-semibold text-slate-500 dark:text-slate-400 uppercase">31–60 Days</div>
          <div className="text-base font-bold text-amber-700 dark:text-amber-400 mt-0.5">{fmtMoney(totals['31_60'])}</div>
        </div>
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
          <div className="text-[11px] font-semibold text-slate-500 dark:text-slate-400 uppercase">61–90 / 90+</div>
          <div className="text-base font-bold text-rose-700 dark:text-rose-400 mt-0.5">{fmtMoney((totals['61_90'] || 0) + (totals['90_plus'] || 0))}</div>
        </div>
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3">
          <div className="text-[11px] font-semibold text-slate-500 dark:text-slate-400 uppercase">Collected</div>
          <div className="text-base font-bold text-emerald-700 dark:text-emerald-400 mt-0.5">{fmtMoney(totals.collected)}</div>
        </div>
        <div className="bg-brand-800 text-white rounded-xl p-3">
          <div className="text-[11px] font-semibold text-blue-100 uppercase">AR Balance</div>
          <div className="text-base font-bold mt-0.5">{fmtMoney(totals.balance)}</div>
        </div>
      </div>

      {/* Filters */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-3.5 shadow-sm flex flex-wrap gap-3 items-center justify-between">
        <input
          type="text"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          placeholder="Filter pharmacy name..."
          className="flex-1 min-w-[220px] rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-1.5 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
        />
        <button
          type="button"
          onClick={() => setOnlyNeedsReview((v) => !v)}
          className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border ${
            onlyNeedsReview
              ? 'bg-amber-600 border-amber-600 text-white'
              : 'bg-amber-50 dark:bg-amber-950/60 border-amber-200 dark:border-amber-800/70 text-amber-800 dark:text-amber-300'
          }`}
        >
          <AlertTriangle className="w-3.5 h-3.5" /> Needs Review ({reviewCount})
        </button>
      </div>

      {/* Matrix Table */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-x-auto">
        <table className="w-full text-xs text-left">
          <thead className="bg-slate-50 dark:bg-slate-800/70 font-semibold text-slate-600 dark:text-slate-400 uppercase">
            <tr>
              <th className="px-4 py-3">Pharmacy</th>
              <th className="px-3 py-3 text-right">Current</th>
              <th className="px-3 py-3 text-right">1–10</th>
              <th className="px-3 py-3 text-right">11–30</th>
              <th className="px-3 py-3 text-right">31–60</th>
              <th className="px-3 py-3 text-right">61–90</th>
              <th className="px-3 py-3 text-right">90+</th>
              <th className="px-3 py-3 text-right">Total Due</th>
              <th className="px-3 py-3 text-right">Collected</th>
              <th className="px-4 py-3 text-right">Balance</th>
              <th className="px-3 py-3 text-right"></th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
            {loading ? (
              <tr><td colSpan={11} className="px-4 py-10 text-center text-slate-500 dark:text-slate-400">Computing monthly aging matrix...</td></tr>
            ) : !rows.length ? (
              <tr><td colSpan={11} className="px-4 py-10 text-center text-slate-500 dark:text-slate-400">No matching pharmacies for this period.</td></tr>
            ) : (
              rows.map((r) => (
                <tr key={r.pharmacy_key} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                  <td className="px-4 py-2.5 font-semibold text-slate-900 dark:text-slate-100">
                    {r.pharmacy_name}
                    {r.terms_display && <span className="ml-2 text-[10px] font-normal text-slate-500 dark:text-slate-400">({r.terms_display})</span>}
                  </td>
                  <td className="px-3 py-2.5 text-right">{r.current ? fmtMoney(r.current) : '—'}</td>
                  <td className="px-3 py-2.5 text-right">{r['1_10'] ? fmtMoney(r['1_10']) : '—'}</td>
                  <td className="px-3 py-2.5 text-right">{r['11_30'] ? fmtMoney(r['11_30']) : '—'}</td>
                  <td className="px-3 py-2.5 text-right">{r['31_60'] ? fmtMoney(r['31_60']) : '—'}</td>
                  <td className="px-3 py-2.5 text-right">{r['61_90'] ? fmtMoney(r['61_90']) : '—'}</td>
                  <td className="px-3 py-2.5 text-right text-rose-700 dark:text-rose-400">{r['90_plus'] ? fmtMoney(r['90_plus']) : '—'}</td>
                  <td className="px-3 py-2.5 text-right font-semibold">{fmtMoney(r.total_due)}</td>
                  <td className="px-3 py-2.5 text-right text-emerald-700 dark:text-emerald-400">{fmtMoney(r.collected)}</td>
                  <td className="px-4 py-2.5 text-right font-bold text-slate-900 dark:text-slate-100">{fmtMoney(r.balance)}</td>
                  <td className="px-3 py-2.5 text-right">
                    <button
                      type="button"
                      onClick={() => openPharmacy(r.pharmacy_key)}
                      className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300 font-semibold hover:bg-blue-100 dark:hover:bg-brand-900/60"
                    >
                      <Eye className="w-3.5 h-3.5" /> Invoices
                    </button>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>

      {/* Pharmacy Invoice Breakdown Modal */}
      <Modal
        open={detailLoading || Boolean(detailPharmacy)}
        onClose={() => {
          setDetailPharmacy(null);
          setDetailLoading(false);
        }}
        title={detailPharmacy?.pharmacy_name || 'Pharmacy Breakdown'}
        size="xl"
      >
        {detailLoading ? (
          <div className="py-10 text-center text-sm text-slate-500 dark:text-slate-400">Loading invoice allocations...</div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-xs text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 font-semibold text-slate-500 dark:text-slate-400">
                <tr>
                  <th className="px-3 py-2">Invoice #</th>
                  <th className="px-3 py-2">Date</th>
                  <th className="px-3 py-2">Due Date</th>
                  <th className="px-3 py-2 text-right">Age (d)</th>
                  <th className="px-3 py-2 text-right">Invoice Amt</th>
                  <th className="px-3 py-2 text-right">Paid</th>
                  <th className="px-3 py-2 text-right">Balance</th>
                  <th className="px-3 py-2 text-right"></th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {(detailPharmacy?.invoices || []).map((inv: any) => (
                  <tr key={inv.mgptracker_id || inv.inv_no}>
                    <td className="px-3 py-2 font-mono font-semibold">{inv.inv_no}</td>
                    <td className="px-3 py-2">{inv.invoice_date}</td>
                    <td className="px-3 py-2">{inv.due_date}</td>
                    <td className="px-3 py-2 text-right">{inv.age_days ?? '—'}</td>
                    <td className="px-3 py-2 text-right">{fmtMoney(inv.total_amount)}</td>
                    <td className="px-3 py-2 text-right text-emerald-700 dark:text-emerald-400">{fmtMoney(inv.collected_amount)}</td>
                    <td className="px-3 py-2 text-right font-bold">{fmtMoney(inv.balance)}</td>
                    <td className="px-3 py-2 text-right">
                      {perms.can_override_due_date && inv.mgptracker_id && (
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
                          className="text-brand-600 dark:text-brand-400 hover:underline font-semibold"
                        >
                          Override Due
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Modal>

      {/* Reopen Month Universal Password Modal */}
      <Modal open={reopenOpen} onClose={() => setReopenOpen(false)} title={`Reopen ${report?.month_label || month}`} size="sm">
        <form onSubmit={handleReopenMonth} className="space-y-4">
          <input
            type="password"
            required
            placeholder="Universal Password"
            value={universalPwd}
            onChange={(e) => setUniversalPwd(e.target.value)}
            className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm"
            autoFocus
          />
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setReopenOpen(false)} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-sm hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={busyPeriod} className="px-4 py-2 rounded-lg bg-amber-600 text-white text-sm font-semibold hover:bg-amber-700">Reopen Month</button>
          </div>
        </form>
      </Modal>

      {/* Override Due Date Modal */}
      <Modal open={overrideModal.open} onClose={() => setOverrideModal({ open: false, trackerId: 0, invNo: '', due: '' })} title={`Override Due Date (${overrideModal.invNo})`} size="sm">
        <form onSubmit={handleOverrideDue} className="space-y-3 text-sm">
          <input type="date" value={overrideModal.due} onChange={(e) => setOverrideModal((p) => ({ ...p, due: e.target.value }))} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          <input type="text" required placeholder="Reason for audit log *" value={overrideReason} onChange={(e) => setOverrideReason(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setOverrideModal({ open: false, trackerId: 0, invNo: '', due: '' })} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={busyPeriod} className="px-4 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800">Save Override</button>
          </div>
        </form>
      </Modal>
    </div>
  );
};
