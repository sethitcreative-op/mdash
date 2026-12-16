import React from 'react';
import {
  ArrowDownToLine,
  CheckCircle2,
  Eye,
  FileDown,
  FileText,
  Package,
  Paperclip,
  Pencil,
  Plus,
  Receipt,
  Search,
  Trash2,
  Upload,
} from 'lucide-react';
import { erpService } from '../../services';
import { fmtMoney } from '../../lib/format';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import type { ErpDocKind, ErpLineItem, ErpVendor } from '../../types';
import { ERP_PAGE_SIZE, avatarToneClass, computeTotals, getInitials, paginateItems } from './erpHelpers';

interface ErpPurchaseOrderEditorViewProps {
  vendors: ErpVendor[];
  busyAction: boolean;
  poId: number;
  poCode: string;
  poVendorId: number | '';
  poAddress: string;
  poRecipient: string;
  poRefNum: string;
  poDate: string;
  poTerms: string;
  poDiscRate: number;
  poDocNote: string;
  poAttachFile: string;
  poItems: ErpLineItem[];
  poLocked: boolean;
  onVendorChange: (vid: number | '') => void;
  onApplyVendorToPo: (v: ErpVendor) => void;
  onAddressChange: (val: string) => void;
  onRecipientChange: (val: string) => void;
  onRefNumChange: (val: string) => void;
  onDateChange: (val: string) => void;
  onTermsChange: (val: string) => void;
  onDiscRateChange: (val: number) => void;
  onDocNoteChange: (val: string) => void;
  onItemsChange: (items: ErpLineItem[]) => void;
  onUploadAttachment: (file: File) => void;
  onOpenVendorPicker: () => void;
  onOpenCreateVendor: () => void;
  onOpenProductPicker: () => void;
  onViewPdf: (docId: number) => void;
  onBackToList: () => void;
  onOpenPreview: () => void;
  onSavePo: () => void;
}

