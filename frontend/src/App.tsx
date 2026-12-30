import React, { Suspense, lazy } from 'react';
import { BrowserRouter, Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { AuthProvider, useAuth } from './context/AuthContext';
import { CompanySettingsProvider, useCompanySettings } from './context/CompanySettingsContext';
import { ThemeProvider } from './context/ThemeContext';
import { ToastProvider } from './context/ToastContext';
import { VaultRevealProvider } from './context/VaultRevealContext';
import { AppShell } from './components';
import { LoginPage } from './features/auth/LoginPage';
import type { UserRole } from './types';

const DashboardPage = lazy(() => import('./features/dashboard/DashboardPage').then((m) => ({ default: m.DashboardPage })));
const OneUpErpPage = lazy(() => import('./features/erp/OneUpErpPage').then((m) => ({ default: m.OneUpErpPage })));
const ProductsPage = lazy(() => import('./features/products/ProductsPage').then((m) => ({ default: m.ProductsPage })));
const CustomersPage = lazy(() => import('./features/customers/CustomersPage').then((m) => ({ default: m.CustomersPage })));
const CustomerPaymentPage = lazy(() => import('./features/payments/CustomerPaymentPage').then((m) => ({ default: m.CustomerPaymentPage })));
const PaymentVaultPage = lazy(() => import('./features/payments/PaymentVaultPage').then((m) => ({ default: m.PaymentVaultPage })));
const TrackersPage = lazy(() => import('./features/trackers/TrackersPage').then((m) => ({ default: m.TrackersPage })));
const AgingReportPage = lazy(() => import('./features/aging/AgingReportPage').then((m) => ({ default: m.AgingReportPage })));
const CreditMemosPage = lazy(() => import('./features/credit-memos/CreditMemosPage').then((m) => ({ default: m.CreditMemosPage })));
const LogsPage = lazy(() => import('./features/logs/LogsPage').then((m) => ({ default: m.LogsPage })));
const TrainingPage = lazy(() => import('./features/training/TrainingPage').then((m) => ({ default: m.TrainingPage })));
const UsersPage = lazy(() => import('./features/users/UsersPage').then((m) => ({ default: m.UsersPage })));
const RecycleBinPage = lazy(() => import('./features/recycle-bin/RecycleBinPage').then((m) => ({ default: m.RecycleBinPage })));
const CompanySettingsPage = lazy(() => import('./features/settings/CompanySettingsPage').then((m) => ({ default: m.CompanySettingsPage })));
const NotFoundPage = lazy(() => import('./features/erp/NotFoundPage').then((m) => ({ default: m.NotFoundPage })));

const RouteFallback: React.FC = () => (
  <div className="min-h-[60vh] flex items-center justify-center text-sm text-slate-500 dark:text-slate-400 font-medium">
    Loading page...
  </div>
);

const LegacyPaymentsRedirect: React.FC = () => {
  const location = useLocation();
  const params = new URLSearchParams(location.search);
  params.set('tab', 'cards');
  return <Navigate to={`/trackers?${params.toString()}`} replace />;
};

const Guard: React.FC<{ roles?: UserRole[]; children: React.ReactNode }> = ({ roles, children }) => {
  const { authenticated, loading, user } = useAuth();
  const { settings } = useCompanySettings();

  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-slate-50 dark:bg-slate-950 text-sm text-slate-500 dark:text-slate-400 font-medium">
        Loading {settings.website_name || 'MDash'} session...
      </div>
    );
  }
  if (!authenticated || !user) {
    return <Navigate to="/login" replace />;
  }
  if (roles && !roles.includes(user.role)) {
    return <Navigate to="/dashboard" replace />;
  }
  return <AppShell>{children}</AppShell>;
};

export const App: React.FC = () => {
  return (
    <ThemeProvider>
      <ToastProvider>
        <AuthProvider>
          <VaultRevealProvider>
            <CompanySettingsProvider>
              <BrowserRouter>
              <Suspense fallback={<RouteFallback />}>
              <Routes>
                <Route path="/" element={<Navigate to="/dashboard" replace />} />
                <Route path="/login" element={<LoginPage />} />
                <Route path="/dashboard" element={<Guard><DashboardPage /></Guard>} />
                <Route path="/erp" element={<Guard><OneUpErpPage /></Guard>} />
                <Route path="/products" element={<Guard><ProductsPage /></Guard>} />
                <Route path="/customers" element={<Guard><CustomersPage /></Guard>} />
                <Route path="/payments" element={<Guard roles={['ADMIN', 'ACCOUNTING']}><LegacyPaymentsRedirect /></Guard>} />
                <Route path="/payments/customer/:customerId" element={<Guard roles={['ADMIN', 'ACCOUNTING']}><CustomerPaymentPage /></Guard>} />
                <Route path="/payments/vault/:payId" element={<Guard roles={['ADMIN', 'ACCOUNTING']}><PaymentVaultPage /></Guard>} />
                <Route path="/trackers" element={<Guard><TrackersPage /></Guard>} />
                <Route path="/aging" element={<Guard roles={['ADMIN', 'ACCOUNTING']}><AgingReportPage /></Guard>} />
                <Route path="/credit-memos" element={<Guard roles={['ADMIN', 'ACCOUNTING', 'ADMIN_SALES']}><CreditMemosPage /></Guard>} />
                <Route path="/logs" element={<Guard><LogsPage /></Guard>} />
                <Route path="/training" element={<Guard><TrainingPage /></Guard>} />
                <Route path="/users" element={<Guard roles={['ADMIN']}><UsersPage /></Guard>} />
                <Route path="/recycle-bin" element={<Guard roles={['ADMIN']}><RecycleBinPage /></Guard>} />
                <Route path="/junk-files" element={<Navigate to="/recycle-bin" replace />} />
                <Route path="/company-settings" element={<Guard roles={['ADMIN']}><CompanySettingsPage /></Guard>} />
                <Route path="*" element={<Guard><NotFoundPage /></Guard>} />
              </Routes>
              </Suspense>
              </BrowserRouter>
            </CompanySettingsProvider>
          </VaultRevealProvider>
        </AuthProvider>
      </ToastProvider>
    </ThemeProvider>
  );
};

export default App;
