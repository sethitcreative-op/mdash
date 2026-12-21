import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  BookOpen,
  Download,
  ExternalLink,
  Eye,
  File,
  FileImage,
  FileSpreadsheet,
  FileText,
  Maximize2,
  Search,
  Trash2,
  Upload,
  XCircle,
} from 'lucide-react';
import { adminOpsService } from '../../services';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import './training.css';

interface FileMetaInfo {
  ext: string;
  group: string;
  tone: 'teal' | 'indigo' | 'rose' | 'amber' | 'violet';
  isImage: boolean;
  icon: React.ComponentType<{ className?: string }>;
}

function getFileMeta(fileName?: string, fileUrl?: string): FileMetaInfo {
  const raw = String(fileName || fileUrl || '').split('?')[0];
  const extMatch = raw.match(/\.([a-z0-9]+)$/i);
  const ext = (extMatch ? extMatch[1] : 'IMG').toUpperCase();

  if (ext === 'PNG') {
    return { ext: 'PNG', group: 'PNG', tone: 'teal', isImage: true, icon: FileImage };
  }
  if (ext === 'JPG' || ext === 'JPEG') {
    return { ext, group: 'JPG', tone: 'indigo', isImage: true, icon: FileImage };
  }
  if (ext === 'WEBP' || ext === 'GIF') {
    return { ext, group: ext, tone: 'violet', isImage: true, icon: FileImage };
  }
  if (ext === 'PDF') {
    return { ext: 'PDF', group: 'PDF', tone: 'rose', isImage: false, icon: FileText };
  }
  if (ext === 'XLS' || ext === 'XLSX' || ext === 'CSV') {
    return { ext, group: 'SHEET', tone: 'teal', isImage: false, icon: FileSpreadsheet };
  }
  if (ext === 'DOC' || ext === 'DOCX') {
    return { ext, group: 'DOC', tone: 'amber', isImage: false, icon: FileText };
  }
  return { ext, group: ext, tone: 'violet', isImage: false, icon: File };
}

function getInitials(name?: string): string {
  const clean = String(name || 'U').trim();
  if (!clean) return 'U';
  const parts = clean.split(/\s+/);
  if (parts.length >= 2) {
    return `${parts[0][0]}${parts[1][0]}`.toUpperCase();
  }
  return clean.slice(0, 2).toUpperCase();
}

function getAvatarToneIndex(name?: string): number {
  const s = String(name || '');
  let sum = 0;
  for (let i = 0; i < s.length; i += 1) {
    sum += s.charCodeAt(i);
  }
  return sum % 7;
}

function formatUploadDate(raw?: string): string {
  if (!raw) return '';
  const dt = new Date(String(raw).replace(' ', 'T'));
  if (Number.isNaN(dt.getTime())) return String(raw);
  return dt.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' });
}