export const ErpPurchaseOrderEditorView: React.FC<ErpPurchaseOrderEditorViewProps> = ({
  vendors,
  busyAction,
  poId,
  poCode,
  poVendorId,
  poAddress,
  poRecipient,
  poRefNum,
  poDate,
  poTerms,
  poDiscRate,
  poDocNote,
  poAttachFile,
  poItems,
  poLocked,
  onVendorChange,
  onApplyVendorToPo,
  onAddressChange,
  onRecipientChange,
  onRefNumChange,
  onDateChange,
  onTermsChange,
  onDiscRateChange,
  onDocNoteChange,
  onItemsChange,
  onUploadAttachment,
  onOpenVendorPicker,
  onOpenCreateVendor,
  onOpenProductPicker,
  onViewPdf,
  onBackToList,
  onOpenPreview,
  onSavePo,
}) => {
  const poTotals = computeTotals(poItems, poDiscRate);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--sky">
            <Receipt />
          </span>
          <div>
            <h2 className="cust-card-title">{poId > 0 ? `Purchase Order ${poCode}` : 'New Purchase Order'}</h2>
            <p className="cust-card-sub">Vendor purchasing details, zone pricing items &amp; supplier quotes</p>
          </div>
          <span className="cust-no-chip">{poCode}</span>
          {poLocked && <StatusBadge status="Billed" />}
        </div>
        <div className="cust-card-head__right">
          {poId > 0 && (
            <>
              <button type="button" onClick={() => onViewPdf(poId)} className="cust-btn cust-btn--secondary">
                <FileText /> View PDF
              </button>
              <a href={erpService.documentPdfUrl('po', poId, true)} download className="cust-btn cust-btn--export">
                <FileDown /> Download PDF
              </a>
            </>
          )}
          <button type="button" onClick={onBackToList} className="cust-btn cust-btn--secondary">
            Cancel
          </button>
          <button type="button" onClick={onOpenPreview} className="cust-btn cust-btn--export">
            <Eye /> Generate Preview
          </button>
          <button
            type="button"
            disabled={busyAction || poLocked}
            onClick={onSavePo}
            className="cust-btn cust-btn--primary"
          >
            {busyAction ? 'Saving...' : 'Done'}
          </button>
        </div>
      </div>

      <div className="cust-card-body erp-editor-stack">
        <div className="erp-editor-grid">
          <div className="cust-info-card">
            <div className="cust-info-card__label">Vendor &amp; Address Details</div>
            <div className="erp-field-stack">
              <div>
                <div className="erp-label-row">
                  <label className="cust-label">
                    Vendor <span className="cust-req">*</span>
                  </label>
                  <div className="erp-inline-links">
                    <button
                      type="button"
                      disabled={poLocked}
                      onClick={onOpenVendorPicker}
                      className="erp-inline-link"
                    >
                      View all Vendors
                    </button>
                    <button
                      type="button"
                      disabled={poLocked}
                      onClick={onOpenCreateVendor}
                      className="erp-inline-link erp-inline-link--teal"
                    >
                      + Create Vendor
                    </button>
                  </div>
                </div>
                <select
                  disabled={poLocked}
                  value={poVendorId}
                  onChange={(e) => {
                    const vid = Number(e.target.value);
                    if (!vid) {
                      onVendorChange('');
                      return;
                    }
                    const v = vendors.find((x) => Number(x.vendor_id) === vid);
                    if (v) {
                      onApplyVendorToPo(v);
                    } else {
                      onVendorChange(vid);
                    }
                  }}
                  className="cust-select erp-select-full"
                >
                  <option value="">-- Select Vendor --</option>
                  {vendors.map((v) => (
                    <option key={v.vendor_id} value={v.vendor_id}>
                      {v.vendor_name} ({v.vendor_code})
                    </option>
                  ))}
                </select>
              </div>
              <div>
                <label className="cust-label">Vendor Address</label>
                <textarea
                  rows={2}
                  value={poAddress}
                  onChange={(e) => onAddressChange(e.target.value)}
                  className="cust-input erp-textarea"
                />
              </div>
              <div>
                <label className="cust-label">Recipient</label>
                <input
                  type="text"
                  value={poRecipient}
                  onChange={(e) => onRecipientChange(e.target.value)}
                  className="cust-input"
                />
              </div>
            </div>
          </div>

          <div className="cust-info-card">
            <div className="cust-info-card__label">Reference &amp; Payment Terms</div>
            <div className="erp-field-stack">
              <div>
                <label className="cust-label">Ref. Number (Your Name &amp; Date)</label>
                <input
                  type="text"
                  value={poRefNum}
                  onChange={(e) => onRefNumChange(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">
                  Date <span className="cust-req">*</span>
                </label>
                <input
                  type="date"
                  value={poDate}
                  onChange={(e) => onDateChange(e.target.value)}
                  className="cust-input"
                />
              </div>
              <div>
                <label className="cust-label">Payment Terms</label>
                <input
                  type="text"
                  value={poTerms}
                  onChange={(e) => onTermsChange(e.target.value)}
                  className="cust-input"
                />
              </div>
            </div>
          </div>
        </div>

        {/* PO Line Items */}
        <div>
          <div className="cust-modal-section-label">Line Items</div>
          <div className="erp-line-wrap">
            <div className="cust-table-scroll">
              <table className="cust-table erp-line-table">
                <thead>
                  <tr className="cust-col-row">
                    <th style={{ minWidth: 220 }}>Description</th>
                    <th className="cust-right" style={{ width: 92 }}>
                      Pack Qty
                    </th>
                    <th className="cust-right" style={{ width: 92 }}>
                      Qty
                    </th>
                    <th className="cust-right" style={{ width: 105 }}>
                      Outstanding
                    </th>
                    <th className="cust-right" style={{ width: 122 }}>
                      Zone Price ($)
                    </th>
                    <th className="cust-right" style={{ width: 92 }}>
                      Disc.%
                    </th>
                    <th className="cust-right" style={{ width: 118 }}>
                      Total
                    </th>
                    <th className="cust-center" style={{ width: 52 }} />
                  </tr>
                </thead>
                <tbody>
                  {!poItems.length ? (
                    <tr>
                      <td colSpan={8} className="cust-empty-cell">
                        <div className="cust-empty-box">No items added yet. Click &ldquo;+ Add Product&rdquo;.</div>
                      </td>
                    </tr>
                  ) : (
                    poItems.map((it, idx) => {
                      const lineTot =
                        Math.round(it.qty * it.unit_price * (1 - (it.discount_pct || 0) / 100) * 100) / 100;
                      return (
                        <tr key={idx}>
                          <td>
                            <input
                              type="text"
                              value={it.description}
                              onChange={(e) =>
                                onItemsChange(
                                  poItems.map((r, j) => (j === idx ? { ...r, description: e.target.value } : r))
                                )
                              }
                              className="cust-input cust-input--sm"
                            />
                          </td>
                          <td>
                            <input
                              type="number"
                              min="0.01"
                              step="0.01"
                              value={it.pack_qty}
                              onChange={(e) =>
                                onItemsChange(
                                  poItems.map((r, j) =>
                                    j === idx ? { ...r, pack_qty: parseFloat(e.target.value) || 1 } : r
                                  )
                                )
                              }
                              className="cust-input cust-input--sm cust-right"
                            />
                          </td>
                          <td>
                            <input
                              type="number"
                              min="0"
                              step="0.01"
                              value={it.qty}
                              onChange={(e) => {
                                const qVal = parseFloat(e.target.value) || 0;
                                onItemsChange(
                                  poItems.map((r, j) =>
                                    j === idx ? { ...r, qty: qVal, outstanding_qty: qVal } : r
                                  )
                                );
                              }}
                              className="cust-input cust-input--sm cust-right"
                            />
                          </td>
                          <td>
                            <input
                              type="number"
                              readOnly
                              value={it.outstanding_qty ?? it.qty}
                              className="cust-input cust-input--sm cust-right erp-input--readonly"
                            />
                          </td>
                          <td>
                            <input
                              type="number"
                              min="0"
                              step="0.01"
                              value={it.unit_price}
                              onChange={(e) =>
                                onItemsChange(
                                  poItems.map((r, j) =>
                                    j === idx ? { ...r, unit_price: parseFloat(e.target.value) || 0 } : r
                                  )
                                )
                              }
                              className="cust-input cust-input--sm cust-right"
                            />
                          </td>
                          <td>
                            <input
                              type="number"
                              min="0"
                              max="100"
                              step="0.01"
                              value={it.discount_pct}
                              onChange={(e) =>
                                onItemsChange(
                                  poItems.map((r, j) =>
                                    j === idx ? { ...r, discount_pct: parseFloat(e.target.value) || 0 } : r
                                  )
                                )
                              }
                              className="cust-input cust-input--sm cust-right"
                            />
                          </td>
                          <td className="cust-right cust-num">{fmtMoney(lineTot)}</td>
                          <td className="cust-center">
                            <button
                              type="button"
                              onClick={() => onItemsChange(poItems.filter((_, j) => j !== idx))}
                              className="cust-icon-btn cust-icon-btn--danger"
                              title="Remove item"
                              aria-label="Remove item"
                            >
                              <Trash2 />
                            </button>
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
          </div>
          <div className="erp-line-actions">
            <button
              type="button"
              disabled={poLocked}
              onClick={onOpenProductPicker}
              className="cust-btn cust-btn--secondary cust-btn--sm"
            >
              <Search /> Add Product
            </button>
            <button
              type="button"
              disabled={poLocked}
              onClick={() =>
                onItemsChange([
                  ...poItems,
                  { description: '', pack_qty: 1, qty: 1, outstanding_qty: 1, unit_price: 0, discount_pct: 0 },
                ])
              }
              className="cust-btn cust-btn--ghost cust-btn--sm"
            >
              <Plus /> Add Blank Row
            </button>
          </div>
        </div>

        <div className="erp-editor-grid">
          <div className="cust-info-card erp-field-stack">
            <div>
              <label className="cust-label">Document Note (Pharmacy Address)</label>
              <textarea
                rows={2}
                value={poDocNote}
                onChange={(e) => onDocNoteChange(e.target.value)}
                placeholder="Put the pharmacy delivery address & zone note here..."
                className="cust-input erp-textarea"
              />
            </div>
            <label className="erp-upload-zone">
              <Upload />
              <span>Click to attach Vendor/Zone quote</span>
              <input
                type="file"
                accept=".pdf,image/png,image/jpeg"
                className="hidden"
                onChange={(e) => e.target.files?.[0] && onUploadAttachment(e.target.files[0])}
              />
            </label>
            {poAttachFile && (
              <div>
                <span className="erp-attached-pill">
                  <Paperclip className="w-3.5 h-3.5" />
                  Attached:{' '}
                  <a
                    className="cust-link"
                    target="_blank"
                    rel="noreferrer"
                    href={erpService.attachmentDownloadUrl(poAttachFile, false)}
                    title="View attachment"
                  >
                    {poAttachFile}
                  </a>
                  <a
                    className="cust-link"
                    download={poAttachFile}
                    href={erpService.attachmentDownloadUrl(poAttachFile, true)}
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
              Purchase Order Summary
            </div>
            <div className="erp-totals-row">
              <span>Subtotal</span>
              <span className="cust-num">{fmtMoney(poTotals.subtotal)}</span>
            </div>
            <div className="erp-totals-row">
              <span>Discount Rate (%)</span>
              <input
                type="number"
                min="0"
                max="100"
                step="0.01"
                value={poDiscRate}
                onChange={(e) => onDiscRateChange(parseFloat(e.target.value) || 0)}
                className="cust-input cust-input--sm erp-totals-disc-input"
              />
            </div>
            <div className="erp-totals-row">
              <span>Discount Amount</span>
              <span className="cust-num">-{fmtMoney(poTotals.discAmt)}</span>
            </div>
            <hr className="erp-totals-divider" />
            <div className="erp-totals-grand">
              <span>Total</span>
              <span className="cust-num">{fmtMoney(poTotals.total)}</span>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
};

interface ErpPurchaseOrdersListViewProps {
  poList: any[];
  poQ: string;
  poStatusFilter: string;
  poPage: number;
  onPoQChange: (val: string) => void;
  onPoStatusFilterChange: (val: string) => void;
  onPoPageChange: (page: number) => void;
  onOpenNewPurchaseOrder: () => void;
  onOpenEditPurchaseOrder: (poId: number) => void;
  onOpenReceiveModal: (poId: number, poCode: string) => void;
  onViewPdf: (docType: ErpDocKind, docId: number) => void;
}

export const ErpPurchaseOrdersListView: React.FC<ErpPurchaseOrdersListViewProps> = ({
  poList,
  poQ,
  poStatusFilter,
  poPage,
  onPoQChange,
  onPoStatusFilterChange,
  onPoPageChange,
  onOpenNewPurchaseOrder,
  onOpenEditPurchaseOrder,
  onOpenReceiveModal,
  onViewPdf,
}) => {
  const poPaged = paginateItems(poList, poPage);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--sky">
            <Receipt />
          </span>
          <div>
            <h2 className="cust-card-title">Purchase Orders</h2>
            <p className="cust-card-sub">
              Manage supplier purchase orders, inventory receiving, and vendor invoices
            </p>
          </div>
          <span className="cust-count-pill">{poList.length} orders</span>
        </div>
        <div className="cust-card-head__right">
          <button type="button" onClick={onOpenNewPurchaseOrder} className="cust-btn cust-btn--primary">
            <Plus /> New Purchase Order
          </button>
        </div>
      </div>

      <div className="cust-toolbar">
        <div className="cust-search">
          <Search />
          <input
            type="text"
            placeholder="Search PO#, Vendor, Ref..."
            value={poQ}
            onChange={(e) => {
              onPoQChange(e.target.value);
              onPoPageChange(1);
            }}
            className="cust-input"
          />
        </div>
        <select
          value={poStatusFilter}
          onChange={(e) => {
            onPoStatusFilterChange(e.target.value);
            onPoPageChange(1);
          }}
          className="cust-select"
        >
          <option value="All">All Statuses</option>
          <option value="Not Received">Not Received</option>
          <option value="Received">Received</option>
          <option value="Billed">Billed</option>
          <option value="Cancelled">Cancelled</option>
        </select>
      </div>

      <div className="cust-table-scroll">
        <table className="cust-table">
          <thead>
            <tr className="cust-col-row">
              <th>PO Code</th>
              <th>Date</th>
              <th>Vendor</th>
              <th>Ref. Number</th>
              <th className="cust-right">Total</th>
              <th>Status</th>
              <th>Supplier Inv #</th>
              <th className="cust-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            {!poPaged.pageItems.length ? (
              <tr>
                <td colSpan={8} className="cust-empty-cell">
                  <div className="cust-empty-box">No purchase orders found.</div>
                </td>
              </tr>
            ) : (
              poPaged.pageItems.map((r, idx) => {
                const canReceive = r.status === 'Not Received' || r.status === 'Partially Received';
                return (
                  <tr key={r.po_id}>
                    <td>
                      <span className="cust-no-chip">{r.po_code}</span>
                    </td>
                    <td>
                      <span className="cust-plain">{r.po_date}</span>
                    </td>
                    <td>
                      <div className="cust-pharm-cell">
                        <span className={`cust-avatar ${avatarToneClass(r.vendor_id ?? idx)}`}>
                          {getInitials(r.vendor_name)}
                        </span>
                        <span className="cust-pharm-name">{r.vendor_name}</span>
                      </div>
                    </td>
                    <td>
                      {r.ref_number ? (
                        <span className="cust-plain">{r.ref_number}</span>
                      ) : (
                        <span className="cust-empty-dash">—</span>
                      )}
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
                    <td>
                      <StatusBadge status={r.status} />
                      {r.cancel_request_status === 'Pending' && (
                        <div className="cust-sub text-rose-600 dark:text-rose-400 font-semibold">
                          Cancel Requested
                        </div>
                      )}
                    </td>
                    <td>
                      {r.supplier_invoice_no ? (
                        <span className="cust-mono">{r.supplier_invoice_no}</span>
                      ) : (
                        <span className="cust-empty-dash">—</span>
                      )}
                    </td>
                    <td className="cust-right">
                      <div className="cust-row-actions">
                        <button
                          type="button"
                          onClick={() => onOpenEditPurchaseOrder(r.po_id)}
                          className="cust-icon-btn"
                          title={r.status === 'Billed' ? 'View Purchase Order' : 'Edit Purchase Order'}
                          aria-label={r.status === 'Billed' ? 'View' : 'Edit'}
                        >
                          {r.status === 'Billed' ? <Eye /> : <Pencil />}
                        </button>
                        {canReceive && (
                          <button
                            type="button"
                            onClick={() => onOpenReceiveModal(r.po_id, r.po_code)}
                            className="cust-icon-btn cust-icon-btn--warning erp-icon-btn--amber-rest"
                            title="Receive PO into Inventory"
                            aria-label="Receive"
                          >
                            <ArrowDownToLine />
                          </button>
                        )}
                        <button
                          type="button"
                          onClick={() => onViewPdf('po', r.po_id)}
                          className="cust-icon-btn"
                          title="View Purchase Order PDF"
                          aria-label="View Purchase Order PDF"
                        >
                          <FileText />
                        </button>
                        <a
                          href={erpService.documentPdfUrl('po', r.po_id, true)}
                          download
                          className="cust-icon-btn cust-icon-btn--teal"
                          title="Download Purchase Order PDF"
                          aria-label="Download Purchase Order PDF"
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
      <Pagination page={poPaged.safePage} limit={ERP_PAGE_SIZE} total={poList.length} onPageChange={onPoPageChange} />
    </section>
  );
};

interface ErpReceivingNotesListViewProps {
  rnList: any[];
  rnQ: string;
  rnStatusFilter: string;
  rnPage: number;
  busyAction: boolean;
  onRnQChange: (val: string) => void;
  onRnStatusFilterChange: (val: string) => void;
  onRnPageChange: (page: number) => void;
  onMarkRnBilled: (rnId: number) => void;
}

export const ErpReceivingNotesListView: React.FC<ErpReceivingNotesListViewProps> = ({
  rnList,
  rnQ,
  rnStatusFilter,
  rnPage,
  busyAction,
  onRnQChange,
  onRnStatusFilterChange,
  onRnPageChange,
  onMarkRnBilled,
}) => {
  const rnPaged = paginateItems(rnList, rnPage);

  return (
    <section className="cust-card">
      <div className="cust-card-head">
        <div className="cust-card-head__left">
          <span className="cust-card-icon cust-card-icon--amber">
            <Package />
          </span>
          <div>
            <h2 className="cust-card-title">Receiving Notes (Inventory)</h2>
            <p className="cust-card-sub">Confirm supplier deliveries and mark received inventory notes as billed</p>
          </div>
          <span className="cust-count-pill cust-count-pill--amber">{rnList.length} notes</span>
        </div>
      </div>

      <div className="cust-toolbar">
        <div className="cust-search">
          <Search />
          <input
            type="text"
            placeholder="Search RN#, PO#, Supplier Inv..."
            value={rnQ}
            onChange={(e) => {
              onRnQChange(e.target.value);
              onRnPageChange(1);
            }}
            className="cust-input"
          />
        </div>
        <select
          value={rnStatusFilter}
          onChange={(e) => {
            onRnStatusFilterChange(e.target.value);
            onRnPageChange(1);
          }}
          className="cust-select"
        >
          <option value="All">All Statuses</option>
          <option value="To Bill">To Bill</option>
          <option value="Billed">Billed</option>
        </select>
      </div>

      <div className="cust-table-scroll">
        <table className="cust-table">
          <thead>
            <tr className="cust-col-row">
              <th>RN Code</th>
              <th>Receive Date</th>
              <th>PO Code</th>
              <th>Vendor</th>
              <th>Supplier Inv #</th>
              <th className="cust-right">Total</th>
              <th>Status</th>
              <th className="cust-right">Action</th>
            </tr>
          </thead>
          <tbody>
            {!rnPaged.pageItems.length ? (
              <tr>
                <td colSpan={8} className="cust-empty-cell">
                  <div className="cust-empty-box">No receiving notes found.</div>
                </td>
              </tr>
            ) : (
              rnPaged.pageItems.map((r, idx) => (
                <tr key={r.rn_id}>
                  <td>
                    <span className="cust-no-chip">{r.rn_code}</span>
                  </td>
                  <td>
                    <span className="cust-plain">{r.receive_date}</span>
                  </td>
                  <td>
                    <span className="cust-no-chip">{r.po_code}</span>
                  </td>
                  <td>
                    <div className="cust-pharm-cell">
                      <span className={`cust-avatar ${avatarToneClass(r.vendor_name || idx)}`}>
                        {getInitials(r.vendor_name)}
                      </span>
                      <span className="cust-pharm-name">{r.vendor_name}</span>
                    </div>
                  </td>
                  <td>
                    <span className="cust-mono">{r.supplier_invoice_no}</span>
                  </td>
                  <td className="cust-right cust-num">{fmtMoney(r.total_amount)}</td>
                  <td>
                    <StatusBadge status={r.status} />
                  </td>
                  <td className="cust-right">
                    {r.status === 'To Bill' ? (
                      <div className="cust-row-actions">
                        <button
                          type="button"
                          disabled={busyAction}
                          onClick={() => onMarkRnBilled(r.rn_id)}
                          className="cust-icon-btn cust-icon-btn--teal erp-icon-btn--teal-rest"
                          title="Mark Billed"
                          aria-label="Mark Billed"
                        >
                          <CheckCircle2 />
                        </button>
                      </div>
                    ) : (
                      <span className="cust-status-pill cust-status-pill--active">Billed</span>
                    )}
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
      <Pagination page={rnPaged.safePage} limit={ERP_PAGE_SIZE} total={rnList.length} onPageChange={onRnPageChange} />
    </section>
  );
};
