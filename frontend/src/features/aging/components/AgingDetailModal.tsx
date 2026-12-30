import React, { useEffect, useState } from 'react';
import { Banknote, Building2, CalendarClock, ExternalLink, FileDown, FileText, Paperclip } from 'lucide-react';
import { agingService, erpService } from '../../../services';
import { fmtMoney } from '../../../lib/format';
import { Modal } from '../../../components/Modal';
import { StatusBadge } from '../../../components/StatusBadge';
import { ErpDocumentViewerModal } from '../../erp/ErpDocumentViewerModal';
import type { DetailTab } from '../agingHelpers';

interface AgingDetailModalProps {
  detailLoading: boolean;
  detailPharmacy: any;
  detailTab: DetailTab;
  onDetailTabChange: (tab: DetailTab) => void;
  monthLabel: string;
  asOfDate: string;
  timezone: string;
  canOverrideDueDate: boolean;
  highlightTrackerId?: number;
  highlightInvNo?: string;
  onOpenOverride: (trackerId: number, invNo: string, due: string) => void;
  onClose: () => void;
}

export const AgingDetailModal: React.FC<AgingDetailModalProps> = ({
  detailLoading,
  detailPharmacy,
  detailTab,
  onDetailTabChange,
  monthLabel,
  asOfDate,
  timezone,
  canOverrideDueDate,
  highlightTrackerId = 0,
  highlightInvNo = '',
  onOpenOverride,
  onClose,
}) => {
  const [docViewer, setDocViewer] = useState<{ type: 'cm' | 'inv'; id: number }>({
    type: 'cm',
    id: 0,
  });
  const modalOpen = detailLoading || Boolean(detailPharmacy);

  useEffect(() => {
    if (!modalOpen) {
      setDocViewer({ type: 'cm', id: 0 });
    }
  }, [modalOpen]);

  const detailCmCount = Number(detailPharmacy?.credit_memo_count || 0);
  const detailCmTotal = Number(detailPharmacy?.credit_memo_total || 0);
  const detailAvailCm = Number(detailPharmacy?.available_store_credit_total ?? 0);
  const detailNetAfterCm =
    detailPharmacy?.net_balance_after_cm != null
      ? Number(detailPharmacy.net_balance_after_cm)
      : Number(detailPharmacy?.balance || 0) - detailAvailCm;
  const hasExtraDetailTabs = Boolean(
    detailPharmacy &&
      (Array.isArray(detailPharmacy.future_invoices) ||
        Array.isArray(detailPharmacy.payments) ||
        Array.isArray(detailPharmacy.credit_memos))
  );

  return (
    <>
      <Modal
        open={modalOpen}
        onClose={onClose}
        disableEscape={docViewer.id > 0}
        title={detailPharmacy?.pharmacy_name || 'Pharmacy Breakdown'}
      subtitle={
        detailPharmacy
          ? `${monthLabel} • As of ${asOfDate || '--'} (${timezone || 'America/New_York'})`
          : 'Loading invoice allocations...'
      }
      size="xl"
      icon={<Building2 />}
      tone="indigo"
      footer={
        <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
          Close
        </button>
      }
    >
      {detailLoading ? (
        <div className="space-y-3 py-4">
          <span className="cust-skel-bar" style={{ width: '48%' }} />
          <span className="cust-skel-bar" />
          <span className="cust-skel-bar" />
          <div className="cust-empty-box">Loading invoice allocations...</div>
        </div>
      ) : (
        <div>
          {detailPharmacy && detailPharmacy.total_due != null && (
            <div className="ar-mini-grid">
              <div className="ar-mini-stat">
                <span>Current</span>
                <strong>{fmtMoney(detailPharmacy.current)}</strong>
              </div>
              <div className="ar-mini-stat">
                <span>1–10 Days</span>
                <strong>{fmtMoney(detailPharmacy['1_10'])}</strong>
              </div>
              <div className="ar-mini-stat">
                <span>11–30 Days</span>
                <strong>{fmtMoney(detailPharmacy['11_30'])}</strong>
              </div>
              <div className="ar-mini-stat">
                <span>31–60 Days</span>
                <strong>{fmtMoney(detailPharmacy['31_60'])}</strong>
              </div>
              <div className="ar-mini-stat">
                <span>61–90 Days</span>
                <strong>{fmtMoney(detailPharmacy['61_90'])}</strong>
              </div>
              <div className="ar-mini-stat">
                <span>90+ Days</span>
                <strong>{fmtMoney(detailPharmacy['90_plus'])}</strong>
              </div>
              <div className="ar-mini-stat">
                <span>Total Due</span>
                <strong>{fmtMoney(detailPharmacy.total_due)}</strong>
              </div>
              <div className="ar-mini-stat">
                <span>Collected</span>
                <strong>{fmtMoney(detailPharmacy.collected)}</strong>
              </div>
              <div className="ar-mini-stat">
                <span>Balance</span>
                <strong>{fmtMoney(detailPharmacy.balance)}</strong>
              </div>
              {(detailCmCount > 0 || detailAvailCm > 0.004) && (
                <>
                  <div className="ar-mini-stat ar-mini-stat--cm">
                    <span>Avail. CM Credit</span>
                    <strong>-{fmtMoney(detailAvailCm)}</strong>
                  </div>
                  <div className="ar-mini-stat ar-mini-stat--net">
                    <span>Net After CM</span>
                    <strong>{fmtMoney(detailNetAfterCm)}</strong>
                  </div>
                </>
              )}
            </div>
          )}

          {(detailCmCount > 0 || detailAvailCm > 0.004) && (
            <div className="ar-cm-banner">
              <div className="ar-cm-banner__left">
                <span className="ar-cm-banner__icon" aria-hidden="true">
                  <Banknote />
                </span>
                <div>
                  <div className="ar-cm-banner__title">
                    {detailCmCount} Active/Legacy Credit {detailCmCount === 1 ? 'Memo' : 'Memos'} on file (
                    {fmtMoney(detailCmTotal)} issued; {fmtMoney(detailAvailCm)} unapplied store credit)
                  </div>
                  <div className="ar-cm-banner__sub">
                    AR Balance ({fmtMoney(detailPharmacy?.balance)}) minus Available CM Credit (-
                    {fmtMoney(detailAvailCm)}) = Net Balance {fmtMoney(detailNetAfterCm)}
                  </div>
                </div>
              </div>
              {hasExtraDetailTabs && (
                <button
                  type="button"
                  onClick={() => onDetailTabChange('credit_memos')}
                  className="cust-btn cust-btn--review cust-btn--sm"
                >
                  <span>View Credit Memos</span>
                </button>
              )}
            </div>
          )}

          {hasExtraDetailTabs && (
            <div className="cust-tabs ar-modal-tabs-bar" role="tablist">
              <button
                type="button"
                role="tab"
                aria-selected={detailTab === 'invoices'}
                onClick={() => onDetailTabChange('invoices')}
                className={`cust-tab ${detailTab === 'invoices' ? 'cust-tab--active' : ''}`}
              >
                <span>Invoices in Report</span>
                <span className="cust-tab__count">{(detailPharmacy?.invoices || []).length}</span>
              </button>
              <button
                type="button"
                role="tab"
                aria-selected={detailTab === 'future'}
                onClick={() => onDetailTabChange('future')}
                className={`cust-tab ${detailTab === 'future' ? 'cust-tab--active' : ''}`}
              >
                <span>Not Yet Due</span>
                <span className="cust-tab__count">{(detailPharmacy?.future_invoices || []).length}</span>
              </button>
              <button
                type="button"
                role="tab"
                aria-selected={detailTab === 'payments'}
                onClick={() => onDetailTabChange('payments')}
                className={`cust-tab ${detailTab === 'payments' ? 'cust-tab--active' : ''}`}
              >
                <span>Collected Payments</span>
                <span className="cust-tab__count">{(detailPharmacy?.payments || []).length}</span>
              </button>
              <button
                type="button"
                role="tab"
                aria-selected={detailTab === 'credit_memos'}
                onClick={() => onDetailTabChange('credit_memos')}
                className={`cust-tab ${detailTab === 'credit_memos' ? 'cust-tab--active' : ''}`}
              >
                <span>Credit Memos</span>
                <span className="cust-tab__count">{(detailPharmacy?.credit_memos || []).length}</span>
              </button>
            </div>
          )}

          {detailTab === 'invoices' && (
            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Invoice #</th>
                    <th>Date</th>
                    <th>Due Date</th>
                    <th className="cust-right">Age (d)</th>
                    <th className="cust-right">Invoice Amt</th>
                    <th className="cust-right">Paid</th>
                    <th className="cust-right">Balance</th>
                    <th className="cust-center">Status</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!(detailPharmacy?.invoices || []).length ? (
                    <tr>
                      <td colSpan={9} className="cust-empty-cell">
                        <div className="cust-empty-box">No invoices active in this month&apos;s report.</div>
                      </td>
                    </tr>
                  ) : (
                    (detailPharmacy?.invoices || []).map((inv: any) => {
                      const invAmt = inv.total_amount ?? inv.open_amount ?? inv.amount ?? 0;
                      const invPaid = inv.collected_amount ?? inv.paid_in_month ?? 0;
                      const invBal = inv.balance ?? inv.remaining_balance ?? 0;
                      const invStatus =
                        inv.paid_status ||
                        (Number(invBal) <= 0.004 && Number(invAmt) > 0 ? 'PAID' : 'UNPAID');
                      const normInv = (v: unknown) => String(v ?? '').trim().replace(/^#/, '').toUpperCase();
                      const isHighlighted =
                        (highlightTrackerId > 0 && Number(inv.mgptracker_id) === highlightTrackerId) ||
                        (highlightInvNo !== '' && normInv(inv.inv_no) === normInv(highlightInvNo));
                      const erpInvoiceId = Number(inv.erp_invoice_id || 0);
                      const invoiceFile = String(inv.invoice_file || '').trim();
                      const invoiceFileMissing = invoiceFile !== '' && inv.invoice_file_exists === false;
                      const invLabel =
                        inv.inv_no || (erpInvoiceId > 0 ? `INV-${erpInvoiceId}` : `#${inv.mgptracker_id || ''}`);
                      const useErpViewer = erpInvoiceId > 0;
                      const hasUploadedFile = invoiceFile !== '' && inv.invoice_file_exists !== false;
                      const canOverride = Boolean(canOverrideDueDate && inv.mgptracker_id);
                      const hasAnyAction = useErpViewer || hasUploadedFile || invoiceFileMissing || canOverride;

                      return (
                        <tr
                          key={inv.mgptracker_id || inv.inv_no}
                          className={isHighlighted ? 'cust-row--notif-highlight' : undefined}
                        >
                          <td>
                            <span className="cust-no-chip cust-mono">{inv.inv_no || '—'}</span>
                          </td>
                          <td>{inv.invoice_date ?? inv.date ?? '—'}</td>
                          <td>
                            {inv.due_date || '—'}
                            {inv.is_due_overridden && inv.base_due_date && (
                              <span className="ar-override-note">Orig: {inv.base_due_date}</span>
                            )}
                          </td>
                          <td className="cust-right cust-num">{inv.age_days ?? '—'}</td>
                          <td className="cust-right cust-num">{fmtMoney(invAmt)}</td>
                          <td className="cust-right cust-num ar-cell-collected">{fmtMoney(invPaid)}</td>
                          <td className="cust-right cust-num ar-cell-balance">{fmtMoney(invBal)}</td>
                          <td className="cust-center">
                            <StatusBadge status={invStatus} />
                          </td>
                          <td className="cust-right">
                            {hasAnyAction ? (
                              <div className="cust-row-actions">
                                {useErpViewer ? (
                                  <>
                                    <button
                                      type="button"
                                      onClick={() => setDocViewer({ type: 'inv', id: erpInvoiceId })}
                                      className="cust-icon-btn"
                                      title={
                                        invoiceFileMissing
                                          ? `View Editable Invoice Template (${invLabel}) — uploaded file not found`
                                          : `View Invoice (${invLabel})`
                                      }
                                      aria-label={
                                        invoiceFileMissing
                                          ? `View editable invoice template for ${invLabel}`
                                          : `View invoice PDF for ${invLabel}`
                                      }
                                    >
                                      <FileText className="ar-pdf-icon" />
                                    </button>
                                    <a
                                      href={erpService.documentPdfUrl('inv', erpInvoiceId, true)}
                                      download
                                      className="cust-icon-btn cust-icon-btn--teal"
                                      title={`Download Invoice PDF (${invLabel})`}
                                      aria-label={`Download invoice PDF for ${invLabel}`}
                                    >
                                      <FileDown />
                                    </a>
                                    {hasUploadedFile && (
                                      <a
                                        href={agingService.invoiceFileUrl(invoiceFile, 'preview')}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="cust-icon-btn cust-icon-btn--primary"
                                        title={`View Uploaded Invoice PDF (${invLabel})`}
                                        aria-label={`View uploaded invoice PDF for ${invLabel}`}
                                      >
                                        <ExternalLink />
                                      </a>
                                    )}
                                  </>
                                ) : hasUploadedFile ? (
                                    <>
                                      <a
                                        href={agingService.invoiceFileUrl(invoiceFile, 'preview')}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="cust-icon-btn"
                                        title={`View Invoice PDF (${invLabel})`}
                                        aria-label={`View invoice PDF for ${invLabel}`}
                                      >
                                        <FileText className="ar-pdf-icon" />
                                      </a>
                                      <a
                                        href={agingService.invoiceFileUrl(invoiceFile, 'download')}
                                        download
                                        className="cust-icon-btn cust-icon-btn--teal"
                                        title={`Download Invoice PDF (${invLabel})`}
                                        aria-label={`Download invoice PDF for ${invLabel}`}
                                      >
                                        <FileDown />
                                      </a>
                                    </>
                                ) : (
                                  invoiceFileMissing && (
                                    <button
                                      type="button"
                                      disabled
                                      className="cust-icon-btn opacity-40 cursor-not-allowed"
                                      title={`Uploaded file not found on server (${invLabel}) and no ERP invoice record is linked`}
                                      aria-label={`Uploaded file not found for ${invLabel}`}
                                    >
                                      <FileText className="ar-pdf-icon" />
                                    </button>
                                  )
                                )}
                                {canOverride && (
                                  <button
                                    type="button"
                                    onClick={() => onOpenOverride(inv.mgptracker_id, inv.inv_no, inv.due_date || '')}
                                    className="cust-icon-btn cust-icon-btn--warning"
                                    title="Override Due Date"
                                    aria-label={`Override due date for ${inv.inv_no}`}
                                  >
                                    <CalendarClock />
                                  </button>
                                )}
                              </div>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
          )}

          {detailTab === 'future' && (
            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Invoice #</th>
                    <th>Date</th>
                    <th>Terms</th>
                    <th>Due Date</th>
                    <th className="cust-right">Amount</th>
                    <th>Appears In</th>
                  </tr>
                </thead>
                <tbody>
                  {!(detailPharmacy?.future_invoices || []).length ? (
                    <tr>
                      <td colSpan={6} className="cust-empty-cell">
                        <div className="cust-empty-box">No future-dated invoices pending entry.</div>
                      </td>
                    </tr>
                  ) : (
                    (detailPharmacy?.future_invoices || []).map((finv: any) => (
                      <tr key={finv.mgptracker_id || finv.inv_no}>
                        <td>
                          <span className="cust-no-chip cust-mono">{finv.inv_no || '—'}</span>
                        </td>
                        <td>{finv.date ?? finv.invoice_date ?? '—'}</td>
                        <td>{finv.terms_display || finv.terms_label || 'NET30'}</td>
                        <td>{finv.due_date || '—'}</td>
                        <td className="cust-right cust-num">{fmtMoney(finv.amount ?? finv.total_amount ?? 0)}</td>
                        <td>
                          <StatusBadge status="OPEN" />
                          <span className="cust-sub">
                            {(finv.tags && finv.tags[0]) ||
                              (finv.orig_month_label || finv.orig_month
                                ? `Appears in ${finv.orig_month_label || finv.orig_month}`
                                : '')}
                          </span>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          )}

          {detailTab === 'payments' && (
            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Payment Date</th>
                    <th>Invoice #</th>
                    <th className="cust-right">Amount</th>
                    <th>Transaction #</th>
                    <th className="cust-center">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {!(detailPharmacy?.payments || []).length ? (
                    <tr>
                      <td colSpan={5} className="cust-empty-cell">
                        <div className="cust-empty-box">No collected payments applied in this month.</div>
                      </td>
                    </tr>
                  ) : (
                    (detailPharmacy?.payments || []).map((pay: any, idx: number) => (
                      <tr key={pay.proc_trackerid || `${pay.trans_number}-${idx}`}>
                        <td>{pay.date || '—'}</td>
                        <td>
                          <span className="cust-no-chip cust-mono">{pay.inv_number || '—'}</span>
                        </td>
                        <td className="cust-right cust-num ar-cell-collected">{fmtMoney(pay.amount)}</td>
                        <td className="cust-mono">{pay.trans_number || '—'}</td>
                        <td className="cust-center">
                          <StatusBadge status={pay.status || 'PAID'} />
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          )}

          {detailTab === 'credit_memos' && (
            <div className="cust-table-scroll">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th>Credit No.</th>
                    <th>Date</th>
                    <th>Recorded Pharmacy</th>
                    <th>Status</th>
                    <th className="cust-right">Original Credit</th>
                    <th className="cust-right">Avail. Remaining</th>
                    <th>Uploaded By</th>
                    <th className="cust-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {!(detailPharmacy?.credit_memos || []).length ? (
                    <tr>
                      <td colSpan={8} className="cust-empty-cell">
                        <div className="cust-empty-box">No credit memos recorded for this period.</div>
                      </td>
                    </tr>
                  ) : (
                    (detailPharmacy?.credit_memos || []).map((cm: any) => {
                      const cmId = Number(cm.creditmemo_id || 0);
                      const cmLabel = cm.credit_no || (cmId > 0 ? `CM-${cmId}` : 'Credit Memo');
                      const uploadedCmFile = String(cm.creditfile || '').trim();
                      const uploadedIrFile = String(cm.ir_file || '').trim();
                      const hasPdfAction = cmId > 0 || uploadedCmFile !== '' || uploadedIrFile !== '';

                      return (
                        <tr key={cm.creditmemo_id || cm.credit_no}>
                          <td>
                            <span className="cust-no-chip cust-mono">{cmLabel}</span>
                          </td>
                          <td>{cm.date || '—'}</td>
                          <td>{cm.pharmacy_name || detailPharmacy?.pharmacy_name || '—'}</td>
                          <td>
                            <StatusBadge status={cm.status || 'Legacy'} />
                          </td>
                          <td className="cust-right cust-num">-{fmtMoney(cm.balance_credit)}</td>
                          <td className="cust-right cust-num ar-cell-collected">
                            -{fmtMoney(cm.remaining_credit ?? 0)}
                          </td>
                          <td>{cm.uploaded_by || '—'}</td>
                          <td className="cust-right">
                            {hasPdfAction ? (
                              <div className="cust-row-actions">
                                {cmId > 0 && (
                                  <>
                                    <button
                                      type="button"
                                      onClick={() => setDocViewer({ type: 'cm', id: cmId })}
                                      className="cust-btn cust-btn--secondary cust-btn--sm"
                                      title={`View Credit Memo PDF (${cmLabel})`}
                                      aria-label={`View Credit Memo PDF for ${cmLabel}`}
                                    >
                                      <FileText className="ar-pdf-icon" />
                                      <span>View PDF</span>
                                    </button>
                                    <a
                                      href={erpService.documentPdfUrl('cm', cmId, true)}
                                      download
                                      className="cust-icon-btn cust-icon-btn--teal"
                                      title={`Download Credit Memo PDF (${cmLabel})`}
                                      aria-label={`Download Credit Memo PDF for ${cmLabel}`}
                                    >
                                      <FileDown />
                                    </a>
                                  </>
                                )}
                                {uploadedCmFile !== '' && (
                                  <a
                                    href={agingService.creditMemoFileUrl(uploadedCmFile, 'preview')}
                                    target="_blank"
                                    rel="noreferrer"
                                    className={
                                      cmId > 0
                                        ? 'cust-icon-btn cust-icon-btn--primary'
                                        : 'cust-btn cust-btn--secondary cust-btn--sm'
                                    }
                                    title={`View Uploaded Credit Memo PDF (${cmLabel})`}
                                    aria-label={`View uploaded Credit Memo PDF for ${cmLabel}`}
                                  >
                                    {cmId > 0 ? (
                                      <ExternalLink />
                                    ) : (
                                      <>
                                        <FileText className="ar-pdf-icon" />
                                        <span>View PDF</span>
                                      </>
                                    )}
                                  </a>
                                )}
                                {uploadedIrFile !== '' && (
                                  <a
                                    href={agingService.incidentReportFileUrl(uploadedIrFile, 'preview')}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="cust-icon-btn cust-icon-btn--warning"
                                    title={`View Incident Report PDF (${cmLabel})`}
                                    aria-label={`View Incident Report PDF for ${cmLabel}`}
                                  >
                                    <Paperclip />
                                  </a>
                                )}
                              </div>
                            ) : (
                              <span className="cust-empty-dash">—</span>
                            )}
                          </td>
                        </tr>
                      );
                    })
                  )}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}
      </Modal>

      <ErpDocumentViewerModal
        open={docViewer.id > 0}
        docType={docViewer.type}
        docId={docViewer.id}
        onClose={() => setDocViewer({ type: 'cm', id: 0 })}
      />
    </>
  );
};
