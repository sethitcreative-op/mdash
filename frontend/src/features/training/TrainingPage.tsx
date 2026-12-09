import React, { useCallback, useEffect, useState } from 'react';
import { Upload, Trash2 } from 'lucide-react';
import { adminOpsService } from '../../services';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';

export const TrainingPage: React.FC = () => {
  const { notify } = useToast();
  const [items, setItems] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [openUpload, setOpenUpload] = useState(false);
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
      notify('Please attach an image file (PNG/JPG).', 'warning');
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
        loadItems();
      }
    } catch (err: any) {
      notify(err?.message || 'Delete failed.', 'error');
    }
  };

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">Training &amp; SOP Materials</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">Visual SOP reference cards for Operations &amp; Admin staff</p>
        </div>
        <button
          type="button"
          onClick={() => setOpenUpload(true)}
          className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800"
        >
          <Upload className="w-4 h-4" /> Upload Material
        </button>
      </div>

      {loading ? (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-10 text-center text-sm text-slate-500 dark:text-slate-400">Loading training guides...</div>
      ) : !items.length ? (
        <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-10 text-center text-sm text-slate-500 dark:text-slate-400">No training materials uploaded yet.</div>
      ) : (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
          {items.map((it) => (
            <div key={it.id} className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-hidden flex flex-col">
              <a href={it.file_url} target="_blank" rel="noreferrer" className="block bg-slate-100 dark:bg-slate-800 h-44 overflow-hidden">
                <img src={it.file_url} alt={it.title} className="w-full h-full object-cover hover:scale-105 transition" />
              </a>
              <div className="p-4 flex-1 flex flex-col justify-between gap-3">
                <div>
                  <h3 className="font-bold text-slate-900 dark:text-slate-100 text-sm">{it.title}</h3>
                  {it.description && <p className="text-xs text-slate-600 dark:text-slate-400 mt-1 line-clamp-3">{it.description}</p>}
                </div>
                <div className="flex items-center justify-between pt-2 border-t border-slate-100 dark:border-slate-800 text-xs text-slate-400 dark:text-slate-500">
                  <span>By {it.uploader_name}</span>
                  {it.can_delete && (
                    <button type="button" onClick={() => handleDelete(it.id)} className="text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 p-1 rounded">
                      <Trash2 className="w-4 h-4" />
                    </button>
                  )}
                </div>
              </div>
            </div>
          ))}
        </div>
      )}

      <Modal open={openUpload} onClose={() => setOpenUpload(false)} title="Upload Training Material" size="sm">
        <form onSubmit={handleUpload} className="space-y-3 text-sm">
          <input type="text" required placeholder="Title *" value={title} onChange={(e) => setTitle(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          <textarea rows={3} placeholder="Description / Steps" value={desc} onChange={(e) => setDesc(e.target.value)} className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          <input type="file" required accept="image/png,image/jpeg" onChange={(e) => setFile(e.target.files?.[0] || null)} className="w-full text-xs text-slate-700 dark:text-slate-300 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border file:border-slate-300 dark:file:border-slate-700 file:bg-slate-50 dark:file:bg-slate-800 file:text-slate-700 dark:file:text-slate-200" />
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setOpenUpload(false)} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={busy} className="px-4 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800 disabled:opacity-50">
              {busy ? 'Uploading...' : 'Upload'}
            </button>
          </div>
        </form>
      </Modal>
    </div>
  );
};
