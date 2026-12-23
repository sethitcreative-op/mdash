import React, { useCallback, useEffect, useState } from 'react';
import {
  AlertTriangle,
  BarChart3,
  CheckCircle2,
  CreditCard,
  DollarSign,
  Landmark,
  Plus,
  RefreshCw,
  Scale,
  Trash2,
  TrendingUp,
  Wallet,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtDate, fmtMoney, todayYmd } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';

const EXPENSE_CATEGORIES = [
  'COGS / Shipping',
  'Payroll',
  'Rent & Utilities',
  'Merchant & Bank Fees',
  'Software & IT',
  'Marketing',
  'Taxes & Licenses',
  'Other Operating',
];

const ADJUSTMENT_TYPES = [
  'Opening Cash',
  'Owner Capital / Equity',
  'Owner Draw',
  'Loan / Financing In',
  'Loan Repayment Out',
  'Fixed / Other Asset',
  'Other Liability',
  'Manual Cash Adjustment',
];

function firstOfMonthYmd(): string {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`;
}

export const ErpPaymentBreakdownView: React.FC = () => {
  const { notify } = useToast();
  const [fromDate, setFromDate] = useState(firstOfMonthYmd());
  const [toDate, setToDate] = useState(todayYmd());
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<any>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await erpService.getPaymentBreakdown(fromDate, toDate);
      if (res?.success) setData(res.data);
    } catch (err: any) {
      notify(err?.message || 'Unable to load Payment Breakdown.', 'error');
    } finally {
      setLoading(false);
    }
  }, [fromDate, toDate, notify]);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--teal"><CreditCard /></span>
          <div>
            <h2 className="cust-card-title">Payment Breakdown</h2>
            <p className="cust-card-sub">Collected amounts by payment method, collection status, month &amp; payment reversals</p>
          </div>
        </div>
      </div>

      <div className="cust-toolbar">
        <div>
          <label className="cust-label">From</label>
          <input type="date" value={fromDate} onChange={(e) => setFromDate(e.target.value)} className="cust-input" />
        </div>
        <div>
          <label className="cust-label">To</label>
          <input type="date" value={toDate} onChange={(e) => setToDate(e.target.value)} className="cust-input" />
        </div>
        <div className="self-end">
          <button type="button" onClick={load} disabled={loading} className="cust-btn cust-btn--primary">
            <RefreshCw />
            <span>{loading ? 'Loading...' : 'Apply'}</span>
          </button>
        </div>
      </div>

      <div className="cust-card-body space-y-5">
        {loading || !data ? (
          <div className="cust-empty-box">Loading payment breakdown...</div>
        ) : (
          <>
            <div className="cust-stat-grid">
              <div className="cust-stat cust-stat--teal">
                <span className="cust-stat__icon"><CheckCircle2 /></span>
                <div>
                  <div className="cust-stat__label">Collected ({data.collected_count} entries)</div>
                  <div className="cust-stat__value">{fmtMoney(data.total_collected)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--amber">
                <span className="cust-stat__icon"><Wallet /></span>
                <div>
                  <div className="cust-stat__label">Pending / Unpaid ({data.pending_count})</div>
                  <div className="cust-stat__value">{fmtMoney(data.pending_total)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--rose">
                <span className="cust-stat__icon"><AlertTriangle /></span>
                <div>
                  <div className="cust-stat__label">Declined / Reverted ({data.void_declined_count})</div>
                  <div className="cust-stat__value">{fmtMoney(data.void_declined_total)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--violet">
                <span className="cust-stat__icon"><CreditCard /></span>
                <div>
                  <div className="cust-stat__label">Voided / Declined Transactions</div>
                  <div className="cust-stat__value">{data.tx_voided_summary?.count || 0} ({fmtMoney(data.tx_voided_summary?.amount)})</div>
                </div>
              </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              <div className="cust-card">
                <div className="cust-card-head"><h3 className="cust-card-title">By Payment Method</h3></div>
                <div className="cust-table-scroll">
                  <table className="cust-table">
                    <thead><tr className="cust-col-row"><th>Method</th><th className="cust-right">Count</th><th className="cust-right">Amount</th></tr></thead>
                    <tbody>
                      {!data.by_method?.length ? (
                        <tr><td colSpan={3} className="cust-empty-cell"><div className="cust-empty-box">No collected payments in period.</div></td></tr>
                      ) : data.by_method.map((m: any) => (
                        <tr key={m.method}>
                          <td className="font-semibold">{m.method}</td>
                          <td className="cust-right">{m.count}</td>
                          <td className="cust-right cust-num">{fmtMoney(m.amount)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>

              <div className="cust-card">
                <div className="cust-card-head"><h3 className="cust-card-title">By Status</h3></div>
                <div className="cust-table-scroll">
                  <table className="cust-table">
                    <thead><tr className="cust-col-row"><th>Status</th><th className="cust-right">Count</th><th className="cust-right">Amount</th></tr></thead>
                    <tbody>
                      {!data.by_status?.length ? (
                        <tr><td colSpan={3} className="cust-empty-cell"><div className="cust-empty-box">No records in period.</div></td></tr>
                      ) : data.by_status.map((s: any) => (
                        <tr key={s.status}>
                          <td><StatusBadge status={s.status} /></td>
                          <td className="cust-right">{s.count}</td>
                          <td className="cust-right cust-num">{fmtMoney(s.amount)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </>
        )}
      </div>
    </section>
  );
};

export const ErpIncomeBreakdownView: React.FC = () => {
  const { notify } = useToast();
  const [fromDate, setFromDate] = useState(firstOfMonthYmd());
  const [toDate, setToDate] = useState(todayYmd());
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<any>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await erpService.getIncomeBreakdown(fromDate, toDate);
      if (res?.success) setData(res.data);
    } catch (err: any) {
      notify(err?.message || 'Unable to load Income Breakdown.', 'error');
    } finally {
      setLoading(false);
    }
  }, [fromDate, toDate, notify]);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--blue"><TrendingUp /></span>
          <div>
            <h2 className="cust-card-title">Income &amp; Revenue Breakdown</h2>
            <p className="cust-card-sub">Gross billed sales, Credit Memos, Net Revenue &amp; item-level margins across pharmacies, products, and reps</p>
          </div>
        </div>
      </div>

      <div className="cust-toolbar">
        <div>
          <label className="cust-label">From</label>
          <input type="date" value={fromDate} onChange={(e) => setFromDate(e.target.value)} className="cust-input" />
        </div>
        <div>
          <label className="cust-label">To</label>
          <input type="date" value={toDate} onChange={(e) => setToDate(e.target.value)} className="cust-input" />
        </div>
        <div className="self-end">
          <button type="button" onClick={load} disabled={loading} className="cust-btn cust-btn--primary">
            <RefreshCw />
            <span>{loading ? 'Loading...' : 'Apply'}</span>
          </button>
        </div>
      </div>

      <div className="cust-card-body space-y-5">
        {loading || !data ? (
          <div className="cust-empty-box">Loading income breakdown...</div>
        ) : (
          <>
            <div className="cust-stat-grid">
              <div className="cust-stat cust-stat--blue">
                <span className="cust-stat__icon"><DollarSign /></span>
                <div>
                  <div className="cust-stat__label">Gross Billed Sales</div>
                  <div className="cust-stat__value">{fmtMoney(data.gross_billed)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--rose">
                <span className="cust-stat__icon"><AlertTriangle /></span>
                <div>
                  <div className="cust-stat__label">Credit Memos Issued</div>
                  <div className="cust-stat__value">-{fmtMoney(data.credit_memos)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--teal">
                <span className="cust-stat__icon"><TrendingUp /></span>
                <div>
                  <div className="cust-stat__label">Net Revenue</div>
                  <div className="cust-stat__value">{fmtMoney(data.net_revenue)}</div>
                </div>
              </div>
              <div className="cust-stat cust-stat--teal">
                <span className="cust-stat__icon"><BarChart3 /></span>
                <div>
                  <div className="cust-stat__label">Gross Profit ({data.margin_pct}%)</div>
                  <div className="cust-stat__value">{fmtMoney(data.gross_profit)}</div>
                </div>
              </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              <div className="cust-card">
                <div className="cust-card-head"><h3 className="cust-card-title">Top Pharmacies</h3></div>
                <div className="cust-table-scroll max-h-80 overflow-y-auto">
                  <table className="cust-table">
                    <thead><tr className="cust-col-row"><th>Pharmacy</th><th className="cust-right">Invoices</th><th className="cust-right">Billed</th></tr></thead>
                    <tbody>
                      {!data.by_customer?.length ? (
                        <tr><td colSpan={3} className="cust-empty-cell"><div className="cust-empty-box">No sales in period.</div></td></tr>
                      ) : data.by_customer.map((c: any) => (
                        <tr key={`${c.customer_id}-${c.customer_name}`}>
                          <td className="font-semibold">{c.customer_name}</td>
                          <td className="cust-right">{c.invoices}</td>
                          <td className="cust-right cust-num">{fmtMoney(c.billed)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>

              <div className="cust-card">
                <div className="cust-card-head"><h3 className="cust-card-title">By Sales Rep</h3></div>
                <div className="cust-table-scroll max-h-80 overflow-y-auto">
                  <table className="cust-table">
                    <thead><tr className="cust-col-row"><th>Rep</th><th className="cust-right">Invoices</th><th className="cust-right">Billed</th></tr></thead>
                    <tbody>
                      {!data.by_rep?.length ? (
                        <tr><td colSpan={3} className="cust-empty-cell"><div className="cust-empty-box">No rep data in period.</div></td></tr>
                      ) : data.by_rep.map((r: any) => (
                        <tr key={r.sales_rep}>
                          <td className="font-semibold">{r.sales_rep}</td>
                          <td className="cust-right">{r.invoices}</td>
                          <td className="cust-right cust-num">{fmtMoney(r.billed)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>

            <div className="cust-card">
              <div className="cust-card-head"><h3 className="cust-card-title">Product Revenue &amp; Cost Breakdown (Operations Hub Invoices)</h3></div>
              <div className="cust-table-scroll">
                <table className="cust-table">
                  <thead>
                    <tr className="cust-col-row">
                      <th>SKU</th>
                      <th>Product</th>
                      <th className="cust-right">Qty Sold</th>
                      <th className="cust-right">Revenue</th>
                      <th className="cust-right">Unit Cost Total</th>
                      <th className="cust-right">Gross Margin</th>
                    </tr>
                  </thead>
                  <tbody>
                    {!data.by_product?.length ? (
                      <tr><td colSpan={6} className="cust-empty-cell"><div className="cust-empty-box">No ERP invoice line items in period.</div></td></tr>
                    ) : data.by_product.map((p: any, i: number) => (
                      <tr key={`${p.sku}-${i}`}>
                        <td>{p.sku ? <span className="cust-no-chip">{p.sku}</span> : '—'}</td>
                        <td className="font-semibold">{p.name}</td>
                        <td className="cust-right">{p.qty_sold}</td>
                        <td className="cust-right cust-num">{fmtMoney(p.revenue)}</td>
                        <td className="cust-right cust-num">{fmtMoney(p.cogs)}</td>
                        <td className="cust-right cust-num font-semibold">{fmtMoney(p.margin)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          </>
        )}
      </div>
    </section>
  );
};

export const ErpAccountingSetupView: React.FC = () => {
  const { notify } = useToast();
  const [expenses, setExpenses] = useState<any[]>([]);
  const [expTotals, setExpTotals] = useState({ paid: 0, unpaid: 0 });
  const [adjustments, setAdjustments] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  const [expModalOpen, setExpModalOpen] = useState(false);
  const [expDate, setExpDate] = useState(todayYmd());
  const [expCat, setExpCat] = useState(EXPENSE_CATEGORIES[0]);
  const [expDesc, setExpDesc] = useState('');
  const [expVendor, setExpVendor] = useState('');
  const [expAmt, setExpAmt] = useState('');
  const [expStatus, setExpStatus] = useState<'Paid' | 'Unpaid'>('Paid');
  const [expMethod, setExpMethod] = useState('ACH');
  const [expRef, setExpRef] = useState('');

  const [adjModalOpen, setAdjModalOpen] = useState(false);
  const [adjDate, setAdjDate] = useState(todayYmd());
  const [adjType, setAdjType] = useState(ADJUSTMENT_TYPES[0]);
  const [adjLabel, setAdjLabel] = useState('');
  const [adjAmt, setAdjAmt] = useState('');
  const [adjNotes, setAdjNotes] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const [eRes, aRes] = await Promise.all([
        erpService.listExpenses(),
        erpService.listCashAdjustments(),
      ]);
      if (eRes?.success && eRes.data) {
        setExpenses(eRes.data.rows || []);
        setExpTotals({ paid: Number(eRes.data.total_paid || 0), unpaid: Number(eRes.data.total_unpaid || 0) });
      }
      if (aRes?.success) {
        setAdjustments(aRes.data || []);
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load Accounting Setup data.', 'error');
    } finally {
      setLoading(false);
    }
  }, [notify]);

  useEffect(() => {
    load();
  }, [load]);

  const handleSaveExpense = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const res = await erpService.saveExpense({
        expense_date: expDate,
        category: expCat,
        vendor_name: expVendor,
        description: expDesc,
        amount: parseFloat(expAmt) || 0,
        status: expStatus,
        payment_method: expMethod,
        reference_no: expRef,
      });
      if (res?.success) {
        notify('Expense saved.', 'success');
        setExpModalOpen(false);
        setExpDesc('');
        setExpVendor('');
        setExpAmt('');
        setExpRef('');
        load();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save expense.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const handleSaveAdj = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const res = await erpService.saveCashAdjustment({
        adj_date: adjDate,
        entry_type: adjType,
        label: adjLabel,
        amount: parseFloat(adjAmt) || 0,
        notes: adjNotes,
      });
      if (res?.success) {
        notify('Balance/Cash adjustment saved.', 'success');
        setAdjModalOpen(false);
        setAdjLabel('');
        setAdjAmt('');
        setAdjNotes('');
        load();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to save adjustment.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="erp-hub-stack">
      <section className="cust-card">
        <div className="cust-card-head">
          <div className="cust-card-head__left">
            <span className="cust-card-icon cust-card-icon--amber"><DollarSign /></span>
            <div>
              <h2 className="cust-card-title">Operating Expenses Ledger</h2>
              <p className="cust-card-sub">
                Record payroll, rent, merchant fees, shipping, and overhead so Profit &amp; Loss, Cash Flow, and Balance Sheet are accurate
              </p>
            </div>
            <span className="cust-count-pill">Paid: {fmtMoney(expTotals.paid)} · Unpaid: {fmtMoney(expTotals.unpaid)}</span>
          </div>
          <div className="cust-card-head__right">
            <button type="button" onClick={() => setExpModalOpen(true)} className="cust-btn cust-btn--primary">
              <Plus />
              <span>Record Expense</span>
            </button>
          </div>
        </div>
        <div className="cust-table-scroll">
          <table className="cust-table">
            <thead>
              <tr className="cust-col-row">
                <th>Date</th>
                <th>Category</th>
                <th>Description</th>
                <th>Payee / Vendor</th>
                <th>Status</th>
                <th className="cust-right">Amount</th>
                <th className="cust-right">Action</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr><td colSpan={7} className="cust-empty-cell"><div className="cust-empty-box">Loading expenses...</div></td></tr>
              ) : !expenses.length ? (
                <tr><td colSpan={7} className="cust-empty-cell"><div className="cust-empty-box">No operating expenses recorded yet.</div></td></tr>
              ) : expenses.map((ex) => (
                <tr key={ex.expense_id}>
                  <td>{fmtDate(ex.expense_date)}</td>
                  <td><span className="cust-status-pill cust-status-pill--violet">{ex.category}</span></td>
                  <td className="font-semibold">{ex.description}</td>
                  <td>{ex.vendor_name || '—'}</td>
                  <td><StatusBadge status={ex.status} /></td>
                  <td className="cust-right cust-num">{fmtMoney(ex.amount)}</td>
                  <td className="cust-right">
                    <button
                      type="button"
                      onClick={async () => {
                        if (!window.confirm('Remove this expense entry?')) return;
                        await erpService.deleteExpense(ex.expense_id);
                        load();
                      }}
                      className="cust-icon-btn cust-icon-btn--danger"
                      title="Delete expense"
                    >
                      <Trash2 />
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <section className="cust-card">
        <div className="cust-card-head">
          <div className="cust-card-head__left">
            <span className="cust-card-icon cust-card-icon--teal"><Landmark /></span>
            <div>
              <h2 className="cust-card-title">Opening Cash &amp; Balance Sheet Adjustments</h2>
              <p className="cust-card-sub">
                Record Opening Bank Cash, Owner Capital, Draws, Loans, or Equipment Assets for Cash Flow &amp; Balance Sheet reconciliation
              </p>
            </div>
          </div>
          <div className="cust-card-head__right">
            <button type="button" onClick={() => setAdjModalOpen(true)} className="cust-btn cust-btn--primary">
              <Plus />
              <span>Add Opening / Capital Entry</span>
            </button>
          </div>
        </div>
        <div className="cust-table-scroll">
          <table className="cust-table">
            <thead>
              <tr className="cust-col-row">
                <th>Date</th>
                <th>Type</th>
                <th>Bucket</th>
                <th>Label</th>
                <th className="cust-right">Amount</th>
                <th className="cust-right">Cash Impact</th>
                <th className="cust-right">Action</th>
              </tr>
            </thead>
            <tbody>
              {!adjustments.length ? (
                <tr><td colSpan={7} className="cust-empty-cell"><div className="cust-empty-box">No opening cash or balance adjustments recorded yet.</div></td></tr>
              ) : adjustments.map((a) => (
                <tr key={a.adj_id}>
                  <td>{fmtDate(a.adj_date)}</td>
                  <td><span className="cust-no-chip">{a.entry_type}</span></td>
                  <td>{a.account_bucket}</td>
                  <td className="font-semibold">{a.label}</td>
                  <td className="cust-right cust-num">{fmtMoney(a.amount)}</td>
                  <td className="cust-right cust-num">{fmtMoney(a.cash_impact)}</td>
                  <td className="cust-right">
                    <button
                      type="button"
                      onClick={async () => {
                        if (!window.confirm('Remove this adjustment entry?')) return;
                        await erpService.deleteCashAdjustment(a.adj_id);
                        load();
                      }}
                      className="cust-icon-btn cust-icon-btn--danger"
                      title="Delete adjustment"
                    >
                      <Trash2 />
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      <Modal
        open={expModalOpen}
        onClose={() => !busy && setExpModalOpen(false)}
        title="Record Operating Expense"
        icon={<DollarSign />}
        tone="amber"
        footer={
          <>
            <button type="button" onClick={() => setExpModalOpen(false)} className="cust-btn cust-btn--secondary">Cancel</button>
            <button type="submit" form="erp-exp-form" disabled={busy} className="cust-btn cust-btn--primary">Save Expense</button>
          </>
        }
      >
        <form id="erp-exp-form" onSubmit={handleSaveExpense} className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
          <div>
            <label className="cust-label">Date <span className="cust-req">*</span></label>
            <input type="date" required value={expDate} onChange={(e) => setExpDate(e.target.value)} className="cust-input" />
          </div>
          <div>
            <label className="cust-label">Category <span className="cust-req">*</span></label>
            <select value={expCat} onChange={(e) => setExpCat(e.target.value)} className="cust-select !w-full">
              {EXPENSE_CATEGORIES.map((c) => <option key={c} value={c}>{c}</option>)}
            </select>
          </div>
          <div className="sm:col-span-2">
            <label className="cust-label">Description <span className="cust-req">*</span></label>
            <input type="text" required value={expDesc} onChange={(e) => setExpDesc(e.target.value)} placeholder="e.g. Monthly payroll, warehouse rent, UPS shipping" className="cust-input" />
          </div>
          <div>
            <label className="cust-label">Amount (USD) <span className="cust-req">*</span></label>
            <input type="number" step="0.01" min="0.01" required value={expAmt} onChange={(e) => setExpAmt(e.target.value)} className="cust-input" />
          </div>
          <div>
            <label className="cust-label">Status</label>
            <select value={expStatus} onChange={(e) => setExpStatus(e.target.value as 'Paid' | 'Unpaid')} className="cust-select !w-full">
              <option value="Paid">Paid</option>
              <option value="Unpaid">Unpaid (Accrued)</option>
            </select>
          </div>
          <div>
            <label className="cust-label">Vendor / Payee</label>
            <input type="text" value={expVendor} onChange={(e) => setExpVendor(e.target.value)} className="cust-input" />
          </div>
          <div>
            <label className="cust-label">Method &amp; Ref #</label>
            <div className="flex gap-2">
              <select value={expMethod} onChange={(e) => setExpMethod(e.target.value)} className="cust-select">
                <option value="ACH">ACH</option>
                <option value="CREDIT CARD">CREDIT CARD</option>
                <option value="CHEQUE">CHEQUE</option>
                <option value="CASH">CASH</option>
              </select>
              <input type="text" placeholder="Ref #" value={expRef} onChange={(e) => setExpRef(e.target.value)} className="cust-input" />
            </div>
          </div>
        </form>
      </Modal>

      <Modal
        open={adjModalOpen}
        onClose={() => !busy && setAdjModalOpen(false)}
        title="Opening Cash &amp; Balance Adjustment"
        icon={<Landmark />}
        tone="teal"
        footer={
          <>
            <button type="button" onClick={() => setAdjModalOpen(false)} className="cust-btn cust-btn--secondary">Cancel</button>
            <button type="submit" form="erp-adj-form" disabled={busy} className="cust-btn cust-btn--primary">Save Adjustment</button>
          </>
        }
      >
        <form id="erp-adj-form" onSubmit={handleSaveAdj} className="space-y-3.5">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
            <div>
              <label className="cust-label">Date <span className="cust-req">*</span></label>
              <input type="date" required value={adjDate} onChange={(e) => setAdjDate(e.target.value)} className="cust-input" />
            </div>
            <div>
              <label className="cust-label">Entry Type <span className="cust-req">*</span></label>
              <select value={adjType} onChange={(e) => setAdjType(e.target.value)} className="cust-select !w-full">
                {ADJUSTMENT_TYPES.map((t) => <option key={t} value={t}>{t}</option>)}
              </select>
            </div>
            <div className="sm:col-span-2">
              <label className="cust-label">Label / Account Name <span className="cust-req">*</span></label>
              <input type="text" required value={adjLabel} onChange={(e) => setAdjLabel(e.target.value)} placeholder="e.g. Beginning Bank Balance, Owner Capital Contribution" className="cust-input" />
            </div>
            <div>
              <label className="cust-label">Amount (USD) <span className="cust-req">*</span></label>
              <input type="number" step="0.01" required value={adjAmt} onChange={(e) => setAdjAmt(e.target.value)} className="cust-input" />
            </div>
            <div>
              <label className="cust-label">Notes</label>
              <input type="text" value={adjNotes} onChange={(e) => setAdjNotes(e.target.value)} className="cust-input" />
            </div>
          </div>
        </form>
      </Modal>
    </div>
  );
};

export const ErpProfitAndLossView: React.FC = () => {
  const { notify } = useToast();
  const [fromDate, setFromDate] = useState(firstOfMonthYmd());
  const [toDate, setToDate] = useState(todayYmd());
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<any>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await erpService.getProfitAndLoss(fromDate, toDate);
      if (res?.success) setData(res.data);
    } catch (err: any) {
      notify(err?.message || 'Unable to load Profit & Loss.', 'error');
    } finally {
      setLoading(false);
    }
  }, [fromDate, toDate, notify]);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--violet"><TrendingUp /></span>
          <div>
            <h2 className="cust-card-title">Profit &amp; Loss (Income Statement)</h2>
            <p className="cust-card-sub">Net Sales Revenue minus Cost of Goods Sold &amp; Operating Expenses</p>
          </div>
        </div>
      </div>

      <div className="cust-toolbar">
        <div>
          <label className="cust-label">From</label>
          <input type="date" value={fromDate} onChange={(e) => setFromDate(e.target.value)} className="cust-input" />
        </div>
        <div>
          <label className="cust-label">To</label>
          <input type="date" value={toDate} onChange={(e) => setToDate(e.target.value)} className="cust-input" />
        </div>
        <div className="self-end">
          <button type="button" onClick={load} disabled={loading} className="cust-btn cust-btn--primary">
            <RefreshCw /><span>Apply</span>
          </button>
        </div>
      </div>

      <div className="cust-card-body">
        {loading || !data ? (
          <div className="cust-empty-box">Calculating Profit &amp; Loss...</div>
        ) : (
          <div className="cust-table-scroll">
            <table className="cust-table">
              <thead><tr className="cust-col-row"><th>Line Item</th><th className="cust-right">Amount</th></tr></thead>
              <tbody>
                <tr><td>Gross Sales Billed</td><td className="cust-right cust-num">{fmtMoney(data.gross_sales)}</td></tr>
                <tr><td>Less: Sales Discounts</td><td className="cust-right cust-num">-{fmtMoney(data.sales_discounts)}</td></tr>
                <tr><td>Less: Credit Memos Issued</td><td className="cust-right cust-num">-{fmtMoney(data.credit_memos)}</td></tr>
                <tr className="font-semibold bg-slate-50/70 dark:bg-slate-900/40">
                  <td>Net Sales Revenue</td>
                  <td className="cust-right cust-num">{fmtMoney(data.net_revenue)}</td>
                </tr>
                <tr>
                  <td>
                    Less: Cost of Goods Sold (COGS)
                    <div className="cust-sub">{data.cogs_method_note}</div>
                  </td>
                  <td className="cust-right cust-num">-{fmtMoney(data.cogs_amount)}</td>
                </tr>
                <tr className="font-semibold bg-slate-50/70 dark:bg-slate-900/40">
                  <td>Gross Profit ({data.gross_margin_pct}%)</td>
                  <td className="cust-right cust-num">{fmtMoney(data.gross_profit)}</td>
                </tr>
                {(data.expenses_by_cat || []).map((ex: any) => (
                  <tr key={ex.category}>
                    <td className="pl-8">Operating Expense — {ex.category} ({ex.count})</td>
                    <td className="cust-right cust-num">-{fmtMoney(ex.amount)}</td>
                  </tr>
                ))}
                <tr><td>Total Operating Expenses</td><td className="cust-right cust-num">-{fmtMoney(data.total_expenses)}</td></tr>
                <tr className="font-bold text-base bg-emerald-50/60 dark:bg-emerald-950/30">
                  <td>Net Profit / (Loss) ({data.net_margin_pct}%)</td>
                  <td className="cust-right cust-num">{fmtMoney(data.net_profit)}</td>
                </tr>
              </tbody>
            </table>
          </div>
        )}
      </div>
    </section>
  );
};

export const ErpCashFlowView: React.FC = () => {
  const { notify } = useToast();
  const [fromDate, setFromDate] = useState(firstOfMonthYmd());
  const [toDate, setToDate] = useState(todayYmd());
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<any>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await erpService.getCashFlowReport(fromDate, toDate);
      if (res?.success) setData(res.data);
    } catch (err: any) {
      notify(err?.message || 'Unable to load Cash Flow.', 'error');
    } finally {
      setLoading(false);
    }
  }, [fromDate, toDate, notify]);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--teal"><Landmark /></span>
          <div>
            <h2 className="cust-card-title">Cash Flow Statement</h2>
            <p className="cust-card-sub">Cash collected from customers, vendor bill payouts, operating expenses &amp; cash adjustments</p>
          </div>
        </div>
      </div>

      <div className="cust-toolbar">
        <div>
          <label className="cust-label">From</label>
          <input type="date" value={fromDate} onChange={(e) => setFromDate(e.target.value)} className="cust-input" />
        </div>
        <div>
          <label className="cust-label">To</label>
          <input type="date" value={toDate} onChange={(e) => setToDate(e.target.value)} className="cust-input" />
        </div>
        <div className="self-end">
          <button type="button" onClick={load} disabled={loading} className="cust-btn cust-btn--primary">
            <RefreshCw /><span>Apply</span>
          </button>
        </div>
      </div>

      <div className="cust-card-body">
        {loading || !data ? (
          <div className="cust-empty-box">Calculating Cash Flow...</div>
        ) : (
          <div className="cust-table-scroll">
            <table className="cust-table">
              <thead><tr className="cust-col-row"><th>Cash Flow Section</th><th className="cust-right">Amount</th></tr></thead>
              <tbody>
                <tr className="font-semibold"><td>Beginning Cash Balance (prior to {fmtDate(data.from_date)})</td><td className="cust-right cust-num">{fmtMoney(data.opening_cash)}</td></tr>
                <tr><td className="pl-8">Cash Inflows: Customer Collections</td><td className="cust-right cust-num text-emerald-700 dark:text-emerald-300">+{fmtMoney(data.customer_cash_in)}</td></tr>
                <tr><td className="pl-8">Cash Outflows: Paid Vendor Bills (Receiving Notes)</td><td className="cust-right cust-num">-{fmtMoney(data.vendor_cash_out)}</td></tr>
                <tr><td className="pl-8">Cash Outflows: Paid Operating Expenses</td><td className="cust-right cust-num">-{fmtMoney(data.expense_cash_out)}</td></tr>
                <tr className="font-semibold bg-slate-50/70 dark:bg-slate-900/40"><td>Net Cash from Operating Activities</td><td className="cust-right cust-num">{fmtMoney(data.net_operating_cash)}</td></tr>
                <tr><td>Net Investing Cash Flows</td><td className="cust-right cust-num">{fmtMoney(data.investing_net)}</td></tr>
                <tr><td>Net Financing / Capital / Opening Adjustments</td><td className="cust-right cust-num">{fmtMoney(data.financing_net)}</td></tr>
                <tr className="font-semibold"><td>Net Cash Change in Period</td><td className="cust-right cust-num">{fmtMoney(data.net_cash_change)}</td></tr>
                <tr className="font-bold text-base bg-teal-50/60 dark:bg-teal-950/30"><td>Ending Cash Balance (as of {fmtDate(data.to_date)})</td><td className="cust-right cust-num">{fmtMoney(data.ending_cash)}</td></tr>
              </tbody>
            </table>
          </div>
        )}
      </div>
    </section>
  );
};

export const ErpBalanceSheetView: React.FC = () => {
  const { notify } = useToast();
  const [asOfDate, setAsOfDate] = useState(todayYmd());
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<any>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await erpService.getBalanceSheet(asOfDate);
      if (res?.success) setData(res.data);
    } catch (err: any) {
      notify(err?.message || 'Unable to load Balance Sheet.', 'error');
    } finally {
      setLoading(false);
    }
  }, [asOfDate, notify]);

  useEffect(() => {
    load();
  }, [load]);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--pink"><Scale /></span>
          <div>
            <h2 className="cust-card-title">Balance Sheet</h2>
            <p className="cust-card-sub">Point-in-time snapshot of Assets, Liabilities (including Store Credit held), and Equity</p>
          </div>
        </div>
      </div>

      <div className="cust-toolbar">
        <div>
          <label className="cust-label">As of Date</label>
          <input type="date" value={asOfDate} onChange={(e) => setAsOfDate(e.target.value)} className="cust-input" />
        </div>
        <div className="self-end">
          <button type="button" onClick={load} disabled={loading} className="cust-btn cust-btn--primary">
            <RefreshCw /><span>Refresh Snapshot</span>
          </button>
        </div>
      </div>

      <div className="cust-card-body">
        {loading || !data ? (
          <div className="cust-empty-box">Building Balance Sheet...</div>
        ) : (
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-5">
            <div className="cust-card">
              <div className="cust-card-head"><h3 className="cust-card-title">Assets</h3></div>
              <div className="cust-table-scroll">
                <table className="cust-table">
                  <tbody>
                    <tr><td>Cash &amp; Bank Balance</td><td className="cust-right cust-num">{fmtMoney(data.assets?.cash_and_bank)}</td></tr>
                    <tr><td>Accounts Receivable (Unpaid Invoices)</td><td className="cust-right cust-num">{fmtMoney(data.assets?.accounts_receivable)}</td></tr>
                    <tr><td>Inventory On-Hand (Stock × Unit Cost)</td><td className="cust-right cust-num">{fmtMoney(data.assets?.inventory_on_hand)}</td></tr>
                    <tr><td>Other / Fixed Assets</td><td className="cust-right cust-num">{fmtMoney(data.assets?.other_assets)}</td></tr>
                    <tr className="font-bold bg-slate-50 dark:bg-slate-900/50">
                      <td>Total Assets</td>
                      <td className="cust-right cust-num">{fmtMoney(data.assets?.total_assets)}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>

            <div className="cust-card">
              <div className="cust-card-head"><h3 className="cust-card-title">Liabilities &amp; Equity</h3></div>
              <div className="cust-table-scroll">
                <table className="cust-table">
                  <tbody>
                    <tr><td>Accounts Payable (Unpaid Vendor Bills)</td><td className="cust-right cust-num">{fmtMoney(data.liabilities?.accounts_payable)}</td></tr>
                    <tr><td>Unpaid Operating Expenses</td><td className="cust-right cust-num">{fmtMoney(data.liabilities?.unpaid_expenses)}</td></tr>
                    <tr><td>Customer Store Credit Liability (Paid-Invoice CMs)</td><td className="cust-right cust-num">{fmtMoney(data.liabilities?.customer_store_credit)}</td></tr>
                    <tr><td>Other Liabilities / Loans</td><td className="cust-right cust-num">{fmtMoney(data.liabilities?.other_liabilities)}</td></tr>
                    <tr className="font-semibold bg-slate-50/70 dark:bg-slate-900/40">
                      <td>Total Liabilities</td>
                      <td className="cust-right cust-num">{fmtMoney(data.liabilities?.total_liabilities)}</td>
                    </tr>
                    <tr><td>Owner Capital &amp; Draws</td><td className="cust-right cust-num">{fmtMoney(data.equity?.capital_and_draws)}</td></tr>
                    <tr><td>Cumulative Net Earnings</td><td className="cust-right cust-num">{fmtMoney(data.equity?.retained_earnings)}</td></tr>
                    <tr className="font-semibold bg-slate-50/70 dark:bg-slate-900/40">
                      <td>Total Equity</td>
                      <td className="cust-right cust-num">{fmtMoney(data.equity?.total_equity)}</td>
                    </tr>
                    <tr className="font-bold bg-slate-100 dark:bg-slate-800/60">
                      <td>Total Liabilities &amp; Equity</td>
                      <td className="cust-right cust-num">{fmtMoney(data.total_liabilities_and_equity)}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        )}
      </div>
    </section>
  );
};
