import React from 'react';
import {
  Eye,
  FileDown,
  FileSpreadsheet,
  FileText,
  Pencil,
  Plus,
  RefreshCw,
  Search,
  Send,
  ShieldCheck,
  X,
  XCircle,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtMoney } from '../../lib/format';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import type { CustomerRow, ErpDocKind, ErpLineItem, SoCreditPlan } from '../../types';
import { ErpAttachmentField } from './ErpAttachmentField';
import {
  type AvailableCreditRow,
  ErpCreditPlanSelector,
  type SoCreditReservationRow,
  computeCreditPlanPreview,
} from './ErpCreditPlanSelector';
import { ErpCustomerCombobox } from './ErpCustomerCombobox';
import { ErpLineItemsEditor } from './ErpLineItemsEditor';
import { ERP_PAGE_SIZE, avatarToneClass, computeTotals, getInitials, paginateItems } from './erpHelpers';

interface ErpSalesOrdersListViewProps {
  soList: any[];
  soQ: string;
  soStatusFilter: string;
  soPage: number;
  isAgent: boolean;
  canVerifySo: boolean;
  canConvert: boolean;
  busyAction: boolean;
  highlightSoId?: number;
  highlightSoCode?: string;
  onClearHighlight?: () => void;
  onSoQChange: (val: string) => void;
  onSoStatusFilterChange: (val: string) => void;
  onSoPageChange: (page: number) => void;
  onOpenConvertSo: () => void;
  onOpenNewSalesOrder: () => void;
  onOpenEditSalesOrder: (soId: number) => void;
  onSubmitForVerification: (soId: number) => void;
  onOpenVerifyModal: (so: any) => void;
  onOpenCancelReqModal: (so: any) => void;
  onViewPdf: (docType: ErpDocKind, docId: number) => void;
}

