import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  AlertTriangle,
  Briefcase,
  Edit3,
  Eye,
  EyeOff,
  KeyRound,
  Lock,
  Mail,
  RefreshCw,
  RotateCcw,
  Search,
  ShieldCheck,
  UserCheck,
  UserPlus,
  Users,
} from 'lucide-react';
import { adminOpsService } from '../../services';
import { useToast } from '../../context/ToastContext';
import { Modal } from '../../components/Modal';
import { StatusBadge } from '../../components/StatusBadge';
import './users.css';

type RoleType = 'ADMIN' | 'ACCOUNTING' | 'ADMIN_SALES' | 'EMPLOYEE';
type RoleFilter = 'ALL' | RoleType;

function getInitials(name?: string | null): string {
  const parts = String(name || '')
    .trim()
    .split(/\s+/)
    .filter(Boolean);
  if (!parts.length) return 'US';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0]}${parts[1][0]}`.toUpperCase();
}

function hasCustomPhoto(u: any): boolean {
  const rawPhoto = String(u?.photo || '').trim();
  const url = String(u?.photo_url || '').trim();
  if (!url) return false;
  if (!rawPhoto || rawPhoto === 'default.png') return false;
  if (url.endsWith('/default.png')) return false;
  return true;
}

const UserAvatar: React.FC<{ user: any; index: number }> = ({ user, index }) => {
  const [imgFailed, setImgFailed] = useState(false);

  useEffect(() => {
    setImgFailed(false);
  }, [user?.photo_url]);

  if (hasCustomPhoto(user) && !imgFailed) {
    return (
      <img
        src={user.photo_url}
        alt={user.emp_name || ''}
        onError={() => setImgFailed(true)}
        className="usr-avatar-img"
      />
    );
  }

  return (
    <span className={`cust-avatar cust-avatar--${index % 7}`} aria-hidden="true">
      {getInitials(user?.emp_name)}
    </span>
  );
};

function renderRolePill(role?: string | null) {
  const r = String(role || '').toUpperCase();
  if (r === 'ADMIN') {
    return <span className="cust-status-pill cust-status-pill--violet">ADMIN</span>;
  }
  if (r === 'ADMIN_SALES') {
    return <span className="cust-status-pill cust-status-pill--pending">ADMIN SALES</span>;
  }
  if (r === 'ACCOUNTING') {
    return <span className="cust-status-pill cust-status-pill--info">ACCOUNTING</span>;
  }
  if (r === 'EMPLOYEE') {
    return <span className="cust-status-pill cust-status-pill--active">AGENT (EMPLOYEE)</span>;
  }
  return <span className="cust-status-pill cust-status-pill--unset">{r || 'N/A'}</span>;
}

export const UsersPage: React.FC = () => {
  const { notify } = useToast();
  const [users, setUsers] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);

  const [search, setSearch] = useState('');
  const [roleFilter, setRoleFilter] = useState<RoleFilter>('ALL');
  const [colId, setColId] = useState('');
  const [colName, setColName] = useState('');
  const [colUser, setColUser] = useState('');
  const [colEmail, setColEmail] = useState('');

  const [modalOpen, setModalOpen] = useState(false);
  const [empId, setEmpId] = useState(0);
  const [empName, setEmpName] = useState('');
  const [empUser, setEmpUser] = useState('');
  const [email, setEmail] = useState('');
  const [empType, setEmpType] = useState<RoleType>('EMPLOYEE');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [photoFile, setPhotoFile] = useState<File | null>(null);
  const [existingPhotoUrl, setExistingPhotoUrl] = useState('');
  const [paySecCode, setPaySecCode] = useState('');
  const [showPaySecCode, setShowPaySecCode] = useState(false);
  const [clearPaySecCode, setClearPaySecCode] = useState(false);
  const [editingHasPayCode, setEditingHasPayCode] = useState(false);
  const [canManageAgingPeriods, setCanManageAgingPeriods] = useState(false);
  const [busy, setBusy] = useState(false);

  const [resetTarget, setResetTarget] = useState<any | null>(null);
  const [resetPassword, setResetPassword] = useState('');
  const [resetConfirm, setResetConfirm] = useState('');
  const [showResetPw, setShowResetPw] = useState(false);
  const [resetBusy, setResetBusy] = useState(false);

  const [unblockTarget, setUnblockTarget] = useState<any | null>(null);
  const [unblockBusy, setUnblockBusy] = useState(false);

  const [vaultTarget, setVaultTarget] = useState<any | null>(null);
  const [vaultOtpSentTo, setVaultOtpSentTo] = useState('');
  const [vaultOtpSending, setVaultOtpSending] = useState(false);
  const [vaultOtpCode, setVaultOtpCode] = useState('');
  const [vaultNewCode, setVaultNewCode] = useState('');
  const [vaultConfirmCode, setVaultConfirmCode] = useState('');
  const [showVaultCode, setShowVaultCode] = useState(false);
  const [vaultBusy, setVaultBusy] = useState(false);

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

  const photoPreviewUrl = useMemo(() => {
    if (!photoFile) return '';
    return URL.createObjectURL(photoFile);
  }, [photoFile]);

  useEffect(() => {
    return () => {
      if (photoPreviewUrl) URL.revokeObjectURL(photoPreviewUrl);
    };
  }, [photoPreviewUrl]);

  const openModal = (u: any | null) => {
    setEmpId(u?.emp_id || 0);
    setEmpName(u?.emp_name || '');
    setEmpUser(u?.emp_user || '');
    setEmail(u?.email || '');
    setEmpType(u?.emp_type || 'EMPLOYEE');
    setPassword('');
    setShowPassword(false);
    setPhotoFile(null);
    setExistingPhotoUrl(u && hasCustomPhoto(u) ? String(u.photo_url || '') : '');
    setPaySecCode('');
    setShowPaySecCode(false);
    setClearPaySecCode(false);
    setEditingHasPayCode(Boolean(Number(u?.has_payment_code || 0)));
    setCanManageAgingPeriods(Boolean(Number(u?.can_manage_aging_periods || 0)));
    setModalOpen(true);
  };

  const openResetModal = (u: any) => {
    setResetTarget(u);
    setResetPassword('');
    setResetConfirm('');
    setShowResetPw(false);
  };

  const openVaultModal = (u: any) => {
    setVaultTarget(u);
    setVaultOtpSentTo('');
    setVaultOtpSending(false);
    setVaultOtpCode('');
    setVaultNewCode('');
    setVaultConfirmCode('');
    setShowVaultCode(false);
    setVaultBusy(false);
  };

  const handleSendVaultOtp = async () => {
    if (!vaultTarget) return;
    setVaultOtpSending(true);
    try {
      const res = await adminOpsService.requestVaultCodeOtp(Number(vaultTarget.emp_id));
      if (res?.success) {
        const sentEmail = res.data?.email || String(vaultTarget.email || '');
        setVaultOtpSentTo(sentEmail);
        notify(res.message || `OTP sent to ${sentEmail}.`, 'success');
      } else {
        notify(res?.message || 'Unable to send OTP.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Failed to send OTP.', 'error');
    } finally {
      setVaultOtpSending(false);
    }
  };

  const handleChangeVaultCode = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!vaultTarget) return;

    const cleanOtp = vaultOtpCode.trim();
    const cleanNew = vaultNewCode.trim();
    if (!/^\d{6}$/.test(cleanOtp)) {
      notify('Please enter a valid 6-digit OTP code.', 'warning');
      return;
    }
    if (!STRONG_SEC_REGEX.test(cleanNew)) {
      notify('Vault code must be 8–32 non-space chars with uppercase, lowercase, number, and special character.', 'warning');
      return;
    }
    if (cleanNew !== vaultConfirmCode.trim()) {
      notify('Vault codes do not match.', 'warning');
      return;
    }

    setVaultBusy(true);
    try {
      const res = await adminOpsService.changeVaultCodeWithOtp(
        Number(vaultTarget.emp_id),
        cleanOtp,
        cleanNew,
      );
      if (res?.success) {
        notify(res.message || 'Vault code updated successfully.', 'success');
        setVaultTarget(null);
        loadUsers();
      } else {
        notify(res?.message || 'Unable to update vault code.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Vault code update failed.', 'error');
    } finally {
      setVaultBusy(false);
    }
  };

  const STRONG_PW_REGEX = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,128}$/;
  const STRONG_SEC_REGEX = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9\s])\S{8,32}$/;

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    if (password && !STRONG_PW_REGEX.test(password)) {
      notify('Password must be 8–128 non-space chars with uppercase, lowercase, number, and special character.', 'warning');
      return;
    }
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
      if (empType === 'ADMIN' || empType === 'ACCOUNTING') {
        const trimmedCode = paySecCode.trim();
        if (trimmedCode !== '') {
          if (!STRONG_SEC_REGEX.test(trimmedCode)) {
            notify('Payment security code must be 8–32 non-space chars with uppercase, lowercase, number, and special character.', 'error');
            setBusy(false);
            return;
          }
          fd.append('payment_security_code', trimmedCode);
        } else if (empId > 0 && clearPaySecCode) {
          fd.append('clear_payment_security_code', '1');
        }
      }
      fd.append(
        'can_manage_aging_periods',
        empType === 'ACCOUNTING' && canManageAgingPeriods ? '1' : '0',
      );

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

  const handleResetPassword = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resetTarget) return;
    if (!STRONG_PW_REGEX.test(resetPassword)) {
      notify('Password must be 8–128 non-space chars with uppercase, lowercase, number, and special character.', 'warning');
      return;
    }
    if (resetPassword !== resetConfirm) {
      notify('Passwords do not match.', 'warning');
      return;
    }

    setResetBusy(true);
    try {
      const fd = new FormData();
      fd.append('emp_id', String(resetTarget.emp_id));
      fd.append('emp_name', String(resetTarget.emp_name || '').trim());
      fd.append('emp_user', String(resetTarget.emp_user || '').trim());
      fd.append('email', String(resetTarget.email || '').trim());
      fd.append('emp_type', String(resetTarget.emp_type || 'EMPLOYEE').trim());
      fd.append('password', resetPassword);

      const res = await adminOpsService.saveUser(Number(resetTarget.emp_id), fd);
      if (res?.success || res?.status === 'success') {
        notify(res.message || 'Password reset successfully.', 'success');
        setResetTarget(null);
        setResetPassword('');
        setResetConfirm('');
        loadUsers();
      } else {
        notify(res?.message || 'Unable to reset password.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Password reset failed.', 'error');
    } finally {
      setResetBusy(false);
    }
  };

  const handleUnblockUser = async () => {
    if (!unblockTarget) return;
    setUnblockBusy(true);
    try {
      const fd = new FormData();
      fd.append('emp_id', String(unblockTarget.emp_id));
      fd.append('emp_name', String(unblockTarget.emp_name || '').trim());
      fd.append('emp_user', String(unblockTarget.emp_user || '').trim());
      fd.append('email', String(unblockTarget.email || '').trim());
      fd.append('emp_type', String(unblockTarget.emp_type || 'EMPLOYEE').trim());
      fd.append('unblock_user', '1');

      const res = await adminOpsService.saveUser(Number(unblockTarget.emp_id), fd);
      if (res?.success || res?.status === 'success') {
        notify(res.message || 'User account unblocked.', 'success');
        setUnblockTarget(null);
        loadUsers();
      } else {
        notify(res?.message || 'Unable to unblock user.', 'error');
      }
    } catch (err: any) {
      notify(err?.message || 'Unblock user failed.', 'error');
    } finally {
      setUnblockBusy(false);
    }
  };

  const roleCounts = useMemo(() => {
    let admin = 0;
    let adminSales = 0;
    let accounting = 0;
    let employee = 0;
    let blocked = 0;
    for (const u of users) {
      const r = String(u.emp_type || '').toUpperCase();
      if (r === 'ADMIN') admin += 1;
      else if (r === 'ADMIN_SALES') adminSales += 1;
      else if (r === 'ACCOUNTING') accounting += 1;
      else if (r === 'EMPLOYEE') employee += 1;
      if (Number(u.is_blocked) === 1) blocked += 1;
    }
    return { admin, adminSales, accounting, employee, blocked, active: users.length - blocked };
  }, [users]);

  const filteredUsers = useMemo(() => {
    const q = search.trim().toLowerCase();
    const idQ = colId.trim().toLowerCase();
    const nameQ = colName.trim().toLowerCase();
    const userQ = colUser.trim().toLowerCase();
    const emailQ = colEmail.trim().toLowerCase();

    return users.filter((u) => {
      const role = String(u.emp_type || '').toUpperCase();
      if (roleFilter !== 'ALL' && role !== roleFilter) return false;
      if (q) {
        const hay = `${u.emp_id ?? ''} ${u.emp_name ?? ''} ${u.emp_user ?? ''} ${u.email ?? ''} ${role}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      if (idQ && !String(u.emp_id ?? '').toLowerCase().includes(idQ)) return false;
      if (nameQ && !String(u.emp_name ?? '').toLowerCase().includes(nameQ)) return false;
      if (userQ && !String(u.emp_user ?? '').toLowerCase().includes(userQ)) return false;
      if (emailQ && !String(u.email ?? '').toLowerCase().includes(emailQ)) return false;
      return true;
    });
  }, [users, search, roleFilter, colId, colName, colUser, colEmail]);

  const hasFilters =
    Boolean(search.trim()) ||
    roleFilter !== 'ALL' ||
    Boolean(colId.trim()) ||
    Boolean(colName.trim()) ||
    Boolean(colUser.trim()) ||
    Boolean(colEmail.trim());

  const clearFilters = () => {
    setSearch('');
    setRoleFilter('ALL');
    setColId('');
    setColName('');
    setColUser('');
    setColEmail('');
  };

  const modalPreviewSrc = photoPreviewUrl || existingPhotoUrl;

  return (
    <div className="cust-page">
      <div className="cust-inner">
        <header className="cust-header">
          <div className="cust-header__titles">
            <span className="cust-kicker">Administration</span>
            <h1 className="cust-title">Manage Staff &amp; Permissions</h1>
            <p className="cust-subtitle">
              Admin-only staff accounts, role assignments, and credential management
            </p>
          </div>
          <div className="cust-actions">
            <button
              type="button"
              onClick={loadUsers}
              disabled={loading}
              className="cust-btn cust-btn--secondary"
            >
              <RefreshCw className={loading ? 'animate-spin' : ''} />
              <span>Refresh</span>
            </button>
            <button
              type="button"
              onClick={() => openModal(null)}
              className="cust-btn cust-btn--primary"
            >
              <UserPlus />
              <span>Register Employee</span>
            </button>
          </div>
        </header>

        <section className="cust-stat-grid" aria-label="Staff summary">
          <div className="cust-stat">
            <span className="cust-stat__icon">
              <Users />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Total Staff</div>
              <div className="cust-stat__value">{users.length}</div>
              <div className="cust-stat__hint">
                {roleCounts.blocked > 0
                  ? `${roleCounts.active} active • ${roleCounts.blocked} blocked`
                  : `${roleCounts.active} active accounts`}
              </div>
            </div>
          </div>

          <div className="cust-stat cust-stat--violet">
            <span className="cust-stat__icon">
              <ShieldCheck />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Admins</div>
              <div className="cust-stat__value">{roleCounts.admin}</div>
              <div className="cust-stat__hint">Full administrative privileges</div>
            </div>
          </div>

          <div className="cust-stat cust-stat--blue">
            <span className="cust-stat__icon">
              <Briefcase />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Accounting</div>
              <div className="cust-stat__value">{roleCounts.accounting}</div>
              <div className="cust-stat__hint">Receivables &amp; billing access</div>
            </div>
          </div>

          <div className="cust-stat cust-stat--teal">
            <span className="cust-stat__icon">
              <UserCheck />
            </span>
            <div className="min-w-0">
              <div className="cust-stat__label">Admin Sales &amp; Agents</div>
              <div className="cust-stat__value">{roleCounts.adminSales + roleCounts.employee}</div>
              <div className="cust-stat__hint">
                {roleCounts.adminSales} Admin Sales • {roleCounts.employee} Agents
              </div>
            </div>
          </div>
        </section>

        <section className="cust-card" aria-labelledby="usrDirectoryTitle">
          <div className="cust-card-head">
            <div className="cust-card-head__left">
              <span className="cust-card-icon">
                <Users />
              </span>
              <div>
                <h2 id="usrDirectoryTitle" className="cust-card-title">
                  Staff Directory
                </h2>
                <p className="cust-card-sub">
                  Filter accounts by role, employee name, username, or email
                </p>
              </div>
              <span className="cust-count-pill">
                {hasFilters
                  ? `${filteredUsers.length} of ${users.length} staff`
                  : `${users.length} ${users.length === 1 ? 'account' : 'accounts'}`}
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
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Search employee name, username, or email..."
                className="cust-input"
                aria-label="Search staff accounts"
              />
            </div>

            <div className="usr-tabs-scroll">
              <div className="cust-tabs" role="tablist" aria-label="Filter by role">
                {(
                  [
                    { key: 'ALL', label: 'All', count: users.length },
                    { key: 'ADMIN', label: 'Admin', count: roleCounts.admin },
                    { key: 'ADMIN_SALES', label: 'Admin Sales', count: roleCounts.adminSales },
                    { key: 'ACCOUNTING', label: 'Accounting', count: roleCounts.accounting },
                    { key: 'EMPLOYEE', label: 'Agents', count: roleCounts.employee },
                  ] as const
                ).map((tab) => (
                  <button
                    key={tab.key}
                    type="button"
                    role="tab"
                    aria-selected={roleFilter === tab.key}
                    onClick={() => setRoleFilter(tab.key)}
                    className={`cust-tab ${roleFilter === tab.key ? 'cust-tab--active' : ''}`}
                  >
                    <span>{tab.label}</span>
                    <span className="cust-tab__count">{tab.count}</span>
                  </button>
                ))}
              </div>
            </div>
          </div>

          <div className="cust-table-scroll erp-scroll-thin">
            <table className="cust-table">
              <thead>
                <tr className="cust-col-row">
                  <th>Employee No</th>
                  <th>Employee</th>
                  <th>Username</th>
                  <th>Email</th>
                  <th>Role</th>
                  <th>Status</th>
                  <th className="cust-right">Actions</th>
                </tr>
                <tr className="cust-filter-row">
                  <th>
                    <input
                      type="text"
                      value={colId}
                      onChange={(e) => setColId(e.target.value)}
                      placeholder="ID..."
                      aria-label="Filter by employee ID"
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      value={colName}
                      onChange={(e) => setColName(e.target.value)}
                      placeholder="Filter name..."
                      aria-label="Filter by employee name"
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      value={colUser}
                      onChange={(e) => setColUser(e.target.value)}
                      placeholder="Filter username..."
                      aria-label="Filter by username"
                    />
                  </th>
                  <th>
                    <input
                      type="text"
                      value={colEmail}
                      onChange={(e) => setColEmail(e.target.value)}
                      placeholder="Filter email..."
                      aria-label="Filter by email"
                    />
                  </th>
                  <th>
                    <select
                      value={roleFilter}
                      onChange={(e) => setRoleFilter(e.target.value as RoleFilter)}
                      aria-label="Filter by role"
                    >
                      <option value="ALL">All Roles</option>
                      <option value="ADMIN">ADMIN</option>
                      <option value="ADMIN_SALES">ADMIN SALES</option>
                      <option value="ACCOUNTING">ACCOUNTING</option>
                      <option value="EMPLOYEE">AGENT (EMPLOYEE)</option>
                    </select>
                  </th>
                  <th />
                  <th />
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  Array.from({ length: 6 }).map((_, idx) => (
                    <tr key={`usr-skel-${idx}`}>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '54px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '175px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '100px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '180px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '92px' }} />
                      </td>
                      <td>
                        <span className="cust-skel-bar" style={{ width: '74px' }} />
                      </td>
                      <td className="cust-right">
                        <span
                          className="cust-skel-bar"
                          style={{ width: '68px', marginLeft: 'auto' }}
                        />
                      </td>
                    </tr>
                  ))
                ) : !filteredUsers.length ? (
                  <tr>
                    <td colSpan={7} className="cust-empty-cell">
                      <div className="cust-empty-box">
                        <div className="usr-empty-icon">
                          <Users />
                        </div>
                        <div>No users found.</div>
                        <p className="usr-empty-sub">
                          {hasFilters
                            ? 'No staff accounts match your active filters.'
                            : 'Register an employee to create the first staff account.'}
                        </p>
                      </div>
                    </td>
                  </tr>
                ) : (
                  filteredUsers.map((u, idx) => {
                    const isBlocked = Number(u.is_blocked) === 1;
                    return (
                      <tr key={u.emp_id} className={isBlocked ? 'cust-row--rose' : undefined}>
                        <td>
                          <span className="cust-no-chip cust-mono">#{u.emp_id}</span>
                        </td>
                        <td>
                          <div className="cust-pharm-cell">
                            <UserAvatar user={u} index={idx} />
                            <div className="min-w-0">
                              <div className="cust-pharm-name">{u.emp_name}</div>
                              <span className="cust-sub">Staff #{u.emp_id}</span>
                            </div>
                          </div>
                        </td>
                        <td>
                          <span className="cust-mono usr-username">@{u.emp_user}</span>
                        </td>
                        <td>
                          <span className="cust-email">{u.email}</span>
                        </td>
                        <td>
                          <div className="flex flex-col items-start gap-1">
                            {renderRolePill(u.emp_type)}
                            {(u.emp_type === 'ADMIN' || u.emp_type === 'ACCOUNTING') && (
                              <span
                                className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-semibold ${
                                  Number(u.has_payment_code || 0) === 1
                                    ? 'bg-emerald-50 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800'
                                    : 'bg-amber-50 dark:bg-amber-950/40 text-amber-700 dark:text-amber-300 border border-amber-200 dark:border-amber-800'
                                }`}
                              >
                                <KeyRound className="w-2.5 h-2.5" />
                                {Number(u.has_payment_code || 0) === 1 ? 'Vault Code Set' : 'No Vault Code'}
                              </span>
                            )}
                            {u.emp_type === 'ACCOUNTING' && Number(u.can_manage_aging_periods || 0) === 1 && (
                              <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-indigo-50 dark:bg-indigo-950/40 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-800">
                                <ShieldCheck className="w-2.5 h-2.5" />
                                Aging Period Lead
                              </span>
                            )}
                          </div>
                        </td>
                        <td>
                          <StatusBadge status={isBlocked ? 'INACTIVE' : 'ACTIVE'} />
                        </td>
                        <td className="cust-right">
                          <div className="cust-row-actions">
                            <button
                              type="button"
                              onClick={() => openModal(u)}
                              className="cust-icon-btn"
                              title="Edit user account"
                              aria-label={`Edit ${u.emp_name}`}
                            >
                              <Edit3 />
                            </button>
                            <button
                              type="button"
                              onClick={() => openResetModal(u)}
                              className="cust-icon-btn cust-icon-btn--warning"
                              title="Reset password"
                              aria-label={`Reset password for ${u.emp_name}`}
                            >
                              <KeyRound />
                            </button>
                            {(u.emp_type === 'ADMIN' || u.emp_type === 'ACCOUNTING') && (
                              <button
                                type="button"
                                onClick={() => openVaultModal(u)}
                                className="cust-icon-btn cust-icon-btn--teal"
                                title="Change vault code (OTP)"
                                aria-label={`Change vault code for ${u.emp_name}`}
                              >
                                <Lock />
                              </button>
                            )}
                            {isBlocked && (
                              <button
                                type="button"
                                onClick={() => setUnblockTarget(u)}
                                className="cust-icon-btn cust-icon-btn--teal"
                                title="Unblock account"
                                aria-label={`Unblock ${u.emp_name}`}
                              >
                                <ShieldCheck />
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>
        </section>

        <Modal
          open={modalOpen}
          onClose={() => setModalOpen(false)}
          title={empId > 0 ? 'Edit User Account' : 'Register New Employee'}
          subtitle={
            empId > 0
              ? 'Update staff details, role permissions, or credentials'
              : 'Provision a new staff account with role access'
          }
          size="md"
          icon={empId > 0 ? <Edit3 /> : <UserPlus />}
          tone={empId > 0 ? 'amber' : 'indigo'}
          footer={
            <>
              <button
                type="button"
                onClick={() => setModalOpen(false)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="usrAccountForm"
                disabled={busy}
                className="cust-btn cust-btn--primary"
              >
                {empId > 0 ? <Edit3 /> : <UserPlus />}
                <span>{busy ? 'Saving...' : 'Save Account'}</span>
              </button>
            </>
          }
        >
          <form id="usrAccountForm" onSubmit={handleSave} className="space-y-4">
            <div className="usr-photo-panel">
              {modalPreviewSrc ? (
                <img
                  src={modalPreviewSrc}
                  alt={empName || 'Employee preview'}
                  className="usr-photo-preview"
                />
              ) : (
                <span
                  className={`cust-avatar cust-avatar--${empId % 7} usr-photo-initials`}
                  aria-hidden="true"
                >
                  {getInitials(empName)}
                </span>
              )}
              <div className="min-w-0 flex-1">
                <label htmlFor="usrPhotoInput" className="cust-label">
                  Profile Photo (optional)
                </label>
                <input
                  id="usrPhotoInput"
                  type="file"
                  accept="image/png,image/jpeg"
                  onChange={(e) => setPhotoFile(e.target.files?.[0] || null)}
                  className="usr-file-input"
                />
                <div className="usr-helper-text">PNG or JPG up to 5MB</div>
              </div>
            </div>

            <div>
              <div className="cust-modal-section-label">Account Details</div>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                  <label htmlFor="usrNameInput" className="cust-label">
                    Full Name <span className="cust-req">*</span>
                  </label>
                  <input
                    id="usrNameInput"
                    type="text"
                    required
                    placeholder="e.g. Jane Doe"
                    value={empName}
                    onChange={(e) => setEmpName(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label htmlFor="usrUsernameInput" className="cust-label">
                    Username <span className="cust-req">*</span>
                  </label>
                  <input
                    id="usrUsernameInput"
                    type="text"
                    required
                    placeholder="e.g. jdoe"
                    value={empUser}
                    onChange={(e) => setEmpUser(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label htmlFor="usrEmailInput" className="cust-label">
                    Email <span className="cust-req">*</span>
                  </label>
                  <input
                    id="usrEmailInput"
                    type="email"
                    required
                    placeholder="name@company.com"
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    className="cust-input"
                  />
                </div>
                <div>
                  <label htmlFor="usrRoleSelect" className="cust-label">
                    Role <span className="cust-req">*</span>
                  </label>
                  <select
                    id="usrRoleSelect"
                    value={empType}
                    onChange={(e) => setEmpType(e.target.value as RoleType)}
                    className="cust-select w-full"
                  >
                    <option value="EMPLOYEE">AGENT / EMPLOYEE (Sales Agent)</option>
                    <option value="ADMIN_SALES">ADMIN SALES (Sales Verifier)</option>
                    <option value="ACCOUNTING">ACCOUNTING (Receivable)</option>
                    <option value="ADMIN">ADMIN</option>
                  </select>
                </div>
              </div>
            </div>

            <div className="cust-modal-panel">
              <div className="cust-modal-section-label">Credentials &amp; Security</div>
              <label htmlFor="usrPasswordInput" className="cust-label">
                {empId > 0 ? (
                  'New Password (optional)'
                ) : (
                  <>
                    Initial Password <span className="cust-req">*</span>
                  </>
                )}
              </label>
              <div className="usr-pw-wrap">
                <input
                  id="usrPasswordInput"
                  type={showPassword ? 'text' : 'password'}
                  required={empId === 0}
                  minLength={8}
                  placeholder={
                    empId > 0
                      ? 'Leave blank to keep existing password'
                      : 'Minimum 8 characters'
                  }
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  className="cust-input"
                />
                <button
                  type="button"
                  onClick={() => setShowPassword((prev) => !prev)}
                  className="usr-pw-eye"
                  aria-label={showPassword ? 'Hide password' : 'Show password'}
                >
                  {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                </button>
              </div>
              <div className="usr-helper-text">
                {empId > 0
                  ? 'Leave blank to keep current password. New passwords require 8–128 chars with uppercase, lowercase, number, and symbol.'
                  : 'Required: 8–128 non-space chars with uppercase, lowercase, number, and symbol.'}
              </div>

              {empId > 0 && password.length > 0 && (
                <div className="cust-warning-banner mt-3">
                  <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                  <div>
                    Saving with a new password will immediately replace{' '}
                    <strong>{empName || empUser}</strong>&rsquo;s current login credentials.
                  </div>
                </div>
              )}

              {(empType === 'ADMIN' || empType === 'ACCOUNTING') && (
                <div className="mt-4 pt-4 border-t border-slate-200 dark:border-slate-700/80">
                  <div className="flex items-center justify-between mb-1.5">
                    <label className="cust-label !mb-0 flex items-center gap-1.5" htmlFor="usr-pay-code">
                      <KeyRound className="w-3.5 h-3.5 text-brand-500" />
                      Personal Payment Security Code
                    </label>
                    {empId > 0 && (
                      <span
                        className={`text-[11px] font-semibold ${
                          editingHasPayCode ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400'
                        }`}
                      >
                        {editingHasPayCode ? 'Currently configured' : 'Not set yet'}
                      </span>
                    )}
                  </div>

                  {empId > 0 ? (
                    <div className="space-y-2.5">
                      <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 dark:border-slate-700/80 bg-slate-50/70 dark:bg-slate-800/40 px-3 py-2.5">
                        <div className="text-xs text-slate-600 dark:text-slate-300">
                          Changing a user&rsquo;s Payment Vault Code requires OTP verification sent to their registered email.
                        </div>
                        <button
                          type="button"
                          onClick={() => {
                            const targetUser = users.find((x) => Number(x.emp_id) === empId);
                            setModalOpen(false);
                            if (targetUser) {
                              openVaultModal(targetUser);
                            } else {
                              openVaultModal({
                                emp_id: empId,
                                emp_name: empName,
                                emp_user: empUser,
                                email,
                                emp_type: empType,
                                has_payment_code: editingHasPayCode ? 1 : 0,
                              });
                            }
                          }}
                          className="cust-btn cust-btn--secondary !py-1.5 !px-3 !text-xs"
                        >
                          <Lock className="w-3.5 h-3.5" />
                          <span>Change Vault Code (OTP)</span>
                        </button>
                      </div>
                      {editingHasPayCode && (
                        <label className="inline-flex items-center gap-2 text-xs text-rose-600 dark:text-rose-400 cursor-pointer select-none">
                          <input
                            type="checkbox"
                            checked={clearPaySecCode}
                            onChange={(e) => {
                              setClearPaySecCode(e.target.checked);
                              if (e.target.checked) setPaySecCode('');
                            }}
                          />
                          Clear existing payment security code (forces user to set a new code)
                        </label>
                      )}
                    </div>
                  ) : (
                    <>
                      <div className="usr-pw-wrap">
                        <input
                          id="usr-pay-code"
                          type={showPaySecCode ? 'text' : 'password'}
                          value={paySecCode}
                          onChange={(e) => setPaySecCode(e.target.value)}
                          placeholder="4–32 characters (or user can set on first entry)"
                          maxLength={32}
                          className="cust-input"
                        />
                        <button
                          type="button"
                          onClick={() => setShowPaySecCode((s) => !s)}
                          className="usr-pw-eye"
                          aria-label={showPaySecCode ? 'Hide payment security code' : 'Show payment security code'}
                        >
                          {showPaySecCode ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                        </button>
                      </div>
                      <div className="usr-helper-text">
                        Personal vault gate code required for Admin &amp; Accounting users to enter the Payment Module (4–32 chars).
                      </div>
                    </>
                  )}
                </div>
              )}

              {empType === 'ACCOUNTING' && (
                <div className="mt-4 pt-4 border-t border-slate-200 dark:border-slate-700/80">
                  <label className="flex items-start gap-2.5 cursor-pointer select-none">
                    <input
                      type="checkbox"
                      checked={canManageAgingPeriods}
                      onChange={(e) => setCanManageAgingPeriods(e.target.checked)}
                      className="mt-0.5"
                    />
                    <span className="text-xs text-slate-700 dark:text-slate-200">
                      <span className="font-semibold block">
                        Allow closing &amp; reopening Aging Report months
                      </span>
                      <span className="text-[11px] text-slate-500 dark:text-slate-400">
                        Grants this Accounting user permission to freeze or reopen Aging periods (Admins always have this access).
                      </span>
                    </span>
                  </label>
                </div>
              )}
            </div>
          </form>
        </Modal>

        <Modal
          open={Boolean(resetTarget)}
          onClose={() => {
            if (!resetBusy) setResetTarget(null);
          }}
          title="Reset User Password"
          subtitle={
            resetTarget ? `${resetTarget.emp_name} (@${resetTarget.emp_user})` : undefined
          }
          size="sm"
          icon={<KeyRound />}
          tone="amber"
          footer={
            <>
              <button
                type="button"
                disabled={resetBusy}
                onClick={() => setResetTarget(null)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="usrResetPwForm"
                disabled={resetBusy}
                className="cust-btn cust-btn--amber"
              >
                <KeyRound />
                <span>{resetBusy ? 'Resetting...' : 'Reset Password'}</span>
              </button>
            </>
          }
        >
          {resetTarget && (
            <form id="usrResetPwForm" onSubmit={handleResetPassword} className="space-y-4">
              <div className="cust-warning-banner">
                <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                <div>
                  Resetting this password will immediately overwrite{' '}
                  <strong>{resetTarget.emp_name}</strong>&rsquo;s current password. Share the new
                  password securely with the staff member.
                </div>
              </div>

              <div className="cust-modal-panel">
                <div className="cust-modal-section-label">New Password</div>
                <div className="space-y-3">
                  <div>
                    <label htmlFor="usrResetPwInput" className="cust-label">
                      New Password <span className="cust-req">*</span>
                    </label>
                    <div className="usr-pw-wrap">
                      <input
                        id="usrResetPwInput"
                        type={showResetPw ? 'text' : 'password'}
                        required
                        minLength={8}
                        value={resetPassword}
                        onChange={(e) => setResetPassword(e.target.value)}
                        placeholder="Minimum 8 characters"
                        className="cust-input"
                      />
                      <button
                        type="button"
                        onClick={() => setShowResetPw((prev) => !prev)}
                        className="usr-pw-eye"
                        aria-label={showResetPw ? 'Hide password' : 'Show password'}
                      >
                        {showResetPw ? (
                          <EyeOff className="w-4 h-4" />
                        ) : (
                          <Eye className="w-4 h-4" />
                        )}
                      </button>
                    </div>
                    <div className="usr-helper-text">
                      Minimum 8 characters (uppercase, lowercase, number, and symbol recommended).
                    </div>
                  </div>
                  <div>
                    <label htmlFor="usrResetConfirmInput" className="cust-label">
                      Confirm Password <span className="cust-req">*</span>
                    </label>
                    <input
                      id="usrResetConfirmInput"
                      type={showResetPw ? 'text' : 'password'}
                      required
                      minLength={8}
                      value={resetConfirm}
                      onChange={(e) => setResetConfirm(e.target.value)}
                      placeholder="Re-enter new password"
                      className="cust-input"
                    />
                  </div>
                </div>
              </div>
            </form>
          )}
        </Modal>

        <Modal
          open={Boolean(unblockTarget)}
          onClose={() => {
            if (!unblockBusy) setUnblockTarget(null);
          }}
          title="Unblock Staff Account"
          subtitle={
            unblockTarget ? `${unblockTarget.emp_name} (@${unblockTarget.emp_user})` : undefined
          }
          size="sm"
          icon={<ShieldCheck />}
          tone="teal"
          footer={
            <>
              <button
                type="button"
                disabled={unblockBusy}
                onClick={() => setUnblockTarget(null)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={unblockBusy}
                onClick={handleUnblockUser}
                className="cust-btn cust-btn--teal"
              >
                <ShieldCheck />
                <span>{unblockBusy ? 'Unblocking...' : 'Unblock Account'}</span>
              </button>
            </>
          }
        >
          {unblockTarget && (
            <div className="space-y-4">
              <div className="cust-warning-banner">
                <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
                <div>
                  Unblocking <strong>{unblockTarget.emp_name}</strong> restores portal sign-in
                  access and clears login &amp; OTP rate-limit locks.
                </div>
              </div>

              <div className="cust-modal-panel">
                <div className="cust-modal-section-label">Account Summary</div>
                <div className="cust-kv">
                  <span>Full Name</span>
                  <span>{unblockTarget.emp_name}</span>
                </div>
                <div className="cust-kv">
                  <span>Username</span>
                  <span className="cust-mono">@{unblockTarget.emp_user}</span>
                </div>
                <div className="cust-kv">
                  <span>Email</span>
                  <span>{unblockTarget.email}</span>
                </div>
                <div className="cust-kv">
                  <span>Role</span>
                  <span>{unblockTarget.emp_type}</span>
                </div>
              </div>
            </div>
          )}
        </Modal>

        <Modal
          open={Boolean(vaultTarget)}
          onClose={() => {
            if (!vaultBusy && !vaultOtpSending) setVaultTarget(null);
          }}
          title="Change Payment Vault Code"
          subtitle={
            vaultTarget ? `${vaultTarget.emp_name} (@${vaultTarget.emp_user})` : undefined
          }
          size="sm"
          icon={<Lock />}
          tone="teal"
          footer={
            <>
              <button
                type="button"
                disabled={vaultBusy || vaultOtpSending}
                onClick={() => setVaultTarget(null)}
                className="cust-btn cust-btn--secondary"
              >
                Cancel
              </button>
              <button
                type="submit"
                form="usrVaultCodeForm"
                disabled={vaultBusy || vaultOtpSending || !vaultOtpSentTo}
                className="cust-btn cust-btn--teal"
              >
                <Lock />
                <span>{vaultBusy ? 'Updating...' : 'Verify OTP & Update Code'}</span>
              </button>
            </>
          }
        >
          {vaultTarget && (
            <form id="usrVaultCodeForm" onSubmit={handleChangeVaultCode} className="space-y-4">
              <div className="cust-modal-panel">
                <div className="cust-modal-section-label">Step 1: Email OTP Verification</div>
                <div className="space-y-2.5">
                  <div className="text-xs text-slate-600 dark:text-slate-300">
                    To change the Payment Vault Code, send a 6-digit verification OTP to the
                    user&rsquo;s registered email:
                  </div>
                  <div className="flex items-center justify-between gap-2 rounded-lg border border-slate-200 dark:border-slate-700/80 bg-white dark:bg-slate-900/50 px-3 py-2">
                    <div className="flex items-center gap-2 min-w-0">
                      <Mail className="w-4 h-4 text-teal-600 dark:text-teal-400 shrink-0" />
                      <span className="text-xs font-medium text-slate-800 dark:text-slate-100 truncate">
                        {vaultTarget.email || 'No registered email'}
                      </span>
                    </div>
                    <button
                      type="button"
                      disabled={vaultOtpSending || vaultBusy || !vaultTarget.email}
                      onClick={handleSendVaultOtp}
                      className="cust-btn cust-btn--secondary !py-1.5 !px-3 !text-xs shrink-0"
                    >
                      {vaultOtpSending
                        ? 'Sending...'
                        : vaultOtpSentTo
                          ? 'Resend OTP'
                          : 'Send OTP'}
                    </button>
                  </div>
                  {vaultOtpSentTo && (
                    <div className="text-xs text-emerald-700 dark:text-emerald-300 bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 rounded-lg px-3 py-2">
                      OTP sent to <strong>{vaultOtpSentTo}</strong>. Valid for 10 minutes.
                    </div>
                  )}
                </div>
              </div>

              <div className="cust-modal-panel">
                <div className="cust-modal-section-label">Step 2: Enter OTP &amp; New Vault Code</div>
                <div className="space-y-3">
                  <div>
                    <label htmlFor="usrVaultOtpInput" className="cust-label">
                      6-Digit Email OTP <span className="cust-req">*</span>
                    </label>
                    <input
                      id="usrVaultOtpInput"
                      type="text"
                      inputMode="numeric"
                      pattern="\d{6}"
                      maxLength={6}
                      required
                      disabled={!vaultOtpSentTo}
                      value={vaultOtpCode}
                      onChange={(e) => setVaultOtpCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
                      placeholder="Enter 6-digit OTP"
                      className="cust-input cust-mono tracking-widest"
                    />
                  </div>
                  <div>
                    <label htmlFor="usrVaultNewCodeInput" className="cust-label">
                      New Vault Code <span className="cust-req">*</span>
                    </label>
                    <div className="usr-pw-wrap">
                      <input
                        id="usrVaultNewCodeInput"
                        type={showVaultCode ? 'text' : 'password'}
                        required
                        minLength={8}
                        maxLength={32}
                        disabled={!vaultOtpSentTo}
                        value={vaultNewCode}
                        onChange={(e) => setVaultNewCode(e.target.value)}
                        placeholder="8–32 chars (upper, lower, digit, symbol)"
                        className="cust-input"
                      />
                      <button
                        type="button"
                        onClick={() => setShowVaultCode((prev) => !prev)}
                        className="usr-pw-eye"
                        aria-label={showVaultCode ? 'Hide vault code' : 'Show vault code'}
                      >
                        {showVaultCode ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                      </button>
                    </div>
                  </div>
                  <div>
                    <label htmlFor="usrVaultConfirmInput" className="cust-label">
                      Confirm New Vault Code <span className="cust-req">*</span>
                    </label>
                    <input
                      id="usrVaultConfirmInput"
                      type={showVaultCode ? 'text' : 'password'}
                      required
                      minLength={8}
                      maxLength={32}
                      disabled={!vaultOtpSentTo}
                      value={vaultConfirmCode}
                      onChange={(e) => setVaultConfirmCode(e.target.value)}
                      placeholder="Re-enter new vault code"
                      className="cust-input"
                    />
                  </div>
                </div>
              </div>
            </form>
          )}
        </Modal>
      </div>
    </div>
  );
};
