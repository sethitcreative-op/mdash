import React, { useCallback, useEffect, useState } from 'react';
import { Link, NavLink, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  Grid,
  Users,
  CreditCard,
  ClipboardList,
  BarChart3,
  FileMinus,
  MessageSquare,
  GraduationCap,
  ScrollText,
  UserCog,
  Trash2,
  Bell,
  LogOut,
  KeyRound,
  Menu,
  X,
  ExternalLink,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { apiGet, apiPostFormUrlEncoded } from '../lib/api';
import type { NotificationItem } from '../types';
import { ChangePasswordModal } from './ChangePasswordModal';

export const AppShell: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { user, logout } = useAuth();
  const navigate = useNavigate();
  const [mobileOpen, setMobileOpen] = useState(false);
  const [notifOpen, setNotifOpen] = useState(false);
  const [profileOpen, setProfileOpen] = useState(false);
  const [pwdOpen, setPwdOpen] = useState(false);
  const [notifications, setNotifications] = useState<NotificationItem[]>([]);
  const [unreadNotif, setUnreadNotif] = useState(0);
  const [unreadChat, setUnreadChat] = useState(0);

  const role = user?.role || 'EMPLOYEE';

  const loadBadges = useCallback(async () => {
    try {
      const [nRes, cRes] = await Promise.all([
        apiGet<{ success: boolean; unread_count: number; notifications?: NotificationItem[] }>('/table_settings/get_notifications.php', { limit: 12 }),
        apiGet<{ success: boolean; unread_count?: number; count?: number }>('/table_settings/get_unread_count.php'),
      ]);
      if (nRes?.success) {
        setUnreadNotif(nRes.unread_count || 0);
        if (nRes.notifications) setNotifications(nRes.notifications);
      }
      if (cRes?.success) {
        setUnreadChat(cRes.unread_count ?? cRes.count ?? 0);
      }
    } catch {
      // ignore transient poll failures
    }
  }, []);

  useEffect(() => {
    loadBadges();
    const timer = window.setInterval(loadBadges, 25000);
    return () => window.clearInterval(timer);
  }, [loadBadges]);

  const markNotifRead = async (notifId?: number) => {
    try {
      await apiPostFormUrlEncoded('/table_settings/mark_notification_read.php', notifId ? { notif_id: notifId } : { mark_all: 1 });
      loadBadges();
    } catch {
      // ignore
    }
  };

  const handleLogout = async () => {
    await logout();
    navigate('/login');
  };

  const navItems = [
    { to: '/dashboard', label: 'Dashboard', icon: LayoutDashboard, show: true },
    { to: '/erp', label: 'OneUp ERP', icon: Grid, show: true },
    { to: '/customers', label: 'Customers', icon: Users, show: true },
    { to: '/payments', label: 'Payments', icon: CreditCard, show: true },
    { to: '/trackers', label: 'Trackers', icon: ClipboardList, show: true },
    { to: '/aging', label: 'Aging Report', icon: BarChart3, show: true },
    { to: '/credit-memos', label: 'Credit Memos', icon: FileMinus, show: true },
    { to: '/chat', label: 'Team Chat', icon: MessageSquare, show: true, badge: unreadChat },
    { to: '/training', label: 'Training', icon: GraduationCap, show: role === 'ADMIN' || role === 'EMPLOYEE' },
    { to: '/logs', label: 'System Logs', icon: ScrollText, show: true },
    { to: '/users', label: 'Manage Users', icon: UserCog, show: role === 'ADMIN' },
    { to: '/junk-files', label: 'Junk Files', icon: Trash2, show: role === 'ADMIN' },
  ].filter((item) => item.show);

  const linkClass = ({ isActive }: { isActive: boolean }) =>
    `flex items-center gap-2.5 px-3 py-2 rounded-xl text-sm font-medium transition ${
      isActive
        ? 'bg-brand-800 text-white shadow-sm'
        : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
    }`;

  return (
    <div className="min-h-screen flex bg-slate-50">
      {/* Desktop Sidebar */}
      <aside className="hidden lg:flex lg:flex-col w-64 bg-white border-r border-slate-200 sticky top-0 h-screen">
        <div className="px-4 py-4 border-b border-slate-200 flex items-center gap-3">
          <img src="/pics/mgp-clear.png" alt="MGP" className="w-9 h-9 rounded-lg object-contain bg-slate-100 p-1" />
          <div className="min-w-0">
            <div className="text-sm font-bold text-slate-900 truncate">MDash React</div>
            <div className="text-[11px] font-semibold text-brand-700 uppercase tracking-wide">{role} Portal</div>
          </div>
        </div>
        <nav className="flex-1 overflow-y-auto p-3 space-y-1 erp-scroll-thin">
          {navItems.map((item) => {
            const Icon = item.icon;
            return (
              <NavLink key={item.to} to={item.to} className={linkClass}>
                <Icon className="w-4 h-4 shrink-0" />
                <span className="flex-1 truncate">{item.label}</span>
                {typeof item.badge === 'number' && item.badge > 0 && (
                  <span className="px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-rose-600 text-white">
                    {item.badge}
                  </span>
                )}
              </NavLink>
            );
          })}
        </nav>
        <div className="p-3 border-t border-slate-200 bg-slate-50">
          <a
            href={`${user?.portal_prefix || '/access/operations'}/index`}
            className="flex items-center justify-center gap-1.5 w-full px-3 py-2 rounded-lg text-xs font-semibold text-slate-600 bg-white border border-slate-200 hover:bg-slate-100"
          >
            <ExternalLink className="w-3.5 h-3.5" /> Open Legacy PHP View
          </a>
        </div>
      </aside>

      {/* Mobile Drawer */}
      {mobileOpen && (
        <div className="fixed inset-0 z-50 lg:hidden flex">
          <div className="fixed inset-0 bg-slate-900/50" onClick={() => setMobileOpen(false)} />
          <aside className="relative w-72 max-w-[85vw] bg-white h-full shadow-2xl flex flex-col z-10">
            <div className="px-4 py-4 border-b border-slate-200 flex items-center justify-between">
              <div className="flex items-center gap-2.5">
                <img src="/pics/mgp-clear.png" alt="MGP" className="w-8 h-8 rounded object-contain" />
                <div>
                  <div className="text-sm font-bold">MDash React</div>
                  <div className="text-[11px] font-semibold text-brand-700">{role}</div>
                </div>
              </div>
              <button type="button" onClick={() => setMobileOpen(false)} className="p-1.5 rounded-lg hover:bg-slate-100">
                <X className="w-5 h-5" />
              </button>
            </div>
            <nav className="flex-1 overflow-y-auto p-3 space-y-1">
              {navItems.map((item) => {
                const Icon = item.icon;
                return (
                  <NavLink
                    key={item.to}
                    to={item.to}
                    onClick={() => setMobileOpen(false)}
                    className={linkClass}
                  >
                    <Icon className="w-4 h-4 shrink-0" />
                    <span className="flex-1">{item.label}</span>
                    {typeof item.badge === 'number' && item.badge > 0 && (
                      <span className="px-1.5 py-0.5 rounded-full text-[11px] font-bold bg-rose-600 text-white">
                        {item.badge}
                      </span>
                    )}
                  </NavLink>
                );
              })}
            </nav>
          </aside>
        </div>
      )}

      {/* Main Content */}
      <div className="flex-1 flex flex-col min-w-0">
        <header className="sticky top-0 z-30 h-16 bg-white/95 backdrop-blur border-b border-slate-200 px-4 sm:px-6 flex items-center justify-between gap-3">
          <div className="flex items-center gap-3">
            <button
              type="button"
              onClick={() => setMobileOpen(true)}
              className="lg:hidden p-2 rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-100"
              aria-label="Open menu"
            >
              <Menu className="w-5 h-5" />
            </button>
            <Link to="/erp" className="text-xs sm:text-sm font-semibold text-brand-800 bg-brand-50 px-3 py-1.5 rounded-full border border-brand-100 hover:bg-brand-100 transition">
              + OneUp Quick Launcher
            </Link>
          </div>

          <div className="flex items-center gap-2 sm:gap-3">
            {/* Notifications */}
            <div className="relative">
              <button
                type="button"
                onClick={() => {
                  setNotifOpen((v) => !v);
                  setProfileOpen(false);
                }}
                className="relative p-2 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-100 transition"
                aria-label="Notifications"
              >
                <Bell className="w-4 h-4" />
                {unreadNotif > 0 && (
                  <span className="absolute -top-1 -right-1 px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-rose-600 text-white leading-none">
                    {unreadNotif > 99 ? '99+' : unreadNotif}
                  </span>
                )}
              </button>
              {notifOpen && (
                <div className="absolute right-0 mt-2 w-80 max-w-[90vw] bg-white rounded-2xl shadow-xl border border-slate-200 z-40 overflow-hidden">
                  <div className="px-4 py-3 border-b border-slate-100 flex items-center justify-between">
                    <span className="text-sm font-bold text-slate-900">Notifications</span>
                    {unreadNotif > 0 && (
                      <button type="button" onClick={() => markNotifRead()} className="text-xs font-semibold text-brand-600 hover:underline">
                        Mark all read
                      </button>
                    )}
                  </div>
                  <div className="max-h-72 overflow-y-auto divide-y divide-slate-100">
                    {notifications.length === 0 ? (
                      <div className="p-4 text-center text-xs text-slate-500">No recent notifications.</div>
                    ) : (
                      notifications.map((n) => (
                        <div
                          key={n.notif_id}
                          onClick={() => markNotifRead(n.notif_id)}
                          className={`p-3 text-xs cursor-pointer hover:bg-slate-50 ${n.is_read ? 'opacity-70' : 'bg-blue-50/40'}`}
                        >
                          <div className="font-semibold text-slate-800">{n.title}</div>
                          <div className="text-slate-600 mt-0.5">{n.message}</div>
                          <div className="text-[11px] text-slate-400 mt-1">{n.formatted_us_time || n.date}</div>
                        </div>
                      ))
                    )}
                  </div>
                </div>
              )}
            </div>

            {/* User Profile */}
            <div className="relative">
              <button
                type="button"
                onClick={() => {
                  setProfileOpen((v) => !v);
                  setNotifOpen(false);
                }}
                className="flex items-center gap-2 pl-2 pr-3 py-1 rounded-xl border border-slate-200 hover:bg-slate-50 transition"
              >
                <img
                  src={user?.photo_url || '/img/userspic/default.png'}
                  alt={user?.full_name || 'User'}
                  className="w-7 h-7 rounded-full object-cover border border-slate-200"
                />
                <div className="hidden sm:block text-left">
                  <div className="text-xs font-semibold text-slate-900 leading-tight">{user?.full_name}</div>
                  <div className="text-[10px] text-slate-500">{user?.role}</div>
                </div>
              </button>
              {profileOpen && (
                <div className="absolute right-0 mt-2 w-56 bg-white rounded-2xl shadow-xl border border-slate-200 z-40 py-2">
                  <div className="px-4 py-2 border-b border-slate-100">
                    <div className="text-xs font-bold text-slate-900 truncate">{user?.full_name}</div>
                    <div className="text-[11px] text-slate-500 truncate">{user?.email}</div>
                  </div>
                  <button
                    type="button"
                    onClick={() => {
                      setProfileOpen(false);
                      setPwdOpen(true);
                    }}
                    className="w-full px-4 py-2 text-left text-xs font-medium text-slate-700 hover:bg-slate-50 flex items-center gap-2"
                  >
                    <KeyRound className="w-3.5 h-3.5 text-slate-400" /> Change Password
                  </button>
                  <button
                    type="button"
                    onClick={handleLogout}
                    className="w-full px-4 py-2 text-left text-xs font-semibold text-rose-600 hover:bg-rose-50 flex items-center gap-2"
                  >
                    <LogOut className="w-3.5 h-3.5" /> Sign Out
                  </button>
                </div>
              )}
            </div>
          </div>
        </header>

        <main className="flex-1 p-4 sm:p-6 max-w-[1440px] w-full mx-auto">{children}</main>
      </div>

      <ChangePasswordModal open={pwdOpen} onClose={() => setPwdOpen(false)} />
    </div>
  );
};