export const ErpSalesOrdersListView: React.FC<ErpSalesOrdersListViewProps> = ({
  soList,
  soQ,
  soStatusFilter,
  soPage,
  isAgent,
  canVerifySo,
  canConvert,
  busyAction,
  highlightSoId = 0,
  highlightSoCode = '',
  onClearHighlight,
  onSoQChange,
  onSoStatusFilterChange,
  onSoPageChange,
  onOpenConvertSo,
  onOpenNewSalesOrder,
  onOpenEditSalesOrder,
  onSubmitForVerification,
  onOpenVerifyModal,
  onOpenCancelReqModal,
  onViewPdf,
}) => {
  const soPaged = paginateItems(soList, soPage);
  const normCode = (val: unknown) => String(val ?? '').trim().replace(/^#/, '').toUpperCase();
  const targetSoCode = normCode(highlightSoCode);
  const hasHighlight = highlightSoId > 0 || targetSoCode !== '';

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--teal">
            <FileSpreadsheet />
          </span>
          <div>
            <h2 className="cust-card-title">Sales Orders</h2>
            <p className="cust-card-sub">
              Track customer sales orders, admin verification, PO references &amp; invoice conversion
            </p>
          </div>
          <span className="cust-count-pill cust-count-pill--teal">{soList.length} orders</span>
          {hasHighlight && (
            <span className="cust-notif-focus-pill">
              <span>Highlighted: {highlightSoCode || `SO #${highlightSoId}`}</span>
              {onClearHighlight && (
                <button type="button" onClick={onClearHighlight} aria-label="Clear highlight" title="Clear highlight">
                  <X className="w-3 h-3" />
                </button>
              )}
            </span>
          )}
        </div>
        <div className="cust-card-head__right">
          {canConvert && (
            <button type="button" onClick={onOpenConvertSo} className="cust-btn cust-btn--secondary">
              <RefreshCw /> Convert SO to Invoice
            </button>
          )}
          <button type="button" onClick={onOpenNewSalesOrder} className="cust-btn cust-btn--primary">
            <Plus /> New Sales Order
          </button>
        </div>
      </div>

      <div className="cust-toolbar">
        <div className="cust-search">
          <Search />
          <input
            type="text"
            placeholder="Search SO#, Pharmacy, PO..."
            value={soQ}
            onChange={(e) => {
              onSoQChange(e.target.value);
              onSoPageChange(1);
            }}
            className="cust-input"
          />
        </div>
        <select
          value={soStatusFilter}
          onChange={(e) => {
            onSoStatusFilterChange(e.target.value);
            onSoPageChange(1);
          }}
          className="cust-select"
        >
          <option value="All">All Statuses</option>
          <option value="Open">Open</option>
          <option value="Pending Verification">Pending Verification</option>
          <option value="Changes Requested">Changes Requested</option>
          <option value="Verified">Verified</option>
          <option value="Confirmed">Confirmed</option>
          <option value="Converted">Converted</option>
          <option value="Cancelled">Cancelled</option>
        </select>
      </div>

      <div className="cust-table-scroll">
        <table className="cust-table">
          <thead>
            <tr className="cust-col-row">
              <th>Order Code</th>
              <th>Date</th>
              <th>Customer</th>
              <th>PO #</th>
              <th className="cust-right">Items</th>
              <th className="cust-right">Total</th>
              <th>Status</th>
              <th>Verification</th>
              <th>Invoice</th>
              <th className="cust-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {!soPaged.pageItems.length ? (
              <tr>
                <td colSpan={10} className="cust-empty-cell">
                  <div className="cust-empty-box">No sales orders found.</div>
                </td>
              </tr>
            ) : (
              soPaged.pageItems.map((r, idx) => {
                const soRowLocked =
                  r.status === 'Converted' || (isAgent && r.status !== 'Open' && r.status !== 'Changes Requested');
                const canSubmitRow = r.status === 'Open' || r.status === 'Changes Requested';
                const canVerifyRow = canVerifySo && r.status !== 'Converted' && r.status !== 'Cancelled';
                const isHighlighted =
                  (highlightSoId > 0 && Number(r.so_header_id) === highlightSoId) ||
                  (targetSoCode !== '' && normCode(r.so_code) === targetSoCode);
                return (
                  <tr
                    key={r.so_header_id}
                    data-notif-row-id={`so-${r.so_header_id}`}
                    className={isHighlighted ? 'cust-row--notif-highlight' : undefined}
                  >
                    <td>
                      <span className="cust-no-chip">{r.so_code}</span>
                    </td>
                    <td>
                      <span className="cust-plain">{r.order_date}</span>
                    </td>
                    <td>
                      <div className="cust-pharm-cell">
                        <span className={`cust-avatar ${avatarToneClass(r.customer_id ?? idx)}`}>
                          {getInitials(r.customer_name)}
                        </span>
                        <span className="cust-pharm-name">{r.customer_name}</span>
                      </div>
                    </td>
                    <td>
                      {r.po_number ? (
                        <span className="cust-mono">{r.po_number}</span>
                      ) : (
                        <span className="cust-empty-dash">—</span>
                      )}
                    </td>
                    <td className="cust-right cust-num">{r.item_count}</td>
                    <td className="cust-right cust-num">
                      <div>{fmtMoney(r.total_amount)}</div>
                      {Number(r.zero_price_count || 0) > 0 && r.status !== 'Cancelled' && (
                        <div className="mt-0.5">
                          <span className="erp-zero-pill" title="Contains line items priced at $0.00">
                            {Number(r.zero_price_count)} @ $0.00
                          </span>
                        </div>
                      )}
                      {r.credit_choice === 'use' && Number(r.planned_credit_amount || 0) > 0.004 && (
                        <div className="text-[11px] font-semibold text-emerald-700 dark:text-emerald-300">
                          Planned CM: -{fmtMoney(r.planned_credit_amount)}
                        </div>
                      )}
                      {r.credit_choice === 'none' && r.status !== 'Converted' && r.status !== 'Cancelled' && (
                        <div className="text-[11px] text-slate-500 dark:text-slate-400">Save CM for later</div>
                      )}
                    </td>
                    <td>
                      <StatusBadge status={r.status} />
                      {r.cancel_request_status === 'Pending' && (
                        <div className="cust-sub text-rose-600 dark:text-rose-400 font-semibold">
                          Cancel Requested
                        </div>
                      )}
                    </td>
                    <td>
                      {r.verified_by_name ? (
                        <span className="cust-plain">Verified by {r.verified_by_name}</span>
                      ) : r.submitted_by_name ? (
                        <span className="cust-plain">Submitted by {r.submitted_by_name}</span>
                      ) : (
                        <span className="cust-empty-dash">—</span>
                      )}
                    </td>
                    <td>
                      {r.converted_invoice_no ? (
                        <span className="cust-no-chip">{r.converted_invoice_no}</span>
                      ) : (
                        <span className="cust-empty-dash">—</span>
                      )}
                    </td>
                    <td className="cust-right">
                      <div className="cust-row-actions">
                        <button
                          type="button"
                          onClick={() => onOpenEditSalesOrder(r.so_header_id)}
                          className="cust-icon-btn"
                          title={soRowLocked ? 'View Sales Order' : 'Edit Sales Order'}
                          aria-label={soRowLocked ? 'View' : 'Edit'}
                        >
                          {soRowLocked ? <Eye /> : <Pencil />}
                        </button>
                        {canSubmitRow && (
                          <button
                            type="button"
                            disabled={busyAction}
                            onClick={() => onSubmitForVerification(r.so_header_id)}
                            className="cust-icon-btn erp-icon-btn--amber-rest"
                            title="Submit for Admin Verification"
                            aria-label="Submit for Verification"
                          >
                            <Send />
                          </button>
                        )}
                        {canVerifyRow && (
                          <button
                            type="button"
                            disabled={busyAction}
                            onClick={() => onOpenVerifyModal(r)}
                            className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                            title="Verify / Review Sales Order"
                            aria-label="Verify Sales Order"
                          >
                            <ShieldCheck />
                          </button>
                        )}
                        {r.status === 'Converted' && (
                          <button
                            type="button"
                            onClick={() => onOpenCancelReqModal(r)}
                            className="cust-icon-btn cust-icon-btn--danger"
                            title={
                              canConvert && r.cancel_request_status === 'Pending'
                                ? 'Review Cancellation Request'
                                : 'Request Cancellation'
                            }
                          >
                            <XCircle />
                          </button>
                        )}
                        <button
                          type="button"
                          onClick={() => onViewPdf('so', r.so_header_id)}
                          className="cust-icon-btn"
                          title="View Sales Order PDF"
                          aria-label="View Sales Order PDF"
                        >
                          <FileText />
                        </button>
                        <a
                          href={erpService.documentPdfUrl('so', r.so_header_id, true)}
                          download
                          className="cust-icon-btn cust-icon-btn--teal"
                          title="Download Sales Order PDF"
                          aria-label="Download Sales Order PDF"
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
      <Pagination page={soPaged.safePage} limit={ERP_PAGE_SIZE} total={soList.length} onPageChange={onSoPageChange} />
    </section>
  );
};

interface ErpSalesOrderEditorViewProps {
  customers: CustomerRow[];
  isAgent: boolean;
  canVerifySo: boolean;
  canConvert: boolean;
  busyAction: boolean;
  soHeaderId: number;
  soCode: string;
  soCustomerId: number | '';
  soRecipient: string;
  soAddress: string;
  soPoNum: string;
  soOrderDate: string;
  soDelivDate: string;
  soTerms: string;
  soStatus: string;
  soDiscRate: number;
  soDocNote: string;
  soAttachFile: string;
  soItems: ErpLineItem[];
  soLocked: boolean;
  soSubmittedByName: string;
  soSubmittedAt: string;
  soVerifiedByName: string;
  soVerifiedAt: string;
  soVerificationNotes: string;
  soCreditPlan: SoCreditPlan;
  soAvailableCredits: AvailableCreditRow[];
  soOtherReservations: SoCreditReservationRow[];
  onCustomerChange: (cid: number) => void;
  onSelectCustomer: (c: CustomerRow) => void;
  onRecipientChange: (val: string) => void;
  onAddressChange: (val: string) => void;
  onPoNumChange: (val: string) => void;
  onOrderDateChange: (val: string) => void;
  onDelivDateChange: (val: string) => void;
  onStatusChange: (val: string) => void;
  onTermsChange: (val: string) => void;
  onDiscRateChange: (val: number) => void;
  onDocNoteChange: (val: string) => void;
  onItemsChange: (items: ErpLineItem[]) => void;
  onCreditPlanChange: (plan: SoCreditPlan) => void;
  onUploadAttachment: (file: File) => void;
  onClearAttachment: () => void;
  onOpenCreateCustomer?: () => void;
  onOpenProductPicker: () => void;
  onViewPdf: (docId: number) => void;
  onOpenVerifyModal: () => void;
  onOpenConvertModal: () => void;
  onOpenCancelReqModal: () => void;
  onBackToList: () => void;
  onOpenPreview: () => void;
  onSaveSo: (overrideStatus?: string) => void;
}

export const ErpSalesOrderEditorView: React.FC<ErpSalesOrderEditorViewProps> = ({
  customers,
  isAgent,
  canVerifySo,
  canConvert,
  busyAction,
  soHeaderId,
  soCode,
  soCustomerId,
  soRecipient,
  soAddress,
  soPoNum,
  soOrderDate,
  soDelivDate,
  soTerms,
  soStatus,
  soDiscRate,
  soDocNote,
  soAttachFile,
  soItems,
  soLocked,
  soSubmittedByName,
  soSubmittedAt,
  soVerifiedByName,
  soVerifiedAt,
  soVerificationNotes,
  soCreditPlan,
  soAvailableCredits,
  soOtherReservations,
  onCustomerChange,
  onSelectCustomer,
  onRecipientChange,
  onAddressChange,
  onPoNumChange,
  onOrderDateChange,
  onDelivDateChange,
  onStatusChange,
  onTermsChange,
  onDiscRateChange,
  onDocNoteChange,
  onItemsChange,
  onCreditPlanChange,
  onUploadAttachment,
  onClearAttachment,
  onOpenCreateCustomer,
  onOpenProductPicker,
  onViewPdf,
  onOpenVerifyModal,
  onOpenConvertModal,
  onOpenCancelReqModal,
  onBackToList,
  onOpenPreview,
  onSaveSo,
}) => {
  const soTotals = computeTotals(soItems, soDiscRate);
  const creditPrev = computeCreditPlanPreview(soAvailableCredits, soTotals.total, soCreditPlan);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--teal">
            <FileSpreadsheet />
          </span>
          <div>
            <h2 className="cust-card-title">
              {soHeaderId > 0 ? `Sales Order ${soCode}` : 'New Sales Order'}
            </h2>
            <p className="cust-card-sub">
              Customer order header, verification workflow, line items &amp; attachments
            </p>
          </div>
          <span className="cust-no-chip">{soCode}</span>
          <StatusBadge status={soStatus} />
        </div>
        <div className="cust-card-head__right">
          {soHeaderId > 0 && (
            <>
              <button
                type="button"
                onClick={() => onViewPdf(soHeaderId)}
                className="cust-btn cust-btn--secondary"
              >
                <FileText /> View PDF
              </button>
              <a
                href={erpService.documentPdfUrl('so', soHeaderId, true)}
                download
                className="cust-btn cust-btn--export"
              >
                <FileDown /> Download PDF
              </a>
            </>
          )}
          {canVerifySo && soHeaderId > 0 && !['Converted', 'Cancelled'].includes(soStatus) && (
            <button
              type="button"
              disabled={busyAction}
              onClick={onOpenVerifyModal}
              className="cust-btn cust-btn--secondary"
            >
              <ShieldCheck /> {soStatus === 'Verified' ? 'Review Verification' : 'Verify / Review'}
            </button>
          )}
          {canConvert && soHeaderId > 0 && soStatus === 'Verified' && (
            <button type="button" onClick={onOpenConvertModal} className="cust-btn cust-btn--secondary">
              <RefreshCw /> Convert to Invoice
            </button>
          )}
          {soHeaderId > 0 && soStatus === 'Converted' && (
            <button type="button" onClick={onOpenCancelReqModal} className="cust-btn cust-btn--danger">
              <XCircle /> Request Cancellation
            </button>
          )}
          <button type="button" onClick={onBackToList} className="cust-btn cust-btn--secondary">
            {soLocked ? 'Back' : 'Cancel'}
          </button>
          <button type="button" onClick={onOpenPreview} className="cust-btn cust-btn--export">
            <Eye /> Generate Preview
          </button>
          {!soLocked && (soStatus === 'Open' || soStatus === 'Changes Requested') && (
            <button
              type="button"
              disabled={busyAction}
              onClick={() => onSaveSo('Pending Verification')}
              className="cust-btn cust-btn--amber"
            >
              <Send /> Submit for Verification
            </button>
          )}
          {!soLocked && (
            <button
              type="button"
              disabled={busyAction}
              onClick={() => onSaveSo()}
              className="cust-btn cust-btn--primary"
            >
              {busyAction ? 'Saving...' : 'Save Sales Order'}
            </button>
          )}
        </div>
      </div>

      <div className="cust-card-body erp-editor-stack">
        {(soSubmittedByName || soVerifiedByName || soVerificationNotes || soLocked) && (
          <div className="cust-info-banner">
            <ShieldCheck className="w-4 h-4 shrink-0" />
            <div className="text-sm">
              <span className="font-semibold">Workflow Status: {soStatus}.</span>{' '}
              {soSubmittedByName && (
                <span>
                  Submitted by {soSubmittedByName}
                  {soSubmittedAt ? ` on ${soSubmittedAt}` : ''}.{' '}
                </span>
              )}
              {soVerifiedByName && (
                <span>
                  Reviewed by {soVerifiedByName}
                  {soVerifiedAt ? ` on ${soVerifiedAt}` : ''}.{' '}
                </span>
              )}
              {soVerificationNotes && <span>Notes: {soVerificationNotes}. </span>}
              {soLocked && (
                <span>
                  {soStatus === 'Converted'
                    ? 'Converted orders are locked.'
                    : 'This order is locked for Sales Agents while under review or verified.'}
                </span>
              )}
            </div>
          </div>
        )}

        <div className="erp-editor-grid">
          <div className="cust-info-card">
            <div className="cust-info-card__label">Customer &amp; Delivery Details</div>
            <div className="erp-field-stack">
              <div>
                <div className="erp-label-row">
                  <label className="cust-label">
                    Customer / Lead <span className="cust-req">*</span>
                  </label>
                  {!soLocked && (
                    <div className="erp-inline-links">
                      {onOpenCreateCustomer && (
                        <button
                          type="button"
                          onClick={onOpenCreateCustomer}
                          className="erp-inline-link erp-inline-link--teal"
                        >
                          + Create Customer / Lead
                        </button>
                      )}
                    </div>
                  )}
                </div>
                <ErpCustomerCombobox
                  customers={customers}
                  value={soCustomerId}
                  disabled={soLocked}
                  onSelect={(c) => onSelectCustomer(c)}
                  onClear={() => onCustomerChange(0)}
                  onCreateNew={!soLocked && onOpenCreateCustomer ? onOpenCreateCustomer : undefined}
                />
              </div>
              <div>
                <label className="cust-label">Recipient</label>
                <input
                  disabled={soLocked}
                  type="text"
                  value={soRecipient}
                  onChange={(e) => onRecipientChange(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">Address</label>
                <textarea
                  disabled={soLocked}
                  rows={2}
                  value={soAddress}
                  onChange={(e) => onAddressChange(e.target.value)}
                  className="cust-input erp-textarea"
                />
              </div>
            </div>
          </div>

          <div className="cust-info-card">
            <div className="cust-info-card__label">Order Schedule &amp; Payment Terms</div>
            <div className="erp-field-stack">
              <div className="erp-field-row2">
                <div>
                  <label className="cust-label">PO Number</label>
                  <input
                    disabled={soLocked}
                    type="text"
                    value={soPoNum}
                    onChange={(e) => onPoNumChange(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label">Date</label>
                  <input
                    disabled={soLocked}
                    type="date"
                    value={soOrderDate}
                    onChange={(e) => onOrderDateChange(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
              <div className="erp-field-row2">
                <div>
                  <label className="cust-label">Status</label>
                  <select
                    disabled={soLocked}
                    value={soStatus}
                    onChange={(e) => onStatusChange(e.target.value)}
                    className="cust-select erp-select-full"
                  >
                    <option value="Open">Open</option>
                    {(!isAgent || soStatus === 'Pending Verification') && (
                      <option value="Pending Verification">Pending Verification</option>
                    )}
                    {(!isAgent || soStatus === 'Changes Requested') && (
                      <option value="Changes Requested">Changes Requested</option>
                    )}
                    {(!isAgent || soStatus === 'Verified') && <option value="Verified">Verified</option>}
                    {!isAgent && <option value="Confirmed">Confirmed</option>}
                    {soStatus === 'Converted' && <option value="Converted">Converted</option>}
                    <option value="Cancelled">Cancelled</option>
                  </select>
                </div>
                <div>
                  <label className="cust-label">Delivery Date</label>
                  <input
                    disabled={soLocked}
                    type="date"
                    value={soDelivDate}
                    onChange={(e) => onDelivDateChange(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
              <div>
                <label className="cust-label">Payment Terms</label>
                <input
                  disabled={soLocked}
                  type="text"
                  value={soTerms}
                  onChange={(e) => onTermsChange(e.target.value)}
                  className="cust-input"
                />
              </div>
            </div>
          </div>
        </div>

        <ErpLineItemsEditor
          items={soItems}
          onChange={onItemsChange}
          readOnly={soLocked}
          onOpenPicker={onOpenProductPicker}
          warnZeroPrice
        />

        {(soAvailableCredits.length > 0 || soCreditPlan.mode === 'use') && (
          <ErpCreditPlanSelector
            credits={soAvailableCredits}
            orderTotal={soTotals.total}
            plan={soCreditPlan}
            onChange={onCreditPlanChange}
            readOnly={soLocked}
            modeVariant="so"
            reservations={soOtherReservations}
          />
        )}

        <div className="erp-editor-grid">
          <div className="cust-info-card erp-field-stack">
            <div>
              <label className="cust-label">Document Note</label>
              <textarea
                disabled={soLocked}
                rows={2}
                value={soDocNote}
                onChange={(e) => onDocNoteChange(e.target.value)}
                placeholder="Add order notes, delivery instructions, or call recording summary..."
                className="cust-input erp-textarea"
              />
            </div>
            <ErpAttachmentField
              attachFile={soAttachFile}
              locked={soLocked}
              onUpload={onUploadAttachment}
              onClear={onClearAttachment}
            />
          </div>

          <div className="erp-totals-card">
            <div className="cust-info-card__label" style={{ marginBottom: 4 }}>
              Order Summary
            </div>
            <div className="erp-totals-row">
              <span>Subtotal</span>
              <span className="cust-num">{fmtMoney(soTotals.subtotal)}</span>
            </div>
            <div className="erp-totals-row">
              <span>Discount Rate (%)</span>
              <input
                disabled={soLocked}
                type="number"
                min="0"
                max="100"
                step="0.01"
                value={soDiscRate}
                onChange={(e) => onDiscRateChange(parseFloat(e.target.value) || 0)}
                className="cust-input cust-input--sm erp-totals-disc-input"
              />
            </div>
            <div className="erp-totals-row">
              <span>Discount Amount</span>
              <span className="cust-num">-{fmtMoney(soTotals.discAmt)}</span>
            </div>
            <hr className="erp-totals-divider" />
            <div className="erp-totals-grand">
              <span>Total</span>
              <span className="cust-num">{fmtMoney(soTotals.total)}</span>
            </div>
            {creditPrev.appliedAmount > 0.004 && (
              <>
                <div className="erp-totals-row text-emerald-700 dark:text-emerald-300">
                  <span>Planned Store Credit (Upon Invoicing)</span>
                  <span className="cust-num">-{fmtMoney(creditPrev.appliedAmount)}</span>
                </div>
                <div className="erp-totals-row font-semibold text-indigo-700 dark:text-indigo-300">
                  <span>Estimated Balance Due</span>
                  <span className="cust-num">{fmtMoney(creditPrev.estimatedBalanceDue)}</span>
                </div>
              </>
            )}
          </div>
        </div>
      </div>
    </section>
  );
};