export const TrainingPage: React.FC = () => {
  const { notify } = useToast();
  const [items, setItems] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [typeFilter, setTypeFilter] = useState('ALL');
  const [brokenImages, setBrokenImages] = useState<Record<number, boolean>>({});

  const [openUpload, setOpenUpload] = useState(false);
  const [previewItem, setPreviewItem] = useState<any | null>(null);
  const [title, setTitle] = useState('');
  const [desc, setDesc] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);

  const loadItems = useCallback(async () => {
    setLoading(true);
    try {
      const res = await adminOpsService.listTraining();
      if (res?.success) setItems(res.data || []);
    } catch (err: any) {
      notify(err?.message || 'Unable to load training materials.', 'error');
    } finally {
      setLoading(false);
    }
  }, [notify]);

  useEffect(() => {
    loadItems();
  }, [loadItems]);

  const handleUpload = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!file) {
      notify('Please attach an image or PDF file.', 'warning');
      return;
    }
    setBusy(true);
    try {
      const res = await adminOpsService.uploadTraining(title.trim(), desc.trim(), file);
      if (res?.success) {
        notify('Training material uploaded.', 'success');
        setOpenUpload(false);
        setTitle('');
        setDesc('');
        setFile(null);
        loadItems();
      }
    } catch (err: any) {
      notify(err?.message || 'Upload failed.', 'error');
    } finally {
      setBusy(false);
    }
  };

  const handleDelete = async (id: number) => {
    if (!window.confirm('Delete this training item?')) return;
    try {
      const res = await adminOpsService.deleteTraining(id);
      if (res?.success) {
        notify('Deleted.', 'success');
        setPreviewItem((cur: any) => (cur?.id === id ? null : cur));
        loadItems();
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    }
  };

  const fileTypeFilters = useMemo(() => {
    const counts: Record<string, { group: string; tone: FileMetaInfo['tone']; count: number }> = {};
    items.forEach((it) => {
      const meta = getFileMeta(it.file_name, it.file_url);
      if (!counts[meta.group]) {
        counts[meta.group] = { group: meta.group, tone: meta.tone, count: 0 };
      }
      counts[meta.group].count += 1;
    });
    return Object.values(counts);
  }, [items]);

  const filteredItems = useMemo(() => {
    const q = search.trim().toLowerCase();
    return items.filter((it) => {
      const meta = getFileMeta(it.file_name, it.file_url);
      if (typeFilter !== 'ALL' && meta.group !== typeFilter) return false;
      if (!q) return true;
      const haystack = [
        it.title,
        it.description,
        it.uploader_name,
        it.file_name,
        formatUploadDate(it.uploaded_at),
      ]
        .filter(Boolean)
        .join(' ')
        .toLowerCase();
      return haystack.includes(q);
    });
  }, [items, search, typeFilter]);

  const isFiltered = Boolean(search.trim() || typeFilter !== 'ALL');
  const countLabel = loading
    ? 'Loading...'
    : isFiltered
      ? `${filteredItems.length} of ${items.length} ${items.length === 1 ? 'material' : 'materials'}`
      : `${items.length} ${items.length === 1 ? 'material' : 'materials'}`;

  const previewMeta = previewItem ? getFileMeta(previewItem.file_name, previewItem.file_url) : null;

  return (
    <div className="cust-page tx-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <h1 className="cust-title">Training &amp; SOP Materials</h1>
            <p className="cust-subtitle">
              Reference guides, visual SOPs, and training materials for Operations &amp; Admin staff
            </p>
          </div>
          <div className="cust-header__actions">
            <button
              type="button"
              onClick={() => setOpenUpload(true)}
              className="cust-btn cust-btn--primary"
            >
              <Upload />
              <span>Upload Material</span>
            </button>
          </div>
        </header>

        <section className="cust-card" aria-labelledby="trainingDirectoryTitle">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon cust-card-icon--teal" aria-hidden="true">
                <BookOpen />
              </span>
              <div>
                <h2 id="trainingDirectoryTitle" className="cust-card-title">Training Materials</h2>
                <p className="cust-card-sub">Visual reference library — click any card to preview or download</p>
              </div>
              <span className="cust-count-pill">{countLabel}</span>
            </div>

            <div className="cust-card-head__right">
              {isFiltered && (
                <button
                  type="button"
                  onClick={() => {
                    setSearch('');
                    setTypeFilter('ALL');
                  }}
                  className="cust-btn cust-btn--ghost"
                >
                  <XCircle aria-hidden="true" />
                  <span>Clear</span>
                </button>
              )}
              <label className="cust-search tx-search-field">
                <Search aria-hidden="true" />
                <input
                  type="search"
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                  placeholder="Search title, description, uploader..."
                  aria-label="Search training materials"
                  className="cust-input"
                />
              </label>
            </div>
          </div>

          {items.length > 0 && (
            <div className="cust-toolbar tx-toolbar">
              <div className="tx-filter-chips" role="group" aria-label="Filter training materials by file type">
                <button
                  type="button"
                  onClick={() => setTypeFilter('ALL')}
                  className={`cust-chip${typeFilter === 'ALL' ? ' cust-chip--active' : ''}`}
                >
                  <span className="cust-chip__dot" aria-hidden="true" />
                  <span>All</span>
                  <span className="cust-chip__count">{items.length}</span>
                </button>
                {fileTypeFilters.map((f) => (
                  <button
                    key={f.group}
                    type="button"
                    onClick={() => setTypeFilter(typeFilter === f.group ? 'ALL' : f.group)}
                    className={`cust-chip${typeFilter === f.group ? ' cust-chip--active' : ''}`}
                  >
                    <span className={`cust-chip__dot cust-chip__dot--${f.tone}`} aria-hidden="true" />
                    <span>{f.group}</span>
                    <span className="cust-chip__count">{f.count}</span>
                  </button>
                ))}
              </div>
            </div>
          )}

          <div className="tx-gallery-body">
            {loading ? (
              <div className="tx-grid">
                {Array.from({ length: 6 }).map((_, idx) => (
                  <div key={`tx-skel-${idx}`} className="tx-material-card">
                    <div className="tx-material-thumb">
                      <span className="cust-skel-bar" style={{ width: '70%', height: '18px' }} />
                    </div>
                    <div className="tx-material-body">
                      <span className="cust-skel-bar" style={{ width: '75%', marginBottom: '10px' }} />
                      <span className="cust-skel-bar" style={{ width: '95%', height: '10px', marginBottom: '6px' }} />
                      <span className="cust-skel-bar" style={{ width: '60%', height: '10px' }} />
                    </div>
                  </div>
                ))}
              </div>
            ) : !items.length ? (
              <div className="tx-empty-state">
                <span className="tx-empty-icon" aria-hidden="true">
                  <BookOpen />
                </span>
                <h3 className="tx-empty-title">No training materials yet</h3>
                <p className="tx-empty-sub">Click &ldquo;Upload Material&rdquo; to add the first training guide or image.</p>
              </div>
            ) : !filteredItems.length ? (
              <div className="tx-empty-state">
                <span className="tx-empty-icon" aria-hidden="true">
                  <Search />
                </span>
                <h3 className="tx-empty-title">No matching materials found</h3>
                <p className="tx-empty-sub">Try adjusting your search keywords or clear the filter.</p>
                <button
                  type="button"
                  onClick={() => {
                    setSearch('');
                    setTypeFilter('ALL');
                  }}
                  className="cust-btn cust-btn--ghost mt-4"
                >
                  <XCircle />
                  <span>Clear filters</span>
                </button>
              </div>
            ) : (
              <div className="tx-grid">
                {filteredItems.map((it) => {
                  const fMeta = getFileMeta(it.file_name, it.file_url);
                  const FileIcon = fMeta.icon;
                  const showImage = fMeta.isImage && !brokenImages[it.id];
                  const uploader = it.uploader_name || 'Unknown';
                  const uploadDate = formatUploadDate(it.uploaded_at);
                  const avatarIdx = getAvatarToneIndex(uploader);

                  return (
                    <article key={it.id} className="tx-material-card">
                      <div
                        className="tx-material-thumb"
                        onClick={() => setPreviewItem(it)}
                        role="button"
                        tabIndex={0}
                        onKeyDown={(e) => {
                          if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            setPreviewItem(it);
                          }
                        }}
                        aria-label={`Preview ${it.title || 'training material'}`}
                      >
                        <span className={`tx-file-badge tx-file-badge--${fMeta.tone}`}>
                          {fMeta.ext}
                        </span>

                        {showImage ? (
                          <img
                            src={it.file_url}
                            alt={it.title || 'Training material'}
                            onError={() => setBrokenImages((prev) => ({ ...prev, [it.id]: true }))}
                          />
                        ) : (
                          <div className="tx-thumb-fallback">
                            <span className={`tx-type-chip tx-type-chip--lg tx-type-chip--${fMeta.tone}`}>
                              <FileIcon />
                            </span>
                            <span className="tx-thumb-fallback__ext">{fMeta.ext}</span>
                          </div>
                        )}

                        <span className="tx-preview-pill">
                          <Maximize2 />
                          <span>View</span>
                        </span>
                      </div>

                      <div className="tx-material-body">
                        <div className="tx-card-title-row">
                          <span className={`tx-type-chip tx-type-chip--${fMeta.tone}`} aria-hidden="true">
                            <FileIcon />
                          </span>
                          <h3
                            className="tx-material-title"
                            title={it.title}
                            onClick={() => setPreviewItem(it)}
                          >
                            {it.title || 'Untitled'}
                          </h3>
                        </div>

                        <p className={`tx-material-desc${it.description ? '' : ' tx-material-desc--empty'}`}>
                          {it.description || 'No description provided.'}
                        </p>

                        <div className="tx-material-meta">
                          <div className="tx-meta-author">
                            <span className={`cust-avatar cust-avatar--${avatarIdx}`} aria-hidden="true">
                              {getInitials(uploader)}
                            </span>
                            <div className="tx-meta-text">
                              <div className="tx-uploader-name">{uploader}</div>
                              {uploadDate && <div className="tx-upload-date">{uploadDate}</div>}
                            </div>
                          </div>

                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => setPreviewItem(it)}
                              className="cust-icon-btn"
                              title="View material"
                              aria-label={`View ${it.title}`}
                            >
                              <Eye />
                            </button>
                            <a
                              href={it.download_url || it.file_url}
                              download={it.file_name || true}
                              className="cust-icon-btn cust-icon-btn--teal"
                              title="Download material"
                              aria-label={`Download ${it.title}`}
                            >
                              <Download />
                            </a>
                            {it.can_delete && (
                              <button
                                type="button"
                                onClick={() => handleDelete(it.id)}
                                className="cust-icon-btn cust-icon-btn--danger"
                                title="Delete material"
                                aria-label={`Delete ${it.title}`}
                              >
                                <Trash2 />
                              </button>
                            )}
                          </div>
                        </div>
                      </div>
                    </article>
                  );
                })}
              </div>
            )}
          </div>
        </section>
      </div>

      {/* Upload Training Material Modal */}
      <Modal
        open={openUpload}
        onClose={() => setOpenUpload(false)}
        title="Upload Training Material"
        subtitle="Add a PNG, JPG, or JPEG training image with a title and optional details"
        size="md"
        icon={<Upload />}
        tone="teal"
        footer={
          <>
            <button type="button" onClick={() => setOpenUpload(false)} className="cust-btn cust-btn--secondary">
              Cancel
            </button>
            <button type="submit" form="txUploadForm" disabled={busy} className="cust-btn cust-btn--primary">
              <Upload />
              <span>{busy ? 'Uploading...' : 'Upload Material'}</span>
            </button>
          </>
        }
      >
        <form id="txUploadForm" onSubmit={handleUpload} className="space-y-4">
          <div>
            <label htmlFor="txUploadTitle" className="cust-label">
              Title <span className="cust-req">*</span>
            </label>
            <input
              id="txUploadTitle"
              type="text"
              required
              placeholder="e.g. CRM Order Entry SOP"
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label htmlFor="txUploadDesc" className="cust-label">
              Description / Steps
            </label>
            <textarea
              id="txUploadDesc"
              rows={3}
              placeholder="Brief details or step-by-step instructions for this training guide..."
              value={desc}
              onChange={(e) => setDesc(e.target.value)}
              className="cust-input"
            />
          </div>

          <div>
            <label htmlFor="txUploadFile" className="cust-label">
              Select Image or PDF <span className="cust-req">*</span>
            </label>
            <div className="tx-file-box">
              <input
                id="txUploadFile"
                type="file"
                required
                accept="image/png,image/jpeg,image/webp,image/gif,application/pdf,.pdf"
                onChange={(e) => setFile(e.target.files?.[0] || null)}
                className="tx-file-input"
              />
              <div className="tx-file-hint">
                {file
                  ? `Selected: ${file.name} (${(file.size / 1024).toFixed(1)} KB)`
                  : 'Accepted formats: PNG, JPG, JPEG, WEBP, GIF, PDF (max 10 MB)'}
              </div>
            </div>
          </div>
        </form>
      </Modal>

      {/* View / Preview Training Material Modal */}
      <Modal
        open={Boolean(previewItem)}
        onClose={() => setPreviewItem(null)}
        title={previewItem?.title || 'View Material'}
        subtitle={
          previewItem
            ? `Uploaded by ${previewItem.uploader_name || 'Unknown'}${previewItem.uploaded_at ? ` on ${formatUploadDate(previewItem.uploaded_at)}` : ''
            }`
            : undefined
        }
        size="xl"
        icon={<FileImage />}
        tone="indigo"
        footer={
          <>
            <button type="button" onClick={() => setPreviewItem(null)} className="cust-btn cust-btn--secondary">
              Close
            </button>
            {previewItem && (
              <>
                <a
                  href={previewItem.file_url}
                  target="_blank"
                  rel="noreferrer"
                  className="cust-btn cust-btn--secondary"
                >
                  <ExternalLink />
                  <span>Open in New Tab</span>
                </a>
                <a
                  href={previewItem.download_url || previewItem.file_url}
                  download={previewItem.file_name || true}
                  className="cust-btn cust-btn--primary"
                >
                  <Download />
                  <span>Download</span>
                </a>
              </>
            )}
          </>
        }
      >
        {previewItem && previewMeta && (
          <div>
            <div className="tx-preview-meta">
              <span className={`tx-file-badge tx-file-badge--${previewMeta.tone}`}>
                {previewMeta.ext}
              </span>
              {previewItem.file_name && (
                <span className="cust-plain cust-mono">{previewItem.file_name}</span>
              )}
            </div>

            <div className="tx-preview-stage">
              {previewMeta.isImage && !brokenImages[previewItem.id] ? (
                <img
                  src={previewItem.file_url}
                  alt={previewItem.title || 'Training material preview'}
                  onError={() => setBrokenImages((prev) => ({ ...prev, [previewItem.id]: true }))}
                />
              ) : previewMeta.ext === 'PDF' ? (
                <iframe
                  src={previewItem.file_url}
                  sandbox="allow-same-origin"
                  referrerPolicy="no-referrer"
                  title={previewItem.title || 'Training PDF preview'}
                  style={{ width: '100%', height: '65vh', border: 'none', borderRadius: 8, background: '#fff' }}
                />
              ) : (
                <div className="py-10 flex flex-col items-center gap-3">
                  <span className="cust-card-icon">
                    <File />
                  </span>
                  <p className="cust-plain">Preview unavailable for this file. Use Download to open it locally.</p>
                </div>
              )}
            </div>

            {previewItem.description && (
              <div className="tx-preview-desc">
                <span className="tx-preview-desc-label">Description</span>
                <p className="tx-preview-desc-text">{previewItem.description}</p>
              </div>
            )}
          </div>
        )}
      </Modal>
    </div>
  );
};
