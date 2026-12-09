import React, { useEffect, useState } from 'react';
import { FileDown, FolderOpen } from 'lucide-react';
import { adminOpsService } from '../../services';
import { useToast } from '../../context/ToastContext';

export const JunkFilesPage: React.FC = () => {
  const { notify } = useToast();
  const [files, setFiles] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    adminOpsService.listJunkFiles()
      .then((res) => {
        if (res?.success) setFiles(res.data || []);
      })
      .catch((err) => notify(err?.message || 'Unable to list files.', 'error'))
      .finally(() => setLoading(false));
  }, [notify]);

  return (
    <div className="space-y-5">
      <div>
        <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">Junk / Upload Vault Files</h1>
        <p className="text-sm text-slate-500 dark:text-slate-400">Authenticated Admin download stream for archived files</p>
      </div>
      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm divide-y divide-slate-100 dark:divide-slate-800">
        {loading ? (
          <div className="p-10 text-center text-sm text-slate-500 dark:text-slate-400">Scanning files directory...</div>
        ) : !files.length ? (
          <div className="p-10 text-center text-sm text-slate-500 dark:text-slate-400 flex flex-col items-center gap-2">
            <FolderOpen className="w-8 h-8 text-slate-300 dark:text-slate-600" />
            <span>No uploaded junk files found.</span>
          </div>
        ) : (
          files.map((f) => (
            <div key={f.name} className="px-5 py-3.5 flex items-center justify-between gap-4 hover:bg-slate-50 dark:hover:bg-slate-800/60">
              <div className="min-w-0">
                <div className="font-semibold text-sm text-slate-900 dark:text-slate-100 truncate">{f.name}</div>
                <div className="text-xs text-slate-400 dark:text-slate-500">
                  {(Number(f.size_bytes || 0) / 1024).toFixed(1)} KB • {f.modified_at}
                </div>
              </div>
              <a
                href={f.download_url}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800"
              >
                <FileDown className="w-3.5 h-3.5" /> Download
              </a>
            </div>
          ))
        )}
      </div>
    </div>
  );
};
