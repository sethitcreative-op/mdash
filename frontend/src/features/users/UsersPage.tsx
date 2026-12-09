import React, { useCallback, useEffect, useState } from 'react';
import { UserPlus, Edit3 } from 'lucide-react';
import { adminOpsService } from '../../services';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';

export const UsersPage: React.FC = () => {
  const { notify } = useToast();
  const [users, setUsers] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);

  const [modalOpen, setModalOpen] = useState(false);
  const [empId, setEmpId] = useState(0);
  const [empName, setEmpName] = useState('');
  const [empUser, setEmpUser] = useState('');
  const [email, setEmail] = useState('');
  const [empType, setEmpType] = useState<'ADMIN' | 'ACCOUNTING' | 'EMPLOYEE'>('EMPLOYEE');
  const [password, setPassword] = useState('');
  const [photoFile, setPhotoFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);

  const loadUsers = useCallback(async () => {
    setLoading(true);
    try {
      const res = await adminOpsService.listUsers();
      if (res?.success) setUsers(res.data || []);
    } catch (err: any) {
      notify(err?.message || 'Unable to load users.', 'error');
    } finally {
      setLoading(false);
    }
  }, [notify]);

  useEffect(() => {
    loadUsers();
  }, [loadUsers]);

  const openModal = (u: any | null) => {
    setEmpId(u?.emp_id || 0);
    setEmpName(u?.emp_name || '');
    setEmpUser(u?.emp_user || '');
    setEmail(u?.email || '');
    setEmpType(u?.emp_type || 'EMPLOYEE');
    setPassword('');
    setPhotoFile(null);
    setModalOpen(true);
  };

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      const fd = new FormData();
      if (empId > 0) fd.append('emp_id', String(empId));
      fd.append('emp_name', empName.trim());
      fd.append('emp_user', empUser.trim());
      fd.append('email', email.trim());
      fd.append('emp_type', empType);
      if (password) fd.append('password', password);
      if (photoFile) fd.append('photo', photoFile);

      const res = await adminOpsService.saveUser(empId, fd);
      if (res?.success || res?.status === 'success') {
        notify(res.message || 'User account saved.', 'success');
        setModalOpen(false);
        loadUsers();
      } else {
        notify(res?.message || 'Unable to save user.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Save user failed.', 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900 dark:text-slate-100">Manage Staff &amp; Permissions</h1>
          <p className="text-sm text-slate-500 dark:text-slate-400">Admin-only staff accounts &amp; role assignments</p>
        </div>
        <button
          type="button"
          onClick={() => openModal(null)}
          className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-brand-700 text-white text-xs font-semibold hover:bg-brand-800"
        >
          <UserPlus className="w-4 h-4" /> Register Employee
        </button>
      </div>

      <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 shadow-sm overflow-x-auto">
        <table className="w-full text-sm text-left">
          <thead className="bg-slate-50 dark:bg-slate-800/70 text-xs font-semibold text-slate-500 dark:text-slate-400 uppercase">
            <tr>
              <th className="px-4 py-3">Employee</th>
              <th className="px-4 py-3">Username</th>
              <th className="px-4 py-3">Email</th>
              <th className="px-4 py-3">Role</th>
              <th className="px-4 py-3 text-right">Edit</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
            {loading ? (
              <tr><td colSpan={5} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">Loading users...</td></tr>
            ) : !users.length ? (
              <tr><td colSpan={5} className="px-4 py-10 text-center text-xs text-slate-500 dark:text-slate-400">No users found.</td></tr>
            ) : (
              users.map((u) => (
                <tr key={u.emp_id} className="hover:bg-slate-50 dark:hover:bg-slate-800/60">
                  <td className="px-4 py-3 flex items-center gap-3 font-semibold text-slate-900 dark:text-slate-100">
                    <img src={u.photo_url} alt="" className="w-8 h-8 rounded-full object-cover border border-slate-200 dark:border-slate-700" />
                    <span>{u.emp_name}</span>
                  </td>
                  <td className="px-4 py-3 font-mono text-xs">{u.emp_user}</td>
                  <td className="px-4 py-3 text-xs">{u.email}</td>
                  <td className="px-4 py-3"><StatusBadge status={u.emp_type} /></td>
                  <td className="px-4 py-3 text-right">
                    <button type="button" onClick={() => openModal(u)} className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-300 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold hover:bg-slate-100 dark:hover:bg-slate-800">
                      <Edit3 className="w-3.5 h-3.5" /> Edit
                    </button>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>

      <Modal open={modalOpen} onClose={() => setModalOpen(false)} title={empId > 0 ? 'Edit User Account' : 'Register New Employee'} size="md">
        <form onSubmit={handleSave} className="space-y-3 text-sm">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <input type="text" required placeholder="Full Name *" value={empName} onChange={(e) => setEmpName(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <input type="text" required placeholder="Username *" value={empUser} onChange={(e) => setEmpUser(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <input type="email" required placeholder="Email *" value={email} onChange={(e) => setEmail(e.target.value)} className="rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2" />
            <select value={empType} onChange={(e) => setEmpType(e.target.value as any)} className="rounded-lg border border-slate-300 dark:border-slate-700 px-3 py-2 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100">
              <option value="EMPLOYEE">EMPLOYEE (Operations)</option>
              <option value="ACCOUNTING">ACCOUNTING (Receivable)</option>
              <option value="ADMIN">ADMIN</option>
            </select>
          </div>
          <div>
            <input
              type="password"
              required={empId === 0}
              minLength={8}
              placeholder={empId > 0 ? 'New Password (leave blank to keep existing)' : 'Initial Password (min 8 chars) *'}
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              className="w-full rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-900 dark:text-slate-100 placeholder:text-slate-400 dark:placeholder:text-slate-500 px-3 py-2"
            />
          </div>
          <div>
            <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1">Profile Photo (optional)</label>
            <input type="file" accept="image/png,image/jpeg" onChange={(e) => setPhotoFile(e.target.files?.[0] || null)} className="w-full text-xs text-slate-700 dark:text-slate-300 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border file:border-slate-300 dark:file:border-slate-700 file:bg-slate-50 dark:file:bg-slate-800 file:text-slate-700 dark:file:text-slate-200" />
          </div>
          <div className="flex justify-end gap-2 pt-2">
            <button type="button" onClick={() => setModalOpen(false)} className="px-4 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700">Cancel</button>
            <button type="submit" disabled={busy} className="px-4 py-2 rounded-lg bg-brand-700 text-white font-semibold hover:bg-brand-800 disabled:opacity-50">
              {busy ? 'Saving...' : 'Save Account'}
            </button>
          </div>
        </form>
      </Modal>
    </div>
  );
};
