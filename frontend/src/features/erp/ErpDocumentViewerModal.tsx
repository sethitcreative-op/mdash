import React, { useCallback, useEffect, useState } from 'react';
import {
  ChevronDown,
  ChevronRight,
  Download,
  ExternalLink,
  FileEdit,
  FileText,
  Mail,
  Pencil,
  Printer,
  RotateCcw,
  Send,
} from 'lucide-react';
import { Modal } from '../../components/Modal';
import { erpService } from '../../services';
import { useAuth } from '../../context/AuthContext';
import { useCompanySettings } from '../../context/CompanySettingsContext';
import { useToast } from '../../context/ToastContext';
import type {
  ErpDocCustomization,
  ErpDocKind,
  ErpDocumentPayload,
  LegacyInvoiceParseResult,
} from '../../types';
import { ErpDocumentSheet } from './ErpDocPreview';
import {
  LegacyInvoiceImportPanel,
  type LegacyImportDraft,
} from './LegacyInvoiceImportPanel';

const DOC_LABEL: Record<ErpDocKind, string> = {
  inv: 'Invoice',
  quote: 'Quote',
  so: 'Sales Order',
  po: 'Purchase Order',
  cm: 'Credit Memo',
};

const appendCacheBust = (url: string, nonce: number | string) =>
  `${url}${url.includes('?') ? '&' : '?'}_t=${nonce}`;

const OnOffSwitch: React.FC<{ checked: boolean; onChange: (val: boolean) => void; label?: string }> = ({
  checked,
  onChange,
  label,
}) => (
  <button
    type="button"
    role="switch"
    aria-checked={checked}
    aria-label={label}
    onClick={() => onChange(!checked)}
    className={`relative inline-flex h-6 w-14 items-center rounded-md border transition-colors ${
      checked
        ? 'bg-blue-500 border-blue-600 text-white justify-start pl-2'
        : 'bg-slate-200 dark:bg-slate-700 border-slate-300 dark:border-slate-600 text-slate-600 dark:text-slate-300 justify-end pr-2'
    }`}
  >
    <span className="text-[10px] font-bold tracking-wide select-none">{checked ? 'ON' : 'OFF'}</span>
    <span
      className={`absolute top-0.5 bottom-0.5 w-5 rounded bg-white shadow transition-all ${
        checked ? 'right-0.5' : 'left-0.5'
      }`}
    />
  </button>
);

const AccordionSection: React.FC<{
  title: string;
  isOpen: boolean;
  onToggle: () => void;
  children: React.ReactNode;
}> = ({ title, isOpen, onToggle, children }) => (
  <div className="border border-slate-200 dark:border-slate-700 rounded-md overflow-hidden bg-white dark:bg-slate-900">
    <button
      type="button"
      onClick={onToggle}
      className={`w-full px-3.5 py-2.5 flex items-center justify-between text-sm font-medium transition-colors ${
        isOpen
          ? 'bg-blue-500 text-white'
          : 'bg-white dark:bg-slate-900 text-blue-600 dark:text-blue-400 hover:bg-slate-50 dark:hover:bg-slate-800/60'
      }`}
    >
      <span>{title}</span>
      {isOpen ? <ChevronDown className="w-4 h-4" /> : <ChevronRight className="w-4 h-4" />}
    </button>
    {isOpen && <div className="p-3.5 space-y-3 border-t border-slate-200 dark:border-slate-700">{children}</div>}
  </div>
);

