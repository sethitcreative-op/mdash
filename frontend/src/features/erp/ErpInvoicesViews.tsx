import React from 'react';
import { Link } from 'react-router-dom';
import {
  AlertTriangle,
  CheckCircle2,
  ClipboardList,
  Eye,
  FileDown,
  FileSpreadsheet,
  FileText,
  PackageCheck,
  Pencil,
  PieChart,
  RefreshCw,
  RotateCcw,
  Search,
  ShieldCheck,
  Truck,
  Wallet,
  X,
  XCircle,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtMoney } from '../../lib/format';
import { DELIVERY_STATUS_OPTIONS, withLegacySelectOption } from '../../lib/trackerOptions';
import { useToast } from '../../context/ToastContext';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import type { CustomerRow, ErpDocKind, ErpLineItem, SoCreditPlan } from '../../types';
import { round2 } from './ErpCreditPlanSelector';
import { ErpLineItemsEditor } from './ErpLineItemsEditor';
import {
  ERP_PAGE_SIZE,
  avatarToneClass,
  computeTotals,
  getInitials,
  isUploadedLegacyUrl,
  paginateItems,
} from './erpHelpers';

export interface InvoiceDetailMeta {
  amountPaid: number;
  creditApplied: number;
  balanceDue: number;
  paymentMethod: string;
  cancellationReason: string;
  cancelRequestStatus: string;
  creditApplications: any[];
  availableStoreCredits: any[];
}

interface ErpInvoicesListViewProps {
  invData: { buckets: any; rows: any[] };
  invBucket: 'all' | 'draft' | 'unpaid' | 'paid' | 'cancelled';
  invQ: string;
  invPage: number;
  isAgent: boolean;
  canConvert: boolean;
  canVerifyPaid: boolean;
  highlightInvoiceId?: number;
  highlightInvoiceNo?: string;
  onClearHighlight?: () => void;
  onInvBucketChange: (b: 'all' | 'draft' | 'unpaid' | 'paid' | 'cancelled') => void;
  onInvQChange: (val: string) => void;
  onInvPageChange: (page: number) => void;
  onOpenConvertSo: () => void;
  onOpenVerifyPaid: (row: any, balDue: number) => void;
  onOpenInvoiceDetail: (invoiceId: number) => void;
  onViewPdf: (docType: ErpDocKind, docId: number) => void;
  selectedIds?: number[];
  onToggleSelect?: (invoiceId: number) => void;
  onToggleSelectAllPage?: (pageIds: number[], checked: boolean) => void;
  onClearSelection?: () => void;
  onOpenBulkStatus?: (target: 'Paid' | 'Cancelled', ids: number[]) => void;
}

