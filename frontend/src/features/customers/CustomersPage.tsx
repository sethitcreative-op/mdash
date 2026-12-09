import React, { useCallback, useEffect, useState } from 'react';
import { Search, Plus, Eye, MessageSquarePlus, Trash2 } from 'lucide-react';
import { customerService } from '../../services';
import { fmtDate, fmtMoney } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import { ErpCustomerModal } from '../erp/ErpModals';
import type { CustomerRow } from '../../types';

export const CustomersPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const canDelete = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const [q, setQ] = useState('');
  const [status, setStatus] = useState('All');
  const [rep, setRep] = useState('All');
  const [page, setPage] = useState(1);
  const limit = 25;

  const [rows, setRows] = useState<CustomerRow[]>([]);
  const [total, setTotal] = useState(0);
  const [reps, setReps] = useState<string[]>([]);
  const [loading, setLoading] = useState(true);

  const [editModal, setEditModal] = useState<{ open: boolean; id: number }>({ open: false, id: 0 });
  const [detailId, setDetailId] = useState<number>(0);
  const [detailData, setDetailData] = useState<any>(null);
  const [detailTab, setDetailTab] = useState<'overview' | 'notes' | 'orders' | 'invoices' | 'payments' | 'transactions'>('overview');
  const [noteInput, setNoteInput] = useState('');
  const [savingNote, setSavingNote] = useState(false);

  const loadList = useCallback(async () => {
    setLoading(true);
    try {
      const res = await customerService.list({ q, status, rep, page, limit });
      if (res?.success && res.data) {
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
        setReps(res.data.reps || []);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load customers.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, status, rep, page, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadList, 180);
    return () => window.clearTimeout(t);
  }, [loadList]);

  const loadDetail = useCallback(async (cid: number) => {
    setDetailId(cid);
    setDetailTab('overview');
    setDetailData(null);
    try {
      const res = await customerService.getDetail(cid);
      if (res?.success) {
        setDetailData(res.data);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load customer details.', 'error');
    }
  }, [notify]);

  const handleAddNote = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!noteInput.trim() || !detailId) return;
    setSavingNote(true);
    try {
      const res = await customerService.addNote(detailId, noteInput.trim());
      if (res?.success) {
        setNoteInput('');
        notify('Customer note added.', 'success');
        loadDetail(detailId);
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save note.', 'error');
    } finally {
      setSavingNote(false);
    }
  };

  const handleDeleteCustomer = async (cid: number, name: string) => {
    if (!window.confirm(`Archive customer "${name}"?`)) return;
    try {
      const res = await customerService.archive(cid);
      if (res?.success) {
        notify('Customer archived.', 'success');
        if (detailId === cid) setDetailId(0);
        loadList();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to archive customer.', 'error');
    }
  };

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">Customers &amp; Pharmacies</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">Unified directory with notes, payment profiles, invoices, and orders</p>
        </div>
        <button
          type="button"
          onClick={() => setEditModal({ open: true, id: 0 })}
          className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800 shadow-sm"
        >
          <Plus className="w-4 h-4" /> New Customer
        </button>
      </div>

      {/* Filter Bar */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 shadow-sm flex flex-wrap gap-3 items-center">
        <div className="relative flex-1 min-w-[220px]">
          <Search className="w-4 h-4 text-slate-400 dark:text-slate-500 absolute left-3 top-2.5" />
          <input
            type="text"
            value={q}
            onChange={(e) => {
              setPage(1);
              setQ(e.target.value);
            }}
            placeholder="Search name, CUS#, DBA, phone, email..."
            className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 pl-9 pr-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
          />
        </div>
        <select
          value={status}
          onChange={(e) => {
            setPage(1);
            setStatus(e.target.value);
          }}
          className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs font-semibold bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100"
        >
          <option value="All">All Statuses</option>
          <option value="ACTIVE">ACTIVE</option>
          <option value="INACTIVE">INACTIVE</option>
          <option value="ON HOLD">ON HOLD</option>
        </select>
        <select
          value={rep}
          onChange={(e) => {
            setPage(1);
            setRep(e.target.value);
          }}
          className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs font-semibold bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100"
        >
          <option value="All">All Account Owners</option>
          {reps.map((r) => (
            <option key={r} value={r}>{r}</option>
          ))}
        </select>
      </div>

      {/* Table */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
              <tr>
                <th className="px-4 py-3">No.</th>
                <th className="px-4 py-3">Pharmacy Name</th>
                <th className="px-4 py-3">Account Owner</th>
                <th className="px-4 py-3">Contact &amp; Phone</th>
                <th className="px-4 py-3">Email</th>
                <th className="px-4 py-3">Status</th>
                <th className="px-4 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
              {loading ? (
                <tr><td colSpan={7} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading customers...</td></tr>
              ) : !rows.length ? (
                <tr><td colSpan={7} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No customers matched filters.</td></tr>
              ) : (
                rows.map((c) => (
                  <tr key={c.customer_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                    <td className="px-4 py-3 font-mono text-xs">{c.customer_no || '—'}</td>
                    <td className="px-4 py-3">
                      <div className="font-semibold text-slate-900 dark:text-slate-100">{c.customer_name}</div>
                      {c.dba && <div className="text-xs text-slate-500 dark:text-slate-400">DBA: {c.dba}</div>}
                    </td>
                    <td className="px-4 py-3 text-xs font-medium">{c.sales_rep || '—'}</td>
                    <td className="px-4 py-3 text-xs">
                      <div>{c.customer_contact || '—'}</div>
                      <div className="text-slate-500 dark:text-slate-400">{c.customer_phone || c.direct_number || ''}</div>
                    </td>
                    <td className="px-4 py-3 text-xs">{c.customer_email || '—'}</td>
                    <td className="px-4 py-3"><StatusBadge status={c.pharmacy_status || 'ACTIVE'} /></td>
                    <td className="px-4 py-3 text-right whitespace-nowrap space-x-1">
                      <button
                        type="button"
                        onClick={() => loadDetail(c.customer_id)}
                        className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-blue-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300 text-xs font-semibold hover:bg-blue-100 dark:hover:bg-brand-900/60"
                      >
                        <Eye className="w-3.5 h-3.5" /> Profile
                      </button>
                      <button
                        type="button"
                        onClick={() => setEditModal({ open: true, id: c.customer_id })}
                        className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800"
                      >
                        Edit
                      </button>
                      {canDelete && (
                        <button
                          type="button"
                          onClick={() => handleDeleteCustomer(c.customer_id, c.customer_name)}
                          className="p-1.5 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40"
                          title="Archive customer"
                        >
                          <Trash2 className="w-3.5 h-3.5" />
                        </button>
                      )}
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
        <Pagination page={page} limit={limit} total={total} onPageChange={setPage} />
      </div>

      {/* Customer 360 Detail Modal */}
      <Modal
        open={detailId > 0}
        onClose={() => setDetailId(0)}
        title={detailData?.customer?.customer_name || 'Customer Profile'}
        subtitle={detailData?.customer ? `${detailData.customer.customer_no || ''} • Owner: ${detailData.customer.sales_rep || 'Unassigned'}` : 'Loading...'}
        size="xl"
      >
        {!detailData ? (
          <div className="py-12 text-center text-sm text-slate-500 dark:text-slate-400">Loading customer details...</div>
        ) : (
          <div className="space-y-4">
            <div className="flex flex-wrap gap-1.5 border-b border-slate-200 dark:border-slate-800 pb-3">
              {(
                [
                  ['overview', 'Overview'],
                  ['notes', `Notes (${detailData.notes?.length || 0})`],
                  ['payments', `Payments (${detailData.payments?.length || 0})`],
                  ['orders', `Orders (${detailData.sales_orders?.length || 0})`],
                  ['invoices', `Invoices (${detailData.invoices?.length || 0})`],
                  ['transactions', `Transactions (${detailData.transactions?.length || 0})`],
                ] as const
              ).map(([k, label]) => (
                <button
                  key={k}
                  type="button"
                  onClick={() => setDetailTab(k)}
                  className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition ${
                    detailTab === k ? 'bg-brand-700 text-white' : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700'
                  }`}
                >
                  {label}
                </button>
              ))}
            </div>

            {detailTab === 'overview' && (
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div className="p-3.5 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 space-y-1.5">
                  <div className="text-xs font-bold uppercase text-slate-500 dark:text-slate-400">Contact &amp; Billing</div>
                  <div><span className="text-slate-500 dark:text-slate-400">Contact:</span> {detailData.customer.customer_contact || '—'}</div>
                  <div><span className="text-slate-500 dark:text-slate-400">Phone:</span> {detailData.customer.customer_phone || '—'}</div>
                  <div><span className="text-slate-500 dark:text-slate-400">Email:</span> {detailData.customer.customer_email || '—'}</div>
                  <div><span className="text-slate-500 dark:text-slate-400">Billing Address:</span> {detailData.customer.billing_address || '—'}</div>
                  <div><span className="text-slate-500 dark:text-slate-400">Shipping Address:</span> {detailData.customer.shipping_address || '—'}</div>
                </div>
                <div className="p-3.5 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 space-y-2">
                  <div className="text-xs font-bold uppercase text-slate-500 dark:text-slate-400">Additional Contacts</div>
                  {!detailData.contacts?.length ? (
                    <div className="text-xs text-slate-500 dark:text-slate-400">No structured contacts recorded yet.</div>
                  ) : (
                    detailData.contacts.map((ct: any) => (
                      <div key={ct.contact_id} className="text-xs border-b border-slate-200 dark:border-slate-700 pb-1.5 last:border-none">
                        <div className="font-semibold text-slate-900 dark:text-slate-100">{ct.contact_name} {ct.role_title ? `(${ct.role_title})` : ''}</div>
                        <div className="text-slate-500 dark:text-slate-400">{ct.email || ''} {ct.phone ? `• ${ct.phone}` : ''}</div>
                      </div>
                    ))
                  )}
                </div>
              </div>
            )}

            {detailTab === 'notes' && (
              <div className="space-y-4">
                <form onSubmit={handleAddNote} className="flex gap-2">
                  <input
                    type="text"
                    value={noteInput}
                    onChange={(e) => setNoteInput(e.target.value)}
                    placeholder="Add internal customer note..."
                    className="flex-1 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm"
                  />
                  <button
                    type="submit"
                    disabled={savingNote || !noteInput.trim()}
                    className="inline-flex items-center gap-1 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800 disabled:opacity-50"
                  >
                    <MessageSquarePlus className="w-4 h-4" /> Add Note
                  </button>
                </form>
                <div className="space-y-2 max-h-72 overflow-y-auto erp-scroll-thin">
                  {!detailData.notes?.length ? (
                    <div className="text-xs text-slate-500 dark:text-slate-400 text-center py-4">No notes yet.</div>
                  ) : (
                    detailData.notes.map((n: any) => (
                      <div key={n.notes_id} className="p-3 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 text-xs">
                        <div className="flex justify-between font-semibold text-slate-700 dark:text-slate-300">
                          <span>{n.user_name}</span>
                          <span className="text-slate-400 dark:text-slate-500">{n.date}</span>
                        </div>
                        <p className="text-slate-700 dark:text-slate-300 mt-1 whitespace-pre-wrap">{n.notes}</p>
                      </div>
                    ))
                  )}
                </div>
              </div>
            )}

            {detailTab === 'payments' && (
              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-50 dark:bg-slate-800/70 font-semibold text-slate-500 dark:text-slate-400">
                    <tr>
                      <th className="px-3 py-2">MOP</th>
                      <th className="px-3 py-2">Terms</th>
                      <th className="px-3 py-2">Card / Bank</th>
                      <th className="px-3 py-2">Last 4 / Routing</th>
                      <th className="px-3 py-2">Status</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                    {!detailData.payments?.length ? (
                      <tr><td colSpan={5} className="py-6 text-center text-slate-500 dark:text-slate-400">No payment methods on file.</td></tr>
                    ) : (
                      detailData.payments.map((p: any) => (
                        <tr key={p.pay_id}>
                          <td className="px-3 py-2 font-semibold">{p.customer_mop}</td>
                          <td className="px-3 py-2">{p.payment_terms}</td>
                          <td className="px-3 py-2">{p.card_name || p.bank_name || '—'}</td>
                          <td className="px-3 py-2 font-mono">{p.customer_cc_last4 ? `•••• ${p.customer_cc_last4}` : p.routing_number || '—'}</td>
                          <td className="px-3 py-2"><StatusBadge status={p.customer_status} /></td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            )}

            {detailTab === 'orders' && (
              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-50 dark:bg-slate-800/70 font-semibold text-slate-500 dark:text-slate-400">
                    <tr>
                      <th className="px-3 py-2">Order #</th>
                      <th className="px-3 py-2">Date</th>
                      <th className="px-3 py-2 text-right">Total</th>
                      <th className="px-3 py-2">Delivery</th>
                      <th className="px-3 py-2">Assigned</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                    {!detailData.sales_orders?.length ? (
                      <tr><td colSpan={5} className="py-6 text-center text-slate-500 dark:text-slate-400">No orders found.</td></tr>
                    ) : (
                      detailData.sales_orders.map((s: any) => (
                        <tr key={s.sales_order}>
                          <td className="px-3 py-2 font-semibold">{s.order_no}</td>
                          <td className="px-3 py-2">{fmtDate(s.sales_date)}</td>
                          <td className="px-3 py-2 text-right font-semibold">{fmtMoney(s.total_amount)}</td>
                          <td className="px-3 py-2"><StatusBadge status={s.delivery_status} /></td>
                          <td className="px-3 py-2">{s.assigned_to || '—'}</td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            )}

            {detailTab === 'invoices' && (
              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-50 dark:bg-slate-800/70 font-semibold text-slate-500 dark:text-slate-400">
                    <tr>
                      <th className="px-3 py-2">Invoice #</th>
                      <th className="px-3 py-2">Status</th>
                      <th className="px-3 py-2">Assigned</th>
                      <th className="px-3 py-2">Uploaded</th>
                      <th className="px-3 py-2 text-right">File</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                    {!detailData.invoices?.length ? (
                      <tr><td colSpan={5} className="py-6 text-center text-slate-500 dark:text-slate-400">No invoices found.</td></tr>
                    ) : (
                      detailData.invoices.map((i: any) => (
                        <tr key={i.invoice_id}>
                          <td className="px-3 py-2 font-semibold">{i.invoice_no}</td>
                          <td className="px-3 py-2"><StatusBadge status={i.status} /></td>
                          <td className="px-3 py-2">{i.assigned_to || '—'}</td>
                          <td className="px-3 py-2">{fmtDate(i.date_uploaded)}</td>
                          <td className="px-3 py-2 text-right">
                            <a href={i.download_url} target="_blank" rel="noreferrer" className="text-brand-600 dark:text-brand-400 font-semibold hover:underline">PDF</a>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            )}

            {detailTab === 'transactions' && (
              <div className="overflow-x-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-50 dark:bg-slate-800/70 font-semibold text-slate-500 dark:text-slate-400">
                    <tr>
                      <th className="px-3 py-2">Date</th>
                      <th className="px-3 py-2">Trans #</th>
                      <th className="px-3 py-2">Invoice</th>
                      <th className="px-3 py-2 text-right">Amount</th>
                      <th className="px-3 py-2">Status</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                    {!detailData.transactions?.length ? (
                      <tr><td colSpan={5} className="py-6 text-center text-slate-500 dark:text-slate-400">No transactions found.</td></tr>
                    ) : (
                      detailData.transactions.map((t: any) => (
                        <tr key={t.trans_id}>
                          <td className="px-3 py-2">{fmtDate(t.trans_date)}</td>
                          <td className="px-3 py-2 font-mono">{t.trans_no}</td>
                          <td className="px-3 py-2">{t.trans_invoice || '—'}</td>
                          <td className="px-3 py-2 text-right font-semibold">{fmtMoney(t.trans_sales)}</td>
                          <td className="px-3 py-2"><StatusBadge status={t.trans_status} /></td>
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

      <ErpCustomerModal
        open={editModal.open}
        customerId={editModal.id}
        onClose={() => setEditModal({ open: false, id: 0 })}
        onSaved={() => {
          loadList();
          if (detailId > 0) loadDetail(detailId);
        }}
      />
    </div>
  );
};
