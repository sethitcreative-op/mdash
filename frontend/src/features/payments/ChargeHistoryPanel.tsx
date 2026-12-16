import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  ChevronDown,
  ChevronRight,
  Clock,
  CreditCard,
  FileDown,
  History,
  Mail,
  Search,
  Send,
  ShieldAlert,
  XCircle,
} from 'lucide-react';
import { paymentService } from '../../services';
import { fmtDate, fmtMoney } from '../../lib/format';
import { useToast } from '../../context/ToastContext';
import { StatusBadge } from '../../components/StatusBadge';
import { Modal } from '../../components/Modal';
import { triggerPaymentGateLockEvent } from './PaymentSecurityGate';
import type { ChargeAuditLog, ChargeHistoryItem, ChargeHistoryResponse } from '../../types';

interface ChargeHistoryPanelProps {
  customerId: number;
  payId?: number;
  last4?: string;
  customerEmail?: string;
  compact?: boolean;
  initialSubTab?: 'charges' | 'logs';
}

export const ChargeHistoryPanel: React.FC<ChargeHistoryPanelProps> = ({
  customerId,
  payId = 0,
  last4 = '',
  customerEmail = '',
  compact = false,
  initialSubTab = 'charges',
}) => {
  const { notify } = useToast();
  const [subTab, setSubTab] = useState<'charges' | 'logs'>(initialSubTab);
  const [q, setQ] = useState('');
  const [status, setStatus] = useState('All');
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');
  const [logQ, setLogQ] = useState('');
  const [logActionFilter, setLogActionFilter] = useState('All');
  const [logStatusFilter, setLogStatusFilter] = useState('All');
  const [loading, setLoading] = useState(true);
  const [data, setData] = useState<ChargeHistoryResponse>({
    history: [],
    audit_logs: [],
    summary: {
      total_charged: 0,
      charge_count: 0,
      paid_count: 0,
      declined_count: 0,
      pending_count: 0,
      last_charge_date: null,
    },
  });
  const [expandedIds, setExpandedIds] = useState<Record<number, boolean>>({});
  const [emailModalRow, setEmailModalRow] = useState<ChargeHistoryItem | null>(null);
  const [resendTo, setResendTo] = useState('');
  const [resendCc, setResendCc] = useState('');
  const [resendBusy, setResendBusy] = useState(false);

  const loadHistory = useCallback(async () => {
    if (customerId <= 0 && payId <= 0) return;
    setLoading(true);
    try {
      const res = await paymentService.getChargeHistory(customerId, {
        pay_id: payId || undefined,
        last4: last4 || undefined,
        q: q.trim() || undefined,
        status: status !== 'All' ? status : undefined,
        start_date: startDate || undefined,
        end_date: endDate || undefined,
      });
      if (res?.success) {
        setData({
          history: res.history || [],
          audit_logs: res.audit_logs || [],
          summary: res.summary || {
            total_charged: 0,
            charge_count: 0,
            paid_count: 0,
            declined_count: 0,
            pending_count: 0,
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
  }, [customerId, payId, last4, q, status, startDate, endDate, notify]);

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

  const hasFilters = Boolean(q.trim() || status !== 'All' || startDate || endDate);
  const hasLogFilters = Boolean(logQ.trim() || logActionFilter !== 'All' || logStatusFilter !== 'All');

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

  return (
    <div className="space-y-4">
      {/* KPI Strip */}
      <div className={`grid grid-cols-2 ${compact ? 'sm:grid-cols-4' : 'lg:grid-cols-4'} gap-3`}>
        <div className="pay-mini-stat pay-mini-stat--teal">
          <div className="pay-mini-stat__label">Total Charged</div>
          <div className="pay-mini-stat__value">{fmtMoney(data.summary.total_charged)}</div>
        </div>
        <div className="pay-mini-stat pay-mini-stat--indigo">
          <div className="pay-mini-stat__label">Total Records</div>
          <div className="pay-mini-stat__value">{data.summary.charge_count}</div>
        </div>
        <div className="pay-mini-stat pay-mini-stat--emerald">
          <div className="pay-mini-stat__label">Paid / Settled</div>
          <div className="pay-mini-stat__value">{data.summary.paid_count}</div>
        </div>
        <div className="pay-mini-stat pay-mini-stat--amber">
          <div className="pay-mini-stat__label">Pending / Declined</div>
          <div className="pay-mini-stat__value">
            {data.summary.pending_count} / {data.summary.declined_count}
          </div>
        </div>
      </div>

      {/* Sub-tabs & Filter Bar */}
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

        {hasFilters && (
          <button
            type="button"
            onClick={() => {
              setQ('');
              setStatus('All');
              setStartDate('');
              setEndDate('');
            }}
            className="cust-btn cust-btn--ghost cust-btn--sm"
          >
            <XCircle /> Clear filters
          </button>
        )}
      </div>

      {subTab === 'charges' && (
        <>
          <div className="cust-toolbar !px-0 !py-1">
            <div className="cust-search">
              <Search aria-hidden="true" />
              <input
                type="text"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder="Search invoice #, auth code, trans #, notes..."
                className="cust-input"
              />
            </div>
            <select value={status} onChange={(e) => setStatus(e.target.value)} className="cust-select">
              <option value="All">All Statuses</option>
              <option value="PAID">PAID</option>
              <option value="PAID IN ONE UP">PAID IN ONE UP</option>
              <option value="PENDING">PENDING</option>
              <option value="DECLINED">DECLINED</option>
              <option value="CANCELLED">CANCELLED</option>
            </select>
            <input
              type="date"
              value={startDate}
              onChange={(e) => setStartDate(e.target.value)}
              className="cust-input"
              style={{ width: 'auto' }}
              aria-label="Start date"
            />
            <input
              type="date"
              value={endDate}
              onChange={(e) => setEndDate(e.target.value)}
              className="cust-input"
              style={{ width: 'auto' }}
              aria-label="End date"
            />
          </div>

          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th style={{ width: 32 }}></th>
                  <th>Date</th>
                  <th>Card</th>
                  <th>Invoice #</th>
                  <th>Auth / Trans #</th>
                  <th>Authorized / By</th>
                  <th className="cust-right">Amount</th>
                  <th>Status</th>
                  <th className="cust-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  <tr>
                    <td colSpan={9} className="cust-empty-cell">
                      <div className="cust-empty-box">Loading charge history...</div>
                    </td>
                  </tr>
                ) : !data.history.length ? (
                  <tr>
                    <td colSpan={9} className="cust-empty-cell">
                      <div className="cust-empty-box">No card charge history found.</div>
                    </td>
                  </tr>
                ) : (
                  data.history.map((h) => {
                    const isOpen = Boolean(expandedIds[h.proc_trackerid]);
                    return (
                      <React.Fragment key={h.proc_trackerid}>
                        <tr>
                          <td>
                            <button
                              type="button"
                              onClick={() => toggleExpand(h.proc_trackerid)}
                              className="cust-icon-btn"
                              title="Toggle charge logs"
                              aria-label="Toggle charge logs"
                            >
                              {isOpen ? <ChevronDown /> : <ChevronRight />}
                            </button>
                          </td>
                          <td className="whitespace-nowrap">{fmtDate(h.date || '')}</td>
                          <td>
                            {h.ccdigit ? (
                              <span className="cust-no-chip cust-mono">•••• {h.ccdigit}</span>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                          <td>
                            {h.inv_number ? (
                              <span className="cust-no-chip cust-mono">{h.inv_number}</span>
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
                              <div>{h.charged_by_name || h.authorization_form || '—'}</div>
                              {h.receipt_emailed_to && (
                                <div className="text-[11px] text-emerald-600 dark:text-emerald-400 truncate max-w-[160px]" title={`Emailed to ${h.receipt_emailed_to}`}>
                                  Emailed: {h.receipt_emailed_to}
                                </div>
                              )}
                            </div>
                          </td>
                          <td className="cust-right cust-num font-semibold">{fmtMoney(h.processed_amount)}</td>
                          <td>
                            <StatusBadge status={h.status || 'PENDING'} />
                            {h.revert_reason && (
                              <div className="text-[11px] text-rose-600 dark:text-rose-400 mt-0.5">
                                Reverted: {h.revert_reason}
                              </div>
                            )}
                          </td>
                          <td className="cust-right">
                            <div className="cust-row-actions">
                              <button
                                type="button"
                                onClick={() => toggleExpand(h.proc_trackerid)}
                                className="cust-icon-btn"
                                title={`Logs (${h.logs?.length || 0})`}
                              >
                                <History />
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
                              <div className="pay-log-expand-box">
                                <div className="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs mb-3">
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
                                {h.transaction && (
                                  <div className="pay-log-tx-pill mb-2.5">
                                    Linked Transaction #{h.transaction.trans_no} · Status: <strong>{h.transaction.trans_status}</strong> · User: {h.transaction.trans_user}
                                  </div>
                                )}
                                <div className="text-[11px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 mb-1.5">
                                  Process &amp; Charge Modification Logs ({h.logs?.length || 0})
                                </div>
                                {!h.logs?.length ? (
                                  <div className="text-xs text-slate-500 dark:text-slate-400">No log entries recorded for this charge yet.</div>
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
        </>
      )}

      {subTab === 'logs' && (
        <div className="space-y-3">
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
                    <span>Actor: <strong>{al.actor_name || 'System'}</strong>{al.actor_role ? ` (${al.actor_role})` : ''}</span>
                    {al.auth_code && <span>Auth: <span className="cust-mono">{al.auth_code}</span></span>}
                    {al.trans_number && <span>Trans #: <span className="cust-mono">{al.trans_number}</span></span>}
                    {al.recipient_email && <span>Emailed: {al.recipient_email}</span>}
                    {al.ip_address && <span>IP: <span className="cust-mono">{al.ip_address}</span></span>}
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
