import React, { useMemo, useRef, useState } from 'react';
import {
  AlertTriangle,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Download,
  FileSpreadsheet,
  FileText,
  Search,
  Trash2,
  Upload,
} from 'lucide-react';
import { Modal } from '../../components/Modal';
import { erpService } from '../../services';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { fmtMoney } from '../../lib/format';
import type {
  ProductImportCommitResult,
  ProductImportPreviewRow,
  ProductImportSheetInfo,
} from '../../types';

interface ImportProductsModalProps {
  open: boolean;
  onClose: () => void;
  onImported: () => void;
}

type PreviewFilter = 'all' | 'new' | 'existing' | 'warnings';

const PREVIEW_PAGE_SIZE = 50;

const FIELD_LABELS: Record<string, string> = {
  sku: 'SKU',
  name: 'Product Name',
  description: 'Description',
  collection: 'Collection',
  final_price: 'Price',
  unit_cost: 'Unit Cost',
  stock_qty: 'Stock',
  default_location: 'Location',
};

export const ImportProductsModal: React.FC<ImportProductsModalProps> = ({
  open,
  onClose,
  onImported,
}) => {
  const { user } = useAuth();
  const { notify } = useToast();
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const canManageInventory = user?.role === 'ADMIN' || user?.role === 'ACCOUNTING';

  const [file, setFile] = useState<File | null>(null);
  const [dragging, setDragging] = useState(false);
  const [parsing, setParsing] = useState(false);
  const [committing, setCommitting] = useState(false);
  const [parseError, setParseError] = useState('');

  const [format, setFormat] = useState('');
  const [sheets, setSheets] = useState<ProductImportSheetInfo[]>([]);
  const [selectedSheet, setSelectedSheet] = useState(0);
  const [detectedHeaders, setDetectedHeaders] = useState<Record<string, string>>({});
  const [truncated, setTruncated] = useState(false);

  const [rows, setRows] = useState<ProductImportPreviewRow[]>([]);
  const [selected, setSelected] = useState<Record<number, boolean>>({});
  const [duplicateMode, setDuplicateMode] = useState<'skip' | 'update'>('skip');
  const [filterMode, setFilterMode] = useState<PreviewFilter>('all');
  const [searchTerm, setSearchTerm] = useState('');
  const [previewPage, setPreviewPage] = useState(1);
  const [importResult, setImportResult] = useState<ProductImportCommitResult | null>(null);

  const resetState = () => {
    setFile(null);
    setDragging(false);
    setParseError('');
    setFormat('');
    setSheets([]);
    setSelectedSheet(0);
    setDetectedHeaders({});
    setTruncated(false);
    setRows([]);
    setSelected({});
    setDuplicateMode('skip');
    setFilterMode('all');
    setSearchTerm('');
    setPreviewPage(1);
    setImportResult(null);
    if (fileInputRef.current) {
      fileInputRef.current.value = '';
    }
  };

  const handleClose = () => {
    if (parsing || committing) return;
    resetState();
    onClose();
  };

  const applySelectionForMode = (
    parsedRows: ProductImportPreviewRow[],
    mode: 'skip' | 'update'
  ) => {
    const sel: Record<number, boolean> = {};
    parsedRows.forEach((r) => {
      if (!r.valid) {
        sel[r.row_index] = false;
      } else if (r.match_status === 'existing_sku') {
        sel[r.row_index] = mode === 'update';
      } else {
        sel[r.row_index] = !r.duplicate_in_file;
      }
    });
    setSelected(sel);
  };

  const handleParse = async (targetFile: File, sheetIndex = 0) => {
    setFile(targetFile);
    setParsing(true);
    setParseError('');
    setImportResult(null);
    setPreviewPage(1);
    try {
      const res = await erpService.parseProductImport(targetFile, sheetIndex);
      const data = res?.data;
      const parsedRows = data?.rows || [];
      setFormat(data?.format || '');
      setSheets(data?.sheets || []);
      setSelectedSheet(Number(data?.selected_sheet ?? sheetIndex));
      setDetectedHeaders(data?.detected_headers || {});
      setTruncated(Boolean(data?.truncated));
      setRows(parsedRows);
      applySelectionForMode(parsedRows, duplicateMode);
      notify(
        `Parsed ${parsedRows.length} product row(s). Review and confirm import.`,
        'info'
      );
    } catch (err: any) {
      const msg = err?.message || 'Unable to parse uploaded file.';
      setRows([]);
      setSelected({});
      setSheets([]);
      setDetectedHeaders({});
      setParseError(msg);
      notify(msg, 'error');
    } finally {
      setParsing(false);
    }
  };

  const handleDuplicateModeChange = (nextMode: 'skip' | 'update') => {
    setDuplicateMode(nextMode);
    if (rows.length > 0) {
      setSelected((prev) => {
        const next = { ...prev };
        rows.forEach((r) => {
          if (!r.valid) return;
          if (r.match_status === 'existing_sku') {
            next[r.row_index] = nextMode === 'update';
          }
        });
        return next;
      });
    }
  };

  const updateRowField = <K extends keyof ProductImportPreviewRow>(
    rowIndex: number,
    field: K,
    value: ProductImportPreviewRow[K]
  ) => {
    setRows((prev) =>
      prev.map((r) => {
        if (r.row_index !== rowIndex) return r;
        const updated = { ...r, [field]: value };
        if (field === 'name') {
          const cleanName = String(value || '').trim();
          updated.valid = cleanName.length > 0;
          updated.warnings = updated.warnings.filter((w) => w !== 'Product name is required');
          if (!updated.valid) {
            updated.warnings = ['Product name is required', ...updated.warnings];
          }
        }
        return updated;
      })
    );
  };

  const removeRow = (rowIndex: number) => {
    setRows((prev) => prev.filter((r) => r.row_index !== rowIndex));
    setSelected((prev) => {
      const next = { ...prev };
      delete next[rowIndex];
      return next;
    });
  };

  const counts = useMemo(() => {
    let newCount = 0;
    let existingCount = 0;
    let warnCount = 0;
    rows.forEach((r) => {
      if (r.match_status === 'existing_sku') existingCount++;
      else newCount++;
      if (!r.valid || r.duplicate_in_file || r.warnings.length > 0) warnCount++;
    });
    return { total: rows.length, newCount, existingCount, warnCount };
  }, [rows]);

  const filteredRows = useMemo(() => {
    const q = searchTerm.trim().toLowerCase();
    return rows.filter((r) => {
      if (filterMode === 'new' && r.match_status === 'existing_sku') return false;
      if (filterMode === 'existing' && r.match_status !== 'existing_sku') return false;
      if (filterMode === 'warnings' && r.valid && !r.duplicate_in_file && r.warnings.length === 0) {
        return false;
      }
      if (!q) return true;
      return `${r.sku} ${r.name} ${r.description} ${r.collection}`.toLowerCase().includes(q);
    });
  }, [rows, filterMode, searchTerm]);

  const totalPreviewPages = Math.max(1, Math.ceil(filteredRows.length / PREVIEW_PAGE_SIZE));
  const safePreviewPage = Math.min(Math.max(1, previewPage), totalPreviewPages);
  const pageRows = filteredRows.slice(
    (safePreviewPage - 1) * PREVIEW_PAGE_SIZE,
    safePreviewPage * PREVIEW_PAGE_SIZE
  );

  const selectedRows = useMemo(
    () => rows.filter((r) => selected[r.row_index]),
    [rows, selected]
  );
  const selectedCount = selectedRows.length;
  const allFilteredSelected =
    filteredRows.length > 0 && filteredRows.every((r) => Boolean(selected[r.row_index]));

  const toggleAllFiltered = (checked: boolean) => {
    setSelected((prev) => {
      const next = { ...prev };
      filteredRows.forEach((r) => {
        next[r.row_index] = checked && r.valid;
      });
      return next;
    });
  };

  const handleCommit = async () => {
    const picked = selectedRows.filter((r) => String(r.name || '').trim() !== '');
    if (!picked.length) {
      notify('Select at least one valid product row to import.', 'warning');
      return;
    }

    setCommitting(true);
    try {
      const res = await erpService.commitProductImport(picked, duplicateMode);
      if (res?.success && res.data) {
        setImportResult(res.data);
        const { created_count, updated_count, skipped_count } = res.data;
        const okCount = created_count + updated_count;
        notify(
          res.message ||
            `Imported ${created_count} new, updated ${updated_count}, skipped ${skipped_count}.`,
          okCount > 0 ? 'success' : 'warning'
        );
        if (okCount > 0) {
          setSelected({});
          onImported();
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Product import failed.', 'error');
    } finally {
      setCommitting(false);
    }
  };

  const detectedHeaderList = Object.entries(detectedHeaders);

  return (
    <Modal
      open={open}
      onClose={handleClose}
      title="Import Products (XLS / PDF)"
      subtitle="Upload an Excel (.xls, .xlsx), CSV, or PDF product catalog to preview, edit, and bulk add products"
      icon={<Upload />}
      tone="teal"
      size="2xl"
      footer={
        <div className="flex flex-wrap items-center justify-between gap-3 w-full">
          <a
            href={erpService.productImportTemplateUrl()}
            className="cust-btn cust-btn--export"
          >
            <Download />
            <span>CSV Template</span>
          </a>

          <div className="flex items-center gap-2.5 ml-auto">
            <button
              type="button"
              onClick={handleClose}
              disabled={parsing || committing}
              className="cust-btn cust-btn--secondary"
            >
              Close
            </button>
            {rows.length > 0 && (
              <button
                type="button"
                disabled={committing || parsing || selectedCount === 0}
                onClick={handleCommit}
                className="cust-btn cust-btn--primary"
              >
                <CheckCircle2 />
                <span>
                  {committing ? 'Importing...' : `Import ${selectedCount} Selected`}
                </span>
              </button>
            )}
          </div>
        </div>
      }
    >
      <div className="space-y-4">
        {/* Upload Dropzone */}
        <label
          onDragOver={(e) => {
            e.preventDefault();
            if (!parsing && !committing) setDragging(true);
          }}
          onDragLeave={() => setDragging(false)}
          onDrop={(e) => {
            e.preventDefault();
            setDragging(false);
            if (parsing || committing) return;
            const dropped = e.dataTransfer.files?.[0];
            if (dropped) handleParse(dropped, 0);
          }}
          className={`flex flex-col items-center justify-center gap-1.5 px-4 py-6 rounded-xl border-2 border-dashed cursor-pointer transition-colors text-center ${
            dragging
              ? 'border-teal-500 bg-teal-50/70 dark:bg-teal-950/30'
              : 'border-slate-300 dark:border-slate-700 bg-slate-50/60 dark:bg-slate-900/50 hover:border-teal-500 hover:bg-teal-50/40 dark:hover:border-teal-500 dark:hover:bg-teal-950/20'
          }`}
        >
          <div className="flex items-center gap-2 text-teal-600 dark:text-teal-400">
            <FileSpreadsheet className="w-7 h-7" />
            <FileText className="w-6 h-6 text-indigo-500 dark:text-indigo-400" />
          </div>
          <div className="text-sm font-semibold text-slate-800 dark:text-slate-100">
            {parsing
              ? 'Parsing product file...'
              : file
                ? `Selected: ${file.name} (click or drop to replace)`
                : 'Click or drag & drop an XLS, XLSX, CSV, or PDF file'}
          </div>
          <div className="text-xs text-slate-500 dark:text-slate-400">
            Supports Excel (.xls / .xlsx), CSV / TSV, and text-selectable product catalog or invoice PDFs (up to 15 MB)
          </div>
          <input
            ref={fileInputRef}
            type="file"
            accept=".xls,.xlsx,.csv,.tsv,.txt,.pdf,application/pdf,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
            className="hidden"
            disabled={parsing || committing}
            onChange={(e) => {
              const pickedFile = e.target.files?.[0];
              if (pickedFile) {
                handleParse(pickedFile, 0);
              }
              e.target.value = '';
            }}
          />
        </label>

        {/* Parse Error Banner */}
        {parseError && (
          <div className="rounded-xl border border-rose-200 dark:border-rose-800/70 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs text-rose-800 dark:text-rose-200 flex items-start gap-2.5">
            <AlertTriangle className="w-4 h-4 text-rose-600 dark:text-rose-400 shrink-0 mt-0.5" />
            <div className="space-y-1">
              <div className="font-bold">Could not extract products: {parseError}</div>
              <div className="text-[11px] opacity-90">
                Scanned or image-only PDFs cannot be parsed without selectable text. You can export the catalog as Excel (.xls / .xlsx) or use the downloadable CSV Template.
              </div>
            </div>
          </div>
        )}

        {/* Commit Result Banner */}
        {importResult && (
          <div className="rounded-xl border border-emerald-200 dark:border-emerald-800/70 bg-emerald-50 dark:bg-emerald-950/40 px-4 py-3 space-y-1.5">
            <div className="font-bold text-sm text-emerald-800 dark:text-emerald-200">
              Import Summary: {importResult.created_count} created · {importResult.updated_count} updated · {importResult.skipped_count} skipped
            </div>
            {importResult.errors?.length > 0 && (
              <ul className="text-xs text-amber-800 dark:text-amber-300 list-disc pl-4 max-h-28 overflow-y-auto">
                {importResult.errors.map((err, i) => (
                  <li key={i}>{err}</li>
                ))}
              </ul>
            )}
          </div>
        )}

        {/* Preview Controls & Editable Grid */}
        {rows.length > 0 && (
          <div className="space-y-3">
            {/* Summary Pills + Sheet Switcher + Duplicate SKU Strategy */}
            <div className="rounded-xl border border-slate-200/90 dark:border-slate-700/80 bg-slate-50/80 dark:bg-slate-800/40 p-3 space-y-2.5">
              <div className="flex flex-wrap items-center justify-between gap-2.5">
                <div className="flex flex-wrap items-center gap-2">
                  <span className="cust-count-pill">
                    {counts.total} parsed ({format.toUpperCase()})
                  </span>
                  <span className="cust-count-pill cust-count-pill--teal">
                    {counts.newCount} new
                  </span>
                  {counts.existingCount > 0 && (
                    <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">
                      {counts.existingCount} existing SKU
                    </span>
                  )}
                  {counts.warnCount > 0 && (
                    <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300">
                      {counts.warnCount} notes
                    </span>
                  )}
                  {truncated && (
                    <span className="text-xs font-medium text-amber-600 dark:text-amber-400">
                      Showing first {rows.length} rows
                    </span>
                  )}
                </div>

                <div className="flex flex-wrap items-center gap-2">
                  {sheets.length > 1 && file && (
                    <select
                      value={selectedSheet}
                      onChange={(e) => handleParse(file, Number(e.target.value))}
                      disabled={parsing || committing}
                      className="cust-select !w-auto !h-8 text-xs"
                      aria-label="Select worksheet"
                    >
                      {sheets.map((s) => (
                        <option key={s.index} value={s.index}>
                          Sheet: {s.name}
                        </option>
                      ))}
                    </select>
                  )}

                  <select
                    value={duplicateMode}
                    onChange={(e) =>
                      handleDuplicateModeChange(
                        e.target.value === 'update' ? 'update' : 'skip'
                      )
                    }
                    className="cust-select !w-auto !h-8 text-xs"
                    aria-label="Duplicate SKU handling"
                  >
                    <option value="skip">Duplicate SKUs: Skip existing (Add new only)</option>
                    <option value="update">Duplicate SKUs: Update existing &amp; add new</option>
                  </select>
                </div>
              </div>

              <div className="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-200/80 dark:border-slate-700/70">
                <div className="flex flex-wrap items-center gap-2 flex-1 min-w-0">
                  <div className="cust-search !min-w-[180px] !max-w-xs">
                    <Search />
                    <input
                      type="text"
                      value={searchTerm}
                      onChange={(e) => {
                        setSearchTerm(e.target.value);
                        setPreviewPage(1);
                      }}
                      placeholder="Filter parsed rows..."
                      className="cust-input !h-8 text-xs"
                    />
                  </div>
                  <div className="inline-flex items-center rounded-lg p-0.5 bg-slate-200/70 dark:bg-slate-700/60">
                    {(
                      [
                        ['all', `All (${counts.total})`],
                        ['new', `New (${counts.newCount})`],
                        ['existing', `Existing (${counts.existingCount})`],
                        ['warnings', `Notes (${counts.warnCount})`],
                      ] as Array<[PreviewFilter, string]>
                    ).map(([key, label]) => (
                      <button
                        key={key}
                        type="button"
                        onClick={() => {
                          setFilterMode(key);
                          setPreviewPage(1);
                        }}
                        className={`px-2.5 py-1 rounded-md text-xs font-semibold transition-all ${
                          filterMode === key
                            ? 'bg-white dark:bg-slate-900 text-slate-900 dark:text-slate-100 shadow-sm'
                            : 'text-slate-600 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white'
                        }`}
                      >
                        {label}
                      </button>
                    ))}
                  </div>
                </div>

                {detectedHeaderList.length > 0 && (
                  <div className="text-[11px] text-slate-500 dark:text-slate-400">
                    Mapped:{' '}
                    <span className="font-medium text-slate-700 dark:text-slate-200">
                      {detectedHeaderList
                        .map(([field, raw]) => `${FIELD_LABELS[field] || field} (${raw})`)
                        .join(' · ')}
                    </span>
                  </div>
                )}
              </div>
            </div>

            {/* Editable Preview Table */}
            <div className="cust-table-scroll erp-scroll-thin max-h-[380px] overflow-y-auto rounded-xl border border-slate-200 dark:border-slate-700/80">
              <table className="cust-table">
                <thead>
                  <tr className="cust-col-row">
                    <th style={{ width: 34 }}>
                      <input
                        type="checkbox"
                        checked={allFilteredSelected}
                        onChange={(e) => toggleAllFiltered(e.target.checked)}
                        aria-label="Select all visible rows"
                      />
                    </th>
                    <th>Status</th>
                    <th style={{ minWidth: 120 }}>SKU</th>
                    <th style={{ minWidth: 210 }}>Product Name</th>
                    <th style={{ minWidth: 180 }}>Description</th>
                    <th style={{ minWidth: 120 }}>Collection</th>
                    <th style={{ minWidth: 96 }} className="cust-right">Price</th>
                    {canManageInventory && (
                      <>
                        <th style={{ minWidth: 96 }} className="cust-right">Unit Cost</th>
                        <th style={{ minWidth: 74 }} className="cust-right">Stock</th>
                        <th style={{ minWidth: 130 }}>Location</th>
                      </>
                    )}
                    <th style={{ width: 42 }} className="cust-right">Drop</th>
                  </tr>
                </thead>
                <tbody>
                  {!pageRows.length ? (
                    <tr>
                      <td colSpan={canManageInventory ? 11 : 8} className="cust-empty-cell">
                        <div className="cust-empty-box">No rows match this filter.</div>
                      </td>
                    </tr>
                  ) : (
                    pageRows.map((r) => {
                      const isExisting = r.match_status === 'existing_sku';
                      return (
                        <tr key={r.row_index}>
                          <td>
                            <input
                              type="checkbox"
                              checked={Boolean(selected[r.row_index])}
                              disabled={!r.valid}
                              onChange={(e) =>
                                setSelected((prev) => ({
                                  ...prev,
                                  [r.row_index]: e.target.checked,
                                }))
                              }
                            />
                          </td>
                          <td>
                            <div className="space-y-0.5">
                              {!r.valid ? (
                                <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300">
                                  INVALID
                                </span>
                              ) : isExisting ? (
                                <span
                                  className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300"
                                  title={
                                    r.existing_name
                                      ? `Matches ${r.existing_name} (${fmtMoney(r.existing_price ?? 0)})`
                                      : 'Matches existing SKU'
                                  }
                                >
                                  EXISTS
                                </span>
                              ) : (
                                <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300">
                                  NEW
                                </span>
                              )}
                              {r.duplicate_in_file && (
                                <div className="text-[10px] text-amber-600 dark:text-amber-400">
                                  Dup in file
                                </div>
                              )}
                            </div>
                          </td>
                          <td>
                            <input
                              type="text"
                              value={r.sku}
                              placeholder="Auto"
                              onChange={(e) => updateRowField(r.row_index, 'sku', e.target.value)}
                              className="cust-input !h-8 text-xs cust-mono"
                            />
                          </td>
                          <td>
                            <input
                              type="text"
                              value={r.name}
                              placeholder="Product name *"
                              onChange={(e) => updateRowField(r.row_index, 'name', e.target.value)}
                              className={`cust-input !h-8 text-xs ${
                                !r.valid ? '!border-rose-400' : ''
                              }`}
                            />
                          </td>
                          <td>
                            <input
                              type="text"
                              value={r.description}
                              placeholder="Description"
                              onChange={(e) =>
                                updateRowField(r.row_index, 'description', e.target.value)
                              }
                              className="cust-input !h-8 text-xs"
                            />
                          </td>
                          <td>
                            <input
                              type="text"
                              value={r.collection}
                              placeholder="GENERAL"
                              onChange={(e) =>
                                updateRowField(r.row_index, 'collection', e.target.value)
                              }
                              className="cust-input !h-8 text-xs"
                            />
                          </td>
                          <td>
                            <input
                              type="number"
                              step="0.01"
                              min="0"
                              value={r.final_price}
                              onChange={(e) =>
                                updateRowField(
                                  r.row_index,
                                  'final_price',
                                  parseFloat(e.target.value) || 0
                                )
                              }
                              className="cust-input !h-8 text-xs text-right tabular-nums"
                            />
                          </td>
                          {canManageInventory && (
                            <>
                              <td>
                                <input
                                  type="number"
                                  step="0.01"
                                  min="0"
                                  value={r.unit_cost ?? 0}
                                  onChange={(e) =>
                                    updateRowField(
                                      r.row_index,
                                      'unit_cost',
                                      parseFloat(e.target.value) || 0
                                    )
                                  }
                                  className="cust-input !h-8 text-xs text-right tabular-nums"
                                />
                              </td>
                              <td>
                                <input
                                  type="number"
                                  min="0"
                                  value={r.stock_qty ?? 0}
                                  onChange={(e) =>
                                    updateRowField(
                                      r.row_index,
                                      'stock_qty',
                                      parseInt(e.target.value, 10) || 0
                                    )
                                  }
                                  className="cust-input !h-8 text-xs text-right tabular-nums"
                                />
                              </td>
                              <td>
                                <input
                                  type="text"
                                  value={r.default_location ?? 'MAIN WAREHOUSE'}
                                  onChange={(e) =>
                                    updateRowField(
                                      r.row_index,
                                      'default_location',
                                      e.target.value
                                    )
                                  }
                                  className="cust-input !h-8 text-xs"
                                />
                              </td>
                            </>
                          )}
                          <td className="cust-right">
                            <button
                              type="button"
                              onClick={() => removeRow(r.row_index)}
                              className="cust-icon-btn"
                              title="Remove row from import"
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

            {totalPreviewPages > 1 && (
              <div className="flex items-center justify-between text-xs text-slate-600 dark:text-slate-300 px-1">
                <span>
                  Page {safePreviewPage} of {totalPreviewPages} ({filteredRows.length} rows)
                </span>
                <div className="flex items-center gap-1.5">
                  <button
                    type="button"
                    disabled={safePreviewPage <= 1}
                    onClick={() => setPreviewPage((p) => Math.max(1, p - 1))}
                    className="cust-btn cust-btn--secondary cust-btn--sm"
                  >
                    <ChevronLeft /> Prev
                  </button>
                  <button
                    type="button"
                    disabled={safePreviewPage >= totalPreviewPages}
                    onClick={() => setPreviewPage((p) => Math.min(totalPreviewPages, p + 1))}
                    className="cust-btn cust-btn--secondary cust-btn--sm"
                  >
                    Next <ChevronRight />
                  </button>
                </div>
              </div>
            )}
          </div>
        )}
      </div>
    </Modal>
  );
};
