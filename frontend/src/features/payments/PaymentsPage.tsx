import React, { useCallback, useEffect, useState } from 'react';
import {
  Search,
  Eye,
  Plus,
  KeyRound,
  MessageSquare,
  ShieldAlert,
  Trash2,
  CreditCard,
} from 'lucide-react';
import { erpService, paymentService } from '../../services';
import { fmtMoney, todayYmd } from '../../lib/format';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import type { CustomerRow, PaymentRow } from '../../types';

export const PaymentsPage: React.FC = () => {
  const { user } = useAuth();
  const { notify } = useToast();
  const canModify = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const [q, setQ] = useState('');
  const [status, setStatus] = useState('All');
  const [mop, setMop] = useState('All');
  const [page, setPage] = useState(1);
  const limit = 25;

  const [summary, setSummary] = useState<any>({});
  const [rows, setRows] = useState<PaymentRow[]>([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [customers, setCustomers] = useState<CustomerRow[]>([]);

  // Reveal modal
  const [revealPay, setRevealPay] = useState<PaymentRow | null>(null);
  const [revealPwd, setRevealPwd] = useState('');
  const [revealedData, setRevealedData] = useState<{ card?: string; cvv?: string } | null>(null);
  const [revealBusy, setRevealBusy] = useState(false);

  // Payment Notes modal
  const [notesPay, setNotesPay] = useState<PaymentRow | null>(null);
  const [notesList, setNotesList] = useState<any[]>([]);
  const [noteText, setNoteText] = useState('');

  // Add Payment modal
  const [addOpen, setAddOpen] = useState(false);
  const [addCustId, setAddCustId] = useState('');
  const [addMop, setAddMop] = useState('CREDIT CARD');
  const [addTerms, setAddTerms] = useState('NET 30');
  const [addStatus, setAddStatus] = useState('AVAILABLE');
  const [addCardNum, setAddCardNum] = useState('');
  const [addExp, setAddExp] = useState('');
  const [addCvv, setAddCvv] = useState('');
  const [addCardName, setAddCardName] = useState('');
  const [addBillAddr, setAddBillAddr] = useState('');
  const [addBankName, setAddBankName] = useState('');
  const [addAccNum, setAddAccNum] = useState('');
  const [addRouting, setAddRouting] = useState('');
  const [addNameOnBank, setAddNameOnBank] = useState('');
  const [addBusy, setAddBusy] = useState(false);

  // Edit Payment modal
  const [editPay, setEditPay] = useState<PaymentRow | null>(null);
  const [editMop, setEditMop] = useState('CREDIT CARD');
  const [editTerms, setEditTerms] = useState('NET 30');
  const [editStatus, setEditStatus] = useState('AVAILABLE');
  const [editCardNum, setEditCardNum] = useState('');
  const [editExp, setEditExp] = useState('');
  const [editCvv, setEditCvv] = useState('');
  const [editCardName, setEditCardName] = useState('');
  const [editBillAddr, setEditBillAddr] = useState('');
  const [editBankName, setEditBankName] = useState('');
  const [editRouting, setEditRouting] = useState('');
  const [editNameOnBank, setEditNameOnBank] = useState('');

  // Bulk Password Reset 4-step modal
  const [bulkOpen, setBulkOpen] = useState(false);
  const [bulkStep, setBulkStep] = useState<1 | 2 | 3 | 4>(1);
  const [bulkOtp, setBulkOtp] = useState('');
  const [bulkLoginPwd, setBulkLoginPwd] = useState('');
  const [bulkNewPwd, setBulkNewPwd] = useState('');
  const [bulkBusy, setBulkBusy] = useState(false);

  const loadPayments = useCallback(async () => {
    setLoading(true);
    try {
      const res = await paymentService.list({ q, status, mop, page, limit });
      if (res?.success && res.data) {
        setSummary(res.data.summary || {});
        setRows(res.data.rows || []);
        setTotal(res.data.total || 0);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load payment records.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, status, mop, page, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadPayments, 180);
    return () => window.clearTimeout(t);
  }, [loadPayments]);

  const ensureCustomersList = async () => {
    if (customers.length) return;
    const res = await erpService.listCustomers('').catch(() => ({ data: [] }));
    setCustomers(res?.data || []);
  };

  const handleRevealSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!revealPay || !revealPwd) return;
    setRevealBusy(true);
    try {
      const res = await paymentService.reveal(revealPay.pay_id, revealPwd);
      if (res?.status === 'success' || res?.success) {
        setRevealedData({
          card: res.card_number || res.ccnum || res.account_number || res.decrypted_value || 'Verified',
          cvv: res.security_code || res.cvv || '',
        });
      } else {
        notify(res?.message || 'Incorrect verification password.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Verification failed.', 'error');
    } finally {
      setRevealBusy(false);
    }
  };

  const openNotes = async (p: PaymentRow) => {
    setNotesPay(p);
    setNotesList([]);
    try {
      const res = await paymentService.getNotes(p.pay_id);
      setNotesList(res?.notes || []);
    } catch {
      setNotesList([]);
    }
  };

  const handleAddPayNote = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!notesPay || !noteText.trim()) return;
    try {
      const res = await paymentService.addNote(notesPay.pay_id, noteText.trim());
      if (res?.success || res?.status === 'success') {
        setNoteText('');
        openNotes(notesPay);
        notify('Payment note saved.', 'success');
      } else {
        notify(res?.message || 'Unable to add note.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Error saving note.', 'error');
    }
  };

  const handleAddPayment = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!addCustId) {
      notify('Please select a customer.', 'warning');
      return;
    }
    setAddBusy(true);
    try {
      const fields: Record<string, string> = {
        customer_pay_id: addCustId,
        modeofpayment: addMop,
        payment_terms: addTerms,
        status: addStatus,
        'cc_date[]': todayYmd(),
      };
      if (addMop === 'CREDIT CARD') {
        fields['ccnum[]'] = addCardNum.trim();
        fields['expiration[]'] = addExp.trim();
        fields['security_code[]'] = addCvv.trim();
        fields['card_name[]'] = addCardName.trim();
        fields['cc_billing_address[]'] = addBillAddr.trim();
      } else {
        fields['acc_num[]'] = addAccNum.trim();
        fields['bank_name[]'] = addBankName.trim();
        fields['routing_number[]'] = addRouting.trim();
        fields['ach_date[]'] = todayYmd();
        fields['name_on_bank[]'] = addNameOnBank.trim();
        fields['bank_billing_address[]'] = addBillAddr.trim();
      }
      const res = await paymentService.addPayment(fields);
      if (res?.success) {
        notify(res.message || 'Payment method saved.', 'success');
        setAddOpen(false);
        loadPayments();
      } else {
        notify(res?.message || 'Failed to save payment method.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to save payment method.', 'error');
    } finally {
      setAddBusy(false);
    }
  };

  const handleEditPayment = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!editPay) return;
    setAddBusy(true);
    try {
      const res = await paymentService.updatePayment({
        pay_id: editPay.pay_id,
        modeofpayment: editMop,
        payment_terms: editTerms,
        status: editStatus,
        ccnum: editCardNum,
        expiration: editExp,
        security_code: editCvv,
        card_name: editCardName,
        cc_billing_address: editBillAddr,
        bank_name: editBankName,
        routing_number: editRouting,
        name_on_bank: editNameOnBank,
        bank_billing_address: editBillAddr,
      });
      if (res?.success || res?.status === 'success') {
        notify('Payment record updated.', 'success');
        setEditPay(null);
        loadPayments();
      } else {
        notify(res?.message || 'Failed to update payment.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Error updating payment.', 'error');
    } finally {
      setAddBusy(false);
    }
  };

  const handleDeletePayment = async (p: PaymentRow) => {
    if (!window.confirm(`Delete payment method for ${p.customer_name}?`)) return;
    try {
      const res = await paymentService.deletePayment(p.pay_id);
      if (res?.success || res?.status === 'success') {
        notify('Payment method deleted.', 'success');
        loadPayments();
      } else {
        notify(res?.message || 'Unable to delete payment method.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    }
  };

  const runBulkStep = async (action: string, extra: Record<string, string> = {}) => {
    setBulkBusy(true);
    try {
      const res = await paymentService.runBulkPasswordResetStep(action, extra);
      if (!res?.success) {
        notify(res?.message || 'Step failed.', 'error');
        return;
      }
      if (action === 'send_otp') {
        notify(res.message || 'OTP sent to admin email.', 'info');
        setBulkStep(2);
      } else if (action === 'verify_otp') {
        setBulkStep(3);
      } else if (action === 'verify_login') {
        setBulkStep(4);
      } else if (action === 'reset_password') {
        notify(res.message || 'Payment vault passwords updated.', 'success');
        setBulkOpen(false);
      }
    } catch (err: any) {
      notify(err?.message || 'Bulk reset request failed.', 'error');
    } finally {
      setBulkBusy(false);
    }
  };

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">Payment Vault &amp; Billing Methods</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">AES-256-GCM encrypted cards/ACH with audited reveal &amp; role permissions</p>
        </div>
        {canModify && (
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              onClick={() => {
                setBulkStep(1);
                setBulkOtp('');
                setBulkLoginPwd('');
                setBulkNewPwd('');
                setBulkOpen(true);
              }}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-amber-300 dark:border-amber-800/70 bg-amber-50 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 text-xs font-semibold hover:bg-amber-100 dark:hover:bg-amber-900/60"
            >
              <ShieldAlert className="w-4 h-4" /> Set All Passwords
            </button>
            <button
              type="button"
              onClick={() => {
                ensureCustomersList();
                setAddOpen(true);
              }}
              className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800 shadow-sm"
            >
              <Plus className="w-4 h-4" /> Add Payment Method
            </button>
          </div>
        )}
      </div>

      {/* Live Payment Summary KPIs */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 shadow-sm">
          <div className="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">MTD Processed</div>
          <div className="text-xl font-bold text-emerald-700 dark:text-emerald-400 mt-1">{fmtMoney(summary?.mtd_processed_amount)}</div>
        </div>
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 shadow-sm">
          <div className="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">Pending Queue Items</div>
          <div className="text-xl font-bold text-amber-700 dark:text-amber-400 mt-1">{summary?.pending_process_count ?? 0}</div>
        </div>
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 shadow-sm">
          <div className="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">Open Tracker Balance</div>
          <div className="text-xl font-bold text-slate-900 dark:text-slate-100 mt-1">{fmtMoney(summary?.pending_tracker_amount)}</div>
        </div>
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-4 shadow-sm">
          <div className="text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">Active Payment Methods</div>
          <div className="text-xl font-bold text-brand-700 dark:text-brand-400 mt-1">{summary?.available_methods_count ?? 0}</div>
        </div>
      </div>

      {/* Filters */}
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
            placeholder="Search pharmacy, cardholder, bank, last 4..."
            className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 pl-9 pr-3 py-2 text-sm focus:border-brand-600 dark:focus:border-brand-500 focus:outline-none"
          />
        </div>
        <select value={mop} onChange={(e) => { setPage(1); setMop(e.target.value); }} className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs font-semibold bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
          <option value="All">All Modes</option>
          <option value="CREDIT CARD">CREDIT CARD</option>
          <option value="ACH">ACH</option>
          <option value="CHEQUE">CHEQUE</option>
          <option value="ACH CHEQUE">ACH CHEQUE</option>
          <option value="COD">COD</option>
        </select>
        <select value={status} onChange={(e) => { setPage(1); setStatus(e.target.value); }} className="rounded-xl border border-slate-300 dark:border-slate-700 px-3 py-2 text-xs font-semibold bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
          <option value="All">All Statuses</option>
          <option value="AVAILABLE">AVAILABLE</option>
          <option value="ON-HOLD">ON-HOLD</option>
          <option value="CANCELLED">CANCELLED</option>
          <option value="TEMPORARY">TEMPORARY</option>
          <option value="ONE-TIME PAYMENT">ONE-TIME PAYMENT</option>
        </select>
      </div>

      {/* Payments Table */}
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
              <tr>
                <th className="px-4 py-3">Customer</th>
                <th className="px-4 py-3">MOP / Terms</th>
                <th className="px-4 py-3">Card / Bank</th>
                <th className="px-4 py-3">Masked Account / Exp</th>
                <th className="px-4 py-3">Status</th>
                <th className="px-4 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
              {loading ? (
                <tr><td colSpan={6} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading payment records...</td></tr>
              ) : !rows.length ? (
                <tr><td colSpan={6} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No payment records found.</td></tr>
              ) : (
                rows.map((p) => (
                  <tr key={p.pay_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                    <td className="px-4 py-3">
                      <div className="font-semibold text-slate-900 dark:text-slate-100">{p.customer_name}</div>
                      <div className="text-xs text-slate-400 dark:text-slate-500 font-mono">{p.customer_no}</div>
                    </td>
                    <td className="px-4 py-3 text-xs">
                      <div className="font-semibold flex items-center gap-1"><CreditCard className="w-3.5 h-3.5 text-slate-400 dark:text-slate-500" /> {p.customer_mop}</div>
                      <div className="text-slate-500 dark:text-slate-400">{p.payment_terms}</div>
                    </td>
                    <td className="px-4 py-3 text-xs">
                      <div>{p.card_name || p.bank_name || '—'}</div>
                      {p.routing_number && <div className="text-slate-400 dark:text-slate-500 font-mono">Routing: {p.routing_number}</div>}
                    </td>
                    <td className="px-4 py-3 font-mono text-xs">
                      <div>•••• {p.customer_cc_last4 || 'XXXX'}</div>
                      {p.expiration && <div className="text-slate-400 dark:text-slate-500">Exp: {p.expiration}</div>}
                    </td>
                    <td className="px-4 py-3"><StatusBadge status={p.customer_status} /></td>
                    <td className="px-4 py-3 text-right whitespace-nowrap space-x-1">
                      {canModify && (
                        <>
                          <button
                            type="button"
                            onClick={() => {
                              setRevealPay(p);
                              setRevealPwd('');
                              setRevealedData(null);
                            }}
                            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-slate-900 dark:bg-slate-700 text-white text-xs font-semibold hover:bg-slate-700 dark:hover:bg-slate-600"
                          >
                            <Eye className="w-3.5 h-3.5" /> Reveal
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setEditPay(p);
                              setEditMop(p.customer_mop || 'CREDIT CARD');
                              setEditTerms(p.payment_terms || 'NET 30');
                              setEditStatus(p.customer_status || 'AVAILABLE');
                              setEditCardNum('');
                              setEditCvv('');
                              setEditExp(p.exp_ym || '');
                              setEditCardName(p.card_name || '');
                              setEditBankName(p.bank_name || '');
                              setEditRouting(p.routing_number || '');
                              setEditNameOnBank(p.name_on_bank || '');
                              setEditBillAddr(p.cc_billing_address || p.bank_billing_address || '');
                            }}
                            className="px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800"
                          >
                            Edit
                          </button>
                        </>
                      )}
                      <button type="button" onClick={() => openNotes(p)} className="p-1.5 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800" title="Notes">
                        <MessageSquare className="w-3.5 h-3.5" />
                      </button>
                      {canModify && (
                        <button type="button" onClick={() => handleDeletePayment(p)} className="p-1.5 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40" title="Delete">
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

      {/* Reveal Modal */}
      <Modal
        open={Boolean(revealPay)}
        onClose={() => {
          setRevealPay(null);
          setRevealedData(null);
          setRevealPwd('');
        }}
        title={`Reveal Payment Vault — ${revealPay?.customer_name || ''}`}
        subtitle="Audited in sensitive_access_logs & log_entries"
        size="sm"
      >
        {!revealedData ? (
          <form onSubmit={handleRevealSubmit} className="space-y-4">
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Vault Password</label>
              <input
                type="password"
                required
                value={revealPwd}
                onChange={(e) => setRevealPwd(e.target.value)}
                className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2 text-sm"
                autoFocus
              />
            </div>
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setRevealPay(null)} className="px-4 py-2 rounded-lg text-sm border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
              <button type="submit" disabled={revealBusy} className="px-4 py-2 rounded-lg text-sm font-semibold bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-50">
                {revealBusy ? 'Unlocking...' : 'Reveal'}
              </button>
            </div>
          </form>
        ) : (
          <div className="space-y-3 text-sm">
            <div className="p-4 rounded-xl bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800/70 space-y-2">
              <div className="flex justify-between">
                <span className="text-xs font-semibold text-emerald-800 dark:text-emerald-300">Card / Account #</span>
                <span className="font-mono font-bold text-slate-900 dark:text-slate-100">{revealedData.card}</span>
              </div>
              {revealedData.cvv && (
                <div className="flex justify-between">
                  <span className="text-xs font-semibold text-emerald-800 dark:text-emerald-300">CVV / Security Code</span>
                  <span className="font-mono font-bold text-slate-900 dark:text-slate-100">{revealedData.cvv}</span>
                </div>
              )}
            </div>
            <button type="button" onClick={() => { setRevealPay(null); setRevealedData(null); }} className="w-full py-2 rounded-lg bg-slate-900 dark:bg-slate-700 text-white text-xs font-semibold hover:bg-slate-800 dark:hover:bg-slate-600">
              Close &amp; Clear Screen
            </button>
          </div>
        )}
      </Modal>

      {/* Notes Modal */}
      <Modal open={Boolean(notesPay)} onClose={() => setNotesPay(null)} title={`Payment Notes — ${notesPay?.customer_name || ''}`} size="md">
        <div className="space-y-4">
          <form onSubmit={handleAddPayNote} className="flex gap-2">
            <input type="text" value={noteText} onChange={(e) => setNoteText(e.target.value)} placeholder="Write payment note..." className="flex-1 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-sm" />
            <button type="submit" className="px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800">Add</button>
          </form>
          <div className="space-y-2 max-h-64 overflow-y-auto erp-scroll-thin">
            {!notesList.length ? (
              <div className="text-xs text-slate-500 dark:text-slate-400 text-center py-4">No notes found.</div>
            ) : (
              notesList.map((n) => (
                <div key={n.notes_id} className="p-3 rounded-xl bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 text-xs">
                  <div className="flex justify-between font-semibold"><span>{n.user_name}</span><span className="text-slate-400 dark:text-slate-500">{n.date}</span></div>
                  <p className="mt-1 text-slate-700 dark:text-slate-300">{n.notes}</p>
                </div>
              ))
            )}
          </div>
        </div>
      </Modal>

      {/* Add Payment Modal */}
      <Modal open={addOpen} onClose={() => setAddOpen(false)} title="Add Payment Method" size="lg">
        <form onSubmit={handleAddPayment} className="space-y-4 text-sm">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Customer *</label>
              <select required value={addCustId} onChange={(e) => setAddCustId(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
                <option value="">-- Select Customer --</option>
                {customers.map((c) => <option key={c.customer_id} value={c.customer_id}>{c.customer_name}</option>)}
              </select>
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Mode of Payment</label>
              <select value={addMop} onChange={(e) => setAddMop(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
                <option value="CREDIT CARD">CREDIT CARD</option>
                <option value="ACH">ACH</option>
                <option value="CHEQUE">CHEQUE</option>
                <option value="ACH CHEQUE">ACH CHEQUE</option>
                <option value="COD">COD</option>
              </select>
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Payment Terms</label>
              <select value={addTerms} onChange={(e) => setAddTerms(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
                <option value="NET 30">NET 30</option>
                <option value="NET 15">NET 15</option>
                <option value="NET 10">NET 10</option>
                <option value="AUTOPAY ON DUE">AUTOPAY ON DUE</option>
                <option value="AUTOPAY COD">AUTOPAY COD</option>
              </select>
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Status</label>
              <select value={addStatus} onChange={(e) => setAddStatus(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
                <option value="AVAILABLE">AVAILABLE</option>
                <option value="ON-HOLD">ON-HOLD</option>
                <option value="TEMPORARY">TEMPORARY</option>
                <option value="ONE-TIME PAYMENT">ONE-TIME PAYMENT</option>
                <option value="CANCELLED">CANCELLED</option>
              </select>
            </div>
          </div>

          {addMop === 'CREDIT CARD' ? (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-slate-200 dark:border-slate-800">
              <input type="text" required placeholder="Cardholder Name" value={addCardName} onChange={(e) => setAddCardName(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <input type="text" required placeholder="Card Number" value={addCardNum} onChange={(e) => setAddCardNum(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <input type="month" required value={addExp} onChange={(e) => setAddExp(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
              <input type="text" required placeholder="CVV (leading zero preserved)" value={addCvv} onChange={(e) => setAddCvv(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            </div>
          ) : (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-slate-200 dark:border-slate-800">
              <input type="text" placeholder="Bank Name" value={addBankName} onChange={(e) => setAddBankName(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <input type="text" placeholder="Account Number" value={addAccNum} onChange={(e) => setAddAccNum(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <input type="text" placeholder="Routing Number" value={addRouting} onChange={(e) => setAddRouting(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <input type="text" placeholder="Name on Bank" value={addNameOnBank} onChange={(e) => setAddNameOnBank(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            </div>
          )}

          <input type="text" placeholder="Billing Address" value={addBillAddr} onChange={(e) => setAddBillAddr(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />

          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setAddOpen(false)} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={addBusy} className="px-5 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800 disabled:opacity-50">
              {addBusy ? 'Saving...' : 'Save Payment Method'}
            </button>
          </div>
        </form>
      </Modal>

      {/* Edit Payment Modal */}
      <Modal open={Boolean(editPay)} onClose={() => setEditPay(null)} title={`Edit Payment — ${editPay?.customer_name || ''}`} size="md">
        <form onSubmit={handleEditPayment} className="space-y-3 text-sm">
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
            <select value={editMop} onChange={(e) => setEditMop(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
              <option value="CREDIT CARD">CREDIT CARD</option>
              <option value="ACH">ACH</option>
              <option value="CHEQUE">CHEQUE</option>
              <option value="COD">COD</option>
            </select>
            <select value={editTerms} onChange={(e) => setEditTerms(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
              <option value="NET 30">NET 30</option>
              <option value="NET 15">NET 15</option>
              <option value="NET 10">NET 10</option>
              <option value="AUTOPAY ON DUE">AUTOPAY ON DUE</option>
              <option value="AUTOPAY COD">AUTOPAY COD</option>
            </select>
            <select value={editStatus} onChange={(e) => setEditStatus(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-2.5 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
              <option value="AVAILABLE">AVAILABLE</option>
              <option value="ON-HOLD">ON-HOLD</option>
              <option value="CANCELLED">CANCELLED</option>
              <option value="TEMPORARY">TEMPORARY</option>
              <option value="ONE-TIME PAYMENT">ONE-TIME PAYMENT</option>
            </select>
          </div>
          <input type="text" placeholder="Cardholder / Name on Bank" value={editCardName} onChange={(e) => setEditCardName(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
            <input type="text" placeholder="New Card/Acc # (optional)" value={editCardNum} onChange={(e) => setEditCardNum(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="month" value={editExp} onChange={(e) => setEditExp(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 px-3 py-2" />
            <input type="text" placeholder="New CVV (optional)" value={editCvv} onChange={(e) => setEditCvv(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <input type="text" placeholder="Bank Name" value={editBankName} onChange={(e) => setEditBankName(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" placeholder="Routing Number" value={editRouting} onChange={(e) => setEditRouting(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          </div>
          <input type="text" placeholder="Name on Bank" value={editNameOnBank} onChange={(e) => setEditNameOnBank(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          <input type="text" placeholder="Billing Address" value={editBillAddr} onChange={(e) => setEditBillAddr(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          <div className="flex justify-end gap-2 pt-2">
            <button type="button" onClick={() => setEditPay(null)} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={addBusy} className="px-4 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800 disabled:opacity-50">Save</button>
          </div>
        </form>
      </Modal>

      {/* Bulk Vault Password Reset Modal */}
      <Modal open={bulkOpen} onClose={() => setBulkOpen(false)} title="Set All Vault Passwords" subtitle={`Step ${bulkStep} of 4`} size="sm">
        <div className="space-y-4 text-sm">
          {bulkStep === 1 && (
            <>
              <p className="text-slate-600 dark:text-slate-300 text-xs">Send a 6-digit security verification OTP to the configured Admin email first.</p>
              <button type="button" disabled={bulkBusy} onClick={() => runBulkStep('send_otp')} className="w-full py-2.5 rounded-xl bg-brand-700 text-white font-semibold hover:bg-brand-800">
                {bulkBusy ? 'Sending...' : 'Send Security OTP'}
              </button>
            </>
          )}
          {bulkStep === 2 && (
            <>
              <input type="text" value={bulkOtp} onChange={(e) => setBulkOtp(e.target.value)} placeholder="Enter 6-digit OTP" className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2 text-center font-mono tracking-widest" />
              <button type="button" disabled={bulkBusy} onClick={() => runBulkStep('verify_otp', { otp: bulkOtp })} className="w-full py-2.5 rounded-xl bg-brand-700 text-white font-semibold hover:bg-brand-800">
                Verify OTP
              </button>
            </>
          )}
          {bulkStep === 3 && (
            <>
              <input type="password" value={bulkLoginPwd} onChange={(e) => setBulkLoginPwd(e.target.value)} placeholder="Confirm your own login password" className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <button type="button" disabled={bulkBusy} onClick={() => runBulkStep('verify_login', { login_password: bulkLoginPwd })} className="w-full py-2.5 rounded-xl bg-brand-700 text-white font-semibold hover:bg-brand-800">
                Confirm Account Password
              </button>
            </>
          )}
          {bulkStep === 4 && (
            <>
              <div className="flex items-center gap-2 text-xs text-emerald-700 dark:text-emerald-400 font-semibold"><KeyRound className="w-4 h-4" /> Identity Verified</div>
              <input type="password" value={bulkNewPwd} onChange={(e) => setBulkNewPwd(e.target.value)} placeholder="New vault reveal password (8+ chars)" className="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
              <button type="button" disabled={bulkBusy} onClick={() => runBulkStep('reset_password', { password: bulkNewPwd })} className="w-full py-2.5 rounded-xl bg-emerald-600 text-white font-semibold hover:bg-emerald-700">
                Apply to All Payment Records
              </button>
            </>
          )}
        </div>
      </Modal>
    </div>
  );
};