export const ErpDocumentViewerModal: React.FC<{
  open: boolean;
  docType: ErpDocKind;
  docId: number;
  onClose: () => void;
  onDocumentUpdated?: () => void;
}> = ({ open, docType, docId, onClose, onDocumentUpdated }) => {
  const { user } = useAuth();
  const canCustomize = user?.role !== 'EMPLOYEE';
  const { notify } = useToast();
  const { settings: siteCompany } = useCompanySettings();
  const companyDisplay = (siteCompany.company_name || 'Medical General Products, LLC').trim();
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const [mode, setMode] = useState<'view' | 'customize' | 'import'>('view');
  const [previewTab, setPreviewTab] = useState<'template' | 'original'>('template');
  const [doc, setDoc] = useState<ErpDocumentPayload | null>(null);
  const [savedSettings, setSavedSettings] = useState<ErpDocCustomization | null>(null);
  const [draft, setDraft] = useState<ErpDocCustomization | null>(null);
  const [saveScope, setSaveScope] = useState<'document' | 'doc_type'>('document');
  const [refreshNonce, setRefreshNonce] = useState(0);
  const [uploadImgFailed, setUploadImgFailed] = useState(false);

  // Legacy PDF import review state
  const [parsingLegacy, setParsingLegacy] = useState(false);
  const [legacyMeta, setLegacyMeta] = useState<LegacyInvoiceParseResult | null>(null);
  const [legacyDraft, setLegacyDraft] = useState<LegacyImportDraft | null>(null);

  // Accordion state inside Customize mode
  const [globalOpen, setGlobalOpen] = useState<'appearance' | 'header' | 'bottom' | null>('appearance');
  const [docOpen, setDocOpen] = useState<'header' | 'table' | 'bottom' | null>('header');

  // Inline Email panel inside View mode
  const [emailOpen, setEmailOpen] = useState(false);
  const [emailTo, setEmailTo] = useState('');
  const [emailSubject, setEmailSubject] = useState('');
  const [emailBody, setEmailBody] = useState('');
  const [sendingEmail, setSendingEmail] = useState(false);

  const loadDocument = useCallback(async () => {
    if (!open || !docId) return;
    setLoading(true);
    try {
      const res = await erpService.getDocumentCustomization(docType, docId);
      const data = res?.data;
      if (data) {
        setSavedSettings(data.settings);
        setDraft(data.settings);
        if (data.document) {
          setDoc(data.document);
          const isUnimportedLegacyInv =
            data.document.docType === 'inv' &&
            Boolean(data.document.isLegacyInvoice) &&
            Boolean(data.document.uploadedFileUrl) &&
            !data.document.hasOwnItems &&
            !data.document.hasCustomSettings;
          setPreviewTab(isUnimportedLegacyInv ? 'original' : 'template');
          setEmailTo(data.document.recipientEmail || '');
          setEmailSubject(`${DOC_LABEL[docType]} #${String(data.document.docNumber || '').replace(/^[#\s]+/, '')} - ${companyDisplay}`);
          setEmailBody(
            `Hello,\n\nPlease find attached ${DOC_LABEL[docType]} #${String(data.document.docNumber || '').replace(/^[#\s]+/, '')} from ${companyDisplay}.\n\nThank you.`
          );
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load document PDF preview.', 'error');
      onClose();
    } finally {
      setLoading(false);
    }
  }, [open, docType, docId, notify, onClose, companyDisplay]);

  useEffect(() => {
    if (!open) return;
    setMode('view');
    setEmailOpen(false);
    setSaveScope('document');
    setUploadImgFailed(false);
    setLegacyMeta(null);
    setLegacyDraft(null);
    loadDocument();
  }, [open, loadDocument]);

  const handleOpenLegacyImport = async () => {
    if (!docId || docType !== 'inv') return;
    setParsingLegacy(true);
    try {
      const res = await erpService.parseLegacyInvoice(docId);
      const data = res?.data;
      if (!data) {
        notify('Unable to parse legacy invoice PDF.', 'error');
        return;
      }
      setLegacyMeta(data);
      setLegacyDraft({
        invoice_date: data.invoice_date || '',
        payment_terms: data.payment_terms || 'Due on receipt',
        source_so_code: data.source_so_code || '',
        document_note: data.document_note || '',
        status: data.effective_status === 'Paid' ? 'Paid' : 'Unpaid',
        items: (data.parsed?.items || []).map((it) => ({
          product_id: it.product_id ?? null,
          sku: it.sku || '',
          description: it.description || '',
          pack_qty: Number(it.pack_qty || 1),
          qty: Number(it.qty || 1),
          unit_price: Number(it.unit_price || 0),
          discount_pct: Number(it.discount_pct || 0),
          location: it.location || 'MAIN WAREHOUSE',
        })),
      });
      setMode('import');
    } catch (err: any) {
      notify(err?.message || 'Unable to parse legacy invoice PDF.', 'error');
    } finally {
      setParsingLegacy(false);
    }
  };

  const handleSaveLegacyImport = async () => {
    if (!legacyDraft || !docId) return;
    const validItems = legacyDraft.items.filter((it) => (it.description || '').trim() !== '');
    if (validItems.length === 0) {
      notify('Please include at least one line item with a description.', 'warning');
      return;
    }
    setSaving(true);
    try {
      const res = await erpService.importLegacyInvoice({
        erp_invoice_id: docId,
        invoice_date: legacyDraft.invoice_date,
        payment_terms: legacyDraft.payment_terms,
        source_so_code: legacyDraft.source_so_code,
        document_note: legacyDraft.document_note,
        status: legacyMeta?.can_verify_paid && legacyMeta.erp_status !== 'Cancelled' ? legacyDraft.status : undefined,
        items: validItems,
      });
      notify(res?.message || 'Legacy invoice imported and saved.', 'success');
      setMode('view');
      setRefreshNonce((n) => n + 1);
      await loadDocument();
      setPreviewTab('template');
      onDocumentUpdated?.();
    } catch (err: any) {
      notify(err?.message || 'Failed to save imported legacy invoice.', 'error');
    } finally {
      setSaving(false);
    }
  };

  const setField = <K extends keyof ErpDocCustomization>(key: K, value: ErpDocCustomization[K]) => {
    setDraft((prev) => (prev ? { ...prev, [key]: value } : prev));
  };

  const handleSaveCustomization = async () => {
    if (!draft) return;
    setSaving(true);
    try {
      const res = await erpService.saveDocumentCustomization(docType, docId, draft, saveScope);
      const next = res?.data?.settings || draft;
      setSavedSettings(next);
      setDraft(next);
      setRefreshNonce((n) => n + 1);
      setMode('view');
      setPreviewTab('template');
      await loadDocument();
      setPreviewTab('template');
      onDocumentUpdated?.();
      notify(res?.message || 'Document customization saved.', 'success');
    } catch (err: any) {
      notify(err?.message || 'Failed to save document customization.', 'error');
    } finally {
      setSaving(false);
    }
  };

  const handleReset = async (section: 'global' | 'document') => {
    setSaving(true);
    try {
      const res = await erpService.resetDocumentCustomization(docType, docId, section);
      if (res?.data?.settings) {
        setSavedSettings(res.data.settings);
        setDraft(res.data.settings);
        setRefreshNonce((n) => n + 1);
      }
      notify(`${section === 'global' ? 'Global' : DOC_LABEL[docType]} settings reset to defaults.`, 'info');
    } catch (err: any) {
      notify(err?.message || 'Unable to reset settings.', 'error');
    } finally {
      setSaving(false);
    }
  };

  const hasLegacyOriginal = Boolean(doc?.docType === 'inv' && doc?.isLegacyInvoice && doc?.uploadedFileUrl);
  const isLegacyFileMissing = Boolean(
    doc?.docType === 'inv' && doc?.isLegacyInvoice && !doc?.uploadedFileUrl && doc?.uploadedFileMissing
  );
  const isShowingOriginalFile = Boolean(previewTab === 'original' && hasLegacyOriginal);
  const uploadedIsPdf = doc?.uploadedIsPdfExt !== false;
  const effectiveMode = mode;

  const handlePrint = () => {
    const rawUrl =
      isShowingOriginalFile && doc?.uploadedFileUrl
        ? doc.uploadedFileUrl
        : erpService.documentPdfUrl(docType, docId, false);
    const pdfUrl = appendCacheBust(rawUrl, Date.now());
    const iframe = document.createElement('iframe');
    iframe.style.position = 'fixed';
    iframe.style.width = '0';
    iframe.style.height = '0';
    iframe.style.border = '0';
    iframe.src = pdfUrl;
    document.body.appendChild(iframe);
    iframe.onload = () => {
      try {
        iframe.contentWindow?.focus();
        iframe.contentWindow?.print();
      } catch {
        window.open(pdfUrl, '_blank', 'noopener,noreferrer');
      }
      window.setTimeout(() => iframe.remove(), 60000);
    };
  };

  const handleSendEmail = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!emailTo.trim()) {
      notify('Please enter a recipient email address.', 'warning');
      return;
    }
    setSendingEmail(true);
    try {
      const res = await erpService.emailDocument(docType, docId, emailTo.trim(), emailSubject.trim(), emailBody);
      notify(res?.message || `Document emailed to ${emailTo.trim()}.`, 'success');
      setEmailOpen(false);
    } catch (err: any) {
      notify(err?.message || 'Unable to email document PDF.', 'error');
    } finally {
      setSendingEmail(false);
    }
  };

  const activeCustom = effectiveMode === 'customize' ? draft : savedSettings;
  const docLabel = DOC_LABEL[docType] || 'Document';
  const cleanNum = String(doc?.docNumber || '').replace(/^[#\s]+/, '');
  const pdfInlineUrl =
    isShowingOriginalFile && doc?.uploadedFileUrl
      ? appendCacheBust(doc.uploadedFileUrl, refreshNonce)
      : appendCacheBust(erpService.documentPdfUrl(docType, docId, false), refreshNonce);
  const pdfDownloadUrl =
    isShowingOriginalFile && doc?.uploadedDownloadUrl
      ? appendCacheBust(doc.uploadedDownloadUrl, refreshNonce)
      : appendCacheBust(erpService.documentPdfUrl(docType, docId, true), refreshNonce);

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={
        effectiveMode === 'customize'
          ? `Customize ${docLabel}${cleanNum ? ` # ${cleanNum}` : ''}`
          : effectiveMode === 'import'
            ? `Import & Edit Legacy ${docLabel}${cleanNum ? ` # ${cleanNum}` : ''}`
            : `${docLabel}${cleanNum ? ` # ${cleanNum}` : ''}`
      }
      subtitle={
        effectiveMode === 'customize'
          ? 'Customize appearance, logo, table columns, and footer notes with live preview'
          : effectiveMode === 'import'
            ? 'Verify extracted PDF line items and synced payment status before saving'
            : isShowingOriginalFile
              ? 'Preview, print, download, email, import, or customize the legacy invoice document'
              : 'View, print, download, email, or customize PDF document layout'
      }
      icon={effectiveMode === 'customize' ? <Pencil /> : effectiveMode === 'import' ? <FileEdit /> : <FileText />}
      tone="indigo"
      size="2xl"
      footer={
        effectiveMode === 'customize' ? (
          <div className="flex items-center justify-end gap-2.5 w-full">
            <button
              type="button"
              disabled={saving}
              onClick={() => {
                setDraft(savedSettings);
                setMode('view');
              }}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={saving || !draft}
              onClick={handleSaveCustomization}
              className="cust-btn cust-btn--primary"
            >
              {saving ? 'Saving...' : 'Save'}
            </button>
          </div>
        ) : effectiveMode === 'import' ? (
          <div className="flex items-center justify-end gap-2.5 w-full">
            <button
              type="button"
              disabled={saving}
              onClick={() => setMode('view')}
              className="cust-btn cust-btn--secondary"
            >
              Cancel
            </button>
            <button
              type="button"
              disabled={saving || !legacyDraft}
              onClick={handleSaveLegacyImport}
              className="cust-btn cust-btn--primary"
            >
              {saving ? 'Saving...' : 'Save & Use Editable Invoice'}
            </button>
          </div>
        ) : (
          <button type="button" onClick={onClose} className="cust-btn cust-btn--secondary">
            Close
          </button>
        )
      }
    >
      {loading || !doc || !activeCustom ? (
        <div className="py-16 text-center text-sm text-slate-500 dark:text-slate-400">
          Loading document preview...
        </div>
      ) : effectiveMode === 'import' && legacyMeta && legacyDraft ? (
        <div className="max-h-[75vh] overflow-y-auto pr-1 erp-scroll-thin">
          <LegacyInvoiceImportPanel
            parseMeta={legacyMeta}
            draft={legacyDraft}
            saving={saving}
            onChange={setLegacyDraft}
          />
        </div>
      ) : effectiveMode === 'view' ? (
        <div className="grid grid-cols-1 lg:grid-cols-[1fr_250px] gap-4 items-start">
          <div className="space-y-2.5 min-w-0">
            {hasLegacyOriginal && (
              <div className="flex flex-wrap items-center justify-between gap-2 bg-slate-100 dark:bg-slate-800/70 rounded-lg p-1.5 border border-slate-200 dark:border-slate-700">
                <div className="inline-flex rounded-md bg-white dark:bg-slate-900 p-0.5 border border-slate-200 dark:border-slate-700">
                  <button
                    type="button"
                    onClick={() => setPreviewTab('original')}
                    className={`px-3 py-1 text-xs font-semibold rounded transition-colors ${
                      previewTab === 'original'
                        ? 'bg-blue-600 text-white shadow-sm'
                        : 'text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white'
                    }`}
                  >
                    Original PDF
                  </button>
                  <button
                    type="button"
                    onClick={() => setPreviewTab('template')}
                    className={`px-3 py-1 text-xs font-semibold rounded transition-colors ${
                      previewTab === 'template'
                        ? 'bg-blue-600 text-white shadow-sm'
                        : 'text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white'
                    }`}
                  >
                    Editable Template
                  </button>
                </div>
                <span className="text-[11px] text-slate-600 dark:text-slate-300 px-2">
                  Legacy invoice • Status:{' '}
                  <strong className={doc.isPaid ? 'text-emerald-700 dark:text-emerald-300' : 'text-amber-700 dark:text-amber-300'}>
                    {doc.isPaid ? 'PAID' : doc.status || 'Pending'}
                  </strong>
                  {!doc.hasOwnItems && ' • Not imported yet'}
                </span>
              </div>
            )}

            {isLegacyFileMissing && (
              <div className="flex flex-wrap items-center justify-between gap-2 bg-amber-50 dark:bg-amber-950/40 rounded-lg px-3 py-2 border border-amber-200 dark:border-amber-800/70">
                <span className="text-xs font-medium text-amber-800 dark:text-amber-200">
                  Original uploaded file not found on server — showing Editable Template.
                </span>
                <span className="text-[11px] text-amber-700 dark:text-amber-300">
                  Legacy invoice • Status:{' '}
                  <strong>{doc.isPaid ? 'PAID' : doc.status || 'Pending'}</strong>
                  {!doc.hasOwnItems && ' • Not imported yet'}
                </span>
              </div>
            )}

            {isShowingOriginalFile ? (
              <div className="bg-slate-200 dark:bg-slate-800/80 rounded-xl p-2 overflow-hidden max-h-[75vh] flex items-center justify-center">
                {uploadedIsPdf ? (
                  <iframe
                    src={pdfInlineUrl}
                    title={`${docLabel}${cleanNum ? ` # ${cleanNum}` : ''}`}
                    className="w-full h-[72vh] rounded-lg border-0 bg-white"
                  />
                ) : !uploadImgFailed ? (
                  <img
                    src={pdfInlineUrl}
                    alt={`${docLabel}${cleanNum ? ` # ${cleanNum}` : ''}`}
                    onError={() => setUploadImgFailed(true)}
                    className="max-w-full max-h-[72vh] object-contain rounded-lg bg-white shadow"
                  />
                ) : (
                  <div className="py-16 px-6 text-center text-sm text-slate-600 dark:text-slate-300 space-y-2">
                    <div className="font-semibold">Inline preview is unavailable for this file type.</div>
                    <div>Use Download or Open original file in new tab to view it.</div>
                  </div>
                )}
              </div>
            ) : (
              <div className="bg-slate-200 dark:bg-slate-800/80 rounded-xl p-4 overflow-y-auto max-h-[75vh] erp-scroll-thin">
                <ErpDocumentSheet
                  docType={doc.docType}
                  docTitle={doc.title}
                  docNumber={doc.docNumber}
                  date={doc.date}
                  terms={doc.terms}
                  blocks={doc.blocks}
                  refLabel={doc.refLabel}
                  refValue={doc.refValue}
                  items={doc.items}
                  subtotal={doc.subtotal}
                  discRate={doc.discRate}
                  discAmt={doc.discAmt}
                  total={doc.total}
                  totalDue={doc.totalDue}
                  amountDueLabel={doc.amountDueLabel}
                  creditApplied={doc.creditApplied}
                  plannedCredit={doc.plannedCredit}
                  amountPaid={doc.amountPaid}
                  balanceDue={doc.balanceDue}
                  paymentTransactions={doc.paymentTransactions}
                  creditIssued={doc.creditIssued}
                  creditUsed={doc.creditUsed}
                  creditRemaining={doc.creditRemaining}
                  note={doc.note}
                  isPaid={doc.isPaid}
                  stampText={doc.stampText}
                  custom={activeCustom}
                />
              </div>
            )}
          </div>

          <div className="space-y-3">
            <button
              type="button"
              onClick={() => setEmailOpen((v) => !v)}
              className="w-full py-2.5 px-4 rounded-lg bg-blue-600 hover:bg-blue-700 text-white font-semibold text-sm flex items-center justify-center gap-2 transition-colors shadow-sm"
            >
              <Mail className="w-4 h-4" />
              <span>Email</span>
            </button>

            {emailOpen && (
              <form
                onSubmit={handleSendEmail}
                className="p-3 rounded-lg border border-blue-200 dark:border-blue-800 bg-blue-50/70 dark:bg-blue-950/30 space-y-2.5"
              >
                <div>
                  <label className="cust-label">Recipient Email</label>
                  <input
                    type="email"
                    required
                    value={emailTo}
                    onChange={(e) => setEmailTo(e.target.value)}
                    placeholder="customer@example.com"
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label">Subject</label>
                  <input
                    type="text"
                    value={emailSubject}
                    onChange={(e) => setEmailSubject(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label className="cust-label">Message</label>
                  <textarea
                    rows={3}
                    value={emailBody}
                    onChange={(e) => setEmailBody(e.target.value)}
                    className="cust-input erp-textarea"
                  />
                </div>
                <button
                  type="submit"
                  disabled={sendingEmail}
                  className="cust-btn cust-btn--primary w-full justify-center"
                >
                  <Send className="w-3.5 h-3.5" />
                  <span>{sendingEmail ? 'Sending...' : 'Send PDF'}</span>
                </button>
              </form>
            )}

            <button
              type="button"
              onClick={handlePrint}
              className="cust-btn cust-btn--secondary w-full justify-center"
            >
              <Printer className="w-4 h-4" />
              <span>Print</span>
            </button>

            <a
              href={pdfDownloadUrl}
              download
              className="cust-btn cust-btn--secondary w-full justify-center"
            >
              <Download className="w-4 h-4" />
              <span>Download</span>
            </a>

            {doc.uploadedFileUrl && !isShowingOriginalFile && (
              <a
                href={doc.uploadedFileUrl}
                target="_blank"
                rel="noreferrer"
                className="cust-btn cust-btn--secondary w-full justify-center"
              >
                <ExternalLink className="w-4 h-4" />
                <span>View Uploaded File</span>
              </a>
            )}

            {canCustomize && (
              <>
                <hr className="border-slate-200 dark:border-slate-800 my-1" />

                {doc.docType === 'inv' && doc.isLegacyInvoice && (
                  <button
                    type="button"
                    disabled={parsingLegacy}
                    onClick={handleOpenLegacyImport}
                    className="w-full py-2.5 px-4 rounded-lg border border-emerald-300 dark:border-emerald-700 bg-emerald-50/70 dark:bg-emerald-950/30 hover:bg-emerald-100 dark:hover:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 font-semibold text-sm flex items-center justify-center gap-2 transition-colors disabled:opacity-60"
                  >
                    <FileEdit className="w-4 h-4" />
                    <span>
                      {parsingLegacy
                        ? 'Parsing PDF...'
                        : doc.hasOwnItems
                          ? 'Re-import / Edit Items'
                          : 'Import & Edit Items'}
                    </span>
                  </button>
                )}

                <button
                  type="button"
                  onClick={() => {
                    setDraft(savedSettings);
                    setPreviewTab('template');
                    setMode('customize');
                  }}
                  className="w-full py-2.5 px-4 rounded-lg border border-blue-300 dark:border-blue-700 bg-white dark:bg-slate-900 hover:bg-blue-50 dark:hover:bg-blue-950/40 text-blue-600 dark:text-blue-400 font-semibold text-sm flex items-center justify-center gap-2 transition-colors"
                >
                  <Pencil className="w-4 h-4" />
                  <span>Customize this document</span>
                </button>
              </>
            )}

            <a
              href={pdfInlineUrl}
              target="_blank"
              rel="noreferrer"
              className="flex items-center justify-center gap-1.5 text-xs text-slate-500 dark:text-slate-400 hover:text-blue-600 dark:hover:text-blue-400 pt-1"
            >
              <ExternalLink className="w-3.5 h-3.5" />
              <span>{isShowingOriginalFile && !uploadedIsPdf ? 'Open original file in new tab' : 'Open raw PDF in new tab'}</span>
            </a>
          </div>
        </div>
      ) : (
        <div className="grid grid-cols-1 lg:grid-cols-[1.35fr_1fr] gap-4 items-start">
          <div className="bg-slate-200 dark:bg-slate-800/80 rounded-xl p-4 overflow-y-auto max-h-[73vh] erp-scroll-thin">
            <ErpDocumentSheet
              docType={doc.docType}
              docTitle={doc.title}
              docNumber={doc.docNumber}
              date={doc.date}
              terms={doc.terms}
              blocks={doc.blocks}
              refLabel={doc.refLabel}
              refValue={doc.refValue}
              items={doc.items}
              subtotal={doc.subtotal}
              discRate={doc.discRate}
              discAmt={doc.discAmt}
              total={doc.total}
              totalDue={doc.totalDue}
              amountDueLabel={doc.amountDueLabel}
              creditApplied={doc.creditApplied}
              plannedCredit={doc.plannedCredit}
              amountPaid={doc.amountPaid}
              balanceDue={doc.balanceDue}
              paymentTransactions={doc.paymentTransactions}
              creditIssued={doc.creditIssued}
              creditUsed={doc.creditUsed}
              creditRemaining={doc.creditRemaining}
              note={doc.note}
              isPaid={doc.isPaid}
              stampText={doc.stampText}
              custom={activeCustom}
            />
          </div>

          <div className="space-y-4 overflow-y-auto max-h-[73vh] pr-1 erp-scroll-thin">
            <div className="rounded-lg border border-amber-200 dark:border-amber-800/60 bg-amber-50 dark:bg-amber-950/30 p-3 text-xs text-amber-900 dark:text-amber-200 space-y-2">
              <div className="font-bold">Heads up!</div>
              <p className="leading-relaxed">
                {saveScope === 'document'
                  ? `These changes will only be applied to this ${docLabel.toLowerCase()}.`
                  : `These changes will apply as the default template for all ${docLabel}s.`}
              </p>
              <div className="flex flex-wrap gap-3 pt-1">
                <label className="inline-flex items-center gap-1.5 cursor-pointer font-medium">
                  <input
                    type="radio"
                    name="customScope"
                    checked={saveScope === 'document'}
                    onChange={() => setSaveScope('document')}
                  />
                  <span>This {docLabel.toLowerCase()} only</span>
                </label>
                <label className="inline-flex items-center gap-1.5 cursor-pointer font-medium">
                  <input
                    type="radio"
                    name="customScope"
                    checked={saveScope === 'doc_type'}
                    onChange={() => setSaveScope('doc_type')}
                  />
                  <span>Default for all {docLabel}s</span>
                </label>
              </div>
            </div>

            {/* Global Document Settings */}
            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <h4 className="text-sm font-bold text-slate-800 dark:text-slate-100">Global document settings</h4>
                <button
                  type="button"
                  disabled={saving}
                  onClick={() => handleReset('global')}
                  className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline"
                >
                  <RotateCcw className="w-3 h-3" />
                  <span>Reset</span>
                </button>
              </div>

              <AccordionSection
                title="Appearance"
                isOpen={globalOpen === 'appearance'}
                onToggle={() => setGlobalOpen(globalOpen === 'appearance' ? null : 'appearance')}
              >
                <div className="grid grid-cols-[120px_1fr] items-center gap-y-2.5 gap-x-2 text-xs">
                  <span className="text-slate-600 dark:text-slate-300">Color scheme</span>
                  <div className="flex items-center gap-2">
                    <input
                      type="color"
                      value={activeCustom.colorScheme}
                      onChange={(e) => setField('colorScheme', e.target.value.toUpperCase())}
                      className="h-8 w-14 rounded border border-slate-300 dark:border-slate-600 cursor-pointer bg-transparent p-0.5"
                    />
                    <span className="cust-mono text-slate-500 dark:text-slate-400">{activeCustom.colorScheme}</span>
                  </div>

                  <span className="text-slate-600 dark:text-slate-300">Font</span>
                  <select
                    value={activeCustom.font}
                    onChange={(e) => setField('font', e.target.value as ErpDocCustomization['font'])}
                    className="cust-select !py-1.5 !text-xs"
                  >
                    <option value="Arial">Arial</option>
                    <option value="Times">Times</option>
                    <option value="Courier">Courier</option>
                  </select>

                  <span className="text-slate-600 dark:text-slate-300">Font size</span>
                  <select
                    value={activeCustom.fontSize}
                    onChange={(e) => setField('fontSize', e.target.value as ErpDocCustomization['fontSize'])}
                    className="cust-select !py-1.5 !text-xs"
                  >
                    <option value="Small">Small</option>
                    <option value="Medium">Medium</option>
                    <option value="Large">Large</option>
                  </select>

                  <span className="text-slate-600 dark:text-slate-300">Font color</span>
                  <div className="flex items-center gap-2">
                    <input
                      type="color"
                      value={activeCustom.fontColor}
                      onChange={(e) => setField('fontColor', e.target.value.toUpperCase())}
                      className="h-8 w-14 rounded border border-slate-300 dark:border-slate-600 cursor-pointer bg-transparent p-0.5"
                    />
                    <span className="cust-mono text-slate-500 dark:text-slate-400">{activeCustom.fontColor}</span>
                  </div>

                  <span className="text-slate-600 dark:text-slate-300">Logo placement</span>
                  <div className="flex items-center gap-4">
                    {(['Above', 'Left'] as const).map((pos) => (
                      <label key={pos} className="inline-flex items-center gap-1.5 cursor-pointer">
                        <input
                          type="radio"
                          name="logoPlacement"
                          checked={activeCustom.logoPlacement === pos}
                          onChange={() => setField('logoPlacement', pos)}
                        />
                        <span>{pos}</span>
                      </label>
                    ))}
                  </div>

                  <span className="text-slate-600 dark:text-slate-300">Logo Width</span>
                  <input
                    type="range"
                    min={60}
                    max={220}
                    value={activeCustom.logoWidth}
                    onChange={(e) => setField('logoWidth', Number(e.target.value))}
                    className="w-full accent-blue-500"
                  />

                  <span className="text-slate-600 dark:text-slate-300">Logo Height</span>
                  <input
                    type="range"
                    min={45}
                    max={160}
                    value={activeCustom.logoHeight}
                    onChange={(e) => setField('logoHeight', Number(e.target.value))}
                    className="w-full accent-blue-500"
                  />

                  <span className="text-slate-600 dark:text-slate-300">Company Name</span>
                  <div>
                    <OnOffSwitch
                      label="Company Name"
                      checked={activeCustom.showCompanyName}
                      onChange={(v) => setField('showCompanyName', v)}
                    />
                  </div>

                  <span className="text-slate-600 dark:text-slate-300">Company Address</span>
                  <div>
                    <OnOffSwitch
                      label="Company Address"
                      checked={activeCustom.showCompanyAddress}
                      onChange={(v) => setField('showCompanyAddress', v)}
                    />
                  </div>
                </div>
              </AccordionSection>

              <AccordionSection
                title="Header"
                isOpen={globalOpen === 'header'}
                onToggle={() => setGlobalOpen(globalOpen === 'header' ? null : 'header')}
              >
                <div className="space-y-2.5">
                  <div>
                    <label className="cust-label">Company Name</label>
                    <input
                      type="text"
                      value={activeCustom.companyName}
                      onChange={(e) => setField('companyName', e.target.value)}
                      className="cust-input !text-xs"
                    />
                  </div>
                  <div>
                    <label className="cust-label">Company Address &amp; Contact</label>
                    <textarea
                      rows={4}
                      value={activeCustom.companyAddress}
                      onChange={(e) => setField('companyAddress', e.target.value)}
                      className="cust-input erp-textarea !text-xs"
                    />
                  </div>
                </div>
              </AccordionSection>

              <AccordionSection
                title="Bottom"
                isOpen={globalOpen === 'bottom'}
                onToggle={() => setGlobalOpen(globalOpen === 'bottom' ? null : 'bottom')}
              >
                <div className="space-y-2.5">
                  <div className="flex items-center justify-between text-xs">
                    <span className="text-slate-600 dark:text-slate-300">Payment Instructions Footer</span>
                    <OnOffSwitch
                      label="Payment Instructions Footer"
                      checked={activeCustom.showFooter}
                      onChange={(v) => setField('showFooter', v)}
                    />
                  </div>
                  <textarea
                    rows={4}
                    value={activeCustom.footerText}
                    onChange={(e) => setField('footerText', e.target.value)}
                    className="cust-input erp-textarea !text-xs"
                  />
                </div>
              </AccordionSection>
            </div>

            {/* Document-specific Settings */}
            <div className="space-y-2 pt-1">
              <div className="flex items-center justify-between">
                <h4 className="text-sm font-bold text-slate-800 dark:text-slate-100">{docLabel} settings</h4>
                <button
                  type="button"
                  disabled={saving}
                  onClick={() => handleReset('document')}
                  className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline"
                >
                  <RotateCcw className="w-3 h-3" />
                  <span>Reset</span>
                </button>
              </div>

              <AccordionSection
                title="Header"
                isOpen={docOpen === 'header'}
                onToggle={() => setDocOpen(docOpen === 'header' ? null : 'header')}
              >
                <div className="space-y-2.5 text-xs">
                  <div>
                    <label className="cust-label">Document Title</label>
                    <input
                      type="text"
                      value={activeCustom.docTitle}
                      onChange={(e) => setField('docTitle', e.target.value)}
                      placeholder={docLabel}
                      className="cust-input !text-xs"
                    />
                  </div>
                  <div className="flex items-center justify-between">
                    <span className="text-slate-600 dark:text-slate-300">Show Payment Terms</span>
                    <OnOffSwitch
                      label="Show Payment Terms"
                      checked={activeCustom.showTerms}
                      onChange={(v) => setField('showTerms', v)}
                    />
                  </div>
                  <div className="flex items-center justify-between">
                    <span className="text-slate-600 dark:text-slate-300">Show Amount Due</span>
                    <OnOffSwitch
                      label="Show Amount Due"
                      checked={activeCustom.showAmountDue}
                      onChange={(v) => setField('showAmountDue', v)}
                    />
                  </div>
                  {docType === 'inv' && (
                    <div className="flex items-center justify-between">
                      <span className="text-slate-600 dark:text-slate-300">PAID Stamp (when paid)</span>
                      <OnOffSwitch
                        label="PAID Stamp"
                        checked={activeCustom.showPaidStamp}
                        onChange={(v) => setField('showPaidStamp', v)}
                      />
                    </div>
                  )}
                </div>
              </AccordionSection>

              <AccordionSection
                title="Table"
                isOpen={docOpen === 'table'}
                onToggle={() => setDocOpen(docOpen === 'table' ? null : 'table')}
              >
                <div className="space-y-2.5 text-xs">
                  <input
                    type="text"
                    value={activeCustom.colDescLabel}
                    onChange={(e) => setField('colDescLabel', e.target.value)}
                    placeholder="Item name & description"
                    className="cust-input !text-xs"
                  />

                  <div className="flex items-center justify-between gap-2">
                    <input
                      type="text"
                      value={activeCustom.colQtyLabel}
                      onChange={(e) => setField('colQtyLabel', e.target.value)}
                      placeholder="Qty."
                      className="cust-input !text-xs flex-1"
                    />
                    <OnOffSwitch
                      label="Show Qty column"
                      checked={activeCustom.showQty}
                      onChange={(v) => setField('showQty', v)}
                    />
                  </div>

                  <div className="flex items-center justify-between gap-2">
                    <input
                      type="text"
                      value={activeCustom.colPriceLabel}
                      onChange={(e) => setField('colPriceLabel', e.target.value)}
                      placeholder="Unit price"
                      className="cust-input !text-xs flex-1"
                    />
                    <OnOffSwitch
                      label="Show Unit price column"
                      checked={activeCustom.showUnitPrice}
                      onChange={(v) => setField('showUnitPrice', v)}
                    />
                  </div>

                  <div className="flex items-center justify-between gap-2 pt-0.5">
                    <span className="text-slate-600 dark:text-slate-300">Measurement unit</span>
                    <OnOffSwitch
                      label="Measurement unit"
                      checked={activeCustom.showMeasurementUnit}
                      onChange={(v) => setField('showMeasurementUnit', v)}
                    />
                  </div>
                  {activeCustom.showMeasurementUnit && (
                    <input
                      type="text"
                      value={activeCustom.colUnitLabel}
                      onChange={(e) => setField('colUnitLabel', e.target.value)}
                      placeholder="Unit"
                      className="cust-input !text-xs"
                    />
                  )}

                  <div className="flex items-center justify-between gap-2">
                    <span className="text-slate-600 dark:text-slate-300">Product number</span>
                    <OnOffSwitch
                      label="Product number"
                      checked={activeCustom.showProductNumber}
                      onChange={(v) => setField('showProductNumber', v)}
                    />
                  </div>

                  <div>
                    <label className="cust-label">Amount Column Label</label>
                    <input
                      type="text"
                      value={activeCustom.colAmountLabel}
                      onChange={(e) => setField('colAmountLabel', e.target.value)}
                      placeholder="Amount"
                      className="cust-input !text-xs"
                    />
                  </div>
                </div>
              </AccordionSection>

              <AccordionSection
                title="Bottom"
                isOpen={docOpen === 'bottom'}
                onToggle={() => setDocOpen(docOpen === 'bottom' ? null : 'bottom')}
              >
                <div>
                  <label className="cust-label">Global {docLabel} notes</label>
                  <textarea
                    rows={4}
                    value={activeCustom.globalDocNotes}
                    onChange={(e) => setField('globalDocNotes', e.target.value)}
                    placeholder={`Additional ${docLabel.toLowerCase()} terms or notes...`}
                    className="cust-input erp-textarea !text-xs"
                  />
                </div>
              </AccordionSection>
            </div>
          </div>
        </div>
      )}
    </Modal>
  );
};
