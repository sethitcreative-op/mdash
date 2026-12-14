import React, { useCallback, useEffect, useState } from 'react';
import {
  AlertTriangle,
  ArrowRight,
  CheckCircle2,
  DollarSign,
  FileDown,
  FileText,
  History,
  Paperclip,
  Plus,
  RefreshCw,
  RotateCcw,
  Search,
  Upload,
  Wallet,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtDate, fmtMoney, todayYmd } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';
import type { CustomerRow, ErpLineItem } from '../../types';
import { ErpDocumentViewerModal } from './ErpDocumentViewerModal';
import { ErpLineItemsEditor } from './ErpLineItemsEditor';
import { ErpProductPickerModal } from './ErpModals';

const CM_REASONS = [
  'Damaged Items',
  'Missing / Short Items',
  'Returned Items',
  'Delayed Order Compensation',
  'Price Adjustment',
  'Invoice Correction',
  'Other Client Compensation',
];

function firstOfMonthYmd(): string {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`;
}

export const ErpCustomerStatementView: React.FC<{
  customers: CustomerRow[];
  initialCustomerId?: number;
  canConvert: boolean;
  onJumpToInvoices?: () => void;
}> = ({ customers, initialCustomerId = 0, canConvert, onJumpToInvoices }) => {
  const { notify } = useToast();
  const [customerId, setCustomerId] = useState<number>(initialCustomerId || 0);
  const [fromDate, setFromDate] = useState(firstOfMonthYmd());
  const [toDate, setToDate] = useState(todayYmd());
  const [loading, setLoading] = useState(false);
  const [data, setData] = useState<any>(null);

  useEffect(() => {
    if (initialCustomerId > 0) {
      setCustomerId(initialCustomerId);
    }
  }, [initialCustomerId]);

  const loadStatement = useCallback(async () => {
    if (!customerId) {
      setData(null);
      return;
    }
    setLoading(true);
    try {
      const res = await erpService.getCustomerStatement(customerId, fromDate, toDate);
      if (res?.success) {
        setData(res.data);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load Customer Statement.', 'error');
    } finally {
      setLoading(false);
    }
  }, [customerId, fromDate, toDate, notify]);

  useEffect(() => {
    if (customerId > 0) {
      loadStatement();
    }
  }, [customerId, loadStatement]);

  const rows: any[] = data?.rows || [];
  const availableCreditMemos: any[] = data?.available_credit_memos || [];

  return (
    <div className="erp-hub-stack">
      <section className="cust-card">
        <div className="cust-card-head">
          <div className="cust-card-head__left">
            <span className="cust-card-icon cust-card-icon--teal"><FileText /></span>
            <div>
              <h2 className="cust-card-title">Customer Statement</h2>
              <p className="cust-card-sub">Unified billing ledger, payments received, Credit Memos &amp; Available Store Credit</p>
            </div>
          </div>
          <div className="cust-card-head__right">
            {customerId > 0 && (
              <a
                href={erpService.statementPdfUrl(customerId, fromDate, toDate)}
                target="_blank"
                rel="noreferrer"
                className="cust-btn cust-btn--export"
              >
                <FileDown />
                <span>Download Statement PDF</span>
              </a>
            )}
          </div>
        </div>

        <div className="cust-toolbar">
          <div className="min-w-[260px] flex-1">
            <label className="cust-label">Pharmacy / Customer</label>
            <select
              value={customerId || ''}
              onChange={(e) => setCustomerId(Number(e.target.value) || 0)}
              className="cust-select !w-full"
            >
              <option value="">-- Select Pharmacy / Customer --</option>
              {customers.map((c) => (
                <option key={c.customer_id} value={c.customer_id}>
                  {c.display_label || `${c.customer_name}${c.customer_no ? ` (${c.customer_no})` : ''}`}
                </option>
              ))}
            </select>
          </div>
          <div>
            <label className="cust-label">From Date</label>
            <input type="date" value={fromDate} onChange={(e) => setFromDate(e.target.value)} className="cust-input" />
          </div>
          <div>
            <label className="cust-label">To Date</label>
            <input type="date" value={toDate} onChange={(e) => setToDate(e.target.value)} className="cust-input" />
          </div>
          <div className="self-end">
            <button
              type="button"
              disabled={!customerId || loading}
              onClick={loadStatement}
              className="cust-btn cust-btn--primary"
            >
              <RefreshCw />
              <span>{loading ? 'Loading...' : 'Refresh Statement'}</span>
            </button>
          </div>
        </div>

        {!customerId ? (
          <div className="cust-card-body">
            <div className="cust-empty-box">Select a pharmacy above to generate its Customer Statement.</div>
          </div>
        ) : loading ? (
          <div className="cust-card-body">
            <div className="cust-empty-box">Building Customer Statement...</div>
          </div>
        ) : data && (
          <div className="cust-card-body space-y-5">
            <div className="cust-stat-grid">
              <div className="cust-stat cust-stat--blue">
                <span className="cust-stat__icon"><History /></span>
                <div>
                  <div className="cust-stat__label">Opening Balance</div>
                  <div className="cust-stat__value">{fmtMoney(data.opening_balance)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--violet">
                <span className="cust-stat__icon"><FileText /></span>
                <div>
                  <div className="cust-stat__label">Period Invoiced</div>
                  <div className="cust-stat__value">{fmtMoney(data.period_invoiced)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--teal">
                <span className="cust-stat__icon"><CheckCircle2 /></span>
                <div>
                  <div className="cust-stat__label">Payments &amp; Credits</div>
                  <div className="cust-stat__value">
                    {fmtMoney(Number(data.period_paid || 0) + Number(data.period_credits_applied || 0))}
                  </div>
                </div>
              </div>
              <div className="cust-stat cust-stat--amber">
                <span className="cust-stat__icon"><DollarSign /></span>
                <div>
                  <div className="cust-stat__label">Ending Balance Due</div>
                  <div className="cust-stat__value">{fmtMoney(data.ending_balance)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--teal">
                <span className="cust-stat__icon"><Wallet /></span>
                <div>
                  <div className="cust-stat__label">Available Store Credit</div>
                  <div className="cust-stat__value">{fmtMoney(data.available_store_credit)}</div>
                </div>
              </div>
            </div>

            {availableCreditMemos.length > 0 && (
              <div className="cust-info-banner">
                <Wallet className="w-4 h-4 shrink-0" />
                <div className="flex flex-wrap items-center justify-between gap-2 w-full text-sm">
                  <span>
                    <strong>{fmtMoney(data.available_store_credit)}</strong> in Available Store Credit is waiting on this account from {availableCreditMemos.length} Credit Memo(s) to apply toward unpaid or future orders.
                  </span>
                  {canConvert && onJumpToInvoices && (
                    <button type="button" onClick={onJumpToInvoices} className="cust-btn cust-btn--secondary cust-btn--sm">
                      <ArrowRight />
                      <span>Go to Invoices</span>
                    </button>
                  )}
                </div>
              </div>
            )}

            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Date</th>
                    <th>Activity</th>
                    <th>Reference #</th>
                    <th>Details</th>
                    <th>Status</th>
                    <th className="cust-right">Charges (+)</th>
                    <th className="cust-right">Payments / CM (-)</th>
                    <th className="cust-right">Running Balance</th>
                  </tr>
                </thead>
                <tbody>
                  <tr className="bg-slate-50/70 dark:bg-slate-900/40 font-semibold">
                    <td>{fmtDate(data.from_date)}</td>
                    <td colSpan={6}>Opening Balance prior to {fmtDate(data.from_date)}</td>
                    <td className="cust-right cust-num">{fmtMoney(data.opening_balance)}</td>
                  </tr>
                  {!rows.length ? (
                    <tr>
                      <td colSpan={8} className="cust-empty-cell">
                        <div className="cust-empty-box">No invoices, payments, or credits recorded inside this date range.</div>
                      </td>
                    </tr>
                  ) : (
                    rows.map((r, idx) => (
                      <tr key={`${r.date}-${r.ref_no}-${idx}`}>
                        <td>{fmtDate(r.date)}</td>
                        <td><span className="cust-plain font-medium">{r.type}</span></td>
                        <td><span className="cust-no-chip cust-mono">{r.ref_no}</span></td>
                        <td><span className="cust-plain">{r.details}</span></td>
                        <td><StatusBadge status={r.status} /></td>
                        <td className="cust-right cust-num">{Number(r.debit) > 0 ? fmtMoney(r.debit) : '—'}</td>
                        <td className="cust-right cust-num text-emerald-700 dark:text-emerald-300">
                          {Number(r.credit) > 0 ? `-${fmtMoney(r.credit)}` : '—'}
                        </td>
                        <td className="cust-right cust-num font-semibold">{fmtMoney(r.running_balance)}</td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </section>
    </div>
  );
};

export const ErpCreditMemosView: React.FC<{
  customers: CustomerRow[];
  canManage: boolean;
  onChanged?: () => void;
}> = ({ customers, canManage, onChanged }) => {
  const { notify } = useToast();
  const [loading, setLoading] = useState(true);
  const [rows, setRows] = useState<any[]>([]);
  const [summary, setSummary] = useState<any>({});
  const [q, setQ] = useState('');
  const [statusFilter, setStatusFilter] = useState('All');

  // New Credit Memo modal
  const [createOpen, setCreateOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [cmCustId, setCmCustId] = useState<number | ''>('');
  const [cmRecipient, setCmRecipient] = useState('');
  const [cmAddress, setCmAddress] = useState('');
  const [cmTerms, setCmTerms] = useState('Due on receipt');
  const [cmDate, setCmDate] = useState(todayYmd());
  const [cmNo, setCmNo] = useState('');
  const [cmAmt, setCmAmt] = useState('');
  const [cmDiscRate, setCmDiscRate] = useState(0);
  const [cmItems, setCmItems] = useState<ErpLineItem[]>([]);
  const [cmPickerOpen, setCmPickerOpen] = useState(false);
  const [cmReason, setCmReason] = useState(CM_REASONS[0]);
  const [cmNotes, setCmNotes] = useState('');
  const [cmSourceInvType, setCmSourceInvType] = useState<'NONE' | 'ERP_INVOICE' | 'MAIN_TRACKER'>('NONE');
  const [cmSourceInvId, setCmSourceInvId] = useState<number>(0);
  const [cmOpenInvoices, setCmOpenInvoices] = useState<any[]>([]);
  const [cmPdf, setCmPdf] = useState<File | null>(null);
  const [irPdf, setIrPdf] = useState<File | null>(null);

  // Apply Store Credit Modal
  const [applyTargetCm, setApplyTargetCm] = useState<any>(null);
  const [applyInvoices, setApplyInvoices] = useState<any[]>([]);
  const [applySelInv, setApplySelInv] = useState<string>('');
  const [applyAmt, setApplyAmt] = useState('');
  const [applyNotes, setApplyNotes] = useState('');

  // Reverse Application Modal
  const [historyCm, setHistoryCm] = useState<any>(null);
  const [revAppId, setRevAppId] = useState<number>(0);
  const [revReason, setRevReason] = useState('');

  // Auto-generated Document Viewer Modal
  const [cmViewerId, setCmViewerId] = useState<number>(0);

  const loadCreditMemos = useCallback(async () => {
    setLoading(true);
    try {
      const res = await erpService.listCreditMemos(q, statusFilter);
      if (res?.success && res.data) {
        setRows(res.data.rows || []);
        setSummary(res.data.summary || {});
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load Credit Memos.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, statusFilter, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadCreditMemos, 150);
    return () => window.clearTimeout(t);
  }, [loadCreditMemos]);

  const validCmItems = cmItems.filter((it) => it.description.trim() !== '');
  const cmSubtotal = Math.round(
    validCmItems.reduce(
      (s, it) => s + (Number(it.qty) || 0) * (Number(it.unit_price) || 0) * (1 - (Number(it.discount_pct) || 0) / 100),
      0
    ) * 100
  ) / 100;
  const cmDiscAmt = Math.round(cmSubtotal * (Math.min(100, Math.max(0, Number(cmDiscRate) || 0)) / 100) * 100) / 100;
  const cmItemsTotal = Math.max(0, Math.round((cmSubtotal - cmDiscAmt) * 100) / 100);

  const handleCustomerPick = async (cid: number) => {
    setCmCustId(cid || '');
    setCmSourceInvType('NONE');
    setCmSourceInvId(0);
    setCmOpenInvoices([]);
    if (cid > 0) {
      const [invRes, custRes] = await Promise.all([
        erpService.listOpenInvoicesForCredit(cid).catch(() => ({ data: [] })),
        erpService.getCustomerDetail(cid).catch(() => ({ data: null })),
      ]);
      setCmOpenInvoices(invRes?.data || []);
      const c = custRes?.data;
      if (c) {
        setCmRecipient(c.customer_contact || c.contacts?.[0]?.contact_name || '');
        setCmAddress(c.billing_address || c.shipping_address || '');
        setCmTerms(c.payment_terms_label || 'Due on receipt');
      }
    } else {
      setCmRecipient('');
      setCmAddress('');
      setCmTerms('Due on receipt');
    }
  };

  const handleCreateCm = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!cmCustId) {
      notify('Please select a Pharmacy / Customer.', 'warning');
      return;
    }
    const amt = validCmItems.length > 0 ? cmItemsTotal : parseFloat(cmAmt);
    if (!Number.isFinite(amt) || amt <= 0) {
      notify(
        validCmItems.length > 0
          ? 'Line items total must be greater than $0.00.'
          : 'Add product line items or enter a Credit Amount greater than $0.00.',
        'warning'
      );
      return;
    }
    setBusy(true);
    try {
      const fd = new FormData();
      fd.append('customer_id', String(cmCustId));
      fd.append('date', cmDate);
      fd.append('credit_no', cmNo.trim());
      fd.append('balance_credit', String(amt));
      fd.append('reason', cmReason);
      fd.append('notes', cmNotes.trim());
      fd.append('recipient_contact', cmRecipient.trim());
      fd.append('address', cmAddress.trim());
      fd.append('payment_terms', cmTerms.trim() || 'Due on receipt');
      fd.append('discount_rate', String(cmDiscRate || 0));
      if (validCmItems.length > 0) {
        fd.append('items', JSON.stringify(validCmItems));
      }
      if (cmSourceInvType === 'ERP_INVOICE' && cmSourceInvId > 0) {
        fd.append('source_invoice_id', String(cmSourceInvId));
      } else if (cmSourceInvType === 'MAIN_TRACKER' && cmSourceInvId > 0) {
        fd.append('source_main_tracker_id', String(cmSourceInvId));
      }
      if (cmPdf) fd.append('credit_memo_pdf', cmPdf);
      if (irPdf) fd.append('incident_report_pdf', irPdf);

      const res = await erpService.saveCreditMemo(fd);
      if (res?.success) {
        notify('Credit Memo saved.', 'success');
        setCreateOpen(false);
        setCmNo('');
        setCmAmt('');
        setCmDiscRate(0);
        setCmItems([]);
        setCmRecipient('');
        setCmAddress('');
        setCmTerms('Due on receipt');
        setCmNotes('');
        setCmPdf(null);
        setIrPdf(null);
        loadCreditMemos();
        onChanged?.();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save Credit Memo.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const openApplyModal = async (cm: any) => {
    setApplyTargetCm(cm);
    setApplySelInv('');
    setApplyAmt(String(cm.remaining_credit || cm.balance_credit || '0'));
    setApplyNotes('');
    setApplyInvoices([]);
    if (cm.customer_id > 0) {
      try {
        const res = await erpService.listOpenInvoicesForCredit(Number(cm.customer_id));
        setApplyInvoices(res?.data || []);
      } catch {
        setApplyInvoices([]);
      }
    }
  };

  const handleApplyCm = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!applyTargetCm || !applySelInv) {
      notify('Select an unpaid invoice to apply this credit to.', 'warning');
      return;
    }
    const [tType, tIdStr] = applySelInv.split(':');
    const amt = parseFloat(applyAmt);
    if (!Number.isFinite(amt) || amt <= 0) {
      notify('Enter a valid amount to apply.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.applyCreditMemo({
        creditmemo_id: Number(applyTargetCm.creditmemo_id),
        target_type: (tType === 'MAIN_TRACKER' ? 'MAIN_TRACKER' : 'ERP_INVOICE'),
        target_id: Number(tIdStr),
        amount: amt,
        notes: applyNotes,
        application_type: 'Store Credit Applied',
      });
      if (res?.success) {
        notify(res.message || 'Credit Memo applied to invoice.', 'success');
        setApplyTargetCm(null);
        loadCreditMemos();
        onChanged?.();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to apply Credit Memo.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const handleActivateLegacy = async (cmId: number) => {
    setBusy(true);
    try {
      const res = await erpService.activateLegacyCm(cmId);
      if (res?.success) {
        notify('Historical Credit Memo activated as Available Store Credit.', 'success');
        loadCreditMemos();
        onChanged?.();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to activate Legacy Credit Memo.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const handleReverseApp = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!revAppId || !revReason.trim()) {
      notify('Reversal reason is required.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await erpService.reverseCreditApp(revAppId, revReason.trim());
      if (res?.success) {
        notify('Credit application reversed and invoice reopened.', 'success');
        setRevAppId(0);
        setRevReason('');
        setHistoryCm(null);
        loadCreditMemos();
        onChanged?.();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to reverse application.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="erp-hub-stack">
      <div className="cust-stat-grid">
        <div className="cust-stat cust-stat--violet">
          <span className="cust-stat__icon"><FileText /></span>
          <div>
            <div className="cust-stat__label">Total Credit Memos Issued</div>
            <div className="cust-stat__value">{fmtMoney(summary.total_issued)}</div>
          </div>
        </div>
        <div className="cust-stat cust-stat--teal">
          <span className="cust-stat__icon"><Wallet /></span>
          <div>
            <div className="cust-stat__label">Available Store Credit ({summary.available_count || 0})</div>
            <div className="cust-stat__value">{fmtMoney(summary.available_store_credit)}</div>
          </div>
        </div>
        <div className="cust-stat cust-stat--teal">
          <span className="cust-stat__icon"><CheckCircle2 /></span>
          <div>
            <div className="cust-stat__label">Applied to Invoices</div>
            <div className="cust-stat__value">{fmtMoney(summary.applied_total)}</div>
          </div>
        </div>
      </div>

      <section className="cust-card">
        <div className="cust-card-head">
          <div className="cust-card-head__left">
            <span className="cust-card-icon cust-card-icon--pink"><Wallet /></span>
            <div>
              <h2 className="cust-card-title">Credit Memos &amp; Store Credit Ledger</h2>
              <p className="cust-card-sub">
                Direct deduction on Unpaid invoices, or held as Available Customer Store Credit on Paid invoices (no cash refunds)
              </p>
            </div>
            <span className="cust-count-pill">{rows.length} credit memos</span>
          </div>
          <div className="cust-card-head__right">
            {canManage && (
              <button type="button" onClick={() => setCreateOpen(true)} className="cust-btn cust-btn--primary">
                <Plus />
                <span>New Credit Memo</span>
              </button>
            )}
          </div>
        </div>

        <div className="cust-toolbar">
          <div className="cust-search">
            <Search />
            <input
              type="text"
              placeholder="Search Pharmacy, Credit #, Reason, Source Inv#..."
              value={q}
              onChange={(e) => setQ(e.target.value)}
              className="cust-input"
            />
          </div>
          <select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)} className="cust-select">
            <option value="All">All Statuses</option>
            <option value="Available Store Credit">Available Store Credit</option>
            <option value="Available">Available</option>
            <option value="Partially Applied">Partially Applied</option>
            <option value="Fully Applied">Fully Applied</option>
            <option value="Legacy">Legacy Reference</option>
          </select>
        </div>

        <div className="cust-table-scroll">
          <table className="cust-table">
            <thead>
              <tr className="cust-col-row">
                <th>Credit #</th>
                <th>Date</th>
                <th>Pharmacy</th>
                <th>Reason</th>
                <th>Source Inv</th>
                <th className="cust-right">Total Credit</th>
                <th className="cust-right">Applied</th>
                <th className="cust-right">Store Credit Left</th>
                <th>Status</th>
                <th className="cust-right">Actions</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr><td colSpan={10} className="cust-empty-cell"><div className="cust-empty-box">Loading Credit Memos...</div></td></tr>
              ) : !rows.length ? (
                <tr><td colSpan={10} className="cust-empty-cell"><div className="cust-empty-box">No matching Credit Memos found.</div></td></tr>
              ) : (
                rows.map((cm) => {
                  const canApply = canManage && (cm.status === 'Available' || cm.status === 'Partially Applied') && Number(cm.remaining_credit || 0) > 0.004;
                  const apps: any[] = cm.applications || [];
                  return (
                    <tr key={cm.creditmemo_id}>
                      <td><span className="cust-no-chip cust-mono">{cm.credit_no}</span></td>
                      <td>{fmtDate(cm.date)}</td>
                      <td><span className="cust-pharm-name">{cm.pharmacy_name}</span></td>
                      <td>
                        <span className="cust-plain">{cm.reason || 'Damaged Items'}</span>
                        {cm.notes && <div className="cust-sub truncate max-w-[200px]" title={cm.notes}>{cm.notes}</div>}
                      </td>
                      <td>{cm.source_invoice_no ? <span className="cust-no-chip">{cm.source_invoice_no}</span> : '—'}</td>
                      <td className="cust-right cust-num">{fmtMoney(cm.balance_credit)}</td>
                      <td className="cust-right cust-num">{fmtMoney(cm.applied_amount)}</td>
                      <td className="cust-right cust-num font-semibold text-emerald-700 dark:text-emerald-300">
                        {fmtMoney(cm.remaining_credit)}
                      </td>
                      <td><StatusBadge status={cm.status || 'Legacy'} /></td>
                      <td className="cust-right">
                        <div className="cust-row-actions">
                          {canApply && (
                            <button
                              type="button"
                              onClick={() => openApplyModal(cm)}
                              className="cust-btn cust-btn--secondary cust-btn--sm"
                              title="Apply to an Unpaid Invoice"
                            >
                              <ArrowRight />
                              <span>Apply</span>
                            </button>
                          )}
                          {canManage && cm.status === 'Legacy' && (
                            <button
                              type="button"
                              disabled={busy}
                              onClick={() => handleActivateLegacy(cm.creditmemo_id)}
                              className="cust-btn cust-btn--secondary cust-btn--sm"
                              title="Activate historical Credit Memo as open Store Credit"
                            >
                              <CheckCircle2 />
                              <span>Activate</span>
                            </button>
                          )}
                          {apps.length > 0 && (
                            <button
                              type="button"
                              onClick={() => { setHistoryCm(cm); setRevAppId(0); setRevReason(''); }}
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="View / reverse applications"
                            >
                              <History />
                            </button>
                          )}
                          <button
                            type="button"
                            onClick={() => setCmViewerId(Number(cm.creditmemo_id))}
                            className="cust-icon-btn"
                            title="View / Customize Credit Memo PDF"
                            aria-label={`View Credit Memo PDF for ${cm.credit_no || cm.creditmemo_id}`}
                          >
                            <FileText />
                          </button>
                          <a
                            href={cm.generated_download_url || erpService.documentPdfUrl('cm', Number(cm.creditmemo_id), true)}
                            download
                            className="cust-icon-btn cust-icon-btn--teal"
                            title="Download Generated Credit Memo PDF"
                            aria-label={`Download Generated Credit Memo PDF for ${cm.credit_no || cm.creditmemo_id}`}
                          >
                            <FileDown />
                          </a>
                          {cm.cm_download_url && (
                            <a
                              href={cm.cm_download_url}
                              target="_blank"
                              rel="noreferrer"
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="View Uploaded CM PDF"
                              aria-label="View Uploaded CM PDF"
                            >
                              <Upload />
                            </a>
                          )}
                          {cm.ir_download_url && (
                            <a href={cm.ir_download_url} target="_blank" rel="noreferrer" className="cust-icon-btn cust-icon-btn--warning" title="View Incident Report PDF">
                              <Paperclip />
                            </a>
                          )}
                        </div>
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </section>

      {/* New Credit Memo Modal */}
      <Modal
        open={createOpen}
        onClose={() => !busy && setCreateOpen(false)}
        title="New Credit Memo"
        subtitle="Add credited products or enter a lump-sum amount; auto-generates a Credit Memo PDF with optional PDF attachment"
        icon={<Wallet />}
        tone="teal"
        size="2xl"
        footer={
          <>
            <button type="button" disabled={busy} onClick={() => setCreateOpen(false)} className="cust-btn cust-btn--secondary">Cancel</button>
            <button type="submit" form="erp-new-cm-form" disabled={busy} className="cust-btn cust-btn--primary">
              {busy ? 'Saving...' : 'Save Credit Memo'}
            </button>
          </>
        }
      >
        <form id="erp-new-cm-form" onSubmit={handleCreateCm} className="space-y-4">
          <div className="erp-editor-grid">
            <div className="cust-info-card">
              <div className="cust-info-card__label">Customer &amp; Recipient Details</div>
              <div className="erp-field-stack">
                <div>
                  <label className="cust-label">Customer <span className="cust-req">*</span></label>
                  <select
                    required
                    value={cmCustId}
                    onChange={(e) => handleCustomerPick(Number(e.target.value) || 0)}
                    className="cust-select !w-full"
                  >
                    <option value="">-- Select Pharmacy / Customer --</option>
                    {customers.map((c) => (
                      <option key={c.customer_id} value={c.customer_id}>
                        {c.display_label || c.customer_name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="cust-label">Recipient</label>
                  <input type="text" value={cmRecipient} onChange={(e) => setCmRecipient(e.target.value)} placeholder="Contact name" className="cust-input" />
                </div>
                <div>
                  <label className="cust-label">Address</label>
                  <textarea rows={2} value={cmAddress} onChange={(e) => setCmAddress(e.target.value)} className="cust-input erp-textarea" />
                </div>
              </div>
            </div>

            <div className="cust-info-card">
              <div className="cust-info-card__label">Credit Schedule, Reason &amp; Source Invoice</div>
              <div className="erp-field-stack">
                <div className="erp-field-row2">
                  <div>
                    <label className="cust-label">Date <span className="cust-req">*</span></label>
                    <input type="date" required value={cmDate} onChange={(e) => setCmDate(e.target.value)} className="cust-input" />
                  </div>
                  <div>
                    <label className="cust-label">Credit #</label>
                    <input type="text" placeholder="Auto (CM-*) if blank" value={cmNo} onChange={(e) => setCmNo(e.target.value)} className="cust-input" />
                  </div>
                </div>
                <div className="erp-field-row2">
                  <div>
                    <label className="cust-label">Payment Terms</label>
                    <input type="text" value={cmTerms} onChange={(e) => setCmTerms(e.target.value)} className="cust-input" />
                  </div>
                  <div>
                    <label className="cust-label">Reason <span className="cust-req">*</span></label>
                    <select value={cmReason} onChange={(e) => setCmReason(e.target.value)} className="cust-select !w-full">
                      {CM_REASONS.map((r) => <option key={r} value={r}>{r}</option>)}
                    </select>
                  </div>
                </div>
                <div>
                  <label className="cust-label">Direct Apply to Unpaid Invoice (optional — blank holds as Store Credit)</label>
                  <select
                    value={cmSourceInvType === 'NONE' ? '' : `${cmSourceInvType}:${cmSourceInvId}`}
                    onChange={(e) => {
                      const val = e.target.value;
                      if (!val) {
                        setCmSourceInvType('NONE');
                        setCmSourceInvId(0);
                      } else {
                        const [t, idS] = val.split(':');
                        setCmSourceInvType(t === 'MAIN_TRACKER' ? 'MAIN_TRACKER' : 'ERP_INVOICE');
                        setCmSourceInvId(Number(idS) || 0);
                      }
                    }}
                    className="cust-select !w-full"
                  >
                    <option value="">Hold as Available Store Credit (Paid order / Wait for next order)</option>
                    {cmOpenInvoices.map((inv) => (
                      <option key={`${inv.target_type}:${inv.id}`} value={`${inv.target_type}:${inv.id}`}>
                        Apply directly to {inv.invoice_no} ({inv.invoice_date}) — Balance Due: {fmtMoney(inv.balance_due)}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            </div>
          </div>

          <ErpLineItemsEditor
            items={cmItems}
            onChange={setCmItems}
            onOpenPicker={() => setCmPickerOpen(true)}
            addPickerLabel="Add Product or Service"
            emptyText='No product items added yet. Click "Add Product or Service" to credit specific items, or enter a lump-sum Credit Amount below.'
          />

          <div className="erp-editor-grid">
            <div className="cust-info-card erp-field-stack">
              <div>
                <label className="cust-label">Document Note / Details</label>
                <textarea rows={2} value={cmNotes} onChange={(e) => setCmNotes(e.target.value)} placeholder="Damaged lot, shortage details, or compensation note..." className="cust-input erp-textarea" />
              </div>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="cust-label">Credit Memo PDF (optional upload)</label>
                  <input type="file" accept="application/pdf" onChange={(e) => setCmPdf(e.target.files?.[0] || null)} className="cust-input text-xs" />
                </div>
                <div>
                  <label className="cust-label">Incident Report PDF (optional upload)</label>
                  <input type="file" accept="application/pdf" onChange={(e) => setIrPdf(e.target.files?.[0] || null)} className="cust-input text-xs" />
                </div>
              </div>
            </div>

            <div className="erp-totals-card">
              <div className="cust-info-card__label" style={{ marginBottom: 4 }}>Credit Memo Summary</div>
              {validCmItems.length > 0 ? (
                <>
                  <div className="erp-totals-row">
                    <span>Subtotal</span>
                    <span className="cust-num">{fmtMoney(cmSubtotal)}</span>
                  </div>
                  <div className="erp-totals-row">
                    <span>Discount Rate (%)</span>
                    <input
                      type="number"
                      min="0"
                      max="100"
                      step="0.01"
                      value={cmDiscRate}
                      onChange={(e) => setCmDiscRate(parseFloat(e.target.value) || 0)}
                      className="cust-input cust-input--sm erp-totals-disc-input"
                    />
                  </div>
                  <div className="erp-totals-row">
                    <span>Discount Amount</span>
                    <span className="cust-num">-{fmtMoney(cmDiscAmt)}</span>
                  </div>
                  <hr className="erp-totals-divider" />
                  <div className="erp-totals-grand">
                    <span>Total Credit</span>
                    <span className="cust-num">{fmtMoney(cmItemsTotal)}</span>
                  </div>
                </>
              ) : (
                <div className="space-y-2 pt-1">
                  <label className="cust-label">Lump-Sum Credit Amount (USD) <span className="cust-req">*</span></label>
                  <input
                    type="number"
                    step="0.01"
                    min="0.01"
                    placeholder="0.00"
                    value={cmAmt}
                    onChange={(e) => setCmAmt(e.target.value)}
                    className="cust-input"
                  />
                  <p className="text-[11px] text-slate-500 dark:text-slate-400">
                    Used when issuing a dollar credit without itemized product rows.
                  </p>
                </div>
              )}
            </div>
          </div>
        </form>
      </Modal>

      {/* Apply Store Credit Modal */}
      <Modal
        open={Boolean(applyTargetCm)}
        onClose={() => !busy && setApplyTargetCm(null)}
        title={`Apply Credit Memo ${applyTargetCm?.credit_no || ''}`}
        subtitle={`Available Credit: ${fmtMoney(applyTargetCm?.remaining_credit)} for ${applyTargetCm?.pharmacy_name || ''}`}
        icon={<ArrowRight />}
        tone="teal"
        size="md"
        footer={
          <>
            <button type="button" disabled={busy} onClick={() => setApplyTargetCm(null)} className="cust-btn cust-btn--secondary">Cancel</button>
            <button type="submit" form="erp-apply-cm-form" disabled={busy} className="cust-btn cust-btn--primary">
              {busy ? 'Applying...' : 'Apply to Invoice'}
            </button>
          </>
        }
      >
        <form id="erp-apply-cm-form" onSubmit={handleApplyCm} className="space-y-3.5">
          <div>
            <label className="cust-label">Target Unpaid Invoice <span className="cust-req">*</span></label>
            <select
              required
              value={applySelInv}
              onChange={(e) => {
                const v = e.target.value;
                setApplySelInv(v);
                const found = applyInvoices.find((inv) => `${inv.target_type}:${inv.id}` === v);
                if (found) {
                  const maxAllowed = Math.min(Number(applyTargetCm?.remaining_credit || 0), Number(found.balance_due || 0));
                  setApplyAmt(maxAllowed.toFixed(2));
                }
              }}
              className="cust-select !w-full"
            >
              <option value="">-- Select Unpaid Invoice --</option>
              {applyInvoices.map((inv) => (
                <option key={`${inv.target_type}:${inv.id}`} value={`${inv.target_type}:${inv.id}`}>
                  {inv.invoice_no} ({inv.invoice_date}) — Balance Due: {fmtMoney(inv.balance_due)}
                </option>
              ))}
            </select>
            {!applyInvoices.length && (
              <p className="text-xs text-amber-600 dark:text-amber-400 mt-1">
                No unpaid invoices found for this pharmacy right now. Leave as Store Credit until their next order.
              </p>
            )}
          </div>
          <div>
            <label className="cust-label">Amount to Apply (USD) <span className="cust-req">*</span></label>
            <input type="number" step="0.01" min="0.01" required value={applyAmt} onChange={(e) => setApplyAmt(e.target.value)} className="cust-input" />
          </div>
          <div>
            <label className="cust-label">Notes</label>
            <input type="text" value={applyNotes} onChange={(e) => setApplyNotes(e.target.value)} placeholder="Applied to new order / invoice" className="cust-input" />
          </div>
        </form>
      </Modal>

      {/* Applications History & Reversal Modal */}
      <Modal
        open={Boolean(historyCm)}
        onClose={() => !busy && setHistoryCm(null)}
        title={`Applications for ${historyCm?.credit_no || ''}`}
        subtitle={historyCm?.pharmacy_name || ''}
        icon={<History />}
        tone="amber"
        size="lg"
      >
        {historyCm && (
          <div className="space-y-4">
            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Date</th>
                    <th>Invoice #</th>
                    <th>Type</th>
                    <th className="cust-right">Amount</th>
                    <th>Applied By</th>
                    <th>Status</th>
                    <th className="cust-right">Action</th>
                  </tr>
                </thead>
                <tbody>
                  {(historyCm.applications || []).map((a: any) => (
                    <tr key={a.app_id}>
                      <td>{fmtDate(a.applied_at)}</td>
                      <td><span className="cust-no-chip">{a.invoice_no}</span></td>
                      <td>{a.application_type}</td>
                      <td className="cust-right cust-num">{fmtMoney(a.applied_amount)}</td>
                      <td>{a.applied_by_name || '—'}</td>
                      <td>
                        {Number(a.is_reversed) === 1 ? (
                          <span className="cust-status-pill cust-status-pill--inactive" title={a.reverse_reason}>Reversed</span>
                        ) : (
                          <span className="cust-status-pill cust-status-pill--active">Applied</span>
                        )}
                      </td>
                      <td className="cust-right">
                        {canManage && Number(a.is_reversed) !== 1 && (
                          <button
                            type="button"
                            onClick={() => setRevAppId(Number(a.app_id))}
                            className="cust-btn cust-btn--danger cust-btn--sm"
                          >
                            <RotateCcw />
                            <span>Reverse</span>
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {revAppId > 0 && (
              <form onSubmit={handleReverseApp} className="cust-modal-panel space-y-3">
                <div className="cust-warning-banner">
                  <AlertTriangle className="w-4 h-4 shrink-0" />
                  <span>Reversing will restore this credit amount back to Store Credit and reopen the invoice balance.</span>
                </div>
                <label className="cust-label">Reversal Reason <span className="cust-req">*</span></label>
                <input
                  type="text"
                  required
                  value={revReason}
                  onChange={(e) => setRevReason(e.target.value)}
                  placeholder="Why is this Credit Memo application being reversed?"
                  className="cust-input"
                />
                <div className="flex justify-end gap-2">
                  <button type="button" onClick={() => setRevAppId(0)} className="cust-btn cust-btn--secondary cust-btn--sm">Cancel</button>
                  <button type="submit" disabled={busy} className="cust-btn cust-btn--danger cust-btn--sm">Confirm Reversal</button>
                </div>
              </form>
            )}
          </div>
        )}
      </Modal>

      <ErpProductPickerModal
        open={cmPickerOpen}
        canCreateProduct={false}
        onClose={() => setCmPickerOpen(false)}
        onOpenNewProduct={() => { }}
        onSelect={(p) => {
          const item: ErpLineItem = {
            product_id: p.id,
            sku: p.sku || '',
            description: p.name + (p.description && p.description !== p.name ? ` - ${p.description}` : ''),
            pack_qty: 1,
            qty: 1,
            unit_price: p.final_price || 0,
            discount_pct: 0,
            location: p.default_location || 'MAIN WAREHOUSE',
          };
          setCmItems((prev) => [...prev, item]);
        }}
      />

      <ErpDocumentViewerModal
        open={cmViewerId > 0}
        docType="cm"
        docId={cmViewerId}
        onClose={() => setCmViewerId(0)}
      />
    </div>
  );
};
