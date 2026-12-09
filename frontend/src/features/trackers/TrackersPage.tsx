import React, { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Plus, History, Trash2, Download } from 'lucide-react';
import { erpService, trackerService } from '../../services';
import { fmtDate, fmtMoney, todayYmd } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import type { CustomerRow } from '../../types';

type TabKey = 'all' | 'open' | 'processed' | 'process' | 'sales_orders' | 'transactions';

export const TrackersPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const [searchParams, setSearchParams] = useSearchParams();
  const [tab, setTabState] = useState<TabKey>((searchParams.get('tab') as TabKey) || 'all');

  const setTab = (t: TabKey) => {
    setPage(1);
    setTabState(t);
    setSearchParams({ tab: t }, { replace: true });
  };

  const [q, setQ] = useState('');
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');
  const [ptFilter, setPtFilter] = useState<'all' | 'pending' | 'processed'>('all');
  const [page, setPage] = useState(1);
  const limit = 25;

  const [rows, setRows] = useState<any[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);

  // Main Tracker Modal
  const [mtModal, setMtModal] = useState<{ open: boolean; row: any | null }>({ open: false, row: null });
  const [mtDate, setMtDate] = useState(todayYmd());
  const [mtAccount, setMtAccount] = useState('');
  const [mtInv, setMtInv] = useState('');
  const [mtAmt, setMtAmt] = useState('0.00');
  const [mtPayStat, setMtPayStat] = useState('PENDING');
  const [mtDelStat, setMtDelStat] = useState('');
  const [mtNotes, setMtNotes] = useState('');
  const [mtBusy, setMtBusy] = useState(false);

  // History modal
  const [histModal, setHistModal] = useState<{ open: boolean; inv: string; logs: any[] }>({ open: false, inv: '', logs: [] });

  // Process Tracker Modal
  const [ptModal, setPtModal] = useState<{ open: boolean; row: any | null }>({ open: false, row: null });
  const [ptDate, setPtDate] = useState(todayYmd());
  const [ptPharmacy, setPtPharmacy] = useState('');
  const [ptInv, setPtInv] = useState('');
  const [ptCc, setPtCc] = useState('');
  const [ptAmt, setPtAmt] = useState('0.00');
  const [ptAuthBy, setPtAuthBy] = useState('');
  const [ptTransNo, setPtTransNo] = useState('');
  const [ptStatus, setPtStatus] = useState('Pending');
  const [ptEmail, setPtEmail] = useState('');
  const [ptNotes, setPtNotes] = useState('');

  // Add Transaction Modal
  const [trModalOpen, setTrModalOpen] = useState(false);
  const [trCustId, setTrCustId] = useState('');
  const [trDate, setTrDate] = useState(todayYmd());
  const [trInv, setTrInv] = useState('');
  const [trSales, setTrSales] = useState('');
  const [trNo, setTrNo] = useState('');
  const [trStatus, setTrStatus] = useState('SUCCESS');
  const [trCardUsed, setTrCardUsed] = useState('');
  const [trLast4, setTrLast4] = useState('');
  const [trSign, setTrSign] = useState(user?.full_name || '');

  const loadRows = useCallback(async () => {
    setLoading(true);
    try {
      let action = 'main_tracker';
      const params: Record<string, any> = { q, start_date: startDate, end_date: endDate, page, limit };
      if (tab === 'all' || tab === 'open' || tab === 'processed') {
        action = 'main_tracker';
        params.mode = tab;
      } else if (tab === 'process') {
        action = 'process_tracker';
        params.filter_status = ptFilter;
      } else if (tab === 'sales_orders') {
        action = 'sales_orders';
      } else if (tab === 'transactions') {
        action = 'transactions';
      }

      const res = await trackerService.list(action, params);
      if (res?.success && res.data) {
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load tracker records.', 'error');
    } finally {
      setLoading(false);
    }
  }, [tab, q, startDate, endDate, ptFilter, page, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadRows, 160);
    return () => window.clearTimeout(t);
  }, [loadRows]);

  const ensureCustomers = async () => {
    if (customers.length) return;
    const res = await erpService.listCustomers('').catch(() => ({ data: [] }));
    setCustomers(res?.data || []);
  };

  const openMtModal = (r: any | null) => {
    ensureCustomers();
    setMtModal({ open: true, row: r });
    setMtDate(r?.date || todayYmd());
    setMtAccount(r?.account_name || '');
    setMtInv(r?.inv_no || '');
    setMtAmt(String(r?.total_amount ?? '0.00'));
    setMtPayStat(r?.payment_status || 'PENDING');
    setMtDelStat(r?.delivery_status || '');
    setMtNotes(r?.notes || '');
  };

  const saveMainTracker = async (e: React.FormEvent) => {
    e.preventDefault();
    setMtBusy(true);
    try {
      const payload: Record<string, string> = {
        date: mtDate,
        account_name: mtAccount,
        inv_no: mtInv,
        total_amount: mtAmt,
        payment_status: mtPayStat,
        delivery_status: mtDelStat,
        notes: mtNotes,
      };
      if (mtModal.row) {
        payload.id = String(mtModal.row.mgptracker_id);
      } else {
        payload.action = 'add';
      }
      const res = await trackerService.saveMainTracker(payload);
      if (res?.status === 'success' || res?.success) {
        notify(res.message || 'Tracker entry saved.', 'success');
        setMtModal({ open: false, row: null });
        loadRows();
      } else {
        notify(res?.message || 'Unable to save entry.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Save failed.', 'error');
    } finally {
      setMtBusy(false);
    }
  };

  const deleteMainTracker = async (id: number, inv: string) => {
    if (!window.confirm(`Delete Main Tracker invoice ${inv}?`)) return;
    try {
      const res = await trackerService.deleteMainTracker(id);
      if (res?.success) {
        notify('Tracker entry removed.', 'success');
        loadRows();
      } else {
        notify(res?.message || 'Delete failed.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    }
  };

  const openHistory = async (id: number, inv: string) => {
    setHistModal({ open: true, inv, logs: [] });
    try {
      const res = await trackerService.fetchMainTrackerHistory(id);
      setHistModal({ open: true, inv, logs: res?.logs || res?.data || [] });
    } catch {
      setHistModal({ open: true, inv, logs: [] });
    }
  };

  const openPtModal = (r: any | null) => {
    ensureCustomers();
    setPtModal({ open: true, row: r });
    setPtDate(r?.date || todayYmd());
    setPtPharmacy(r?.pharmacy_name || '');
    setPtInv(r?.inv_number || '');
    setPtCc(r?.ccdigit || '');
    setPtAmt(String(r?.processed_amount ?? '0.00'));
    setPtAuthBy(r?.authorization_form || '');
    setPtTransNo(r?.trans_number || '');
    setPtStatus(r?.status || 'Pending');
    setPtEmail(r?.email || '');
    setPtNotes(r?.notes || '');
  };

  const saveProcessTracker = async (e: React.FormEvent) => {
    e.preventDefault();
    setMtBusy(true);
    try {
      const res = await trackerService.saveProcessTracker({
        id: ptModal.row ? ptModal.row.proc_trackerid : 0,
        date: ptDate,
        pharmacy_name: ptPharmacy,
        inv_number: ptInv,
        ccdigit: ptCc,
        processed_amount: ptAmt,
        authorization_form: ptAuthBy,
        trans_number: ptTransNo,
        status: ptStatus,
        email: ptEmail,
        notes: ptNotes,
      });
      if (res?.success) {
        notify('Process tracker entry saved.', 'success');
        setPtModal({ open: false, row: null });
        loadRows();
      } else {
        notify(res?.message || 'Could not save record.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save process tracker record.', 'error');
    } finally {
      setMtBusy(false);
    }
  };

  const deleteProcessTracker = async (id: number) => {
    if (!window.confirm('Delete this process tracker record?')) return;
    try {
      const res = await trackerService.deleteProcessTracker(id);
      if (res?.success) {
        notify('Deleted.', 'success');
        loadRows();
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to delete.', 'error');
    }
  };

  const saveTransaction = async (e: React.FormEvent) => {
    e.preventDefault();
    setMtBusy(true);
    try {
      const res = await trackerService.addTransaction({
        customer_pay_id: trCustId,
        transactionDate: trDate,
        invoice: trInv,
        totalSales: trSales,
        transactionNumber: trNo,
        status: trStatus,
        cardUsed: trCardUsed,
        trans_cc: trLast4,
        sign: trSign,
      });
      if (res?.status === 'success') {
        notify('Transaction saved.', 'success');
        setTrModalOpen(false);
        loadRows();
      } else {
        notify(res?.message || 'Failed to save transaction.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save transaction.', 'error');
    } finally {
      setMtBusy(false);
    }
  };

  const tabs: { key: TabKey; label: string }[] = [
    { key: 'all', label: 'Main Tracker' },
    { key: 'open', label: 'Open Invoices' },
    { key: 'processed', label: 'Processed Invoices' },
    { key: 'process', label: 'Process Tracker' },
    { key: 'sales_orders', label: 'Legacy Sales Orders' },
    { key: 'transactions', label: 'Transactions' },
  ];

  const isMainTab = tab === 'all' || tab === 'open' || tab === 'processed';

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">Trackers &amp; Order Logs</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">Main Tracker, Open Invoices, Process Queue, Legacy SOs &amp; Transactions</p>
        </div>

        <div className="flex flex-wrap gap-2">
          {isMainTab && (
            <>
              <a
                href={trackerService.exportMainTrackerCsvUrl(q, startDate, endDate)}
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700"
              >
                <Download className="w-3.5 h-3.5" /> CSV
              </a>
              <button type="button" onClick={() => openMtModal(null)} className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800">
                <Plus className="w-4 h-4" /> Add Main Tracker
              </button>
            </>
          )}
          {tab === 'process' && (
            <button type="button" onClick={() => openPtModal(null)} className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800">
              <Plus className="w-4 h-4" /> Add Process Entry
            </button>
          )}
          {tab === 'sales_orders' && (
            <a href={trackerService.exportSalesOrdersCsvUrl()} className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-50 dark:hover:bg-slate-700">
              <Download className="w-4 h-4" /> Export SO CSV
            </a>
          )}
          {tab === 'transactions' && (
            <button
              type="button"
              onClick={() => {
                ensureCustomers();
                setTrModalOpen(true);
              }}
              className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800"
            >
              <Plus className="w-4 h-4" /> Add Transaction
            </button>
          )}
        </div>
      </div>

      {/* Sub-navigation Tabs */}
      <div className="flex flex-wrap gap-1.5">
        {tabs.map((t) => (
          <button
            key={t.key}
            type="button"
            onClick={() => setTab(t.key)}
            className={`px-3.5 py-1.5 rounded-full text-xs font-semibold border transition ${
              tab === t.key
                ? 'bg-brand-800 border-brand-800 text-white'
                : 'bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:border-brand-600 dark:hover:border-brand-500'
            }`}
          >
            {t.label}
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
          placeholder="Search account, invoice #, status, notes..."
          className="flex-1 min-w-[200px] rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
        />
        <input type="date" value={startDate} onChange={(e) => { setPage(1); setStartDate(e.target.value); }} className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100" />
        <input type="date" value={endDate} onChange={(e) => { setPage(1); setEndDate(e.target.value); }} className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100" />
        {tab === 'process' && (
          <select value={ptFilter} onChange={(e) => { setPage(1); setPtFilter(e.target.value as any); }} className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs font-semibold bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
            <option value="all">All Queue</option>
            <option value="pending">Pending Only</option>
            <option value="processed">Processed Only</option>
          </select>
        )}
      </div>

      {/* Table */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          {isMainTab && (
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
                <tr>
                  <th className="px-4 py-3">Date</th>
                  <th className="px-4 py-3">Account</th>
                  <th className="px-4 py-3">Invoice #</th>
                  <th className="px-4 py-3 text-right">Amount</th>
                  <th className="px-4 py-3">Payment Status</th>
                  <th className="px-4 py-3">Delivery</th>
                  <th className="px-4 py-3">Uploaded By</th>
                  <th className="px-4 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {loading ? (
                  <tr><td colSpan={8} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading...</td></tr>
                ) : !rows.length ? (
                  <tr><td colSpan={8} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No entries found.</td></tr>
                ) : (
                  rows.map((r) => (
                    <tr key={r.mgptracker_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 text-xs">{fmtDate(r.date)}</td>
                      <td className="px-4 py-3 font-semibold text-slate-900 dark:text-slate-100">{r.account_name}</td>
                      <td className="px-4 py-3 font-mono text-xs">{r.inv_no}</td>
                      <td className="px-4 py-3 text-right font-semibold">{fmtMoney(String(r.total_amount || '0').replace(/,/g, ''))}</td>
                      <td className="px-4 py-3"><StatusBadge status={r.payment_status} /></td>
                      <td className="px-4 py-3 text-xs">{r.delivery_status || '—'}</td>
                      <td className="px-4 py-3 text-xs">{r.uploaded_by_name || '—'}</td>
                      <td className="px-4 py-3 text-right whitespace-nowrap space-x-1">
                        <button type="button" onClick={() => openMtModal(r)} className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">Edit</button>
                        <button type="button" onClick={() => openHistory(r.mgptracker_id, r.inv_no)} className="p-1.5 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800" title="History">
                          <History className="w-3.5 h-3.5" />
                        </button>
                        <button type="button" onClick={() => deleteMainTracker(r.mgptracker_id, r.inv_no)} className="p-1.5 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40" title="Delete">
                          <Trash2 className="w-3.5 h-3.5" />
                        </button>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          )}

          {tab === 'process' && (
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
                <tr>
                  <th className="px-4 py-3">Date</th>
                  <th className="px-4 py-3">Pharmacy</th>
                  <th className="px-4 py-3">Invoice #</th>
                  <th className="px-4 py-3">CC Digits</th>
                  <th className="px-4 py-3 text-right">Amount</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {loading ? (
                  <tr><td colSpan={7} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading...</td></tr>
                ) : !rows.length ? (
                  <tr><td colSpan={7} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No entries found.</td></tr>
                ) : (
                  rows.map((r) => (
                    <tr key={r.proc_trackerid} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 text-xs">{fmtDate(r.date)}</td>
                      <td className="px-4 py-3 font-semibold text-slate-900 dark:text-slate-100">{r.pharmacy_name}</td>
                      <td className="px-4 py-3 font-mono text-xs">{r.inv_number}</td>
                      <td className="px-4 py-3 font-mono text-xs">{r.ccdigit || '—'}</td>
                      <td className="px-4 py-3 text-right font-semibold">{fmtMoney(r.processed_amount)}</td>
                      <td className="px-4 py-3"><StatusBadge status={r.status} /></td>
                      <td className="px-4 py-3 text-right whitespace-nowrap space-x-1">
                        <button type="button" onClick={() => openPtModal(r)} className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">Edit</button>
                        <button type="button" onClick={() => deleteProcessTracker(r.proc_trackerid)} className="p-1.5 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40">
                          <Trash2 className="w-3.5 h-3.5" />
                        </button>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          )}

          {tab === 'sales_orders' && (
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
                <tr>
                  <th className="px-4 py-3">Sales Date</th>
                  <th className="px-4 py-3">Order No</th>
                  <th className="px-4 py-3">Account</th>
                  <th className="px-4 py-3 text-right">Amount</th>
                  <th className="px-4 py-3">Payment</th>
                  <th className="px-4 py-3">Delivery</th>
                  <th className="px-4 py-3 text-right">PDF</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {loading ? (
                  <tr><td colSpan={7} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading...</td></tr>
                ) : !rows.length ? (
                  <tr><td colSpan={7} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No legacy sales orders found.</td></tr>
                ) : (
                  rows.map((r) => (
                    <tr key={r.sales_order} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 text-xs">{fmtDate(r.sales_date)}</td>
                      <td className="px-4 py-3 font-mono font-semibold text-brand-700 dark:text-brand-400">{r.order_no}</td>
                      <td className="px-4 py-3 font-medium">{r.account_name}</td>
                      <td className="px-4 py-3 text-right font-semibold">{fmtMoney(r.total_amount)}</td>
                      <td className="px-4 py-3"><StatusBadge status={r.payment_status} /></td>
                      <td className="px-4 py-3"><StatusBadge status={r.delivery_status} /></td>
                      <td className="px-4 py-3 text-right">
                        <a href={r.download_url} target="_blank" rel="noreferrer" className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">PDF</a>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          )}

          {tab === 'transactions' && (
            <table className="w-full text-sm text-left">
              <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
                <tr>
                  <th className="px-4 py-3">Date</th>
                  <th className="px-4 py-3">Trans #</th>
                  <th className="px-4 py-3">Invoice</th>
                  <th className="px-4 py-3">Pharmacy</th>
                  <th className="px-4 py-3">Card / Last 4</th>
                  <th className="px-4 py-3 text-right">Amount</th>
                  <th className="px-4 py-3">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                {loading ? (
                  <tr><td colSpan={7} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading...</td></tr>
                ) : !rows.length ? (
                  <tr><td colSpan={7} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No transactions found.</td></tr>
                ) : (
                  rows.map((r) => (
                    <tr key={r.trans_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                      <td className="px-4 py-3 text-xs">{fmtDate(r.trans_date)}</td>
                      <td className="px-4 py-3 font-mono text-xs">{r.trans_no}</td>
                      <td className="px-4 py-3 font-mono text-xs">{r.trans_invoice || '—'}</td>
                      <td className="px-4 py-3 font-semibold text-slate-900 dark:text-slate-100">{r.pharmacy_name || r.customer_name || '—'}</td>
                      <td className="px-4 py-3 text-xs">{r.card_used || ''} {r.trans_cc ? `•••• ${r.trans_cc}` : ''}</td>
                      <td className="px-4 py-3 text-right font-semibold">{fmtMoney(r.trans_sales)}</td>
                      <td className="px-4 py-3"><StatusBadge status={r.trans_status} /></td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          )}
        </div>
        <Pagination page={page} limit={limit} total={total} onPageChange={setPage} />
      </div>

      {/* Main Tracker Add/Edit Modal */}
      <Modal open={mtModal.open} onClose={() => setMtModal({ open: false, row: null })} title={mtModal.row ? 'Edit Main Tracker Entry' : 'Add Main Tracker Entry'} size="md">
        <form onSubmit={saveMainTracker} className="space-y-3 text-sm">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Date *</label>
              <input type="date" required value={mtDate} onChange={(e) => setMtDate(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Invoice # *</label>
              <input type="text" required value={mtInv} onChange={(e) => setMtInv(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            </div>
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Account / Pharmacy *</label>
            <input type="text" required list="mtCustList" value={mtAccount} onChange={(e) => setMtAccount(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            <datalist id="mtCustList">
              {customers.map((c) => <option key={c.customer_id} value={c.customer_name} />)}
            </datalist>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Amount</label>
              <input type="number" step="0.01" value={mtAmt} onChange={(e) => setMtAmt(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Payment Status</label>
              <input type="text" value={mtPayStat} onChange={(e) => setMtPayStat(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Delivery Status</label>
              <input type="text" value={mtDelStat} onChange={(e) => setMtDelStat(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            </div>
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Notes</label>
            <textarea rows={2} value={mtNotes} onChange={(e) => setMtNotes(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
          </div>
          <div className="flex justify-end gap-2 pt-2">
            <button type="button" onClick={() => setMtModal({ open: false, row: null })} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={mtBusy} className="px-4 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800 disabled:opacity-50">Save</button>
          </div>
        </form>
      </Modal>

      {/* Main Tracker History Modal */}
      <Modal open={histModal.open} onClose={() => setHistModal({ open: false, inv: '', logs: [] })} title={`Audit History — ${histModal.inv}`} size="md">
        <div className="space-y-2 max-h-80 overflow-y-auto erp-scroll-thin">
          {!histModal.logs.length ? (
            <div className="text-xs text-slate-500 dark:text-slate-400 text-center py-6">No field history found.</div>
          ) : (
            histModal.logs.map((l, idx) => (
              <div key={idx} className="p-3 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 text-xs">
                <div className="font-semibold text-slate-400 dark:text-slate-500">{l.formatted_date || l.date}</div>
                <div className="text-slate-800 dark:text-slate-200 mt-0.5">{l.description}</div>
              </div>
            ))
          )}
        </div>
      </Modal>

      {/* Process Tracker Modal */}
      <Modal open={ptModal.open} onClose={() => setPtModal({ open: false, row: null })} title={ptModal.row ? 'Edit Process Tracker Record' : 'New Process Tracker Record'} size="md">
        <form onSubmit={saveProcessTracker} className="space-y-3 text-sm">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <input type="date" required value={ptDate} onChange={(e) => setPtDate(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            <input type="text" required placeholder="Pharmacy Name" list="ptCustList" value={ptPharmacy} onChange={(e) => setPtPharmacy(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <datalist id="ptCustList">{customers.map((c) => <option key={c.customer_id} value={c.customer_name} />)}</datalist>
            <input type="text" required placeholder="Invoice Number" value={ptInv} onChange={(e) => setPtInv(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" placeholder="CC Last 4 Digits" value={ptCc} onChange={(e) => setPtCc(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="number" step="0.01" placeholder="Processed Amount" value={ptAmt} onChange={(e) => setPtAmt(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" placeholder="Authorized By" value={ptAuthBy} onChange={(e) => setPtAuthBy(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" placeholder="Transaction Number" value={ptTransNo} onChange={(e) => setPtTransNo(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <select value={ptStatus} onChange={(e) => setPtStatus(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
              <option value="Pending">Pending</option>
              <option value="PAID">PAID</option>
              <option value="WEBSITE PAID">WEBSITE PAID</option>
              <option value="PAYLINK PAID">PAYLINK PAID</option>
              <option value="DECLINED">DECLINED</option>
              <option value="PAST DUE">PAST DUE</option>
              <option value="Cancelled">Cancelled</option>
            </select>
          </div>
          <input type="email" placeholder="Receipt Email" value={ptEmail} onChange={(e) => setPtEmail(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          <textarea rows={2} placeholder="Notes" value={ptNotes} onChange={(e) => setPtNotes(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setPtModal({ open: false, row: null })} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={mtBusy} className="px-4 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800">Save</button>
          </div>
        </form>
      </Modal>

      {/* Add Transaction Modal */}
      <Modal open={trModalOpen} onClose={() => setTrModalOpen(false)} title="Record Card / ACH Transaction" size="md">
        <form onSubmit={saveTransaction} className="space-y-3 text-sm">
          <select required value={trCustId} onChange={(e) => setTrCustId(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
            <option value="">-- Select Customer --</option>
            {customers.map((c) => <option key={c.customer_id} value={c.customer_id}>{c.customer_name}</option>)}
          </select>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <input type="date" required value={trDate} onChange={(e) => setTrDate(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            <input type="text" required placeholder="Transaction # *" value={trNo} onChange={(e) => setTrNo(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" placeholder="Invoice #" value={trInv} onChange={(e) => setTrInv(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="number" step="0.01" placeholder="Amount ($)" value={trSales} onChange={(e) => setTrSales(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" placeholder="Card Type (VISA/MC)" value={trCardUsed} onChange={(e) => setTrCardUsed(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" maxLength={4} placeholder="Last 4 Digits" value={trLast4} onChange={(e) => setTrLast4(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <select value={trStatus} onChange={(e) => setTrStatus(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
              <option value="SUCCESS">SUCCESS</option>
              <option value="DECLINED">DECLINED</option>
              <option value="REFUND">REFUND</option>
              <option value="CARD INVALID">CARD INVALID</option>
              <option value="PENDING">PENDING</option>
            </select>
            <input type="text" placeholder="Processed By / Note" value={trSign} onChange={(e) => setTrSign(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          </div>
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setTrModalOpen(false)} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={mtBusy} className="px-4 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800">Save Transaction</button>
          </div>
        </form>
      </Modal>
    </div>
  );
};
