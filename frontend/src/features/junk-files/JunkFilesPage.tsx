import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  Clock,
  Eye,
  FileArchive,
  FileDown,
  FileImage,
  FileSpreadsheet,
  FileText,
  FolderOpen,
  HardDrive,
  Info,
  Layers,
  RefreshCw,
  RotateCcw,
  Search,
} from 'lucide-react';
import { adminOpsService } from '../../services';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { Pagination } from '../../components/Pagination';
import { StatusBadge } from '../../components/StatusBadge';
import './junk-files.css';

function formatBytes(bytes: number): string {
  const b = Number.isFinite(bytes) && bytes > 0 ? bytes : 0;
  if (b < 1024) return `${b} B`;
  if (b < 1024 * 1024) return `${(b / 1024).toFixed(1)} KB`;
  if (b < 1024 * 1024 * 1024) return `${(b / (1024 * 1024)).toFixed(2)} MB`;
  return `${(b / (1024 * 1024 * 1024)).toFixed(2)} GB`;
}

function getFileExt(name?: string | null): string {
  const str = String(name || '').trim();
  const idx = str.lastIndexOf('.');
  if (idx <= 0 || idx === str.length - 1) return 'FILE';
  return str.slice(idx + 1).toUpperCase();
}

function getFileVisual(ext: string): { icon: React.ReactNode; modifier: string } {
  if (ext === 'PDF') return { icon: <FileText />, modifier: 'jf-file-icon--pdf' };
  if (['CSV', 'XLS', 'XLSX', 'TSV'].includes(ext)) {
    return { icon: <FileSpreadsheet />, modifier: 'jf-file-icon--sheet' };
  }
  if (['PNG', 'JPG', 'JPEG', 'GIF', 'WEBP', 'SVG'].includes(ext)) {
    return { icon: <FileImage />, modifier: 'jf-file-icon--image' };
  }
  if (['ZIP', 'RAR', '7Z', 'TAR', 'GZ'].includes(ext)) {
    return { icon: <FileArchive />, modifier: 'jf-file-icon--archive' };
  }
  return { icon: <FileText />, modifier: '' };
}

