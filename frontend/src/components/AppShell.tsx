import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { NavLink, useLocation, useNavigate } from 'react-router-dom';
import {
  LayoutDashboard,
  Grid,
  Users,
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
  ChevronRight,
  CreditCard,
  FileSpreadsheet,
  PieChart,
  Receipt,
  ShieldCheck,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { useCompanySettings } from '../context/CompanySettingsContext';
import { notificationService } from '../services';
import { formatRoleLabel } from '../types';
import type { NotificationItem } from '../types';
import { ChangePasswordModal } from './ChangePasswordModal';
import { ThemeSwitcher } from './ThemeSwitcher';

const AppHeaderSlotContext = createContext<HTMLElement | null>(null);

const NOTIF_PAGE_SIZE = 50;

const inferDestinationLabel = (target: string): string => {
  const qIdx = target.indexOf('?');
  const path = (qIdx >= 0 ? target.slice(0, qIdx) : target).toLowerCase();
  const params = qIdx >= 0 ? new URLSearchParams(target.slice(qIdx + 1)) : new URLSearchParams();
  if (path === '/erp') {
    const view = (params.get('view') || '').toLowerCase();
    if (view === 'sales_orders' || view === 'new_sales_order') return 'Sales Orders';
    if (view === 'invoices' || view === 'edit_invoice') return 'Invoices';
    if (view === 'quotes' || view === 'new_quote') return 'Quotes';
    if (view === 'purchase_orders' || view === 'new_purchase_order') return 'Purchase Orders';
    return 'Operations Hub';
  }
  if (path === '/credit-memos') return 'Credit Memos';
  if (path === '/trackers') {
    const tab = (params.get('tab') || '').toLowerCase();
    if (tab === 'process') return 'Payments Tracker';
    if (tab === 'cards' || tab === 'vault') return 'Credit Cards';
    if (tab === 'transactions') return 'Transactions';
    return 'Process Tracker';
  }
  if (path === '/aging') return 'Aging Report';
  if (path === '/customers') return 'Customers';
  if (path === '/logs') return 'System Logs';
  if (path === '/payments') return 'Credit Cards';
  return 'Open';
};

const resolveNotificationTarget = (n: NotificationItem): { to: string; label: string } => {
  const rawLink = (n.link || '').trim();
  const type = (n.type || '').toLowerCase();
  const haystack = `${n.title || ''} ${n.message || ''}`;
  let resolved = '';

  if (rawLink && rawLink.startsWith('/') && !rawLink.startsWith('//')) {
    const qIdx = rawLink.indexOf('?');
    const pathPart = (qIdx >= 0 ? rawLink.slice(0, qIdx) : rawLink).toLowerCase();
    const queryPart = qIdx >= 0 ? rawLink.slice(qIdx) : '';

    if (pathPart.startsWith('/access/')) {
      if (pathPart.includes('aging_report')) resolved = `/aging${queryPart}`;
      else if (pathPart.includes('credit_memo')) resolved = `/credit-memos${queryPart}`;
      else if (pathPart.includes('mgp_maintracker') || pathPart.includes('tracker')) resolved = `/trackers${queryPart}`;
      else if (pathPart.includes('customer')) resolved = `/customers${queryPart}`;
      else resolved = '/dashboard';
    } else {
      resolved = rawLink;
    }
  } else {
    if (
      type === 'security_alert' ||
      /security|otp|password reset/i.test(haystack)
    ) {
      const cat = /\b(failed|lockout|locked out|error|incorrect|unauthorized)\b/i.test(haystack)
        ? 'failed'
        : 'security';
      resolved = `/logs?source=activity&category=${cat}`;
    } else if (type.includes('sales_order') || type.startsWith('so_')) {
      resolved = '/erp?view=sales_orders';
    } else if (type.includes('invoice')) {
      resolved = '/erp?view=invoices';
    } else if (type.includes('credit_memo')) {
      resolved = '/credit-memos';
    } else if (type.includes('aging')) {
      resolved = '/aging';
    } else if (type.includes('payment') || type.includes('tracker')) {
      resolved = '/trackers?tab=process';
    } else if (type.includes('customer')) {
      resolved = '/customers';
    } else {
      resolved = '/dashboard';
    }
  }

  return {
    to: resolved,
    label: inferDestinationLabel(resolved),
  };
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
  const [totalNotif, setTotalNotif] = useState(0);
  const [hasMoreNotif, setHasMoreNotif] = useState(false);
  const [loadingMoreNotif, setLoadingMoreNotif] = useState(false);
  const notifLimitRef = useRef(NOTIF_PAGE_SIZE);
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

  const isTrackersRoute = location.pathname.startsWith('/trackers');
  const currentTrackerTab = isTrackersRoute
    ? (new URLSearchParams(location.search).get('tab') || 'orders').toLowerCase()
    : '';
  const isTrackerPaymentsActive = isTrackersRoute && currentTrackerTab === 'process';
  const isTrackerCardsActive = isTrackersRoute && (currentTrackerTab === 'cards' || currentTrackerTab === 'vault');
  const isTrackerTxActive = isTrackersRoute && currentTrackerTab === 'transactions';
  const [trackersOpen, setTrackersOpen] = useState(() => isTrackersRoute);

  useEffect(() => {
    if (isTrackersRoute) {
      setTrackersOpen(true);
    }
  }, [isTrackersRoute, currentTrackerTab]);

  const loadBadges = useCallback(async () => {
    try {
      const nRes = await notificationService.list(notifLimitRef.current, 0);
      if (nRes?.success) {
        setUnreadNotif(nRes.unread_count || 0);
        if (typeof nRes.total_count === 'number') setTotalNotif(nRes.total_count);
        setHasMoreNotif(Boolean(nRes.has_more));
        if (nRes.notifications) setNotifications(nRes.notifications);
      }
    } catch {
      // ignore transient poll failures
    }
  }, []);

  const loadMoreNotifications = useCallback(async () => {
    if (loadingMoreNotif) return;
    setLoadingMoreNotif(true);
    try {
      const offset = notifications.length;
      const nRes = await notificationService.list(NOTIF_PAGE_SIZE, offset);
      if (nRes?.success) {
        setUnreadNotif(nRes.unread_count || 0);
        if (typeof nRes.total_count === 'number') setTotalNotif(nRes.total_count);
        setHasMoreNotif(Boolean(nRes.has_more));
        if (nRes.notifications && nRes.notifications.length > 0) {
          setNotifications((prev) => {
            const seen = new Set(prev.map((x) => x.notif_id));
            const merged = [...prev];
            for (const item of nRes.notifications!) {
              if (!seen.has(item.notif_id)) {
                seen.add(item.notif_id);
                merged.push(item);
              }
            }
            notifLimitRef.current = Math.min(200, Math.max(NOTIF_PAGE_SIZE, merged.length));
            return merged;
          });
        }
      }
    } catch {
      // ignore transient errors
    } finally {
      setLoadingMoreNotif(false);
    }
  }, [loadingMoreNotif, notifications.length]);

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
      void loadBadges();
    } catch {
      // ignore
    }
  };

  const handleNotificationClick = (n: NotificationItem) => {
    const target = resolveNotificationTarget(n);
    if (!n.is_read) {
      setNotifications((prev) =>
        prev.map((item) => (item.notif_id === n.notif_id ? { ...item, is_read: 1 } : item))
      );
      setUnreadNotif((prev) => Math.max(0, prev - 1));
      void markNotifRead(n.notif_id);
    }
    setNotifOpen(false);
    navigate(target.to, {
      state: {
        notifTrigger: Date.now(),
        notifId: n.notif_id,
      },
    });
  };

  const handleLogout = async () => {
    await logout();
    navigate('/login');
  };

  const navItems = [
    { to: '/dashboard', label: 'Dashboard', icon: LayoutDashboard, show: true },
    { to: '/erp', label: 'Operations Hub', icon: Grid, show: true },
    { to: '/products', label: 'Products', icon: Tag, show: true },
    { to: '/customers', label: 'Customers', icon: Users, show: true },
    { to: '/trackers', label: 'Process Tracker', icon: ClipboardList, show: true },
    { to: '/aging', label: 'Aging Report', icon: BarChart3, show: role === 'ADMIN' || role === 'ACCOUNTING' },
    { to: '/credit-memos', label: 'Credit Memos', icon: FileMinus, show: role !== 'EMPLOYEE' },
    { to: '/training', label: 'Training', icon: GraduationCap, show: true },
    { to: '/logs', label: 'System Logs', icon: ScrollText, show: true },
    { to: '/users', label: 'Manage Users', icon: UserCog, show: role === 'ADMIN' },
    { to: '/recycle-bin', label: 'Recycle Bin', icon: Trash2, show: role === 'ADMIN' },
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

  const canAccessTrackerCards = role === 'ADMIN' || role === 'ACCOUNTING';
  const trackerSubItems = [
    { to: '/trackers?tab=process', label: 'Payments', icon: CreditCard, active: isTrackerPaymentsActive, show: true },
    { to: '/trackers?tab=cards', label: 'Credit Cards', icon: ShieldCheck, active: isTrackerCardsActive, show: canAccessTrackerCards },
    { to: '/trackers?tab=transactions', label: 'Transaction History', icon: Receipt, active: isTrackerTxActive, show: true },
  ].filter((sub) => sub.show);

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
              aria-label={erpOpen ? 'Collapse Operations Hub menu' : 'Expand Operations Hub menu'}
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

    if (item.to === '/trackers') {
      const submenuId = isMobile ? 'trackers-sidebar-submenu-mobile' : 'trackers-sidebar-submenu-desktop';
      const isOnOrdersOverview = isTrackersRoute && !isTrackerPaymentsActive && !isTrackerCardsActive && !isTrackerTxActive;
      return (
        <div key={item.to}>
          <div className={`${linkClass({ isActive: isTrackersRoute })} justify-between gap-2 !pr-2`}>
            <button
              type="button"
              onClick={() => {
                if (!isOnOrdersOverview) {
                  setTrackersOpen(true);
                  navigate('/trackers?tab=orders');
                  if (isMobile) setMobileOpen(false);
                } else {
                  setTrackersOpen((v) => !v);
                }
              }}
              aria-expanded={trackersOpen}
              aria-controls={submenuId}
              className="flex items-center gap-3 flex-1 min-w-0 text-left cursor-pointer"
            >
              <Icon className={iconClass} />
              <span className="flex-1 truncate">{item.label}</span>
            </button>
            <button
              type="button"
              onClick={() => setTrackersOpen((v) => !v)}
              aria-expanded={trackersOpen}
              aria-controls={submenuId}
              aria-label={trackersOpen ? 'Collapse Process Tracker menu' : 'Expand Process Tracker menu'}
              className={`p-1 rounded-md transition-colors cursor-pointer ${isTrackersRoute
                ? 'text-white/80 hover:text-white hover:bg-white/15'
                : 'text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 hover:bg-slate-200/60 dark:hover:bg-slate-700/60'
              }`}
            >
              <ChevronDown
                className={`w-4 h-4 transition-transform duration-200 ${trackersOpen ? 'rotate-180' : ''}`}
              />
            </button>
          </div>
          {trackersOpen && (
            <div
              id={submenuId}
              className="mt-1 ml-6 pl-3 border-l border-slate-200 dark:border-slate-700/80 space-y-0.5"
            >
              {trackerSubItems.map((sub) => {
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
                const img = e.currentTarget;
                if (img.getAttribute('src') === '/pics/mgp-clear.png') return;
                img.src = '/pics/mgp-clear.png';
              }}
              className="w-10 h-10 rounded-xl object-contain bg-gradient-to-br from-slate-100 to-slate-200 dark:from-slate-800 dark:to-slate-700 p-1.5 shadow-sm"
            />
            <div className="absolute -bottom-0.5 -right-0.5 w-3 h-3 bg-brand-500 rounded-full border-2 border-white dark:border-slate-900" />
          </div>
          <div className="min-w-0">
            <div className="text-sm font-bold text-slate-900 dark:text-slate-100 truncate tracking-tight" title={settings.website_name}>
              {settings.website_name || 'MDash & Operations Hub'}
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
                      const img = e.currentTarget;
                      if (img.getAttribute('src') === '/pics/mgp-clear.png') return;
                      img.src = '/pics/mgp-clear.png';
                    }}
                    className="w-9 h-9 rounded-xl object-contain bg-gradient-to-br from-slate-100 to-slate-200 dark:from-slate-800 dark:to-slate-700 p-1.5 shadow-sm"
                  />
                  <div className="absolute -bottom-0.5 -right-0.5 w-2.5 h-2.5 bg-brand-500 rounded-full border-2 border-white dark:border-slate-900" />
                </div>
                <div className="min-w-0">
                  <div className="text-sm font-bold text-slate-900 dark:text-slate-100 truncate tracking-tight">
                    {settings.website_name || 'MDash & Operations Hub'}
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
                  setNotifOpen((v) => {
                    const next = !v;
                    if (next) void loadBadges();
                    return next;
                  });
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
                <div className="fixed inset-x-3 top-16 sm:inset-auto sm:absolute sm:right-0 sm:top-full sm:mt-2 sm:w-[28rem] max-w-[calc(100vw-1.5rem)] bg-white dark:bg-slate-900 rounded-2xl shadow-xl border border-slate-200 dark:border-slate-800 z-40 overflow-hidden">
                  <div className="px-4 py-3 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between gap-2">
                    <div className="flex items-center gap-2 min-w-0">
                      <span className="text-sm font-bold text-slate-900 dark:text-slate-100">Notifications</span>
                      {totalNotif > 0 && (
                        <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300">
                          {notifications.length < totalNotif
                            ? `${notifications.length} of ${totalNotif}`
                            : totalNotif}
                        </span>
                      )}
                    </div>
                    {unreadNotif > 0 && (
                      <button
                        type="button"
                        onClick={() => {
                          setNotifications((prev) => prev.map((item) => ({ ...item, is_read: 1 })));
                          setUnreadNotif(0);
                          void markNotifRead();
                        }}
                        className="text-xs font-semibold text-brand-600 dark:text-brand-400 hover:underline shrink-0"
                      >
                        Mark all read
                      </button>
                    )}
                  </div>
                  <div className="max-h-[min(34rem,72vh)] overflow-y-auto divide-y divide-slate-100 dark:divide-slate-800 erp-scroll-thin">
                    {notifications.length === 0 ? (
                      <div className="p-5 text-center text-xs text-slate-500 dark:text-slate-400">No recent notifications.</div>
                    ) : (
                      notifications.map((n) => {
                        const target = resolveNotificationTarget(n);
                        return (
                          <button
                            key={n.notif_id}
                            type="button"
                            onClick={() => handleNotificationClick(n)}
                            className={`w-full text-left p-3 text-xs cursor-pointer transition-colors hover:bg-slate-50 dark:hover:bg-slate-800/70 flex items-start justify-between gap-2.5 ${n.is_read ? 'opacity-75' : 'bg-blue-50/50 dark:bg-brand-950/40'
                              }`}
                          >
                            <div className="min-w-0 flex-1">
                              <div className="flex items-center gap-1.5">
                                {!n.is_read && (
                                  <span className="w-2 h-2 rounded-full bg-brand-600 dark:bg-brand-400 shrink-0" aria-hidden="true" />
                                )}
                                <span className="font-semibold text-slate-800 dark:text-slate-100 truncate">
                                  {n.title}
                                </span>
                              </div>
                              <div className="text-slate-600 dark:text-slate-300 mt-0.5 leading-relaxed">
                                {n.message}
                              </div>
                              <div className="flex items-center justify-between gap-2 mt-1.5">
                                <span className="text-[11px] text-slate-400 dark:text-slate-500">
                                  {n.formatted_us_time || n.date}
                                </span>
                                <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-md text-[10px] font-semibold bg-brand-50 dark:bg-brand-950/60 text-brand-700 dark:text-brand-300 border border-brand-200/70 dark:border-brand-800/50">
                                  <span>{target.label}</span>
                                  <ChevronRight className="w-3 h-3" aria-hidden="true" />
                                </span>
                              </div>
                            </div>
                          </button>
                        );
                      })
                    )}
                    {hasMoreNotif && (
                      <div className="p-2.5 bg-slate-50/70 dark:bg-slate-900/70 text-center">
                        <button
                          type="button"
                          disabled={loadingMoreNotif}
                          onClick={() => void loadMoreNotifications()}
                          className="w-full py-1.5 px-3 rounded-lg text-xs font-semibold text-brand-600 dark:text-brand-400 hover:bg-brand-50 dark:hover:bg-brand-950/50 transition-colors disabled:opacity-50"
                        >
                          {loadingMoreNotif
                            ? 'Loading older notifications...'
                            : `Show more history (${Math.max(0, totalNotif - notifications.length)} more)`}
                        </button>
                      </div>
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
