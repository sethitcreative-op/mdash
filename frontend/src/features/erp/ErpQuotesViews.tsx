import React from 'react';
import {
  AlertTriangle,
  Eye,
  FileDown,
  FilePlus2,
  FileText,
  Paperclip,
  Pencil,
  Plus,
  Search,
  Upload,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtMoney } from '../../lib/format';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import type { CustomerRow, ErpDocKind, ErpLineItem } from '../../types';
import { ErpLineItemsEditor } from './ErpLineItemsEditor';
import { ERP_PAGE_SIZE, avatarToneClass, computeTotals, getInitials, paginateItems } from './erpHelpers';

interface ErpQuotesListViewProps {
  quoteList: any[];
  quoteQ: string;
  quoteStatusFilter: string;
  quotePage: number;
  canEditQuotes: boolean;
  busyAction: boolean;
  onQuoteQChange: (val: string) => void;
  onQuoteStatusFilterChange: (val: string) => void;
  onQuotePageChange: (page: number) => void;
  onOpenNewQuote: () => void;
  onOpenEditQuote: (quoteId: number) => void;
  onConvertQuoteToSo: (quoteId: number) => void;
  onViewPdf: (docType: ErpDocKind, docId: number) => void;
}

export const ErpQuotesListView: React.FC<ErpQuotesListViewProps> = ({
  quoteList,
  quoteQ,
  quoteStatusFilter,
  quotePage,
  canEditQuotes,
  busyAction,
  onQuoteQChange,
  onQuoteStatusFilterChange,
  onQuotePageChange,
  onOpenNewQuote,
  onOpenEditQuote,
  onConvertQuoteToSo,
  onViewPdf,
}) => {
  const quotePaged = paginateItems(quoteList, quotePage);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--teal">
            <FileText />
          </span>
          <div>
            <h2 className="cust-card-title">Quotes</h2>
            <p className="cust-card-sub">
              {canEditQuotes
                ? 'Prepare customer quotations and convert approved quotes into Sales Orders'
                : 'Browse and inspect customer price quotations (read-only)'}
            </p>
          </div>
          <span className="cust-count-pill cust-count-pill--teal">{quoteList.length} quotes</span>
        </div>
        <div className="cust-card-head__right">
          {canEditQuotes && (
            <button type="button" onClick={onOpenNewQuote} className="cust-btn cust-btn--primary">
              <Plus /> New Quote
            </button>
          )}
        </div>
      </div>

      <div className="cust-toolbar">
        <div className="cust-search">
          <Search />
          <input
            type="text"
            placeholder="Search Quote#, Pharmacy, Sales Rep..."
            value={quoteQ}
            onChange={(e) => {
              onQuoteQChange(e.target.value);
              onQuotePageChange(1);
            }}
            className="cust-input"
          />
        </div>
        <select
          value={quoteStatusFilter}
          onChange={(e) => {
            onQuoteStatusFilterChange(e.target.value);
            onQuotePageChange(1);
          }}
          className="cust-select"
        >
          <option value="All">All Statuses</option>
          <option value="Draft">Draft</option>
          <option value="Sent">Sent</option>
          <option value="Accepted">Accepted</option>
          <option value="Rejected">Rejected</option>
          <option value="Converted">Converted</option>
        </select>
      </div>

      <div className="cust-table-scroll">
        <table className="cust-table">
          <thead>
            <tr className="cust-col-row">
              <th>Quote #</th>
              <th>Date</th>
              <th>Expiry</th>
              <th>Customer</th>
              <th className="cust-right">Items</th>
              <th className="cust-right">Total</th>
              <th>Status</th>
              <th>Sales Order</th>
              <th className="cust-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {!quotePaged.pageItems.length ? (
              <tr>
                <td colSpan={9} className="cust-empty-cell">
                  <div className="cust-empty-box">No quotes found.</div>
                </td>
              </tr>
            ) : (
              quotePaged.pageItems.map((r, idx) => {
                const canEditThisQuote = canEditQuotes && r.status !== 'Converted';
                const canConvertThisQuote =
                  canEditQuotes && r.status !== 'Converted' && r.status !== 'Rejected' && r.status !== 'Declined';
                return (
                  <tr key={r.quote_id}>
                    <td>
                      <span className="cust-no-chip">{r.quote_code}</span>
                    </td>
                    <td>
                      <span className="cust-plain">{r.quote_date || '—'}</span>
                    </td>
                    <td>
                      <span className="cust-plain">{r.expiry_date || '—'}</span>
                    </td>
                    <td>
                      <div className="cust-pharm-cell">
                        <span className={`cust-avatar ${avatarToneClass(r.customer_id ?? idx)}`}>
                          {getInitials(r.customer_name)}
                        </span>
                        <span className="cust-pharm-name">{r.customer_name}</span>
                      </div>
                    </td>
                    <td className="cust-right cust-num">{r.item_count}</td>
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
                    <td>
                      <StatusBadge status={r.status} />
                      {r.cancel_request_status === 'Pending' && (
                        <div className="cust-sub text-rose-600 dark:text-rose-400 font-semibold">
                          Cancel Requested
                        </div>
                      )}
                    </td>
                    <td>
                      {r.converted_so_code ? (
                        <span className="cust-no-chip">{r.converted_so_code}</span>
                      ) : (
                        <span className="cust-empty-dash">—</span>
                      )}
                    </td>
                    <td className="cust-right">
                      <div className="cust-row-actions">
                        <button
                          type="button"
                          onClick={() => onOpenEditQuote(r.quote_id)}
                          className="cust-icon-btn"
                          title={canEditThisQuote ? 'Edit Quote' : 'View Quote'}
                          aria-label={canEditThisQuote ? 'Edit' : 'View'}
                        >
                          {canEditThisQuote ? <Pencil /> : <Eye />}
                        </button>
                        {canConvertThisQuote && (
                          <button
                            type="button"
                            disabled={busyAction}
                            onClick={() => onConvertQuoteToSo(r.quote_id)}
                            className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                            title="Convert Quote to Sales Order"
                            aria-label="Convert to Sales Order"
                          >
                            <FilePlus2 />
                          </button>
                        )}
                        <button
                          type="button"
                          onClick={() => onViewPdf('quote', r.quote_id)}
                          className="cust-icon-btn"
                          title="View Quote PDF"
                          aria-label="View Quote PDF"
                        >
                          <FileText />
                        </button>
                        <a
                          href={erpService.documentPdfUrl('quote', r.quote_id, true)}
                          download
                          className="cust-icon-btn cust-icon-btn--teal"
                          title="Download Quote PDF"
                          aria-label="Download Quote PDF"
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
      <Pagination page={quotePaged.safePage} limit={ERP_PAGE_SIZE} total={quoteList.length} onPageChange={onQuotePageChange} />
    </section>
  );
};

interface ErpQuoteEditorViewProps {
  customers: CustomerRow[];
  canEditQuotes: boolean;
  busyAction: boolean;
  quoteId: number;
  quoteCode: string;
  quoteCustomerId: number | '';
  quoteRecipient: string;
  quoteAddress: string;
  quoteDate: string;
  quoteExpiryDate: string;
  quoteTerms: string;
  quoteStatus: string;
  quoteDiscRate: number;
  quoteDocNote: string;
  quoteAttachFile: string;
  quoteItems: ErpLineItem[];
  quoteConvertedSoNo: string;
  onCustomerChange: (cid: number | '') => void;
  onPopulateCustomerDefaults: (cid: number) => void;
  onRecipientChange: (val: string) => void;
  onAddressChange: (val: string) => void;
  onDateChange: (val: string) => void;
  onExpiryDateChange: (val: string) => void;
  onTermsChange: (val: string) => void;
  onStatusChange: (val: string) => void;
  onDiscRateChange: (val: number) => void;
  onDocNoteChange: (val: string) => void;
  onItemsChange: (items: ErpLineItem[]) => void;
  onUploadAttachment: (file: File) => void;
  onOpenCustomerPicker: () => void;
  onOpenCreateCustomer: () => void;
  onOpenProductPicker: () => void;
  onViewPdf: (docId: number) => void;
  onConvertQuoteToSo: (quoteId: number) => void;
  onBackToQuotes: () => void;
  onSaveQuote: () => void;
}

export const ErpQuoteEditorView: React.FC<ErpQuoteEditorViewProps> = ({
  customers,
  canEditQuotes,
  busyAction,
  quoteId,
  quoteCode,
  quoteCustomerId,
  quoteRecipient,
  quoteAddress,
  quoteDate,
  quoteExpiryDate,
  quoteTerms,
  quoteStatus,
  quoteDiscRate,
  quoteDocNote,
  quoteAttachFile,
  quoteItems,
  quoteConvertedSoNo,
  onCustomerChange,
  onPopulateCustomerDefaults,
  onRecipientChange,
  onAddressChange,
  onDateChange,
  onExpiryDateChange,
  onTermsChange,
  onStatusChange,
  onDiscRateChange,
  onDocNoteChange,
  onItemsChange,
  onUploadAttachment,
  onOpenCustomerPicker,
  onOpenCreateCustomer,
  onOpenProductPicker,
  onViewPdf,
  onConvertQuoteToSo,
  onBackToQuotes,
  onSaveQuote,
}) => {
  const quoteLocked = !canEditQuotes || quoteStatus === 'Converted';
  const quoteTotals = computeTotals(quoteItems, quoteDiscRate);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--teal">
            <FileText />
          </span>
          <div>
            <h2 className="cust-card-title">{quoteId > 0 ? `Quote ${quoteCode}` : 'New Quote'}</h2>
            <p className="cust-card-sub">
              {canEditQuotes
                ? 'Customer quotation pricing, expiry schedule, line items & Sales Order conversion'
                : 'Read-only view of customer quotation pricing & line items'}
            </p>
          </div>
          <span className="cust-no-chip">{quoteCode}</span>
          <StatusBadge status={quoteStatus} />
          {quoteConvertedSoNo && <span className="cust-no-chip">SO: {quoteConvertedSoNo}</span>}
        </div>
        <div className="cust-card-head__right">
          {quoteId > 0 && (
            <>
              <button
                type="button"
                onClick={() => onViewPdf(quoteId)}
                className="cust-btn cust-btn--secondary"
              >
                <FileText /> View PDF
              </button>
              <a
                href={erpService.documentPdfUrl('quote', quoteId, true)}
                download
                className="cust-btn cust-btn--export"
              >
                <FileDown /> Download PDF
              </a>
            </>
          )}
          {canEditQuotes &&
            quoteId > 0 &&
            quoteStatus !== 'Converted' &&
            quoteStatus !== 'Rejected' &&
            quoteStatus !== 'Declined' && (
              <button
                type="button"
                disabled={busyAction}
                onClick={() => onConvertQuoteToSo(quoteId)}
                className="cust-btn cust-btn--secondary"
              >
                <FilePlus2 /> Convert to Sales Order
              </button>
            )}
          <button type="button" onClick={onBackToQuotes} className="cust-btn cust-btn--secondary">
            {quoteLocked ? 'Back to Quotes' : 'Cancel'}
          </button>
          {!quoteLocked && (
            <button
              type="button"
              disabled={busyAction}
              onClick={onSaveQuote}
              className="cust-btn cust-btn--primary"
            >
              {busyAction ? 'Saving...' : 'Save Quote'}
            </button>
          )}
        </div>
      </div>

      <div className="cust-card-body erp-editor-stack">
        {quoteLocked && (
          <div className="cust-info-banner">
            <AlertTriangle className="w-4 h-4 shrink-0" />
            <span>
              {quoteStatus === 'Converted'
                ? `This quote was already converted to Sales Order ${quoteConvertedSoNo || ''} and is read-only.`
                : 'Quotes are read-only for your role. Contact Admin Sales or Admin for changes.'}
            </span>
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
                  <div className="erp-inline-links">
                    <button
                      type="button"
                      disabled={quoteLocked}
                      onClick={onOpenCustomerPicker}
                      className="erp-inline-link"
                    >
                      View all Leads and Customers
                    </button>
                    {!quoteLocked && (
                      <button
                        type="button"
                        onClick={onOpenCreateCustomer}
                        className="erp-inline-link erp-inline-link--teal"
                      >
                        + Create Customer / Lead
                      </button>
                    )}
                  </div>
                </div>
                <select
                  disabled={quoteLocked}
                  value={quoteCustomerId}
                  onChange={(e) => {
                    const cid = Number(e.target.value);
                    onCustomerChange(cid || '');
                    if (cid) onPopulateCustomerDefaults(cid);
                  }}
                  className="cust-select erp-select-full"
                >
                  <option value="">-- Select Customer / Lead --</option>
                  {customers.map((c) => (
                    <option key={c.customer_id} value={c.customer_id}>
                      {c.display_label || `${c.customer_name} (${c.customer_no})`}
                    </option>
                  ))}
                </select>
              </div>
              <div>
                <label className="cust-label">Recipient</label>
                <input
                  disabled={quoteLocked}
                  type="text"
                  value={quoteRecipient}
                  onChange={(e) => onRecipientChange(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">Address</label>
                <textarea
                  disabled={quoteLocked}
                  rows={2}
                  value={quoteAddress}
                  onChange={(e) => onAddressChange(e.target.value)}
                  className="cust-input erp-textarea"
                />
              </div>
            </div>
          </div>

          <div className="cust-info-card">
            <div className="cust-info-card__label">Quote Schedule &amp; Payment Terms</div>
            <div className="erp-field-stack">
              <div className="erp-field-row2">
                <div>
                  <label className="cust-label">Quote Date</label>
                  <input
                    disabled={quoteLocked}
                    type="date"
                    value={quoteDate}
                    onChange={(e) => onDateChange(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label">Expiry Date</label>
                  <input
                    disabled={quoteLocked}
                    type="date"
                    value={quoteExpiryDate}
                    onChange={(e) => onExpiryDateChange(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
              <div className="erp-field-row2">
                <div>
                  <label className="cust-label">Status</label>
                  <select
                    disabled={quoteLocked}
                    value={quoteStatus}
                    onChange={(e) => onStatusChange(e.target.value)}
                    className="cust-select erp-select-full"
                  >
                    <option value="Draft">Draft</option>
                    <option value="Sent">Sent</option>
                    <option value="Accepted">Accepted</option>
                    <option value="Declined">Declined</option>
                    {quoteStatus === 'Rejected' && <option value="Rejected">Rejected</option>}
                    {quoteStatus === 'Converted' && <option value="Converted">Converted</option>}
                  </select>
                </div>
                <div>
                  <label className="cust-label">Payment Terms</label>
                  <input
                    disabled={quoteLocked}
                    type="text"
                    value={quoteTerms}
                    onChange={(e) => onTermsChange(e.target.value)}
                    className="cust-input"
                  />
                </div>
              </div>
            </div>
          </div>
        </div>

        <ErpLineItemsEditor
          items={quoteItems}
          onChange={onItemsChange}
          readOnly={quoteLocked}
          onOpenPicker={onOpenProductPicker}
        />

        <div className="erp-editor-grid">
          <div className="cust-info-card erp-field-stack">
            <div>
              <label className="cust-label">Document Note</label>
              <textarea
                disabled={quoteLocked}
                rows={2}
                value={quoteDocNote}
                onChange={(e) => onDocNoteChange(e.target.value)}
                className="cust-input erp-textarea"
              />
            </div>
            {!quoteLocked && (
              <label className="erp-upload-zone">
                <Upload />
                <span>Click to attach PDF/Image</span>
                <input
                  type="file"
                  accept=".pdf,image/png,image/jpeg"
                  className="hidden"
                  onChange={(e) => e.target.files?.[0] && onUploadAttachment(e.target.files[0])}
                />
              </label>
            )}
            {quoteAttachFile && (
              <div>
                <span className="erp-attached-pill">
                  <Paperclip className="w-3.5 h-3.5" />
                  Attached:{' '}
                  <a
                    className="cust-link"
                    target="_blank"
                    rel="noreferrer"
                    href={erpService.attachmentDownloadUrl(quoteAttachFile, false)}
                    title="View attachment"
                  >
                    {quoteAttachFile}
                  </a>
                  <a
                    className="cust-link"
                    download={quoteAttachFile}
                    href={erpService.attachmentDownloadUrl(quoteAttachFile, true)}
                    title="Download attachment"
                    aria-label="Download attachment"
                    style={{ marginLeft: 4 }}
                  >
                    <FileDown className="w-3.5 h-3.5" />
                  </a>
                </span>
              </div>
            )}
          </div>

          <div className="erp-totals-card">
            <div className="cust-info-card__label" style={{ marginBottom: 4 }}>
              Quote Summary
            </div>
            <div className="erp-totals-row">
              <span>Subtotal</span>
              <span className="cust-num">{fmtMoney(quoteTotals.subtotal)}</span>
            </div>
            <div className="erp-totals-row">
              <span>Discount Rate (%)</span>
              <input
                disabled={quoteLocked}
                type="number"
                min="0"
                max="100"
                step="0.01"
                value={quoteDiscRate}
                onChange={(e) => onDiscRateChange(parseFloat(e.target.value) || 0)}
                className="cust-input cust-input--sm erp-totals-disc-input"
              />
            </div>
            <div className="erp-totals-row">
              <span>Discount Amount</span>
              <span className="cust-num">-{fmtMoney(quoteTotals.discAmt)}</span>
            </div>
            <hr className="erp-totals-divider" />
            <div className="erp-totals-grand">
              <span>Total</span>
              <span className="cust-num">{fmtMoney(quoteTotals.total)}</span>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
};
