import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { NavLink, useLocation, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  Grid,
  Users,
  CreditCard,
  ClipboardList,
  BarChart3,
  FileMinus,
  GraduationCap,
  ScrollText,
  Tag,
  UserCog,
  Trash2,
  Bell,
  LogOut,
  KeyRound,
  Menu,
  X,
  Settings,
  ChevronDown,
  FileSpreadsheet,
  PieChart,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { useCompanySettings } from '../context/CompanySettingsContext';
import { notificationService } from '../services';
import { formatRoleLabel } from '../types';
import type { NotificationItem } from '../types';
import { ChangePasswordModal } from './ChangePasswordModal';
import { ThemeSwitcher } from './ThemeSwitcher';

const AppHeaderSlotContext = createContext<HTMLElement | null>(null);

const resolveNotificationTarget = (rawLink?: string | null): string | null => {
  const link = (rawLink || '').trim();
  if (!link || !link.startsWith('/') || link.startsWith('//')) {
    return null;
  }
  const qIdx = link.indexOf('?');
  const pathPart = (qIdx >= 0 ? link.slice(0, qIdx) : link).toLowerCase();
  const queryPart = qIdx >= 0 ? link.slice(qIdx) : '';

  if (pathPart.startsWith('/access/')) {
    if (pathPart.includes('aging_report')) return `/aging${queryPart}`;
    if (pathPart.includes('credit_memo')) return '/credit-memos';
    if (pathPart.includes('mgp_maintracker') || pathPart.includes('tracker')) return '/trackers';
    if (pathPart.includes('customer')) return '/customers';
    return '/dashboard';
  }
  return link;
};

/** Portals page-specific controls (such as sub-navigation tabs) into the AppShell top bar. */
export const AppHeaderSlot: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const slotEl = useContext(AppHeaderSlotContext);
  if (!slotEl) return null;
  return createPortal(children, slotEl);
};

