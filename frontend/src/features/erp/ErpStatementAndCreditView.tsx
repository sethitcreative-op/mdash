import React, { useCallback, useEffect, useState } from 'react';
import {
  ArrowRight,
  CheckCircle2,
  DollarSign,
  FileDown,
  FileText,
  History,
  RefreshCw,
  Wallet,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtDate, fmtMoney, todayYmd } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { StatusBadge } from '../../components/StatusBadge';
import type { CustomerRow } from '../../types';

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
