import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  AlertTriangle,
  Info,
  Lock,
  RotateCcw,
  Search,
  Trash2,
  Undo2,
  X,
} from 'lucide-react';
import {
  adminOpsService,
  type RecycleBinItem,
  type RecycleBinModuleOption,
} from '../../services/adminOpsService';
import { useToast } from '../../context/ToastContext';
import { DatePresetFilter, type DatePresetKey } from '../../components/DatePresetFilter';
import { Modal } from '../../components/Modal';
import { Pagination } from '../../components/Pagination';
import './recycle-bin.css';

function toIsoDate(d: Date): string {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

function moduleTone(entityType: string): string {
  switch (entityType) {
    case 'customer':
      return 'rb-mod-pill--indigo';
    case 'main_tracker':
    case 'invoice':
    case 'erp_invoice':
      return 'rb-mod-pill--sky';
    case 'process_tracker':
    case 'cash_adjustment':
      return 'rb-mod-pill--teal';
    case 'credit_memo':
    case 'expense':
      return 'rb-mod-pill--rose';
    case 'payment':
      return 'rb-mod-pill--amber';
    case 'training':
    case 'user':
    default:
      return 'rb-mod-pill--violet';
  }
}

function formatDeletedAt(raw: string): string {
  if (!raw) return '—';
  // SQL timestamps come back in UTC ("YYYY-MM-DD HH:MM:SS")
  const parsed = new Date(raw.replace(' ', 'T') + 'Z');
  if (Number.isNaN(parsed.getTime())) return raw;
  return parsed.toLocaleString(undefined, {
    year: 'numeric',
    month: 'short',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function formatExpiryBadge(daysLeft: number | null): { text: string; cls: string } {
  if (daysLeft === null) return { text: 'Never expires', cls: 'rb-exp-pill--ok' };
  if (daysLeft <= 0) return { text: 'Expiring today', cls: 'rb-exp-pill--urgent' };
  if (daysLeft <= 3) return { text: `${daysLeft}d left`, cls: 'rb-exp-pill--urgent' };
  if (daysLeft <= 7) return { text: `${daysLeft}d left`, cls: 'rb-exp-pill--warn' };
  return { text: `${daysLeft}d left`, cls: 'rb-exp-pill--ok' };
}

export const RecycleBinPage: React.FC = () => {
  const { notify } = useToast();

  const [rows, setRows] = useState<RecycleBinItem[]>([]);
  const [total, setTotal] = useState(0);
  const [modules, setModules] = useState<RecycleBinModuleOption[]>([]);
  const [deletedByOptions, setDeletedByOptions] = useState<string[]>([]);
  const [retentionDays, setRetentionDays] = useState<number>(30);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);

  // Filters
  const [searchInput, setSearchInput] = useState('');
  const [q, setQ] = useState('');
  const [entityType, setEntityType] = useState('ALL');
  const [deletedBy, setDeletedBy] = useState('ALL');
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');
  const [activePreset, setActivePreset] = useState<DatePresetKey>('all');
  const [page, setPage] = useState(1);
  const limit = 25;

  // Bulk selection
  const [selectedIds, setSelectedIds] = useState<number[]>([]);

  // Modals
  const [inspectItem, setInspectItem] = useState<RecycleBinItem | null>(null);
  const [confirmRestore, setConfirmRestore] = useState<RecycleBinItem | 'BULK' | null>(null);
  const [confirmDelete, setConfirmDelete] = useState<RecycleBinItem | 'BULK' | null>(null);

  const purgeNotifiedRef = useRef(false);

  // Debounce search input for smooth auto-fetch
  useEffect(() => {
    const t = window.setTimeout(() => {
      setPage(1);
      setQ(searchInput.trim());
    }, 260);
    return () => window.clearTimeout(t);
  }, [searchInput]);

  const fetchItems = useCallback(async () => {
    setLoading(true);
    try {
      const res = await adminOpsService.listRecycleBin({
        q,
        entity_type: entityType,
        deleted_by: deletedBy,
        start_date: startDate,
        end_date: endDate,
        page,
        limit,
      });
      if (res?.success && res.data) {
        setRows(res.data.rows || []);
        setTotal(Number(res.data.total || 0));
        setModules(res.data.modules || []);
        setDeletedByOptions(res.data.deleted_by_options || []);
        setRetentionDays(Number(res.data.retention_days ?? 30));
        setSelectedIds((prev) => {
          const valid = new Set((res.data.rows || []).map((r) => r.id));
          return prev.filter((id) => valid.has(id));
        });
        if (!purgeNotifiedRef.current && Number(res.data.purged_count || 0) > 0) {
          purgeNotifiedRef.current = true;
          notify(
            `Auto-purged ${res.data.purged_count} expired item(s) per retention policy.`,
            'info',
          );
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to load Recycle Bin items.', 'error');
    } finally {
      setLoading(false);
    }
  }, [q, entityType, deletedBy, startDate, endDate, page, limit, notify]);

  useEffect(() => {
    void fetchItems();
  }, [fetchItems]);

  const applyPreset = (preset: 'all' | 'today' | '7d' | 'month') => {
    setActivePreset(preset);
    setPage(1);
    const today = new Date();
    if (preset === 'all') {
      setStartDate('');
      setEndDate('');
    } else if (preset === 'today') {
      const iso = toIsoDate(today);
      setStartDate(iso);
      setEndDate(iso);
    } else if (preset === '7d') {
      const past = new Date(today);
      past.setDate(today.getDate() - 6);
      setStartDate(toIsoDate(past));
      setEndDate(toIsoDate(today));
    } else if (preset === 'month') {
      const start = new Date(today.getFullYear(), today.getMonth(), 1);
      setStartDate(toIsoDate(start));
      setEndDate(toIsoDate(today));
    }
  };

  const hasFilters =
    Boolean(q) ||
    entityType !== 'ALL' ||
    deletedBy !== 'ALL' ||
    Boolean(startDate) ||
    Boolean(endDate);

  const clearFilters = () => {
    setSearchInput('');
    setQ('');
    setEntityType('ALL');
    setDeletedBy('ALL');
    setStartDate('');
    setEndDate('');
    setActivePreset('all');
    setPage(1);
  };

  const allOnPageSelected = useMemo(
    () => rows.length > 0 && rows.every((r) => selectedIds.includes(r.id)),
    [rows, selectedIds],
  );

  const toggleSelectAll = () => {
    if (allOnPageSelected) {
      setSelectedIds([]);
    } else {
      setSelectedIds(rows.map((r) => r.id));
    }
  };

  const toggleSelectRow = (id: number) => {
    setSelectedIds((prev) =>
      prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id],
    );
  };

  const selectedRows = useMemo(
    () => rows.filter((r) => selectedIds.includes(r.id)),
    [rows, selectedIds],
  );

  const selectedRestorableCount = useMemo(
    () => selectedRows.filter((r) => r.is_restorable).length,
    [selectedRows],
  );

  const totalModuleCount = useMemo(
    () => modules.reduce((acc, m) => acc + Number(m.count || 0), 0),
    [modules],
  );

  const executeRestore = async () => {
    if (!confirmRestore) return;
    setBusy(true);
    try {
      if (confirmRestore === 'BULK') {
        const res = await adminOpsService.bulkRestoreRecycleBin(selectedIds);
        if (res?.success) {
          notify(res.message || 'Selected items restored.', 'success');
          setSelectedIds([]);
          setConfirmRestore(null);
          await fetchItems();
        }
      } else {
        const res = await adminOpsService.restoreRecycleBinItem(confirmRestore.id);
        if (res?.success) {
          notify(`Restored "${confirmRestore.display_label}".`, 'success');
          setConfirmRestore(null);
          setInspectItem(null);
          await fetchItems();
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to restore item(s).', 'error');
    } finally {
      setBusy(false);
    }
  };

  const executePermanentDelete = async () => {
    if (!confirmDelete) return;
    setBusy(true);
    try {
      if (confirmDelete === 'BULK') {
        const res = await adminOpsService.bulkDeleteRecycleBin(selectedIds);
        if (res?.success) {
          notify(res.message || 'Selected items permanently deleted.', 'success');
          setSelectedIds([]);
          setConfirmDelete(null);
          await fetchItems();
        }
      } else {
        const res = await adminOpsService.deleteRecycleBinItem(confirmDelete.id);
        if (res?.success) {
          notify(`Permanently deleted "${confirmDelete.display_label}".`, 'success');
          setConfirmDelete(null);
          setInspectItem(null);
          await fetchItems();
        }
      }
    } catch (err: any) {
      notify(err?.message || 'Unable to permanently delete item(s).', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="cust-page rb-page">
      <div className="cust-inner">
        <header className="cust-header rb-header">
          <div className="cust-header__titles">
            <h1 className="cust-title">Recycle Bin</h1>
          </div>
        </header>

        <section className="cust-card rb-card" aria-label="Deleted items">
          <div className="rb-toolbar">
            <div className="rb-toolbar-row">
              <div className="cust-search rb-search">
                <Search />
                <input
                  type="text"
                  value={searchInput}
                  onChange={(e) => setSearchInput(e.target.value)}
                  placeholder="Search deleted items, ID, user, or reason..."
                  className="cust-input"
                  aria-label="Search deleted items"
                />
              </div>

              <select
                value={entityType}
                onChange={(e) => {
                  setPage(1);
                  setEntityType(e.target.value);
                }}
                className="cust-select rb-filter-select"
                aria-label="Filter by module"
              >
                <option value="ALL">All Modules ({totalModuleCount})</option>
                {modules.map((m) => (
                  <option key={m.entity_type} value={m.entity_type}>
                    {m.module_label} ({m.count})
                  </option>
                ))}
              </select>

              <select
                value={deletedBy}
                onChange={(e) => {
                  setPage(1);
                  setDeletedBy(e.target.value);
                }}
                className="cust-select rb-filter-select"
                aria-label="Filter by who deleted"
              >
                <option value="ALL">Deleted By: Anyone</option>
                {deletedByOptions.map((name) => (
                  <option key={name} value={name}>
                    {name}
                  </option>
                ))}
              </select>

              {hasFilters && (
                <button
                  type="button"
                  onClick={clearFilters}
                  className="cust-btn cust-btn--ghost"
                >
                  <RotateCcw />
                  <span>Clear filters</span>
                </button>
              )}
            </div>

            <div className="rb-toolbar-row">
              <DatePresetFilter
                startDate={startDate}
                endDate={endDate}
                activePreset={activePreset}
                onApplyPreset={applyPreset}
                onStartDateChange={(val) => {
                  setPage(1);
                  setActivePreset('');
                  setStartDate(val);
                }}
                onEndDateChange={(val) => {
                  setPage(1);
                  setActivePreset('');
                  setEndDate(val);
                }}
                ariaLabel="Filter deleted items by date"
              />

              <span className="rb-retention-note">
                {retentionDays > 0
                  ? `Auto-purge after ${retentionDays} days · `
                  : 'Auto-purge disabled · '}
                <Link to="/company-settings">Retention settings</Link>
              </span>
            </div>
          </div>

          {selectedIds.length > 0 && (
            <div className="rb-bulk-bar" role="region" aria-label="Bulk actions">
              <div className="rb-bulk-info">
                {selectedIds.length} item{selectedIds.length === 1 ? '' : 's'} selected
                {selectedRestorableCount < selectedIds.length && (
                  <span className="font-normal opacity-80">
                    {' '}
                    ({selectedIds.length - selectedRestorableCount} non-restorable PCI metadata)
                  </span>
                )}
              </div>
              <div className="rb-bulk-actions">
                <button
                  type="button"
                  disabled={busy || selectedRestorableCount === 0}
                  onClick={() => setConfirmRestore('BULK')}
                  className="cust-btn cust-btn--sm rb-btn-restore"
                >
                  <Undo2 />
                  <span>Restore Selected ({selectedRestorableCount})</span>
                </button>
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => setConfirmDelete('BULK')}
                  className="cust-btn cust-btn--sm rb-btn-danger"
                >
                  <Trash2 />
                  <span>Delete Permanently ({selectedIds.length})</span>
                </button>
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => setSelectedIds([])}
                  className="cust-btn cust-btn--sm cust-btn--secondary"
                >
                  <X />
                  <span>Clear</span>
                </button>
              </div>
            </div>
          )}

          <div className="rb-table-wrap erp-scroll-thin">
            <table className="cust-table rb-table">
              <thead>
                <tr className="cust-col-row">
                  <th className="rb-check-col">
                    <input
                      type="checkbox"
                      className="rb-checkbox"
                      checked={allOnPageSelected}
                      onChange={toggleSelectAll}
                      disabled={loading || rows.length === 0}
                      aria-label="Select all items on this page"
                    />
                  </th>
                  <th>Item</th>
                  <th>Module</th>
                  <th>Deleted By</th>
                  <th>Deleted At</th>
                  <th>Reason</th>
                  <th>Retention</th>
                  <th className="cust-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  Array.from({ length: 6 }).map((_, idx) => (
                    <tr key={`rb-skel-${idx}`}>
                      <td className="rb-check-col">
                        <span className="cust-skel-bar" style={{ width: '16px', margin: '0 auto' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '230px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '88px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '110px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '128px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '140px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '64px' }} />
                      </td>
                      <td className="cust-right">
                        <span className="cust-skel-bar" style={{ width: '92px', marginLeft: 'auto' }} />
                      </td>
                    </tr>
                  ))
                ) : !rows.length ? (
                  <tr>
                    <td colSpan={8} className="cust-empty-cell">
                      <div className="cust-empty-box">
                        <div className="rb-empty-icon">
                          <Trash2 />
                        </div>
                        <div>
                          {hasFilters
                            ? 'No deleted items match your filters.'
                            : 'Recycle Bin is empty.'}
                        </div>
                        <p className="rb-empty-sub">
                          {hasFilters
                            ? 'Clear or adjust your search, module, user, or date filters.'
                            : 'Deleted items from across MDash will appear here automatically.'}
                        </p>
                      </div>
                    </td>
                  </tr>
                ) : (
                  rows.map((item) => {
                    const checked = selectedIds.includes(item.id);
                    const expiry = formatExpiryBadge(item.days_left);

                    return (
                      <tr key={item.id} className={checked ? 'rb-row-selected' : undefined}>
                        <td className="rb-check-col">
                          <input
                            type="checkbox"
                            className="rb-checkbox"
                            checked={checked}
                            onChange={() => toggleSelectRow(item.id)}
                            aria-label={`Select ${item.display_label}`}
                          />
                        </td>
                        <td>
                          <div className="rb-item-title">{item.display_label}</div>
                          <div className="rb-item-sub">
                            <span className="cust-mono">#{item.entity_id || item.id}</span>
                            {item.related_files.length > 0 && (
                              <span>· {item.related_files.length} file(s) attached</span>
                            )}
                            {!item.is_restorable && (
                              <span className="rb-pci-tag">
                                <Lock className="w-3 h-3" />
                                Metadata only
                              </span>
                            )}
                          </div>
                        </td>
                        <td>
                          <span className={`rb-mod-pill ${moduleTone(item.entity_type)}`}>
                            {item.module_label}
                          </span>
                        </td>
                        <td>{item.deleted_by_name}</td>
                        <td>
                          <span className="cust-mono cust-plain">
                            {formatDeletedAt(item.deleted_at)}
                          </span>
                        </td>
                        <td>
                          <div className="rb-reason-cell" title={item.deleted_reason || undefined}>
                            {item.deleted_reason || '—'}
                          </div>
                        </td>
                        <td>
                          <span className={`rb-exp-pill ${expiry.cls}`}>
                            {expiry.text}
                          </span>
                        </td>
                        <td className="cust-right">
                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => setInspectItem(item)}
                              className="cust-icon-btn"
                              title="Inspect details"
                              aria-label={`Inspect ${item.display_label}`}
                            >
                              <Info />
                            </button>
                            {item.is_restorable && (
                              <button
                                type="button"
                                disabled={busy}
                                onClick={() => setConfirmRestore(item)}
                                className="cust-icon-btn rb-icon-btn--restore"
                                title="Restore item"
                                aria-label={`Restore ${item.display_label}`}
                              >
                                <Undo2 />
                              </button>
                            )}
                            <button
                              type="button"
                              disabled={busy}
                              onClick={() => setConfirmDelete(item)}
                              className="cust-icon-btn rb-icon-btn--danger"
                              title="Delete permanently"
                              aria-label={`Delete permanently ${item.display_label}`}
                            >
                              <Trash2 />
                            </button>
                          </div>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>

          <Pagination
            page={page}
            limit={limit}
            total={total}
            onPageChange={setPage}
          />
        </section>

        {/* Inspect Details Modal */}
        <Modal
          open={Boolean(inspectItem)}
          onClose={() => setInspectItem(null)}
          title="Deleted Item Details"
          subtitle={inspectItem?.display_label || undefined}
          size="sm"
          icon={<Info />}
          tone="indigo"
          footer={
            <>
              <button
                type="button"
                onClick={() => setInspectItem(null)}
                className="cust-btn cust-btn--secondary"
              >
                Close
              </button>
              {inspectItem?.is_restorable && (
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => setConfirmRestore(inspectItem)}
                  className="cust-btn rb-btn-restore"
                >
                  <Undo2 />
                  <span>Restore</span>
                </button>
              )}
              {inspectItem && (
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => setConfirmDelete(inspectItem)}
                  className="cust-btn rb-btn-danger"
                >
                  <Trash2 />
                  <span>Delete Permanently</span>
                </button>
              )}
            </>
          }
        >
          {inspectItem && (
            <div className="space-y-4">
              <div className="cust-modal-panel" style={{ marginTop: 0 }}>
                <div className="cust-modal-section-label">Deletion Info</div>
                <div className="cust-kv">
                  <span>Module</span>
                  <span>{inspectItem.module_label}</span>
                </div>
                <div className="cust-kv">
                  <span>Record ID</span>
                  <span className="cust-mono">#{inspectItem.entity_id || inspectItem.id}</span>
                </div>
                <div className="cust-kv">
                  <span>Deleted By</span>
                  <span>{inspectItem.deleted_by_name}</span>
                </div>
                <div className="cust-kv">
                  <span>Deleted At</span>
                  <span className="cust-mono">{formatDeletedAt(inspectItem.deleted_at)}</span>
                </div>
                <div className="cust-kv">
                  <span>Retention</span>
                  <span>{formatExpiryBadge(inspectItem.days_left).text}</span>
                </div>
                {inspectItem.deleted_reason && (
                  <div className="cust-kv">
                    <span>Reason</span>
                    <span>{inspectItem.deleted_reason}</span>
                  </div>
                )}
              </div>

              {Object.keys(inspectItem.summary || {}).length > 0 && (
                <div className="cust-modal-panel">
                  <div className="cust-modal-section-label">Snapshot Summary</div>
                  {Object.entries(inspectItem.summary).map(([key, value]) => (
                    <div key={key} className="cust-kv">
                      <span>{key}</span>
                      <span>{value}</span>
                    </div>
                  ))}
                </div>
              )}

              {inspectItem.related_files.length > 0 && (
                <div className="cust-modal-panel">
                  <div className="cust-modal-section-label">Quarantined Files</div>
                  <ul className="text-xs space-y-1 text-slate-600 dark:text-slate-300">
                    {inspectItem.related_files.map((fname) => (
                      <li key={fname} className="cust-mono break-all">
                        {fname}
                      </li>
                    ))}
                  </ul>
                </div>
              )}

              {!inspectItem.is_restorable && (
                <div className="cust-warning-banner">
                  <Lock className="w-4 h-4 shrink-0 mt-0.5" />
                  <div>
                    This Payment Vault record only stores masked metadata for PCI compliance and
                    cannot be restored. Re-add the payment method directly if needed.
                  </div>
                </div>
              )}
            </div>
          )}
        </Modal>

        {/* Confirm Restore Modal */}
        <Modal
          open={Boolean(confirmRestore)}
          onClose={() => !busy && setConfirmRestore(null)}
          title={confirmRestore === 'BULK' ? 'Restore Selected Items' : 'Restore Item'}
          subtitle={
            confirmRestore === 'BULK'
              ? `${selectedRestorableCount} restorable item(s) will return to their modules`
              : confirmRestore?.display_label
          }
          size="sm"
          icon={<Undo2 />}
          tone="teal"
          footer={
            <>
              <button
                type="button"
                disabled={busy}
                onClick={() => setConfirmRestore(null)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={busy}
                onClick={executeRestore}
                className="cust-btn rb-btn-restore"
              >
                <Undo2 />
                <span>{busy ? 'Restoring...' : 'Confirm Restore'}</span>
              </button>
            </>
          }
        >
          <p className="text-sm text-slate-600 dark:text-slate-300">
            {confirmRestore === 'BULK'
              ? `Are you sure you want to restore ${selectedRestorableCount} selected item(s)? Any non-restorable PCI metadata items will be skipped automatically.`
              : `Are you sure you want to restore "${confirmRestore?.display_label}" back to ${confirmRestore?.module_label}?`}
          </p>
        </Modal>

        {/* Confirm Permanent Delete Modal */}
        <Modal
          open={Boolean(confirmDelete)}
          onClose={() => !busy && setConfirmDelete(null)}
          title={
            confirmDelete === 'BULK'
              ? 'Permanently Delete Selected Items'
              : 'Permanently Delete Item'
          }
          subtitle="This action cannot be undone"
          size="sm"
          icon={<AlertTriangle />}
          tone="rose"
          footer={
            <>
              <button
                type="button"
                disabled={busy}
                onClick={() => setConfirmDelete(null)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={busy}
                onClick={executePermanentDelete}
                className="cust-btn rb-btn-danger"
              >
                <Trash2 />
                <span>{busy ? 'Deleting...' : 'Delete Permanently'}</span>
              </button>
            </>
          }
        >
          <div className="cust-warning-banner">
            <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
            <div>
              {confirmDelete === 'BULK'
                ? `You are about to permanently remove ${selectedIds.length} item(s) and any attached quarantined files. They cannot be recovered.`
                : `"${confirmDelete?.display_label}" and any attached quarantined files will be permanently removed and cannot be recovered.`}
            </div>
          </div>
        </Modal>
      </div>
    </div>
  );
};