export const AppShell: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { user, logout } = useAuth();
  const { settings } = useCompanySettings();
  const navigate = useNavigate();
  const location = useLocation();
  const [mobileOpen, setMobileOpen] = useState(false);
  const [notifOpen, setNotifOpen] = useState(false);
  const [profileOpen, setProfileOpen] = useState(false);
  const [pwdOpen, setPwdOpen] = useState(false);
  const [notifications, setNotifications] = useState<NotificationItem[]>([]);
  const [unreadNotif, setUnreadNotif] = useState(0);
  const [headerSlotEl, setHeaderSlotEl] = useState<HTMLDivElement | null>(null);
  const headerMenuRef = useRef<HTMLDivElement>(null);

  const role = user?.role || 'EMPLOYEE';

  const isErpRoute = location.pathname.startsWith('/erp');
  const currentErpView = isErpRoute ? new URLSearchParams(location.search).get('view') || 'hub' : '';
  const isSalesOrderActive = isErpRoute && (currentErpView === 'sales_orders' || currentErpView === 'new_sales_order');
  const isInvoicesActive = isErpRoute && (currentErpView === 'invoices' || currentErpView === 'edit_invoice');
  const [erpOpen, setErpOpen] = useState(() => isSalesOrderActive || isInvoicesActive);

  useEffect(() => {
    if (isSalesOrderActive || isInvoicesActive) {
      setErpOpen(true);
    }
  }, [isSalesOrderActive, isInvoicesActive]);

  const loadBadges = useCallback(async () => {
    try {
      const nRes = await notificationService.list(12);
      if (nRes?.success) {
        setUnreadNotif(nRes.unread_count || 0);
        if (nRes.notifications) setNotifications(nRes.notifications);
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

  useEffect(() => {
    if (!notifOpen && !profileOpen) return;
    const onMouseDown = (e: MouseEvent) => {
      if (headerMenuRef.current && !headerMenuRef.current.contains(e.target as Node)) {
        setNotifOpen(false);
        setProfileOpen(false);
      }
    };
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        setNotifOpen(false);
        setProfileOpen(false);
      }
    };
    document.addEventListener('mousedown', onMouseDown);
    window.addEventListener('keydown', onKeyDown);
    return () => {
      document.removeEventListener('mousedown', onMouseDown);
      window.removeEventListener('keydown', onKeyDown);
    };
  }, [notifOpen, profileOpen]);

  const markNotifRead = async (notifId?: number) => {
    try {
      await notificationService.markRead(notifId);
      loadBadges();
    } catch {
      // ignore
    }
  };

  const handleNotificationClick = (n: NotificationItem) => {
    void markNotifRead(n.notif_id);
    const target = resolveNotificationTarget(n.link);
    if (target) {
      setNotifOpen(false);
      navigate(target);
    }
  };

  const handleLogout = async () => {
    await logout();
    navigate('/login');
  };

  const navItems = [
    { to: '/dashboard', label: 'Dashboard', icon: LayoutDashboard, show: true },
    { to: '/erp', label: 'OneUp ERP', icon: Grid, show: true },
    { to: '/products', label: 'Products', icon: Tag, show: true },
    { to: '/customers', label: 'Customers', icon: Users, show: true },
    { to: '/payments', label: 'Credit Cards', icon: CreditCard, show: role === 'ADMIN' || role === 'ACCOUNTING' },
    { to: '/trackers', label: 'Trackers', icon: ClipboardList, show: true },
    { to: '/aging', label: 'Aging Report', icon: BarChart3, show: true },
    { to: '/credit-memos', label: 'Credit Memos', icon: FileMinus, show: true },
    { to: '/training', label: 'Training', icon: GraduationCap, show: true },
    { to: '/logs', label: 'System Logs', icon: ScrollText, show: true },
    { to: '/users', label: 'Manage Users', icon: UserCog, show: role === 'ADMIN' },
    { to: '/junk-files', label: 'Junk Files', icon: Trash2, show: role === 'ADMIN' },
    { to: '/company-settings', label: 'Company Settings', icon: Settings, show: role === 'ADMIN' },
  ].filter((item) => item.show);

  const linkClass = ({ isActive }: { isActive: boolean }) =>
    `flex items-center gap-3 px-4 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 ${isActive
      ? 'bg-gradient-to-r from-brand-600 to-brand-700 text-white shadow-lg shadow-brand-500/25'
      : 'text-slate-600 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 hover:text-slate-900 dark:hover:text-slate-100'
    }`;

  const erpSubItems = [
    { to: '/erp?view=sales_orders', label: 'Sales Order', icon: FileSpreadsheet, active: isSalesOrderActive },
    { to: '/erp?view=invoices', label: 'Invoices', icon: PieChart, active: isInvoicesActive },
  ];

  const iconClass = "w-[18px] h-[18px] shrink-0";

  const renderNavItem = (item: (typeof navItems)[number], isMobile = false) => {
    const Icon = item.icon;
    if (item.to === '/erp') {
      const submenuId = isMobile ? 'erp-sidebar-submenu-mobile' : 'erp-sidebar-submenu-desktop';
      return (
        <div key={item.to}>
          <div className={`${linkClass({ isActive: isErpRoute })} justify-between gap-2 !pr-2`}>
            <button
              type="button"
              onClick={() => {
                if (!isErpRoute) {
                  setErpOpen(true);
                  navigate('/erp');
                  if (isMobile) setMobileOpen(false);
                } else {
                  setErpOpen((v) => !v);
                }
              }}
              aria-expanded={erpOpen}
              aria-controls={submenuId}
              className="flex items-center gap-3 flex-1 min-w-0 text-left cursor-pointer"
            >
              <Icon className={iconClass} />
              <span className="flex-1 truncate">{item.label}</span>
            </button>
            <button
              type="button"
              onClick={() => setErpOpen((v) => !v)}
              aria-expanded={erpOpen}
              aria-controls={submenuId}
              aria-label={erpOpen ? 'Collapse OneUp ERP menu' : 'Expand OneUp ERP menu'}
              className={`p-1 rounded-md transition-colors cursor-pointer ${isErpRoute
                ? 'text-white/80 hover:text-white hover:bg-white/15'
                : 'text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 hover:bg-slate-200/60 dark:hover:bg-slate-700/60'
              }`}
            >
              <ChevronDown
                className={`w-4 h-4 transition-transform duration-200 ${erpOpen ? 'rotate-180' : ''}`}
              />
            </button>
          </div>
          {erpOpen && (
            <div
              id={submenuId}
              className="mt-1 ml-6 pl-3 border-l border-slate-200 dark:border-slate-700/80 space-y-0.5"
            >
              {erpSubItems.map((sub) => {
                const SubIcon = sub.icon;
                return (
                  <NavLink
                    key={sub.to}
                    to={sub.to}
                    onClick={() => {
                      if (isMobile) setMobileOpen(false);
                    }}
                    className={`flex items-center gap-2.5 px-3 py-2 rounded-lg text-[13px] transition-all duration-150 ${sub.active
                      ? 'bg-brand-50 text-brand-700 dark:bg-brand-950/60 dark:text-brand-300 font-semibold'
                      : 'text-slate-600 dark:text-slate-400 font-medium hover:bg-slate-100 dark:hover:bg-slate-800/50 hover:text-slate-900 dark:hover:text-slate-100'
                    }`}
                  >
                    <SubIcon className="w-4 h-4 shrink-0" />
                    <span className="truncate">{sub.label}</span>
                  </NavLink>
                );
              })}
            </div>
          )}
        </div>
      );
    }

    return (
      <NavLink
        key={item.to}
        to={item.to}
        onClick={isMobile ? () => setMobileOpen(false) : undefined}
        className={linkClass}
      >
        <Icon className={iconClass} />
        <span className={isMobile ? 'flex-1' : 'flex-1 truncate'}>{item.label}</span>
      </NavLink>
    );
  };

  return (
    <div className="min-h-screen flex bg-slate-50 dark:bg-slate-950 text-slate-900 dark:text-slate-100">
      {/* Desktop Sidebar */}
      <aside className="hidden lg:flex lg:flex-col w-64 bg-white dark:bg-slate-900 border-r border-slate-200/60 dark:border-slate-800/60 sticky top-0 h-screen shadow-[4px_0_24px_-12px_rgba(0,0,0,0.08)] dark:shadow-[4px_0_24px_-12px_rgba(0,0,0,0.4)]">
        <div className="px-5 py-5 border-b border-slate-200/60 dark:border-slate-800/60 flex items-center gap-3 bg-gradient-to-b from-white dark:from-slate-900 to-slate-50/50 dark:to-slate-900/50">
          <div className="relative">
            <img
              src={settings.logo_url || '/pics/mgp-clear.png'}
              alt={settings.website_name || settings.company_name || 'Logo'}
              onError={(e) => {
                (e.currentTarget as HTMLImageElement).src = '/pics/mgp-clear.png';
              }}
              className="w-10 h-10 rounded-xl object-contain bg-gradient-to-br from-slate-100 to-slate-200 dark:from-slate-800 dark:to-slate-700 p-1.5 shadow-sm"
            />
            <div className="absolute -bottom-0.5 -right-0.5 w-3 h-3 bg-brand-500 rounded-full border-2 border-white dark:border-slate-900" />
          </div>
          <div className="min-w-0">
            <div className="text-sm font-bold text-slate-900 dark:text-slate-100 truncate tracking-tight" title={settings.website_name}>
              {settings.website_name || 'MDash & OneUp ERP'}
            </div>
            <div className="text-[10px] font-semibold text-brand-600 dark:text-brand-400 uppercase tracking-widest mt-0.5">{formatRoleLabel(role)} Portal</div>
          </div>
        </div>
        <nav className="flex-1 overflow-y-auto p-4 space-y-0.5 erp-scroll-thin">
          {navItems.map((item) => renderNavItem(item, false))}
        </nav>
      </aside>

      {/* Mobile Drawer */}
      {mobileOpen && (
        <div className="fixed inset-0 z-50 lg:hidden flex">
          <div className="fixed inset-0 bg-slate-900/60 dark:bg-slate-950/80 backdrop-blur-sm" onClick={() => setMobileOpen(false)} />
          <aside className="relative w-72 max-w-[85vw] bg-white dark:bg-slate-900 border-r border-slate-200/60 dark:border-slate-800/60 h-full shadow-2xl flex flex-col z-10">
            <div className="px-5 py-5 border-b border-slate-200/60 dark:border-slate-800/60 flex items-center justify-between bg-gradient-to-b from-white dark:from-slate-900 to-slate-50/50 dark:to-slate-900/50">
              <div className="flex items-center gap-3 min-w-0">
                <div className="relative shrink-0">
                  <img
                    src={settings.logo_url || '/pics/mgp-clear.png'}
                    alt={settings.website_name || settings.company_name || 'Logo'}
                    onError={(e) => {
                      (e.currentTarget as HTMLImageElement).src = '/pics/mgp-clear.png';
                    }}
                    className="w-9 h-9 rounded-xl object-contain bg-gradient-to-br from-slate-100 to-slate-200 dark:from-slate-800 dark:to-slate-700 p-1.5 shadow-sm"
                  />
                  <div className="absolute -bottom-0.5 -right-0.5 w-2.5 h-2.5 bg-brand-500 rounded-full border-2 border-white dark:border-slate-900" />
                </div>
                <div className="min-w-0">
                  <div className="text-sm font-bold text-slate-900 dark:text-slate-100 truncate tracking-tight">
                    {settings.website_name || 'MDash & OneUp ERP'}
                  </div>
                  <div className="text-[10px] font-semibold text-brand-600 dark:text-brand-400 uppercase tracking-widest mt-0.5">{formatRoleLabel(role)}</div>
                </div>
              </div>
              <button
                type="button"
                onClick={() => setMobileOpen(false)}
                className="p-2 rounded-xl text-slate-500 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-slate-800 hover:text-slate-700 dark:hover:text-slate-200 transition-colors"
                aria-label="Close menu"
              >
                <X className="w-5 h-5" />
              </button>
            </div>
            <nav className="flex-1 overflow-y-auto p-4 space-y-0.5">
              {navItems.map((item) => renderNavItem(item, true))}
            </nav>
            <div className="p-4 border-t border-slate-200/60 dark:border-slate-800/60 bg-gradient-to-t from-slate-50/80 dark:from-slate-900/80 to-transparent space-y-3">
              <div className="text-[10px] font-semibold uppercase tracking-widest text-slate-400 dark:text-slate-500 px-1">
                Appearance
              </div>
              <ThemeSwitcher variant="segmented" />
            </div>
          </aside>
        </div>
      )}

      {/* Main Content */}
      <div className="flex-1 flex flex-col min-w-0">
        <header className="sticky top-0 z-30 h-16 bg-white/95 dark:bg-slate-900/95 backdrop-blur border-b border-slate-200 dark:border-slate-800 px-4 sm:px-6 flex items-center justify-between gap-3">
          <div className="flex items-center gap-3 min-w-0 flex-1">
            <button
              type="button"
              onClick={() => setMobileOpen(true)}
              className="lg:hidden shrink-0 p-2 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800"
              aria-label="Open menu"
            >
              <Menu className="w-5 h-5" />
            </button>
            <div id="erp-topbar-slot" ref={setHeaderSlotEl} className="min-w-0 flex-1 flex items-center" />
          </div>

          <div ref={headerMenuRef} className="flex items-center gap-2 sm:gap-3 shrink-0">
            {/* Notifications */}
            <div className="relative">
              <button
                type="button"
                onClick={() => {
                  setNotifOpen((v) => !v);
                  setProfileOpen(false);
                }}
                className="relative p-2 rounded-xl border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition"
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
                <div className="absolute right-0 mt-2 w-80 max-w-[90vw] bg-white dark:bg-slate-900 rounded-2xl shadow-xl border border-slate-200 dark:border-slate-800 z-40 overflow-hidden">
                  <div className="px-4 py-3 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between">
                    <span className="text-sm font-bold text-slate-900 dark:text-slate-100">Notifications</span>
                    {unreadNotif > 0 && (
                      <button type="button" onClick={() => markNotifRead()} className="text-xs font-semibold text-brand-600 dark:text-brand-400 hover:underline">
                        Mark all read
                      </button>
                    )}
                  </div>
                  <div className="max-h-72 overflow-y-auto divide-y divide-slate-100 dark:divide-slate-800">
                    {notifications.length === 0 ? (
                      <div className="p-4 text-center text-xs text-slate-500 dark:text-slate-400">No recent notifications.</div>
                    ) : (
                      notifications.map((n) => (
                        <div
                          key={n.notif_id}
                          onClick={() => handleNotificationClick(n)}
                          className={`p-3 text-xs cursor-pointer hover:bg-slate-50 dark:hover:bg-slate-800/70 ${n.is_read ? 'opacity-70' : 'bg-blue-50/40 dark:bg-brand-950/40'
                            }`}
                        >
                          <div className="font-semibold text-slate-800 dark:text-slate-100">{n.title}</div>
                          <div className="text-slate-600 dark:text-slate-300 mt-0.5">{n.message}</div>
                          <div className="text-[11px] text-slate-400 dark:text-slate-500 mt-1">{n.formatted_us_time || n.date}</div>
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
                className="flex items-center gap-2 pl-2 pr-3 py-1 rounded-xl border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 transition"
              >
                <img
                  src={user?.photo_url || '/img/userspic/default.png'}
                  alt={user?.full_name || 'User'}
                  className="w-7 h-7 rounded-full object-cover border border-slate-200 dark:border-slate-700"
                />
                <div className="hidden sm:block text-left">
                  <div className="text-xs font-semibold text-slate-900 dark:text-slate-100 leading-tight">{user?.full_name}</div>
                  <div className="text-[10px] text-slate-500 dark:text-slate-400">{formatRoleLabel(user?.role)}</div>
                </div>
              </button>
              {profileOpen && (
                <div className="absolute right-0 mt-2 w-64 bg-white dark:bg-slate-900 rounded-2xl shadow-xl border border-slate-200 dark:border-slate-800 z-40 py-2">
                  <div className="px-4 py-2 border-b border-slate-100 dark:border-slate-800">
                    <div className="text-xs font-bold text-slate-900 dark:text-slate-100 truncate">{user?.full_name}</div>
                    <div className="text-[11px] text-slate-500 dark:text-slate-400 truncate">{user?.email}</div>
                  </div>
                  <div className="px-3.5 py-2.5 border-b border-slate-100 dark:border-slate-800 space-y-1.5">
                    <div className="text-[11px] font-semibold uppercase tracking-wider text-slate-400 dark:text-slate-500">
                      Theme Preference
                    </div>
                    <ThemeSwitcher variant="segmented" />
                  </div>
                  {role === 'ADMIN' && (
                    <button
                      type="button"
                      onClick={() => {
                        setProfileOpen(false);
                        navigate('/company-settings');
                      }}
                      className="w-full px-4 py-2 text-left text-xs font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 flex items-center gap-2"
                    >
                      <Settings className="w-3.5 h-3.5 text-slate-400 dark:text-slate-500" /> Company Settings
                    </button>
                  )}
                  <button
                    type="button"
                    onClick={() => {
                      setProfileOpen(false);
                      setPwdOpen(true);
                    }}
                    className="w-full px-4 py-2 text-left text-xs font-medium text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 flex items-center gap-2"
                  >
                    <KeyRound className="w-3.5 h-3.5 text-slate-400 dark:text-slate-500" /> Change Password
                  </button>
                  <button
                    type="button"
                    onClick={handleLogout}
                    className="w-full px-4 py-2 text-left text-xs font-semibold text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 flex items-center gap-2"
                  >
                    <LogOut className="w-3.5 h-3.5" /> Sign Out
                  </button>
                </div>
              )}
            </div>
          </div>
        </header>

        <AppHeaderSlotContext.Provider value={headerSlotEl}>
          <main className="flex-1 w-full min-w-0 overflow-x-hidden mdash-canvas">{children}</main>
        </AppHeaderSlotContext.Provider>
      </div>

      <ChangePasswordModal open={pwdOpen} onClose={() => setPwdOpen(false)} />
    </div>
  );
};
