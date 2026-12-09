import React, { useCallback, useEffect, useState } from 'react';
import { Upload, FileDown, Trash2 } from 'lucide-react';
import { creditMemoService, erpService } from '../../services';
import { fmtDate, fmtMoney } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { Modal } from '../../components/Modal';
import type { CustomerRow } from '../../types';

export const CreditMemosPage: React.FC = () => {
  const { notify } = useToast();
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const limit = 25;
  const [rows, setRows] = useState<any[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);

  const [uploadOpen, setUploadOpen] = useState(false);
  const [custName, setCustName] = useState('');
  const [pdfFile, setPdfFile] = useState<File | null>(null);
  const [uploading, setUploading] = useState(false);

  const loadRows = useCallback(async () => {
    setLoading(true);
    try {
      const res = await creditMemoService.list({ q, page, limit });
      if (res?.success && res.data) {
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load credit memos.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, page, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadRows, 150);
    return () => window.clearTimeout(t);
  }, [loadRows]);

  const handleUpload = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!custName || !pdfFile) {
      notify('Pharmacy name and PDF file are required.', 'warning');
      return;
    }
    setUploading(true);
    try {
      const res = await creditMemoService.uploadPdf(custName, pdfFile);
      if (res?.success) {
        notify(res.message || 'Credit memo uploaded.', 'success');
        setUploadOpen(false);
        setPdfFile(null);
        loadRows();
      } else {
        notify(res?.message || 'Upload failed.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Upload failed.', 'error');
    } finally {
      setUploading(false);
    }
  };

  const handleDelete = async (id: number, creditNo: string) => {
    if (!window.confirm(`Delete Credit Memo ${creditNo}?`)) return;
    try {
      const res = await creditMemoService.deleteRow(id);
      if (res?.success) {
        notify('Credit memo deleted.', 'success');
        loadRows();
      } else {
        notify(res?.message || 'Delete failed.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    }
  };

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">Credit Memos &amp; Incident Reports</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">Authenticated credit memo downloads &amp; PDF import</p>
        </div>
        <button
          type="button"
          onClick={() => {
            if (!customers.length) {
              erpService.listCustomers('').then((r) => setCustomers(r?.data || []));
            }
            setUploadOpen(true);
          }}
          className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800"
        >
          <Upload className="w-4 h-4" /> Upload Credit Memo PDF
        </button>
      </div>

      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 shadow-sm">
        <input
          type="text"
          value={q}
          onChange={(e) => {
            setPage(1);
            setQ(e.target.value);
          }}
          placeholder="Search pharmacy name, credit #, or date..."
          className="w-full sm:w-96 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
        />
      </div>

      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
              <tr>
                <th className="px-4 py-3">Date</th>
                <th className="px-4 py-3">Pharmacy Name</th>
                <th className="px-4 py-3">Credit #</th>
                <th className="px-4 py-3 text-right">Balance Credit</th>
                <th className="px-4 py-3">Files</th>
                <th className="px-4 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
              {loading ? (
                <tr><td colSpan={6} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading...</td></tr>
              ) : !rows.length ? (
                <tr><td colSpan={6} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No credit memos found.</td></tr>
              ) : (
                rows.map((r) => (
                  <tr key={r.creditmemo_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                    <td className="px-4 py-3 text-xs">{fmtDate(r.date)}</td>
                    <td className="px-4 py-3 font-semibold text-slate-900 dark:text-slate-100">{r.pharmacy_name}</td>
                    <td className="px-4 py-3 font-mono text-xs">{r.credit_no || '—'}</td>
                    <td className="px-4 py-3 text-right font-semibold text-amber-700 dark:text-amber-400">{fmtMoney(String(r.balance_credit || '0').replace(/,/g, ''))}</td>
                    <td className="px-4 py-3 space-x-2 text-xs">
                      {r.cm_download_url && (
                        <a href={r.cm_download_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-brand-600 dark:text-brand-400 font-semibold hover:underline">
                          <FileDown className="w-3.5 h-3.5" /> CM PDF
                        </a>
                      )}
                      {r.ir_download_url && (
                        <a href={r.ir_download_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-400 font-semibold hover:underline">
                          <FileDown className="w-3.5 h-3.5" /> IR PDF
                        </a>
                      )}
                    </td>
                    <td className="px-4 py-3 text-right">
                      <button type="button" onClick={() => handleDelete(r.creditmemo_id, r.credit_no)} className="p-1.5 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40">
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
        <Pagination page={page} limit={limit} total={total} onPageChange={setPage} />
      </div>

      <Modal open={uploadOpen} onClose={() => setUploadOpen(false)} title="Upload Credit Memo PDF" size="sm">
        <form onSubmit={handleUpload} className="space-y-4 text-sm">
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Pharmacy *</label>
            <input type="text" required list="cmCustList" value={custName} onChange={(e) => setCustName(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" placeholder="Start typing pharmacy..." />
            <datalist id="cmCustList">{customers.map((c) => <option key={c.customer_id} value={c.customer_name} />)}</datalist>
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Credit Memo PDF *</label>
            <input type="file" required accept="application/pdf" onChange={(e) => setPdfFile(e.target.files?.[0] || null)} className="w-full text-xs text-slate-700 dark:text-slate-300 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border file:border-slate-300 dark:file:border-slate-700 file:bg-slate-50 dark:file:bg-slate-800 file:text-slate-700 dark:file:text-slate-200" />
          </div>
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setUploadOpen(false)} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={uploading} className="px-4 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800 disabled:opacity-50">
              {uploading ? 'Uploading...' : 'Upload'}
            </button>
          </div>
        </form>
      </Modal>
    </div>
  );
};
