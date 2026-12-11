import React, { useCallback, useEffect, useState } from 'react';
import {
  AlertTriangle,
  Building2,
  Calendar,
  CheckCircle2,
  DollarSign,
  Package,
  RefreshCw,
  Search,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtDate, fmtMoney, todayYmd } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';

export const ErpPayableReportView: React.FC<{ onUpdated?: () => void }> = ({ onUpdated }) => {
  const { notify } = useToast();
  const [statusFilter, setStatusFilter] = useState('all');
  const [q, setQ] = useState('');
  const [asOf, setAsOf] = useState(todayYmd());
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<any>(null);

  const [payModalRn, setPayModalRn] = useState<any>(null);
  const [payStatus, setPayStatus] = useState<'Paid' | 'Partial' | 'Unpaid'>('Paid');
  const [payAmt, setPayAmt] = useState('');
  const [payDate, setPayDate] = useState(todayYmd());
  const [payMethod, setPayMethod] = useState('ACH');
  const [payRef, setPayRef] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await erpService.getPayableReport(statusFilter, q, asOf);
      if (res?.success) setData(res.data);
    } catch (err: any) {
      notify(err?.message || 'Unable to load Payable Report.', 'error');
    } finally {
      setLoading(false);
    }
  }, [statusFilter, q, asOf, notify]);

  useEffect(() => {
    const t = window.setTimeout(load, 150);
    return () => window.clearTimeout(t);
  }, [load]);

  const openPayModal = (rn: any) => {
    setPayModalRn(rn);
    setPayStatus('Paid');
    setPayAmt(String(Number(rn.balance_due || rn.total_amount || 0).toFixed(2)));
    setPayDate(todayYmd());
    setPayMethod(rn.payment_method || 'ACH');
    setPayRef(rn.payment_ref || '');
  };

  const handleSavePay = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!payModalRn) return;
    setBusy(true);
    try {
      const res = await erpService.markRnPayment({
        rn_id: Number(payModalRn.rn_id),
        payment_status: payStatus,
        amount_paid: parseFloat(payAmt) || 0,
        paid_date: payDate,
        payment_method: payMethod,
        payment_ref: payRef,
      });
      if (res?.success) {
        notify('Vendor bill payment updated.', 'success');
        setPayModalRn(null);
        load();
        onUpdated?.();
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to update vendor payment.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const buckets = data?.buckets || {};
  const rows: any[] = data?.rows || [];
  const byVendor: any[] = data?.by_vendor || [];

  return (
    <div className="erp-hub-stack">
      <div className="cust-stat-grid">
        <div className="cust-stat cust-stat--rose">
          <span className="cust-stat__icon"><DollarSign /></span>
          <div>
            <div className="cust-stat__label">Total Unpaid Payables</div>
            <div className="cust-stat__value">{fmtMoney(data?.total_payable)}</div>
          </div>
        </div>
        <div className="cust-stat cust-stat--teal">
          <span className="cust-stat__icon"><CheckCircle2 /></span>
          <div>
            <div className="cust-stat__label">Current (Not Yet Due)</div>
            <div className="cust-stat__value">{fmtMoney(buckets.current)}</div>
          </div>
        </div>
        <div className="cust-stat cust-stat--amber">
          <span className="cust-stat__icon"><AlertTriangle /></span>
          <div>
            <div className="cust-stat__label">1–30 Days Overdue</div>
            <div className="cust-stat__value">{fmtMoney(buckets.days_1_30)}</div>
          </div>
        </div>
        <div className="cust-stat cust-stat--violet">
          <span className="cust-stat__icon"><Calendar /></span>
          <div>
            <div className="cust-stat__label">31+ Days Overdue</div>
            <div className="cust-stat__value">{fmtMoney(Number(buckets.days_31_60 || 0) + Number(buckets.days_60_plus || 0))}</div>
          </div>
        </div>
        <div className="cust-stat cust-stat--blue">
          <span className="cust-stat__icon"><Package /></span>
          <div>
            <div className="cust-stat__label">Open Unreceived POs ({data?.open_po_count || 0})</div>
            <div className="cust-stat__value">{fmtMoney(data?.open_po_commitment)}</div>
          </div>
        </div>
      </div>

      <section className="cust-card">
        <div className="cust-card-head">
          <div className="cust-card-head__left">
            <span className="cust-card-icon cust-card-icon--amber"><Building2 /></span>
            <div>
              <h2 className="cust-card-title">Purchasing — Payable Report</h2>
              <p className="cust-card-sub">Vendor bills from Receiving Notes, due dates, AP aging &amp; vendor payment tracking</p>
            </div>
            <span className="cust-count-pill cust-count-pill--amber">{rows.length} vendor bills</span>
          </div>
        </div>

        <div className="cust-toolbar">
          <div className="cust-search">
            <Search />
            <input
              type="text"
              placeholder="Search RN#, PO#, Vendor, Supplier Inv#..."
              value={q}
              onChange={(e) => setQ(e.target.value)}
              className="cust-input"
            />
          </div>
          <select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)} className="cust-select">
            <option value="all">All Bills</option>
            <option value="unpaid">Unpaid / Partial</option>
            <option value="paid">Paid Bills</option>
          </select>
          <input type="date" value={asOf} onChange={(e) => setAsOf(e.target.value)} className="cust-input !w-auto" title="Aging As-Of Date" />
          <button type="button" onClick={load} className="cust-btn cust-btn--secondary">
            <RefreshCw /><span>Refresh</span>
          </button>
        </div>

        <div className="cust-table-scroll">
          <table className="cust-table">
            <thead>
              <tr className="cust-col-row">
                <th>RN #</th>
                <th>Vendor</th>
                <th>Supplier Inv #</th>
                <th>Receive Date</th>
                <th>Due Date</th>
                <th>AP Aging</th>
                <th className="cust-right">Total</th>
                <th className="cust-right">Paid</th>
                <th className="cust-right">Balance Due</th>
                <th>Pay Status</th>
                <th className="cust-right">Action</th>
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr><td colSpan={11} className="cust-empty-cell"><div className="cust-empty-box">Loading Payable Report...</div></td></tr>
              ) : !rows.length ? (
                <tr><td colSpan={11} className="cust-empty-cell"><div className="cust-empty-box">No vendor bills match your filter.</div></td></tr>
              ) : rows.map((r) => (
                <tr key={r.rn_id}>
                  <td><span className="cust-no-chip">{r.rn_code}</span></td>
                  <td className="font-semibold">{r.vendor_name}</td>
                  <td><span className="cust-mono">{r.supplier_invoice_no}</span></td>
                  <td>{fmtDate(r.receive_date)}</td>
                  <td>{fmtDate(r.due_date)}</td>
                  <td><span className="cust-status-pill cust-status-pill--violet">{r.ap_bucket}{r.days_past_due > 0 ? ` (${r.days_past_due}d)` : ''}</span></td>
                  <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                  <td className="cust-right cust-num">{fmtMoney(r.amount_paid)}</td>
                  <td className="cust-right cust-num font-semibold">{fmtMoney(r.balance_due)}</td>
                  <td><StatusBadge status={r.payment_status || 'Unpaid'} /></td>
                  <td className="cust-right">
                    <button
                      type="button"
                      onClick={() => openPayModal(r)}
                      className="cust-btn cust-btn--secondary cust-btn--sm"
                    >
                      <DollarSign />
                      <span>{r.payment_status === 'Paid' ? 'Update' : 'Pay Bill'}</span>
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      {byVendor.length > 0 && (
        <section className="cust-card">
          <div className="cust-card-head">
            <h3 className="cust-card-title">Payables Summary by Vendor</h3>
          </div>
          <div className="cust-table-scroll">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>Vendor</th>
                  <th className="cust-right">Bills</th>
                  <th className="cust-right">Total Billed</th>
                  <th className="cust-right">Paid</th>
                  <th className="cust-right">Balance Due</th>
                </tr>
              </thead>
              <tbody>
                {byVendor.map((v) => (
                  <tr key={v.vendor_id}>
                    <td className="font-semibold">{v.vendor_name}</td>
                    <td className="cust-right">{v.bill_count}</td>
                    <td className="cust-right cust-num">{fmtMoney(v.total_billed)}</td>
                    <td className="cust-right cust-num">{fmtMoney(v.total_paid)}</td>
                    <td className="cust-right cust-num font-semibold">{fmtMoney(v.balance_due)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      )}

      <Modal
        open={Boolean(payModalRn)}
        onClose={() => !busy && setPayModalRn(null)}
        title={`Vendor Bill Payment · ${payModalRn?.rn_code || ''}`}
        subtitle={`${payModalRn?.vendor_name || ''} · Supplier Inv #${payModalRn?.supplier_invoice_no || ''}`}
        icon={<DollarSign />}
        tone="teal"
        size="md"
        footer={
          <>
            <button type="button" disabled={busy} onClick={() => setPayModalRn(null)} className="cust-btn cust-btn--secondary">Cancel</button>
            <button type="submit" form="erp-rn-pay-form" disabled={busy} className="cust-btn cust-btn--primary">
              {busy ? 'Saving...' : 'Save Vendor Payment'}
            </button>
          </>
        }
      >
        <form id="erp-rn-pay-form" onSubmit={handleSavePay} className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
          <div>
            <label className="cust-label">Payment Status</label>
            <select
              value={payStatus}
              onChange={(e) => {
                const st = e.target.value as 'Paid' | 'Partial' | 'Unpaid';
                setPayStatus(st);
                if (st === 'Paid') setPayAmt(String(Number(payModalRn?.total_amount || 0).toFixed(2)));
                if (st === 'Unpaid') setPayAmt('0.00');
              }}
              className="cust-select !w-full"
            >
              <option value="Paid">Paid</option>
              <option value="Partial">Partial</option>
              <option value="Unpaid">Unpaid</option>
            </select>
          </div>
          <div>
            <label className="cust-label">Amount Paid (USD)</label>
            <input type="number" step="0.01" min="0" value={payAmt} onChange={(e) => setPayAmt(e.target.value)} className="cust-input" />
          </div>
          <div>
            <label className="cust-label">Paid Date</label>
            <input type="date" value={payDate} onChange={(e) => setPayDate(e.target.value)} className="cust-input" />
          </div>
          <div>
            <label className="cust-label">Payment Method</label>
            <select value={payMethod} onChange={(e) => setPayMethod(e.target.value)} className="cust-select !w-full">
              <option value="ACH">ACH</option>
              <option value="CHEQUE">CHEQUE</option>
              <option value="CREDIT CARD">CREDIT CARD</option>
              <option value="WIRE">WIRE</option>
            </select>
          </div>
          <div className="sm:col-span-2">
            <label className="cust-label">Check / Reference #</label>
            <input type="text" value={payRef} onChange={(e) => setPayRef(e.target.value)} placeholder="e.g. Check #1042 or ACH trace" className="cust-input" />
          </div>
        </form>
      </Modal>
    </div>
  );
};