export const JunkFilesPage: React.FC = () => {
  const { notify } = useToast();
  const [files, setFiles] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [q, setQ] = useState('');
  const [extFilter, setExtFilter] = useState('ALL');
  const [page, setPage] = useState(1);
  const limit = 25;
  const [inspectFile, setInspectFile] = useState<any | null>(null);

  const loadFiles = useCallback(() => {
    setLoading(true);
    adminOpsService
      .listJunkFiles()
      .then((res) => {
        if (res?.success) setFiles(res.data || []);
      })
      .catch((err) => notify(err?.message || 'Unable to list files.', 'error'))
      .finally(() => setLoading(false));
  }, [notify]);

  useEffect(() => {
    loadFiles();
  }, [loadFiles]);

  const extensions = useMemo(() => {
    const set = new Set<string>();
    for (const f of files) {
      set.add(getFileExt(f.name));
    }
    return Array.from(set).sort();
  }, [files]);

  const stats = useMemo(() => {
    const totalBytes = files.reduce((acc, f) => acc + Number(f.size_bytes || 0), 0);
    let latest = '';
    for (const f of files) {
      const m = String(f.modified_at || '');
      if (m && m > latest) latest = m;
    }
    return {
      totalBytes,
      latestModified: latest ? latest.slice(0, 10) : '—',
    };
  }, [files]);

  const filteredFiles = useMemo(() => {
    const query = q.trim().toLowerCase();
    return files.filter((f) => {
      const ext = getFileExt(f.name);
      if (extFilter !== 'ALL' && ext !== extFilter) return false;
      if (query && !String(f.name || '').toLowerCase().includes(query)) return false;
      return true;
    });
  }, [files, q, extFilter]);

  useEffect(() => {
    const maxPage = Math.max(1, Math.ceil(filteredFiles.length / limit));
    if (page > maxPage) setPage(maxPage);
  }, [filteredFiles.length, page]);

  const pagedFiles = useMemo(() => {
    const start = (page - 1) * limit;
    return filteredFiles.slice(start, start + limit);
  }, [filteredFiles, page]);

  const hasFilters = Boolean(q.trim()) || extFilter !== 'ALL';

  const clearFilters = () => {
    setQ('');
    setExtFilter('ALL');
    setPage(1);
  };

  return (
    <div className="cust-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <span className="cust-kicker">Admin Vault</span>
            <h1 className="cust-title">Junk / Upload Vault Files</h1>
            <p className="cust-subtitle">
              Authenticated Admin download stream for archived uploads and temporary files
            </p>
          </div>
          <div className="cust-actions">
            <button
              type="button"
              onClick={loadFiles}
              disabled={loading}
              className="cust-btn cust-btn--primary"
            >
              <RefreshCw className={loading ? 'animate-spin' : ''} />
              <span>{loading ? 'Scanning...' : 'Rescan Vault'}</span>
            </button>
          </div>
        </header>

        <section className="cust-stat-grid" aria-label="Vault storage summary">
          <div className="cust-stat">
            <span className="cust-stat__icon">
              <FolderOpen />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Vault Files</div>
              <div className="cust-stat__value">{files.length.toLocaleString()}</div>
              <div className="cust-stat__hint">Archived files available for download</div>
            </div>
          </div>

          <div className="cust-stat cust-stat--teal">
            <span className="cust-stat__icon">
              <HardDrive />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Total Storage</div>
              <div className="cust-stat__value">{formatBytes(stats.totalBytes)}</div>
              <div className="cust-stat__hint">Combined directory footprint</div>
            </div>
          </div>

          <div className="cust-stat cust-stat--violet">
            <span className="cust-stat__icon">
              <Layers />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">File Formats</div>
              <div className="cust-stat__value">{extensions.length}</div>
              <div className="cust-stat__hint">Distinct extensions detected</div>
            </div>
          </div>

          <div className="cust-stat cust-stat--amber">
            <span className="cust-stat__icon">
              <Clock />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Latest Modified</div>
              <div className="cust-stat__value">{stats.latestModified}</div>
              <div className="cust-stat__hint">Most recent file timestamp</div>
            </div>
          </div>
        </section>

        <section className="cust-card" aria-labelledby="jfVaultTitle">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon cust-card-icon--rose">
                <FolderOpen />
              </span>
              <div>
                <h2 id="jfVaultTitle" className="cust-card-title">
                  Archived File Directory
                </h2>
                <p className="cust-card-sub">
                  Inspect metadata or download files directly via authenticated stream
                </p>
              </div>
              <span className="cust-count-pill cust-count-pill--rose">
                {hasFilters
                  ? `${filteredFiles.length} of ${files.length} files`
                  : `${files.length} ${files.length === 1 ? 'file' : 'files'}`}
              </span>
            </div>

            <div className="cust-card-head__right">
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
          </div>

          <div className="cust-toolbar">
            <div className="cust-search">
              <Search />
              <input
                type="text"
                value={q}
                onChange={(e) => {
                  setPage(1);
                  setQ(e.target.value);
                }}
                placeholder="Search vault filename..."
                className="cust-input"
                aria-label="Search vault files"
              />
            </div>

            <select
              value={extFilter}
              onChange={(e) => {
                setPage(1);
                setExtFilter(e.target.value);
              }}
              className="cust-select jf-filter-select"
              aria-label="Filter by file extension"
            >
              <option value="ALL">All Formats ({files.length})</option>
              {extensions.map((ext) => (
                <option key={ext} value={ext}>
                  {ext}
                </option>
              ))}
            </select>
          </div>

          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>#</th>
                  <th>File Name</th>
                  <th>Format</th>
                  <th>Status</th>
                  <th className="cust-right">Size</th>
                  <th>Modified</th>
                  <th className="cust-right">Actions</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  Array.from({ length: 5 }).map((_, idx) => (
                    <tr key={`jf-skel-${idx}`}>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '44px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '240px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '56px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '82px' }} />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '74px', marginLeft: 'auto' }}
                        />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '132px' }} />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '72px', marginLeft: 'auto' }}
                        />
                      </td>
                    </tr>
                  ))
                ) : !pagedFiles.length ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell">
                      <div className="cust-empty-box">
                        <div className="jf-empty-icon">
                          <FolderOpen />
                        </div>
                        <div>
                          {hasFilters
                            ? 'No files match your filter.'
                            : 'No uploaded junk files found.'}
                        </div>
                        <p className="jf-empty-sub">
                          {hasFilters
                            ? 'Clear your search query or format filter to see all vault files.'
                            : 'Files uploaded into the storage vault directory will appear here.'}
                        </p>
                      </div>
                    </td>
                  </tr>
                ) : (
                  pagedFiles.map((f, idx) => {
                    const ext = getFileExt(f.name);
                    const visual = getFileVisual(ext);
                    const rowNo = (page - 1) * limit + idx + 1;

                    return (
                      <tr key={f.name}>
                        <td>
                          <span className="cust-no-chip cust-mono">
                            #{String(rowNo).padStart(2, '0')}
                          </span>
                        </td>
                        <td>
                          <div className="jf-file-cell">
                            <span
                              className={`jf-file-icon ${visual.modifier}`}
                              aria-hidden="true"
                            >
                              {visual.icon}
                            </span>
                            <div className="min-w-0">
                              <div className="jf-file-name">{f.name}</div>
                              <span className="cust-sub">
                                {Number(f.size_bytes || 0).toLocaleString()} bytes
                              </span>
                            </div>
                          </div>
                        </td>
                        <td>
                          <span className="jf-ext-pill cust-allow-upper">{ext}</span>
                        </td>
                        <td>
                          <StatusBadge status="AVAILABLE" />
                        </td>
                        <td className="cust-right cust-num">
                          {formatBytes(Number(f.size_bytes || 0))}
                        </td>
                        <td>
                          <span className="cust-mono cust-plain">
                            {f.modified_at || '—'}
                          </span>
                        </td>
                        <td className="cust-right">
                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => setInspectFile(f)}
                              className="cust-icon-btn"
                              title="Inspect file details"
                              aria-label={`Inspect ${f.name}`}
                            >
                              <Info />
                            </button>
                            {f.view_url && (
                              <a
                                href={f.view_url}
                                target="_blank"
                                rel="noreferrer"
                                className="cust-icon-btn"
                                title="View file"
                                aria-label={`View ${f.name}`}
                              >
                                <Eye />
                              </a>
                            )}
                            <a
                              href={f.download_url}
                              download={f.name}
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="Download file"
                              aria-label={`Download ${f.name}`}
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

          <Pagination
            page={page}
            limit={limit}
            total={filteredFiles.length}
            onPageChange={setPage}
          />
        </section>

        <Modal
          open={Boolean(inspectFile)}
          onClose={() => setInspectFile(null)}
          title="Vault File Details"
          subtitle={inspectFile?.name || undefined}
          size="sm"
          icon={<FileText />}
          tone="indigo"
          footer={
            <>
              <button
                type="button"
                onClick={() => setInspectFile(null)}
                className="cust-btn cust-btn--secondary"
              >
                Close
              </button>
              {inspectFile?.view_url && (
                <a
                  href={inspectFile.view_url}
                  target="_blank"
                  rel="noreferrer"
                  className="cust-btn cust-btn--secondary"
                >
                  <Eye />
                  <span>View File</span>
                </a>
              )}
              {inspectFile?.download_url && (
                <a href={inspectFile.download_url} download={inspectFile.name} className="cust-btn cust-btn--primary">
                  <FileDown />
                  <span>Download File</span>
                </a>
              )}
            </>
          }
        >
          {inspectFile && (
            <div className="space-y-4">
              <div className="cust-modal-panel" style={{ marginTop: 0 }}>
                <div className="cust-modal-section-label">File Metadata</div>
                <div className="cust-kv">
                  <span>File Name</span>
                  <span>{inspectFile.name}</span>
                </div>
                <div className="cust-kv">
                  <span>Format</span>
                  <span className="cust-allow-upper">{getFileExt(inspectFile.name)}</span>
                </div>
                <div className="cust-kv">
                  <span>File Size</span>
                  <span>
                    {formatBytes(Number(inspectFile.size_bytes || 0))} (
                    {Number(inspectFile.size_bytes || 0).toLocaleString()} bytes)
                  </span>
                </div>
                <div className="cust-kv">
                  <span>Modified</span>
                  <span className="cust-mono">{inspectFile.modified_at || '—'}</span>
                </div>
                <div className="cust-kv">
                  <span>Availability</span>
                  <span>
                    <StatusBadge status="AVAILABLE" />
                  </span>
                </div>
              </div>

              <div className="cust-info-banner jf-modal-notice">
                <Info className="w-4 h-4 shrink-0 mt-0.5" />
                <div>
                  Files are streamed directly from the authenticated admin vault. Confirm file
                  type before opening locally.
                </div>
              </div>
            </div>
          )}
        </Modal>
      </div>
    </div>
  );
};
