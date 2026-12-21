import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  AlertCircle,
  Ban,
  Calendar,
  CheckCircle2,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  Clock,
  CreditCard,
  DollarSign,
  Download,
  FileDown,
  FileText,
  History,
  Layers,
  Mail,
  Search,
  Send,
  ShieldAlert,
  XCircle,
} from 'lucide-react';
import { paymentService } from '../../services';
import { fmtDate, fmtMoney } from '../../lib/format';
import { csvCell } from '../../lib/csv';
import { useToast } from '../../context/ToastContext';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import { triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import type { ChargeAuditLog, ChargeHistoryItem, ChargeHistoryResponse } from '../../types';

export type DatePeriodMode = 'all' | 'month' | 'week' | 'day' | 'custom';

export const ONEUP_DOC_FILTER_OPTIONS: { value: string; label: string }[] = [
  { value: 'All', label: 'All OneUp Modules' },
  { value: 'INV', label: 'Invoices' },
  { value: 'CM', label: 'Credit Memos' },
  { value: 'QUOTE', label: 'Quotes' },
  { value: 'SO', label: 'Sales Orders' },
  { value: 'PO', label: 'Purchase Orders' },
  { value: 'RN', label: 'Receiving Notes' },
  { value: 'STMT', label: 'Customer Statements' },
  { value: 'ACCT', label: 'Accounting & Reports' },
  { value: 'GENERAL', label: 'Direct Charges' },
];

function toYmd(d: Date): string {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

function parseYmd(s: string): Date {
  const [y, m, d] = s.split('-').map(Number);
  return new Date(y || 2026, (m || 1) - 1, d || 1);
}

function getPeriodRange(mode: DatePeriodMode, anchorYmd: string): { start: string; end: string; label: string } {
  if (mode === 'all' || mode === 'custom') {
    return { start: '', end: '', label: '' };
  }
  const base = parseYmd(anchorYmd);
  if (mode === 'day') {
    const ymd = toYmd(base);
    const label = base.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    return { start: ymd, end: ymd, label };
  }
  if (mode === 'week') {
    const dayOfWeek = base.getDay(); // 0=Sun
    const startDt = new Date(base);
    startDt.setDate(base.getDate() - dayOfWeek);
    const endDt = new Date(startDt);
    endDt.setDate(startDt.getDate() + 6);
    const sLabel = startDt.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    const eLabel = endDt.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    return { start: toYmd(startDt), end: toYmd(endDt), label: `${sLabel} – ${eLabel}` };
  }
  // month
  const startDt = new Date(base.getFullYear(), base.getMonth(), 1);
  const endDt = new Date(base.getFullYear(), base.getMonth() + 1, 0);
  const label = startDt.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
  return { start: toYmd(startDt), end: toYmd(endDt), label };
}

function shiftAnchor(mode: DatePeriodMode, anchorYmd: string, delta: number): string {
  const d = parseYmd(anchorYmd);
  if (mode === 'day') {
    d.setDate(d.getDate() + delta);
  } else if (mode === 'week') {
    d.setDate(d.getDate() + delta * 7);
  } else if (mode === 'month') {
    d.setMonth(d.getMonth() + delta);
  }
  return toYmd(d);
}

interface ChargeHistoryPanelProps {
  customerId: number;
  payId?: number;
  last4?: string;
  customerEmail?: string;
  compact?: boolean;
  initialSubTab?: 'charges' | 'logs';
  mode?: 'combined' | 'charges_only' | 'logs_only';
}

export const ChargeHistoryPanel: React.FC<ChargeHistoryPanelProps> = ({
  customerId,
  payId = 0,
  last4 = '',
  customerEmail = '',
  compact = false,
  initialSubTab = 'charges',
  mode = 'combined',
}) => {
  const { notify } = useToast();
  const [subTab, setSubTab] = useState<'charges' | 'logs'>(
    mode === 'logs_only' ? 'logs' : mode === 'charges_only' ? 'charges' : initialSubTab
  );
  const [q, setQ] = useState('');
  const [status, setStatus] = useState('All');
  const [docType, setDocType] = useState('All');
  const [periodMode, setPeriodMode] = useState<DatePeriodMode>('all');
  const [anchorDate, setAnchorDate] = useState<string>(() => toYmd(new Date()));
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');

  const [logQ, setLogQ] = useState('');
  const [logActionFilter, setLogActionFilter] = useState('All');
  const [logStatusFilter, setLogStatusFilter] = useState('All');
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<ChargeHistoryResponse>({
    history: [],
    pending_invoices: [],
    audit_logs: [],
    summary: {
      total_charged: 0,
      charge_count: 0,
      paid_count: 0,
      declined_count: 0,
      pending_count: 0,
      voided_count: 0,
      voided_amount: 0,
      pending_invoices_count: 0,
      pending_invoices_amount: 0,
      last_charge_date: null,
    },
  });
  const [expandedIds, setExpandedIds] = useState<Record<number, boolean>>({});
  const [emailModalRow, setEmailModalRow] = useState<ChargeHistoryItem | null>(null);
  const [resendTo, setResendTo] = useState('');
  const [resendCc, setResendCc] = useState('');
  const [resendBusy, setResendBusy] = useState(false);

  const activePeriodLabel = useMemo(() => {
    if (periodMode === 'all' || periodMode === 'custom') return '';
    return getPeriodRange(periodMode, anchorDate).label;
  }, [periodMode, anchorDate]);

  const applyPeriodMode = (nextMode: DatePeriodMode, nextAnchor = anchorDate) => {
    setPeriodMode(nextMode);
    setAnchorDate(nextAnchor);
    if (nextMode === 'all') {
      setStartDate('');
      setEndDate('');
    } else if (nextMode !== 'custom') {
      const range = getPeriodRange(nextMode, nextAnchor);
      setStartDate(range.start);
      setEndDate(range.end);
    }
  };

  const loadHistory = useCallback(async () => {
    if (customerId <= 0 && payId <= 0) return;
    setLoading(true);
    try {
      const res = await paymentService.getChargeHistory(customerId, {
        pay_id: payId || undefined,
        last4: last4 || undefined,
        q: q.trim() || undefined,
        status: status !== 'All' ? status : undefined,
        doc_type: docType !== 'All' ? docType : undefined,
        start_date: startDate || undefined,
        end_date: endDate || undefined,
      });
      if (res?.success) {
        setData({
          history: res.history || [],
          pending_invoices: res.pending_invoices || [],
          audit_logs: res.audit_logs || [],
          summary: res.summary || {
            total_charged: 0,
            charge_count: 0,
            paid_count: 0,
            declined_count: 0,
            pending_count: 0,
            voided_count: 0,
            voided_amount: 0,
            pending_invoices_count: 0,
            pending_invoices_amount: 0,
            last_charge_date: null,
          },
        });
      }
    } catch (err: any) {
      if (err?.status === 423) {
        triggerPaymentGateLockEvent();
      }
      notify(err?.message || 'Unable to load charge history.', 'error');
    } finally {
      setLoading(false);
    }
  }, [customerId, payId, last4, q, status, docType, startDate, endDate, notify]);

  useEffect(() => {
    const t = window.setTimeout(loadHistory, 160);
    return () => window.clearTimeout(t);
  }, [loadHistory]);

  const toggleExpand = (id: number) => {
    setExpandedIds((prev) => ({ ...prev, [id]: !prev[id] }));
  };

  const openResendModal = (row: ChargeHistoryItem) => {
    setEmailModalRow(row);
    setResendTo(row.receipt_emailed_to || row.email || customerEmail || '');
    setResendCc('');
  };

  const handleResendEmail = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!emailModalRow || !resendTo.trim()) return;
    setResendBusy(true);
    try {
      const res = await paymentService.resendReceiptEmail({
        proc_trackerid: emailModalRow.proc_trackerid,
        recipient_email: resendTo.trim(),
        cc_emails: resendCc.trim() || undefined,
      });
      if (res?.success) {
        notify(`CC Receipt & Invoice PDF sent to ${res.data?.sent_to || resendTo.trim()}.`, 'success');
        setEmailModalRow(null);
        loadHistory();
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to send receipt email.', 'error');
    } finally {
      setResendBusy(false);
    }
  };

  const handleExportCsv = () => {
    if (!data.history.length) {
      notify('No card charge records to export for the current filters.', 'warning');
      return;
    }
    const headers = [
      'Date',
      'OneUp Module',
      'Document / Invoice #',
      'Card Last 4',
      'Payment Method',
      'Auth Code',
      'Trans #',
      'Authorized By',
      'Amount',
      'Status',
      'Voided / Revert Reason',
      'Reverted By',
      'Receipt Emailed To',
      'Notes',
    ];
    const lines = [
      headers.map(csvCell).join(','),
      ...data.history.map((h) =>
        [
          h.date || '',
          h.doc_type_label || h.doc_type || 'Invoice',
          h.inv_number || '',
          h.ccdigit || '',
          h.payment_method || 'CREDIT CARD',
          h.auth_code || '',
          h.trans_number && h.trans_number !== '0' ? h.trans_number : '',
          h.charged_by_name || h.authorization_form || '',
          Number(h.processed_amount || 0).toFixed(2),
          h.status || '',
          h.revert_reason || '',
          h.reverted_by || '',
          h.receipt_emailed_to || '',
          h.notes || '',
        ]
          .map(csvCell)
          .join(',')
      ),
    ];
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `card_charges_${toYmd(new Date())}.csv`;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
    notify(`Exported ${data.history.length} card charge record(s) to CSV.`, 'success');
  };

  const hasFilters = Boolean(q.trim() || status !== 'All' || docType !== 'All' || periodMode !== 'all' || startDate || endDate);
  const hasLogFilters = Boolean(logQ.trim() || logActionFilter !== 'All' || logStatusFilter !== 'All');

  const clearAllFilters = () => {
    setQ('');
    setStatus('All');
    setDocType('All');
    setPeriodMode('all');
    setStartDate('');
    setEndDate('');
  };

  const logActionOptions = useMemo(() => {
    const set = new Set<string>();
    data.audit_logs.forEach((al) => {
      if (al.action_type) set.add(al.action_type);
    });
    return Array.from(set).sort();
  }, [data.audit_logs]);

  const logStatusOptions = useMemo(() => {
    const set = new Set<string>();
    data.audit_logs.forEach((al) => {
      if (al.status) set.add(al.status);
    });
    return Array.from(set).sort();
  }, [data.audit_logs]);

  const filteredAuditLogs = useMemo(() => {
    const needle = logQ.trim().toLowerCase();
    return data.audit_logs.filter((al) => {
      if (logActionFilter !== 'All' && al.action_type !== logActionFilter) return false;
      if (logStatusFilter !== 'All' && (al.status || '') !== logStatusFilter) return false;
      if (needle) {
        const hay = `${al.action_type || ''} ${al.details || ''} ${al.actor_name || ''} ${al.invoice_no || ''} ${al.auth_code || ''} ${al.trans_number || ''}`.toLowerCase();
        if (!hay.includes(needle)) return false;
      }
      return true;
    });
  }, [data.audit_logs, logQ, logActionFilter, logStatusFilter]);

  const settlementRate =
    data.summary.charge_count > 0
      ? Math.round((data.summary.paid_count / data.summary.charge_count) * 100)
      : 0;

  const showCharges = mode === 'charges_only' || (mode === 'combined' && subTab === 'charges');
  const showLogs = mode === 'logs_only' || (mode === 'combined' && subTab === 'logs');

  return (
    <div className="space-y-4">
      {/* KPI Strip — Shown for Card Charges */}
      {showCharges && (
        <div className={`grid grid-cols-2 md:grid-cols-3 ${compact ? 'xl:grid-cols-5' : 'xl:grid-cols-5'} gap-3`}>
          <div className="pay-mini-stat pay-mini-stat--teal pay-kpi-card">
            <div className="pay-kpi-head">
              <span className="pay-mini-stat__label">Total Charged</span>
              <span className="pay-kpi-icon pay-kpi-icon--teal">
                <DollarSign className="w-3.5 h-3.5" />
              </span>
            </div>
            <div className="pay-mini-stat__value cust-num">{fmtMoney(data.summary.total_charged)}</div>
            <div className="pay-kpi-sub">Settled card volume</div>
          </div>

          <div className="pay-mini-stat pay-mini-stat--indigo pay-kpi-card">
            <div className="pay-kpi-head">
              <span className="pay-mini-stat__label">Total Records</span>
              <span className="pay-kpi-icon pay-kpi-icon--indigo">
                <Layers className="w-3.5 h-3.5" />
              </span>
            </div>
            <div className="pay-mini-stat__value cust-num">{data.summary.charge_count}</div>
            <div className="pay-kpi-sub">
              {data.summary.last_charge_date ? `Last: ${fmtDate(data.summary.last_charge_date)}` : 'No charges yet'}
            </div>
          </div>

          <div className="pay-mini-stat pay-mini-stat--emerald pay-kpi-card">
            <div className="pay-kpi-head">
              <span className="pay-mini-stat__label">Paid / Settled</span>
              <span className="pay-kpi-icon pay-kpi-icon--emerald">
                <CheckCircle2 className="w-3.5 h-3.5" />
              </span>
            </div>
            <div className="pay-mini-stat__value cust-num">{data.summary.paid_count}</div>
            <div className="pay-kpi-sub">{settlementRate}% settlement rate</div>
          </div>

          <div className="pay-mini-stat pay-mini-stat--amber pay-kpi-card">
            <div className="pay-kpi-head">
              <span className="pay-mini-stat__label">Pending / Declined</span>
              <span className="pay-kpi-icon pay-kpi-icon--amber">
                <AlertCircle className="w-3.5 h-3.5" />
              </span>
            </div>
            <div className="pay-mini-stat__value cust-num">
              {data.summary.pending_count} / {data.summary.declined_count}
            </div>
            <div className="pay-kpi-sub">
              {data.pending_invoices && data.pending_invoices.length > 0
                ? `+${data.pending_invoices.length} pending invoice${data.pending_invoices.length === 1 ? '' : 's'} (${fmtMoney(data.summary.pending_invoices_amount ?? 0)})`
                : 'Awaiting / Declined'}
            </div>
          </div>

          <div className="pay-mini-stat pay-mini-stat--rose pay-kpi-card col-span-2 md:col-span-1">
            <div className="pay-kpi-head">
              <span className="pay-mini-stat__label">Voided</span>
              <span className="pay-kpi-icon pay-kpi-icon--rose">
                <Ban className="w-3.5 h-3.5" />
              </span>
            </div>
            <div className="pay-mini-stat__value cust-num">{data.summary.voided_count ?? 0}</div>
            <div className="pay-kpi-sub">
              Cancelled ({fmtMoney(data.summary.voided_amount ?? 0)})
            </div>
          </div>
        </div>
      )}

      {/* Sub-tabs (only in combined mode, e.g. modal or CustomerPaymentPage) */}
      {mode === 'combined' && (
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="cust-tabs">
            <button
              type="button"
              onClick={() => setSubTab('charges')}
              className={`cust-tab ${subTab === 'charges' ? 'cust-tab--active' : ''}`}
            >
              <CreditCard className="w-3.5 h-3.5" />
              <span>Card Charges</span>
              <span className="cust-tab__count">{data.history.length}</span>
            </button>
            <button
              type="button"
              onClick={() => setSubTab('logs')}
              className={`cust-tab ${subTab === 'logs' ? 'cust-tab--active' : ''}`}
            >
              <ShieldAlert className="w-3.5 h-3.5" />
              <span>Detailed Audit Logs</span>
              <span className="cust-tab__count">{data.audit_logs.length}</span>
            </button>
          </div>
        </div>
      )}

      {showCharges && (
        <>
          {/* Auditing Toolbar: Period Switcher (Month/Week/Day) + Search + OneUp Module + Status + Export */}
          <div className="pay-charges-toolbar">
            <div className="pay-charges-toolbar__row">
              {/* Date Audit Period Selector */}
              <div className="pay-period-group" role="group" aria-label="Audit date period">
                <span className="pay-period-label">
                  <Calendar className="w-3.5 h-3.5" />
                  <span>Audit Period:</span>
                </span>
                {(['all', 'month', 'week', 'day', 'custom'] as DatePeriodMode[]).map((m) => (
                  <button
                    key={m}
                    type="button"
                    onClick={() => applyPeriodMode(m)}
                    className={`pay-period-btn ${periodMode === m ? 'pay-period-btn--active' : ''}`}
                  >
                    {m === 'all' ? 'All' : m === 'month' ? 'Month' : m === 'week' ? 'Week' : m === 'day' ? 'Day' : 'Custom'}
                  </button>
                ))}
              </div>

              {(periodMode === 'month' || periodMode === 'week' || periodMode === 'day') && (
                <div className="pay-period-nav">
                  <button
                    type="button"
                    onClick={() => applyPeriodMode(periodMode, shiftAnchor(periodMode, anchorDate, -1))}
                    className="cust-icon-btn"
                    title={`Previous ${periodMode}`}
                    aria-label={`Previous ${periodMode}`}
                  >
                    <ChevronLeft />
                  </button>
                  <span className="pay-period-nav__label">{activePeriodLabel}</span>
                  <button
                    type="button"
                    onClick={() => applyPeriodMode(periodMode, shiftAnchor(periodMode, anchorDate, 1))}
                    className="cust-icon-btn"
                    title={`Next ${periodMode}`}
                    aria-label={`Next ${periodMode}`}
                  >
                    <ChevronRight />
                  </button>
                  <button
                    type="button"
                    onClick={() => applyPeriodMode(periodMode, toYmd(new Date()))}
                    className="cust-btn cust-btn--ghost cust-btn--sm"
                  >
                    {periodMode === 'day' ? 'Today' : periodMode === 'week' ? 'This Week' : 'This Month'}
                  </button>
                </div>
              )}

              {periodMode === 'custom' && (
                <div className="flex flex-wrap items-center gap-2">
                  <input
                    type="date"
                    value={startDate}
                    onChange={(e) => setStartDate(e.target.value)}
                    className="cust-input"
                    style={{ width: 'auto' }}
                    aria-label="Start date"
                  />
                  <span className="text-xs text-slate-400">to</span>
                  <input
                    type="date"
                    value={endDate}
                    onChange={(e) => setEndDate(e.target.value)}
                    className="cust-input"
                    style={{ width: 'auto' }}
                    aria-label="End date"
                  />
                </div>
              )}

              <div className="flex items-center gap-2 ml-auto">
                {hasFilters && (
                  <button
                    type="button"
                    onClick={clearAllFilters}
                    className="cust-btn cust-btn--ghost cust-btn--sm"
                  >
                    <XCircle /> Clear filters
                  </button>
                )}
                <button
                  type="button"
                  onClick={handleExportCsv}
                  className="cust-btn cust-btn--export cust-btn--sm"
                  title="Export filtered card charges to CSV"
                >
                  <Download />
                  <span>Export CSV</span>
                </button>
              </div>
            </div>

            <div className="pay-charges-toolbar__row">
              <div className="cust-search flex-1 min-w-[220px]">
                <Search aria-hidden="true" />
                <input
                  type="text"
                  value={q}
                  onChange={(e) => setQ(e.target.value)}
                  placeholder="Search invoice #, quote, credit memo, auth code, trans #, notes..."
                  className="cust-input"
                />
              </div>
              <select
                value={docType}
                onChange={(e) => setDocType(e.target.value)}
                className="cust-select"
                aria-label="Filter by OneUp module"
              >
                {ONEUP_DOC_FILTER_OPTIONS.map((opt) => (
                  <option key={opt.value} value={opt.value}>
                    {opt.label}
                  </option>
                ))}
              </select>
              <select
                value={status}
                onChange={(e) => setStatus(e.target.value)}
                className="cust-select"
                aria-label="Filter by charge status"
              >
                <option value="All">All Statuses</option>
                <option value="PAID">PAID</option>
                <option value="PAID IN ONE UP">PAID IN ONE UP</option>
                <option value="PENDING">PENDING</option>
                <option value="DECLINED">DECLINED</option>
                <option value="VOIDED">VOIDED (Cancelled w/ Reason)</option>
                <option value="CANCELLED">CANCELLED</option>
              </select>
            </div>
          </div>

          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table pay-charges-table">
              <thead>
                <tr className="cust-col-row">
                  <th style={{ width: 34 }}></th>
                  <th>Date</th>
                  <th>OneUp Doc #</th>
                  <th>Card</th>
                  <th>Auth / Trans #</th>
                  <th>Authorized / By</th>
                  <th className="cust-right">Amount</th>
                  <th>Status &amp; Reason</th>
                  <th className="cust-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  <tr>
                    <td colSpan={9} className="cust-empty-cell">
                      <div className="cust-empty-box">Loading card charges...</div>
                    </td>
                  </tr>
                ) : !data.history.length ? (
                  <tr>
                    <td colSpan={9} className="cust-empty-cell">
                      <div className="pay-empty-box">
                        <div className="pay-empty-box__icon">
                          <CreditCard />
                        </div>
                        <div>No card charges found</div>
                        <div className="pay-empty-box__sub">
                          {hasFilters
                            ? 'Try adjusting your audit period, OneUp module, or status filters.'
                            : 'Charges authorized on this payment method will appear here.'}
                        </div>
                        {hasFilters && (
                          <button
                            type="button"
                            onClick={clearAllFilters}
                            className="cust-btn cust-btn--secondary cust-btn--sm mt-1"
                          >
                            <XCircle /> Reset Filters
                          </button>
                        )}
                      </div>
                    </td>
                  </tr>
                ) : (
                  data.history.map((h) => {
                    const isOpen = Boolean(expandedIds[h.proc_trackerid]);
                    const isVoided =
                      Boolean(h.is_voided) ||
                      ['CANCELLED', 'VOIDED', 'VOID'].includes((h.status || '').toUpperCase()) ||
                      Boolean(h.revert_reason);
                    const isPaid = ['PAID', 'PAID IN ONE UP', 'WEBSITE PAID', 'PAYLINK PAID'].includes(
                      (h.status || '').toUpperCase()
                    );
                    const isDeclined = (h.status || '').toUpperCase().includes('DECLIN');

                    return (
                      <React.Fragment key={h.proc_trackerid}>
                        <tr className={isOpen ? 'pay-row-expanded' : ''}>
                          <td>
                            <button
                              type="button"
                              onClick={() => toggleExpand(h.proc_trackerid)}
                              className="cust-icon-btn"
                              title="Toggle Charge Logs & Flow"
                              aria-label="Toggle Charge Logs & Flow"
                            >
                              {isOpen ? <ChevronDown /> : <ChevronRight />}
                            </button>
                          </td>
                          <td className="whitespace-nowrap text-xs font-medium">{fmtDate(h.date || '')}</td>
                          <td>
                            <div className="flex flex-col items-start gap-1">
                              {h.doc_type_label && (
                                <span className={`pay-doc-badge pay-doc-badge--${(h.doc_type || 'INV').toLowerCase()}`}>
                                  <FileText className="w-2.5 h-2.5" />
                                  {h.doc_type_label}
                                </span>
                              )}
                              {h.inv_number ? (
                                <span className="cust-no-chip cust-mono">{h.inv_number}</span>
                              ) : (
                                <span className="cust-empty-dash">—</span>
                              )}
                            </div>
                          </td>
                          <td>
                            {h.ccdigit ? (
                              <span className="cust-no-chip cust-mono">•••• {h.ccdigit}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td>
                            <div className="text-xs space-y-0.5">
                              {h.auth_code && <div className="cust-mono font-semibold">{h.auth_code}</div>}
                              {h.trans_number && h.trans_number !== '0' && (
                                <div className="cust-mono text-slate-500 dark:text-slate-400">#{h.trans_number}</div>
                              )}
                              {!h.auth_code && (!h.trans_number || h.trans_number === '0') && (
                                <span className="cust-empty-dash">—</span>
                              )}
                            </div>
                          </td>
                          <td>
                            <div className="text-xs">
                              <div className="font-medium text-slate-800 dark:text-slate-200">
                                {h.charged_by_name || h.authorization_form || '—'}
                              </div>
                              {h.receipt_emailed_to && (
                                <div
                                  className="text-[11px] text-emerald-600 dark:text-emerald-400 truncate max-w-[160px]"
                                  title={`Emailed to ${h.receipt_emailed_to}`}
                                >
                                  Emailed: {h.receipt_emailed_to}
                                </div>
                              )}
                            </div>
                          </td>
                          <td
                            className={`cust-right cust-num font-bold ${
                              isVoided ? 'line-through text-slate-400 dark:text-slate-500' : ''
                            }`}
                          >
                            {fmtMoney(h.processed_amount)}
                          </td>
                          <td>
                            <div className="flex flex-col items-start gap-1">
                              <StatusBadge status={isVoided && h.status?.toUpperCase() === 'CANCELLED' ? 'VOIDED' : h.status || 'PENDING'} />
                              {h.revert_reason && (
                                <div className="pay-void-reason">
                                  <strong>Reason:</strong> {h.revert_reason}
                                  {h.reverted_by ? ` · by ${h.reverted_by}` : ''}
                                </div>
                              )}
                            </div>
                          </td>
                          <td className="cust-right">
                            <div className="cust-row-actions">
                              <button
                                type="button"
                                onClick={() => toggleExpand(h.proc_trackerid)}
                                className={`pay-flow-btn ${isOpen ? 'pay-flow-btn--active' : ''}`}
                                title="View Charge Flow & Modification Logs"
                              >
                                <History className="w-3.5 h-3.5" />
                                <span>Logs ({h.logs?.length || 0})</span>
                              </button>
                              <a
                                href={paymentService.receiptPdfUrl(h.proc_trackerid, true)}
                                className="cust-icon-btn cust-icon-btn--teal"
                                title="Download CC Charge Receipt PDF"
                              >
                                <FileDown />
                              </a>
                              <button
                                type="button"
                                onClick={() => openResendModal(h)}
                                className="cust-icon-btn cust-icon-btn--indigo"
                                title="Email CC Receipt & Invoice PDF"
                              >
                                <Mail />
                              </button>
                            </div>
                          </td>
                        </tr>
                        {isOpen && (
                          <tr className="pay-log-expand-row">
                            <td colSpan={9}>
                              <div className="pay-log-expand-box space-y-3">
                                {/* Visual Charge Flow Stepper */}
                                <div>
                                  <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-2">
                                    Charge Lifecycle Flow
                                  </div>
                                  <div className="pay-flow-stepper">
                                    <div className="pay-flow-step pay-flow-step--done">
                                      <span className="pay-flow-step__dot" />
                                      <div>
                                        <div className="pay-flow-step__title">1. Initiated / Authorized</div>
                                        <div className="pay-flow-step__meta">
                                          {fmtDate(h.date || '')} · {h.charged_by_name || h.authorization_form || 'System'}
                                        </div>
                                      </div>
                                    </div>
                                    <div className="pay-flow-step pay-flow-step--done">
                                      <span className="pay-flow-step__dot" />
                                      <div>
                                        <div className="pay-flow-step__title">2. Gateway / Auth</div>
                                        <div className="pay-flow-step__meta cust-mono">
                                          {h.auth_code || 'Pending Auth'}
                                          {h.trans_number && h.trans_number !== '0' ? ` · #${h.trans_number}` : ''}
                                        </div>
                                      </div>
                                    </div>
                                    <div
                                      className={`pay-flow-step ${
                                        isVoided || isDeclined
                                          ? 'pay-flow-step--danger'
                                          : isPaid
                                            ? 'pay-flow-step--done'
                                            : 'pay-flow-step--pending'
                                      }`}
                                    >
                                      <span className="pay-flow-step__dot" />
                                      <div>
                                        <div className="pay-flow-step__title">
                                          3. {isVoided ? 'Voided / Cancelled' : isDeclined ? 'Declined' : isPaid ? 'Settled / Paid' : 'Pending'}
                                        </div>
                                        <div className="pay-flow-step__meta">
                                          {isVoided
                                            ? h.revert_reason || 'Cancelled'
                                            : fmtMoney(h.processed_amount)}
                                        </div>
                                      </div>
                                    </div>
                                    <div
                                      className={`pay-flow-step ${
                                        h.receipt_emailed_to ? 'pay-flow-step--done' : 'pay-flow-step--idle'
                                      }`}
                                    >
                                      <span className="pay-flow-step__dot" />
                                      <div>
                                        <div className="pay-flow-step__title">4. Receipt Delivery</div>
                                        <div className="pay-flow-step__meta truncate max-w-[180px]">
                                          {h.receipt_emailed_to || 'Not emailed yet'}
                                        </div>
                                      </div>
                                    </div>
                                    <div
                                      className={`pay-flow-step ${
                                        h.transaction || h.erp_invoice_id ? 'pay-flow-step--done' : 'pay-flow-step--idle'
                                      }`}
                                    >
                                      <span className="pay-flow-step__dot" />
                                      <div>
                                        <div className="pay-flow-step__title">5. OneUp ERP Sync</div>
                                        <div className="pay-flow-step__meta">
                                          {h.transaction
                                            ? `Tx #${h.transaction.trans_no} (${h.transaction.trans_status})`
                                            : h.erp_invoice_id
                                              ? `ERP #${h.erp_invoice_id}`
                                              : 'Unlinked'}
                                        </div>
                                      </div>
                                    </div>
                                  </div>
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs pt-1">
                                  <div>
                                    <span className="font-semibold text-slate-500 dark:text-slate-400">Method:</span>{' '}
                                    {h.payment_method || 'CREDIT CARD'}
                                  </div>
                                  <div>
                                    <span className="font-semibold text-slate-500 dark:text-slate-400">Receipt Emailed:</span>{' '}
                                    {h.receipt_emailed_to ? `${h.receipt_emailed_to} (${h.receipt_emailed_at || ''})` : 'Not emailed yet'}
                                  </div>
                                  <div>
                                    <span className="font-semibold text-slate-500 dark:text-slate-400">Notes:</span>{' '}
                                    {h.notes || '—'}
                                  </div>
                                </div>

                                <div>
                                  <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5">
                                    Charge Logs &amp; Audit Trail ({h.logs?.length || 0})
                                  </div>
                                  {!h.logs?.length ? (
                                    <div className="text-xs text-slate-500 dark:text-slate-400">
                                      No log entries recorded for this charge yet.
                                    </div>
                                  ) : (
                                    <ul className="pay-log-timeline">
                                      {h.logs.map((lg) => (
                                        <li key={lg.log_id} className="pay-log-timeline__item">
                                          <span className="pay-log-timeline__dot" />
                                          <div className="min-w-0 flex-1">
                                            <div className="text-xs text-slate-800 dark:text-slate-200">{lg.description}</div>
                                            <div className="text-[11px] text-slate-400 dark:text-slate-500">{lg.date}</div>
                                          </div>
                                        </li>
                                      ))}
                                    </ul>
                                  )}
                                </div>
                              </div>
                            </td>
                          </tr>
                        )}
                      </React.Fragment>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>

          {/* Pending Registered Invoices (visible alongside Paid charge history) */}
          {data.pending_invoices && data.pending_invoices.length > 0 && (
            <div className="rounded-2xl border border-amber-200/80 dark:border-amber-800/60 bg-amber-50/50 dark:bg-amber-950/20 overflow-hidden">
              <div className="px-4 py-3 border-b border-amber-200/70 dark:border-amber-800/50 flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                  <span className="inline-flex items-center justify-center w-7 h-7 rounded-lg bg-amber-500/15 text-amber-600 dark:text-amber-300">
                    <Clock className="w-4 h-4" />
                  </span>
                  <div>
                    <div className="text-xs font-bold text-slate-900 dark:text-white flex items-center gap-2">
                      <span>Pending Registered Invoices</span>
                      <span className="cust-count-pill cust-count-pill--amber !py-0.5 !px-2 !text-[11px]">
                        {data.pending_invoices.length}
                      </span>
                    </div>
                    <div className="text-[11px] text-slate-500 dark:text-slate-400">
                      Registered unpaid invoices awaiting card/ACH charge settlement
                    </div>
                  </div>
                </div>
                <div className="text-xs font-bold text-amber-700 dark:text-amber-300 cust-num">
                  Total Open: {fmtMoney(data.summary.pending_invoices_amount ?? 0)}
                </div>
              </div>
              <div className="cust-table-scroll erp-scroll-thin">
                <table className="cust-table">
                  <thead>
                    <tr className="cust-col-row">
                      <th>Invoice Date</th>
                      <th>Invoice #</th>
                      <th>Due Date</th>
                      <th>Source</th>
                      <th className="cust-right">Total Amount</th>
                      <th className="cust-right">Balance Due</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.pending_invoices.map((inv) => (
                      <tr key={`pend-${inv.source}-${inv.invoice_no}`}>
                        <td className="whitespace-nowrap text-xs">{fmtDate(inv.invoice_date || '') || '—'}</td>
                        <td>
                          {inv.erp_invoice_id ? (
                            <a
                              href={`/erp?view=edit_invoice&invoice_id=${inv.erp_invoice_id}`}
                              className="cust-no-chip cust-mono hover:underline"
                            >
                              {inv.invoice_no}
                            </a>
                          ) : (
                            <span className="cust-no-chip cust-mono">{inv.invoice_no}</span>
                          )}
                        </td>
                        <td className="whitespace-nowrap text-xs">{fmtDate(inv.due_date || '') || '—'}</td>
                        <td className="text-xs font-medium text-slate-600 dark:text-slate-300">
                          {inv.source === 'erp' ? 'OneUp ERP' : 'Main Tracker'}
                        </td>
                        <td className="cust-right cust-num text-xs">{fmtMoney(inv.total_amount)}</td>
                        <td className="cust-right cust-num text-xs font-bold text-amber-700 dark:text-amber-300">
                          {fmtMoney(inv.balance_due)}
                        </td>
                        <td>
                          <StatusBadge status={inv.status || 'PENDING'} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          )}
        </>
      )}

      {showLogs && (
        <div className="space-y-3">
          {mode === 'logs_only' && (
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h3 className="text-sm font-bold text-slate-900 dark:text-white flex items-center gap-2">
                  <ShieldAlert className="w-4 h-4 text-indigo-500" />
                  <span>Detailed Vault &amp; Charge Audit Logs</span>
                  <span className="cust-tab__count">{filteredAuditLogs.length}</span>
                </h3>
                <p className="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                  Chronological trail of credential reveals, charge authorizations, email receipts, and status changes.
                </p>
              </div>
            </div>
          )}

          <div className="cust-toolbar !px-0 !py-1">
            <div className="cust-search">
              <Search aria-hidden="true" />
              <input
                type="text"
                value={logQ}
                onChange={(e) => setLogQ(e.target.value)}
                placeholder="Search actor, action, invoice #, details..."
                className="cust-input"
              />
            </div>
            <select
              value={logActionFilter}
              onChange={(e) => setLogActionFilter(e.target.value)}
              className="cust-select"
              aria-label="Filter by audit action"
            >
              <option value="All">All Actions</option>
              {logActionOptions.map((act) => (
                <option key={act} value={act}>
                  {act}
                </option>
              ))}
            </select>
            <select
              value={logStatusFilter}
              onChange={(e) => setLogStatusFilter(e.target.value)}
              className="cust-select"
              aria-label="Filter by audit status"
            >
              <option value="All">All Statuses</option>
              {logStatusOptions.map((st) => (
                <option key={st} value={st}>
                  {st}
                </option>
              ))}
            </select>
            {hasLogFilters && (
              <button
                type="button"
                onClick={() => {
                  setLogQ('');
                  setLogActionFilter('All');
                  setLogStatusFilter('All');
                }}
                className="cust-btn cust-btn--ghost cust-btn--sm"
              >
                <XCircle /> Clear
              </button>
            )}
          </div>

          <div className="pay-audit-list erp-scroll-thin">
            {loading ? (
              <div className="cust-empty-box">Loading audit logs...</div>
            ) : !filteredAuditLogs.length ? (
              <div className="cust-empty-box">No payment audit logs match the current filters.</div>
            ) : (
              filteredAuditLogs.map((al: ChargeAuditLog) => (
                <div key={al.id} className="pay-audit-item">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                      <span className="cust-no-chip">{al.action_type}</span>
                      {al.status && <StatusBadge status={al.status} />}
                      {al.card_last4 && <span className="cust-mono text-xs">•••• {al.card_last4}</span>}
                      {al.invoice_no && <span className="cust-no-chip cust-mono">{al.invoice_no}</span>}
                      {al.amount > 0 && <span className="cust-num text-xs font-bold">{fmtMoney(al.amount)}</span>}
                    </div>
                    <span className="text-[11px] text-slate-400 dark:text-slate-500 flex items-center gap-1">
                      <Clock className="w-3 h-3" /> {al.formatted_date || al.created_at}
                    </span>
                  </div>
                  <p className="text-xs text-slate-700 dark:text-slate-300 mt-1.5">{al.details || '—'}</p>
                  <div className="flex flex-wrap gap-3 text-[11px] text-slate-500 dark:text-slate-400 mt-1">
                    <span>
                      Actor: <strong>{al.actor_name || 'System'}</strong>
                      {al.actor_role ? ` (${al.actor_role})` : ''}
                    </span>
                    {al.auth_code && (
                      <span>
                        Auth: <span className="cust-mono">{al.auth_code}</span>
                      </span>
                    )}
                    {al.trans_number && (
                      <span>
                        Trans #: <span className="cust-mono">{al.trans_number}</span>
                      </span>
                    )}
                    {al.recipient_email && <span>Emailed: {al.recipient_email}</span>}
                    {al.ip_address && (
                      <span>
                        IP: <span className="cust-mono">{al.ip_address}</span>
                      </span>
                    )}
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      )}

      {/* Resend CC Receipt + Invoice Email Modal */}
      <Modal
        open={Boolean(emailModalRow)}
        onClose={() => !resendBusy && setEmailModalRow(null)}
        title={`Email CC Receipt & Invoice — ${emailModalRow?.inv_number || `#${emailModalRow?.proc_trackerid || ''}`}`}
        subtitle="Automatically attaches CC Charge Receipt PDF + Invoice PDF"
        icon={<Mail />}
        tone="indigo"
        size="sm"
        footer={
          <>
            <button type="button" onClick={() => setEmailModalRow(null)} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button type="submit" form="pay-resend-email-form" disabled={resendBusy} className="cust-btn cust-btn--primary">
              <Send /> {resendBusy ? 'Sending...' : 'Send Email'}
            </button>
          </>
        }
      >
        <form id="pay-resend-email-form" onSubmit={handleResendEmail} className="space-y-3">
          <div>
            <label className="cust-label" htmlFor="pay-resend-to">
              Pharmacy Registered Email <span className="cust-req">*</span>
            </label>
            <input
              id="pay-resend-to"
              type="email"
              required
              value={resendTo}
              onChange={(e) => setResendTo(e.target.value)}
              placeholder="billing@pharmacy.com"
              className="cust-input"
              autoFocus
            />
          </div>
          <div>
            <label className="cust-label" htmlFor="pay-resend-cc">
              CC Emails (optional, comma-separated)
            </label>
            <input
              id="pay-resend-cc"
              type="text"
              value={resendCc}
              onChange={(e) => setResendCc(e.target.value)}
              placeholder="accounting@mgpwholesale.com"
              className="cust-input"
            />
          </div>
        </form>
      </Modal>
    </div>
  );
};

export const ChargeHistoryModal: React.FC<{
  open: boolean;
  onClose: () => void;
  customerId: number;
  customerName: string;
  customerEmail?: string;
  payId?: number;
  last4?: string;
}> = ({ open, onClose, customerId, customerName, customerEmail, payId = 0, last4 = '' }) => {
  return (
    <Modal
      open={open}
      onClose={onClose}
      title={`Charge History & Logs — ${customerName}`}
      subtitle={last4 ? `Filtered to card/account •••• ${last4} & detailed audit trail` : 'All card charges, tracker logs & security audits'}
      icon={<History />}
      tone="indigo"
      size="xl"
      footer={
        <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
          Close
        </button>
      }
    >
      {open && (
        <ChargeHistoryPanel
          customerId={customerId}
          payId={payId}
          last4={last4}
          customerEmail={customerEmail}
          compact
        />
      )}
    </Modal>
  );
};