export const ErpInvoicesListView: React.FC<ErpInvoicesListViewProps> = ({
  invData,
  invBucket,
  invQ,
  invPage,
  isAgent,
  canConvert,
  canVerifyPaid,
  highlightInvoiceId = 0,
  highlightInvoiceNo = '',
  onClearHighlight,
  onInvBucketChange,
  onInvQChange,
  onInvPageChange,
  onOpenConvertSo,
  onOpenVerifyPaid,
  onOpenInvoiceDetail,
  onViewPdf,
  selectedIds = [],
  onToggleSelect,
  onToggleSelectAllPage,
  onClearSelection,
  onOpenBulkStatus,
}) => {
  const invRows = invData.rows || [];
  const invPaged = paginateItems(invRows, invPage);
  const showBulkSelect = canVerifyPaid && Boolean(onOpenBulkStatus);
  const selectedSet = new Set(selectedIds);
  const pageIds = invPaged.pageItems.map((r) => Number(r.invoice_id));
  const allPageSelected = pageIds.length > 0 && pageIds.every((id) => selectedSet.has(id));
  const normInv = (val: unknown) => String(val ?? '').trim().replace(/^#/, '').toUpperCase();
  const targetInvNo = normInv(highlightInvoiceNo);
  const hasHighlight = highlightInvoiceId > 0 || targetInvNo !== '';

  const bucketTiles: {
    key: 'all' | 'draft' | 'unpaid' | 'paid' | 'cancelled';
    label: string;
    tone: string;
    icon: React.ReactNode;
  }[] = [
    { key: 'all', label: 'All', tone: 'cust-stat--violet', icon: <PieChart /> },
    ...(!isAgent
      ? [{ key: 'draft' as const, label: 'Draft', tone: 'cust-stat--blue', icon: <FileSpreadsheet /> }]
      : []),
    { key: 'unpaid', label: 'Unpaid', tone: 'cust-stat--amber', icon: <AlertTriangle /> },
    { key: 'paid', label: 'Paid', tone: 'cust-stat--teal', icon: <CheckCircle2 /> },
    { key: 'cancelled', label: 'Cancelled', tone: 'cust-stat--rose', icon: <X /> },
  ];

  return (
    <div className="erp-hub-stack">
      <div className="erp-bucket-grid">
        {bucketTiles.map((item) => {
          const b = invData.buckets?.[item.key] || { count: 0, total: 0 };
          const active = invBucket === item.key;
          return (
            <button
              key={item.key}
              type="button"
              onClick={() => {
                onInvBucketChange(item.key);
                onInvPageChange(1);
              }}
              className={`cust-stat ${item.tone} erp-bucket-btn ${active ? 'erp-bucket-btn--active' : ''}`}
            >
              <span className="cust-stat__icon">{item.icon}</span>
              <div className="min-w-0">
                <div className="cust-stat__label erp-bucket-head">
                  <span>{item.label}</span>
                  <span className="erp-bucket-count">{b.count}</span>
                </div>
                <div className="cust-stat__value">{fmtMoney(b.total)}</div>
              </div>
            </button>
          );
        })}
      </div>

      <section className="cust-card">
        <div className="cust-card-head">
          <div className="cust-card-head__left">
            <span className="cust-card-icon cust-card-icon--pink">
              <PieChart />
            </span>
            <div>
              <h2 className="cust-card-title">Invoices</h2>
              <p className="cust-card-sub">
                {isAgent
                  ? 'Verified customer invoices (read-only view & PDF download)'
                  : 'Sales order & Main Tracker invoices, line-item editing & billing status ledger'}
              </p>
            </div>
            <span className="cust-count-pill">{invRows.length} invoices</span>
            {hasHighlight && (
              <span className="cust-notif-focus-pill">
                <span>Highlighted: {highlightInvoiceNo || `Invoice #${highlightInvoiceId}`}</span>
                {onClearHighlight && (
                  <button type="button" onClick={onClearHighlight} aria-label="Clear highlight" title="Clear highlight">
                    <X className="w-3 h-3" />
                  </button>
                )}
              </span>
            )}
          </div>
          <div className="cust-card-head__right">
            {showBulkSelect && (
              <button
                type="button"
                onClick={() => onOpenBulkStatus?.('Paid', selectedIds)}
                className="cust-btn cust-btn--secondary"
                title="Bulk mark invoices Paid or Cancelled (also supports pasting invoice #s)"
              >
                <ClipboardList /> Bulk Update Status
              </button>
            )}
            {canConvert && (
              <button type="button" onClick={onOpenConvertSo} className="cust-btn cust-btn--primary">
                <RefreshCw /> Convert Sales Orders to Invoices
              </button>
            )}
          </div>
        </div>

        <div className="cust-toolbar">
          <div className="cust-search">
            <Search />
            <input
              type="text"
              placeholder="Search Invoices, Customer, SO#, Tracking #..."
              value={invQ}
              onChange={(e) => {
                onInvQChange(e.target.value);
                onInvPageChange(1);
              }}
              className="cust-input"
            />
          </div>
          {showBulkSelect && selectedIds.length > 0 ? (
            <div className="flex flex-wrap items-center gap-2">
              <span className="cust-count-pill">{selectedIds.length} selected</span>
              <button
                type="button"
                onClick={() => onOpenBulkStatus?.('Paid', selectedIds)}
                className="cust-btn cust-btn--teal"
              >
                <CheckCircle2 /> Mark Paid
              </button>
              <button
                type="button"
                onClick={() => onOpenBulkStatus?.('Cancelled', selectedIds)}
                className="cust-btn cust-btn--danger"
              >
                <XCircle /> Cancel Selected
              </button>
              <button
                type="button"
                onClick={() => onClearSelection?.()}
                className="cust-btn cust-btn--secondary"
              >
                Clear
              </button>
            </div>
          ) : (
            <span className="cust-count-pill cust-count-pill--amber">
              Filter: {invBucket.charAt(0).toUpperCase() + invBucket.slice(1)}
            </span>
          )}
        </div>

        <div className="cust-table-scroll">
          <table className="cust-table">
            <thead>
              <tr className="cust-col-row">
                {showBulkSelect && (
                  <th className="w-10">
                    <input
                      type="checkbox"
                      checked={allPageSelected}
                      disabled={pageIds.length === 0}
                      onChange={(e) => onToggleSelectAllPage?.(pageIds, e.target.checked)}
                      aria-label="Select all invoices on this page"
                    />
                  </th>
                )}
                <th>Invoice #</th>
                <th>Customer</th>
                <th>Source SO</th>
                <th>Date</th>
                <th>Due Date</th>
                <th className="cust-right">Total</th>
                <th className="cust-right">Paid / Credit</th>
                <th className="cust-right">Balance Due</th>
                <th>Status</th>
                <th>Verified</th>
                <th className="cust-right">Actions</th>
              </tr>
            </thead>
            <tbody>
              {!invPaged.pageItems.length ? (
                <tr>
                  <td colSpan={showBulkSelect ? 12 : 11} className="cust-empty-cell">
                    <div className="cust-empty-box">No matching invoices found.</div>
                  </td>
                </tr>
              ) : (
                invPaged.pageItems.map((r, idx) => {
                  const rowVerified = Number(r.is_verified ?? 1) === 1 && r.status !== 'Draft';
                  const settled = Number(r.amount_paid || 0) + Number(r.credit_applied || 0);
                  const balDue =
                    r.balance_due != null
                      ? Number(r.balance_due)
                      : r.status === 'Paid' || r.status === 'Cancelled'
                        ? 0
                        : Number(r.total_amount || 0);
                  const canEditRow = canConvert && (canVerifyPaid || r.status !== 'Paid');
                  const isHighlighted =
                    (highlightInvoiceId > 0 && Number(r.invoice_id) === highlightInvoiceId) ||
                    (targetInvNo !== '' && normInv(r.invoice_no) === targetInvNo);
                  return (
                    <tr
                      key={r.invoice_id}
                      data-notif-row-id={`inv-${r.invoice_id}`}
                      className={isHighlighted ? 'cust-row--notif-highlight' : undefined}
                    >
                      {showBulkSelect && (
                        <td>
                          <input
                            type="checkbox"
                            checked={selectedSet.has(Number(r.invoice_id))}
                            onChange={() => onToggleSelect?.(Number(r.invoice_id))}
                            aria-label={`Select invoice ${r.invoice_no || r.invoice_id}`}
                          />
                        </td>
                      )}
                      <td>
                        <span className="cust-no-chip">{r.invoice_no}</span>
                      </td>
                      <td>
                        <div className="cust-pharm-cell">
                          <span className={`cust-avatar ${avatarToneClass(r.customer_name || idx)}`}>
                            {getInitials(r.customer_name)}
                          </span>
                          <span className="cust-pharm-name">{r.customer_name}</span>
                        </div>
                      </td>
                      <td>
                        {r.source_so_code ? (
                          <span className="cust-no-chip">{r.source_so_code}</span>
                        ) : Number(r.tracker_id || 0) > 0 ? (
                          <span className="cust-status-pill cust-status-pill--info">Tracker</span>
                        ) : (
                          <span className="cust-status-pill cust-status-pill--unset">Direct</span>
                        )}
                      </td>
                      <td>
                        <span className="cust-plain">{r.invoice_date || '—'}</span>
                      </td>
                      <td>
                        <span className="cust-plain">{r.due_date || '—'}</span>
                      </td>
                      <td className="cust-right cust-num">
                        <div>{fmtMoney(r.total_amount)}</div>
                        {r.credit_choice === 'use' && Number(r.planned_credit_amount || 0) > 0.004 && (
                          <div className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                            Planned CM: -{fmtMoney(r.planned_credit_amount)}
                          </div>
                        )}
                        {r.credit_choice === 'none' && r.status !== 'Converted' && r.status !== 'Cancelled' && (
                          <div className="text-[11px] text-slate-500 dark:text-slate-400">Save CM for later</div>
                        )}
                      </td>
                      <td className="cust-right cust-num text-emerald-700 dark:text-emerald-300">
                        {settled > 0.004 ? fmtMoney(settled) : '—'}
                      </td>
                      <td className="cust-right cust-num font-semibold">{fmtMoney(balDue)}</td>
                      <td>
                        <StatusBadge status={r.status} />
                        {r.status === 'Paid' && r.payment_verified_by_name && (
                          <div
                            className="cust-sub text-emerald-700 dark:text-emerald-300 truncate max-w-[170px]"
                            title={`Verified by ${r.payment_verified_by_name}${r.payment_verified_at ? ' on ' + r.payment_verified_at : ''}`}
                          >
                            Verified: {r.payment_verified_by_name}
                          </div>
                        )}
                        {r.cancellation_reason && (
                          <div
                            className="cust-sub text-rose-600 dark:text-rose-400 truncate max-w-[160px]"
                            title={r.cancellation_reason}
                          >
                            {r.cancellation_reason}
                          </div>
                        )}
                        {(r.delivery_status || r.tracking_number) && (
                          <div
                            className="cust-sub text-slate-600 dark:text-slate-300 truncate max-w-[180px]"
                            title={`${r.delivery_status || ''}${r.tracking_number ? ` · Tracking: ${r.tracking_number}` : ''}`}
                          >
                            {r.delivery_status || 'Shipping'}
                            {r.tracking_number ? ` · ${r.tracking_number}` : ''}
                          </div>
                        )}
                      </td>
                      <td>
                        {rowVerified ? (
                          <StatusBadge status="Verified" />
                        ) : (
                          <span className="cust-status-pill cust-status-pill--unset">Unverified</span>
                        )}
                      </td>
                      <td className="cust-right">
                        <div className="cust-row-actions">
                          {canVerifyPaid && r.status === 'Unpaid' && (
                            <button
                              type="button"
                              onClick={() => onOpenVerifyPaid(r, balDue)}
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="Verify Payment as Paid (Accounting/Admin)"
                              aria-label={`Verify ${r.invoice_no || ''} Paid`}
                            >
                              <CheckCircle2 />
                            </button>
                          )}
                          <button
                            type="button"
                            onClick={() => onOpenInvoiceDetail(r.invoice_id)}
                            className="cust-icon-btn"
                            title={canEditRow ? 'Edit Invoice' : 'View Invoice'}
                            aria-label={canEditRow ? 'Edit' : 'View'}
                          >
                            {canEditRow ? <Pencil /> : <Eye />}
                          </button>
                          {Number(r.tracker_id || 0) > 0 && (
                            <Link
                              to={r.tracker_url || `/trackers?tab=all&q=${encodeURIComponent(r.invoice_no || '')}`}
                              className="cust-icon-btn"
                              title="View in Main Tracker"
                              aria-label={`View ${r.invoice_no || ''} in Main Tracker`}
                            >
                              <Truck />
                            </Link>
                          )}
                          {isUploadedLegacyUrl(r.view_url) ? (
                            <a
                              href={r.view_url}
                              target="_blank"
                              rel="noreferrer"
                              className="cust-icon-btn"
                              title="View Invoice PDF"
                              aria-label="View Invoice PDF"
                            >
                              <FileText />
                            </a>
                          ) : (
                            <button
                              type="button"
                              onClick={() => onViewPdf('inv', r.invoice_id)}
                              className="cust-icon-btn"
                              title="View Invoice PDF"
                              aria-label="View Invoice PDF"
                            >
                              <FileText />
                            </button>
                          )}
                          <a
                            href={r.download_url || erpService.documentPdfUrl('inv', r.invoice_id, true)}
                            download
                            className="cust-icon-btn cust-icon-btn--teal"
                            title="Download Invoice PDF"
                            aria-label="Download Invoice PDF"
                          >
                            <FileDown />
                          </a>
                        </div>
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
        <Pagination page={invPaged.safePage} limit={ERP_PAGE_SIZE} total={invRows.length} onPageChange={onInvPageChange} />
      </section>
    </div>
  );
};

interface ErpInvoiceEditorViewProps {
  customers: CustomerRow[];
  canConvert: boolean;
  canVerifyPaid: boolean;
  busyAction: boolean;
  invId: number;
  invNo: string;
  invCustomerId: number | '';
  invSourceSoCode: string;
  invDate: string;
  invDueDate: string;
  invTerms: string;
  invStatus: string;
  invOriginalStatus: string;
  invIsVerified: boolean;
  invDiscRate: number;
  invDocNote: string;
  invDeliveryStatus: string;
  invTrackingNumber: string;
  invTrackingBusy?: boolean;
  invItems: ErpLineItem[];
  invVerifiedByName: string;
  invVerifiedAt: string;
  invPaymentVerifiedByName: string;
  invPaymentVerifiedAt: string;
  invTrackerId: number;
  invTrackerUrl: string;
  invViewUrl: string;
  invDownloadUrl: string;
  invDetailMeta: InvoiceDetailMeta;
  onCustomerChange: (cid: number | '') => void;
  onPopulateCustomerDefaults: (cid: number) => void;
  onTermsChange: (val: string) => void;
  onDateChange: (val: string) => void;
  onDueDateChange: (val: string) => void;
  onStatusChange: (val: string) => void;
  onIsVerifiedChange: (val: boolean) => void;
  onDiscRateChange: (val: number) => void;
  onDocNoteChange: (val: string) => void;
  onDeliveryStatusChange: (val: string) => void;
  onTrackingNumberChange: (val: string) => void;
  onSaveTracking: () => void;
  onItemsChange: (items: ErpLineItem[]) => void;
  onViewPdf: (docId: number) => void;
  onBackToList: () => void;
  onOpenVerifyPaid: (balDue: number) => void;
  onOpenCancelInvoice: () => void;
  onSaveInvoice: () => void;
  onOpenApplyCredit: (plan: SoCreditPlan, notes: string) => void;
  onOpenReverseCreditApp: (app: any) => void;
  onOpenProductPicker: () => void;
}

export const ErpInvoiceEditorView: React.FC<ErpInvoiceEditorViewProps> = ({
  customers,
  canConvert,
  canVerifyPaid,
  busyAction,
  invId,
  invNo,
  invCustomerId,
  invSourceSoCode,
  invDate,
  invDueDate,
  invTerms,
  invStatus,
  invOriginalStatus,
  invIsVerified,
  invDiscRate,
  invDocNote,
  invDeliveryStatus,
  invTrackingNumber,
  invTrackingBusy = false,
  invItems,
  invVerifiedByName,
  invVerifiedAt,
  invPaymentVerifiedByName,
  invPaymentVerifiedAt,
  invTrackerId,
  invTrackerUrl,
  invViewUrl,
  invDownloadUrl,
  invDetailMeta,
  onCustomerChange,
  onPopulateCustomerDefaults,
  onTermsChange,
  onDateChange,
  onDueDateChange,
  onStatusChange,
  onIsVerifiedChange,
  onDiscRateChange,
  onDocNoteChange,
  onDeliveryStatusChange,
  onTrackingNumberChange,
  onSaveTracking,
  onItemsChange,
  onViewPdf,
  onBackToList,
  onOpenVerifyPaid,
  onOpenCancelInvoice,
  onSaveInvoice,
  onOpenApplyCredit,
  onOpenReverseCreditApp,
  onOpenProductPicker,
}) => {
  const { notify } = useToast();
  const invTotals = computeTotals(invItems, invDiscRate);
  const invPaymentLocked = !canVerifyPaid && invOriginalStatus === 'Paid';
  const invReadOnly = !canConvert || invPaymentLocked;
  const computedBalDue = Math.max(
    0,
    round2(invTotals.total - invDetailMeta.amountPaid - invDetailMeta.creditApplied)
  );

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--pink">
            <PieChart />
          </span>
          <div>
            <h2 className="cust-card-title">{invReadOnly ? `Invoice ${invNo}` : `Edit Invoice ${invNo}`}</h2>
            <p className="cust-card-sub">
              {invPaymentLocked
                ? 'Paid invoices are locked — only Accounting and Admin can modify or revert payment status'
                : invReadOnly
                  ? 'Verified invoice line items, billing terms & payment details (read-only)'
                  : 'Update invoice dates, line items, discounts & billing status'}
            </p>
          </div>
          <span className="cust-no-chip">{invNo}</span>
          <StatusBadge status={invStatus} />
          {invSourceSoCode && <span className="cust-no-chip">SO: {invSourceSoCode}</span>}
        </div>
        <div className="cust-card-head__right">
          {invTrackerId > 0 && (
            <Link
              to={invTrackerUrl || `/trackers?tab=all&q=${encodeURIComponent(invNo)}`}
              className="cust-btn cust-btn--secondary"
            >
              <Truck /> View in Tracker
            </Link>
          )}
          {invId > 0 && (
            <>
              {isUploadedLegacyUrl(invViewUrl) ? (
                <a href={invViewUrl} target="_blank" rel="noreferrer" className="cust-btn cust-btn--secondary">
                  <FileText /> View PDF
                </a>
              ) : (
                <button type="button" onClick={() => onViewPdf(invId)} className="cust-btn cust-btn--secondary">
                  <FileText /> View PDF
                </button>
              )}
              <a
                href={invDownloadUrl || erpService.documentPdfUrl('inv', invId, true)}
                download
                className="cust-btn cust-btn--export"
              >
                <FileDown /> Download PDF
              </a>
            </>
          )}
          <button type="button" onClick={onBackToList} className="cust-btn cust-btn--secondary">
            {invReadOnly ? 'Back to Invoices' : 'Cancel'}
          </button>
          {!invReadOnly && (
            <>
              {canVerifyPaid && invId > 0 && invOriginalStatus === 'Unpaid' && (
                <button
                  type="button"
                  disabled={busyAction}
                  onClick={() => onOpenVerifyPaid(computedBalDue)}
                  className="cust-btn cust-btn--teal"
                >
                  <CheckCircle2 /> Verify Paid
                </button>
              )}
              {invId > 0 &&
                invStatus === 'Unpaid' &&
                Number(invDetailMeta.amountPaid || 0) <= 0.004 &&
                Number(invDetailMeta.creditApplied || 0) <= 0.004 && (
                  <button type="button" onClick={onOpenCancelInvoice} className="cust-btn cust-btn--danger">
                    <XCircle /> Cancel Invoice
                  </button>
                )}
              <button
                type="button"
                disabled={busyAction}
                onClick={onSaveInvoice}
                className="cust-btn cust-btn--primary"
              >
                {busyAction ? 'Saving...' : 'Save Invoice'}
              </button>
            </>
          )}
        </div>
      </div>

      <div className="cust-card-body erp-editor-stack">
        {(invReadOnly ||
          invVerifiedByName ||
          invPaymentVerifiedByName ||
          invSourceSoCode ||
          invDetailMeta.cancellationReason) && (
          <div className="cust-info-banner">
            <ShieldCheck className="w-4 h-4 shrink-0" />
            <div className="text-sm">
              {invSourceSoCode && (
                <span>
                  Converted from Sales Order <strong>{invSourceSoCode}</strong>.{' '}
                </span>
              )}
              {invVerifiedByName && (
                <span>
                  Verified by {invVerifiedByName}
                  {invVerifiedAt ? ` on ${invVerifiedAt}` : ''}.{' '}
                </span>
              )}
              {invPaymentVerifiedByName && (
                <span className="font-semibold text-emerald-700 dark:text-emerald-300">
                  Payment verified Paid by {invPaymentVerifiedByName}
                  {invPaymentVerifiedAt ? ` on ${invPaymentVerifiedAt}` : ''}.{' '}
                </span>
              )}
              {invDetailMeta.cancellationReason && (
                <span className="text-rose-700 dark:text-rose-300 font-semibold">
                  Cancellation Reason: {invDetailMeta.cancellationReason}.{' '}
                </span>
              )}
              {invPaymentLocked ? (
                <span>Paid invoices can only be modified or reverted by Accounting or Admin.</span>
              ) : (
                !canConvert && <span>Invoices are read-only for Sales Agents.</span>
              )}
            </div>
          </div>
        )}

        {!invReadOnly &&
          invId > 0 &&
          invStatus === 'Unpaid' &&
          invDetailMeta.availableStoreCredits.length > 0 &&
          invDetailMeta.balanceDue > 0.004 && (
            <div className="cust-warning-banner">
              <Wallet className="w-4 h-4 shrink-0 mt-0.5" />
              <div className="flex flex-wrap items-center justify-between gap-2 w-full text-sm">
                <span>
                  This pharmacy has{' '}
                  <strong>
                    {fmtMoney(
                      invDetailMeta.availableStoreCredits.reduce(
                        (s: number, cm: any) => s + Number(cm.remaining_credit || 0),
                        0
                      )
                    )}{' '}
                    Available Store Credit
                  </strong>{' '}
                  across {invDetailMeta.availableStoreCredits.length} Credit Memo(s)!
                </span>
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    onClick={() => {
                      const totalAvail = invDetailMeta.availableStoreCredits.reduce(
                        (s: number, cm: any) => s + Number(cm.remaining_credit || 0),
                        0
                      );
                      const defAmt = round2(Math.min(totalAvail, computedBalDue));
                      onOpenApplyCredit(
                        {
                          mode: 'use',
                          allocation: 'auto',
                          requested_amount: defAmt,
                          items: [],
                        },
                        `Applied to ${invNo}`
                      );
                    }}
                    className="cust-btn cust-btn--primary cust-btn--sm"
                  >
                    <Wallet />
                    <span>Apply Store Credit (Combine / Custom)</span>
                  </button>
                  {invDetailMeta.availableStoreCredits.map((cm: any) => (
                    <button
                      key={cm.creditmemo_id}
                      type="button"
                      onClick={() => {
                        const defAmt = round2(Math.min(Number(cm.remaining_credit || 0), computedBalDue));
                        onOpenApplyCredit(
                          {
                            mode: 'use',
                            allocation: 'manual',
                            requested_amount: defAmt,
                            items: [
                              {
                                creditmemo_id: Number(cm.creditmemo_id),
                                credit_no: String(cm.credit_no || `CM-${cm.creditmemo_id}`),
                                amount: defAmt,
                              },
                            ],
                          },
                          `Applied to ${invNo}`
                        );
                      }}
                      className="cust-btn cust-btn--secondary cust-btn--sm"
                    >
                      Apply {cm.credit_no} ({fmtMoney(cm.remaining_credit)})
                    </button>
                  ))}
                </div>
              </div>
            </div>
          )}

        <div className="erp-editor-grid">
          <div className="cust-info-card">
            <div className="cust-info-card__label">Customer &amp; Billing Terms</div>
            <div className="erp-field-stack">
              <div>
                <label className="cust-label">
                  Customer <span className="cust-req">*</span>
                </label>
                <select
                  disabled={invReadOnly}
                  value={invCustomerId}
                  onChange={(e) => {
                    const cid = Number(e.target.value);
                    onCustomerChange(cid || '');
                    if (cid) onPopulateCustomerDefaults(cid);
                  }}
                  className="cust-select erp-select-full"
                >
                  <option value="">-- Select Customer --</option>
                  {customers.map((c) => (
                    <option key={c.customer_id} value={c.customer_id}>
                      {c.display_label || `${c.customer_name} (${c.customer_no})`}
                    </option>
                  ))}
                </select>
              </div>
              <div>
                <label className="cust-label">Payment Terms</label>
                <input
                  disabled={invReadOnly}
                  type="text"
                  value={invTerms}
                  onChange={(e) => onTermsChange(e.target.value)}
                  className="cust-input"
                />
              </div>
            </div>
          </div>

          <div className="cust-info-card">
            <div className="cust-info-card__label">Dates, Status &amp; Visibility</div>
            <div className="erp-field-stack">
              <div className="erp-field-row2">
                <div>
                  <label className="cust-label">Invoice Date</label>
                  <input
                    disabled={invReadOnly}
                    type="date"
                    value={invDate}
                    onChange={(e) => onDateChange(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label">Due Date</label>
                  <input
                    disabled={invReadOnly}
                    type="date"
                    value={invDueDate}
                    onChange={(e) => onDueDateChange(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
              <div className="erp-field-row2">
                <div>
                  <label className="cust-label">Status</label>
                  <select
                    disabled={invReadOnly}
                    value={invStatus}
                    onChange={(e) => {
                      const next = e.target.value;
                      if (next === 'Paid' && !canVerifyPaid) {
                        notify('Only Accounting and Admin can mark or verify an invoice as Paid.', 'warning');
                        return;
                      }
                      onStatusChange(next);
                      if (next === 'Draft') onIsVerifiedChange(false);
                    }}
                    className="cust-select erp-select-full"
                  >
                    <option value="Draft">Draft</option>
                    <option value="Unpaid">Unpaid</option>
                    {(canVerifyPaid || invStatus === 'Paid') && (
                      <option value="Paid" disabled={!canVerifyPaid}>
                        Paid
                      </option>
                    )}
                    <option value="Cancelled">Cancelled</option>
                  </select>
                  {!canVerifyPaid && !invReadOnly && (
                    <div className="cust-sub mt-1">Only Accounting &amp; Admin can mark or verify Paid.</div>
                  )}
                </div>
                <div>
                  <label className="cust-label">Verified for Agents</label>
                  <label className="cust-btn cust-btn--secondary erp-select-full justify-start cursor-pointer">
                    <input
                      type="checkbox"
                      disabled={invReadOnly || invStatus === 'Draft'}
                      checked={invStatus !== 'Draft' && invIsVerified}
                      onChange={(e) => onIsVerifiedChange(e.target.checked)}
                    />
                    <span>{invStatus !== 'Draft' && invIsVerified ? 'Verified & Visible' : 'Unverified / Hidden'}</span>
                  </label>
                </div>
              </div>
            </div>
          </div>
        </div>

        <ErpLineItemsEditor
          items={invItems}
          onChange={onItemsChange}
          readOnly={invReadOnly}
          onOpenPicker={onOpenProductPicker}
        />

        <div className="erp-editor-grid">
          <div className="cust-info-card erp-field-stack">
            <div>
              <label className="cust-label">Document Note</label>
              <textarea
                disabled={invReadOnly}
                rows={2}
                value={invDocNote}
                onChange={(e) => onDocNoteChange(e.target.value)}
                className="cust-input erp-textarea"
              />
            </div>

            {invId > 0 && invStatus !== 'Draft' && invOriginalStatus !== 'Draft' ? (
              <div className="pt-2 border-t border-slate-200/80 dark:border-slate-700/80 space-y-2.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="cust-info-card__label !mb-0 flex items-center gap-1.5">
                    <Truck className="w-3.5 h-3.5" />
                    <span>Delivery &amp; Fulfillment Tracking</span>
                  </div>
                  <button
                    type="button"
                    disabled={invTrackingBusy}
                    onClick={onSaveTracking}
                    className="cust-btn cust-btn--secondary cust-btn--sm"
                  >
                    <PackageCheck />
                    <span>{invTrackingBusy ? 'Saving Tracking...' : 'Save Delivery & Tracking'}</span>
                  </button>
                </div>
                <div className="erp-field-row2">
                  <div>
                    <label className="cust-label" htmlFor="erpInvDeliveryStatus">
                      Delivery Status
                    </label>
                    <select
                      id="erpInvDeliveryStatus"
                      value={invDeliveryStatus}
                      onChange={(e) => onDeliveryStatusChange(e.target.value)}
                      className="cust-select erp-select-full"
                    >
                      <option value="">-- Select Delivery Status --</option>
                      {withLegacySelectOption(invDeliveryStatus, DELIVERY_STATUS_OPTIONS).map((opt) => (
                        <option key={opt} value={opt}>
                          {opt}
                        </option>
                      ))}
                    </select>
                  </div>
                  <div>
                    <label className="cust-label" htmlFor="erpInvTrackingNo">
                      Tracking #
                    </label>
                    <input
                      id="erpInvTrackingNo"
                      type="text"
                      placeholder="Carrier / FedEx / UPS tracking #"
                      value={invTrackingNumber}
                      onChange={(e) => onTrackingNumberChange(e.target.value)}
                      className="cust-input cust-mono"
                    />
                  </div>
                </div>
                <p className="text-[11px] text-slate-500 dark:text-slate-400">
                  Syncs directly with Main Tracker so delivery and tracking updates stay in one place without leaving Operations Hub.
                </p>
              </div>
            ) : (
              invId > 0 && (
                <div className="text-xs text-slate-500 dark:text-slate-400 pt-1">
                  Delivery tracking activates automatically once this invoice is moved out of Draft status.
                </div>
              )
            )}
          </div>

          <div className="erp-totals-card">
            <div className="cust-info-card__label" style={{ marginBottom: 4 }}>
              Invoice Summary
            </div>
            <div className="erp-totals-row">
              <span>Subtotal</span>
              <span className="cust-num">{fmtMoney(invTotals.subtotal)}</span>
            </div>
            <div className="erp-totals-row">
              <span>Discount Rate (%)</span>
              <input
                disabled={invReadOnly}
                type="number"
                min="0"
                max="100"
                step="0.01"
                value={invDiscRate}
                onChange={(e) => onDiscRateChange(parseFloat(e.target.value) || 0)}
                className="cust-input cust-input--sm erp-totals-disc-input"
              />
            </div>
            <div className="erp-totals-row">
              <span>Discount Amount</span>
              <span className="cust-num">-{fmtMoney(invTotals.discAmt)}</span>
            </div>
            <hr className="erp-totals-divider" />
            <div className="erp-totals-grand">
              <span>Invoice Total</span>
              <span className="cust-num">{fmtMoney(invTotals.total)}</span>
            </div>
            {invId > 0 && (
              <>
                <div className="erp-totals-row text-emerald-700 dark:text-emerald-300">
                  <span>Paid via Process Tracker</span>
                  <span className="cust-num">-{fmtMoney(invDetailMeta.amountPaid)}</span>
                </div>
                <div className="erp-totals-row text-emerald-700 dark:text-emerald-300">
                  <span>Credit Memos Applied</span>
                  <span className="cust-num">-{fmtMoney(invDetailMeta.creditApplied)}</span>
                </div>
                <hr className="erp-totals-divider" />
                <div className="erp-totals-grand">
                  <span>Balance Due</span>
                  <span className="cust-num">
                    {fmtMoney(Math.max(0, invTotals.total - invDetailMeta.amountPaid - invDetailMeta.creditApplied))}
                  </span>
                </div>
              </>
            )}
          </div>
        </div>

        {invId > 0 && invDetailMeta.creditApplications.length > 0 && (
          <div className="cust-info-card space-y-2.5">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div className="cust-info-card__label !mb-0">Applied Credit Memos on {invNo}</div>
              <span className="text-xs text-slate-500 dark:text-slate-400">
                Reverse an application anytime if the customer decides to save credit for a future order
              </span>
            </div>
            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Credit #</th>
                    <th>Reason</th>
                    <th>Applied On</th>
                    <th>Applied By</th>
                    <th>Notes</th>
                    <th className="cust-right">Amount</th>
                    <th>Status</th>
                    {!invReadOnly && <th className="cust-right">Action</th>}
                  </tr>
                </thead>
                <tbody>
                  {invDetailMeta.creditApplications.map((app: any) => {
                    const reversed = Number(app.is_reversed || 0) === 1;
                    return (
                      <tr key={app.app_id} className={reversed ? 'opacity-60' : ''}>
                        <td>
                          <span className="cust-no-chip cust-mono">{app.credit_no || `CM-${app.creditmemo_id}`}</span>
                        </td>
                        <td className="cust-plain">{app.reason || 'Store Credit'}</td>
                        <td className="cust-plain">{app.applied_at || '—'}</td>
                        <td className="cust-plain">{app.applied_by_name || '—'}</td>
                        <td className="cust-plain">
                          {app.notes || '—'}
                          {reversed && app.reverse_reason && (
                            <div className="text-[11px] text-rose-600 dark:text-rose-400">
                              Reversed: {app.reverse_reason}
                            </div>
                          )}
                        </td>
                        <td className="cust-right cust-num">{fmtMoney(app.applied_amount)}</td>
                        <td>
                          <StatusBadge status={reversed ? 'Reversed' : 'Applied'} />
                        </td>
                        {!invReadOnly && (
                          <td className="cust-right">
                            {!reversed ? (
                              <button
                                type="button"
                                onClick={() => onOpenReverseCreditApp(app)}
                                className="cust-btn cust-btn--secondary cust-btn--sm"
                              >
                                <RotateCcw />
                                <span>Reverse</span>
                              </button>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                        )}
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </div>
    </section>
  );
};
