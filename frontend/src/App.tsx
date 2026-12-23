import React from 'react';
import { BrowserRouter, Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { AuthProvider, useAuth } from './context/AuthContext';
import { CompanySettingsProvider, useCompanySettings } from './context/CompanySettingsContext';
import { ThemeProvider } from './context/ThemeContext';
import { ToastProvider } from './context/ToastContext';
import { VaultRevealProvider } from './context/VaultRevealContext';
import { AppShell } from './components';
import { NotFoundPage } from './features/erp/NotFoundPage';
import {
  AgingReportPage,
  CompanySettingsPage,
  CreditMemosPage,
  CustomersPage,
  DashboardPage,
  JunkFilesPage,
  LoginPage,
  LogsPage,
  OneUpErpPage,
  CustomerPaymentPage,
  PaymentVaultPage,
  ProductsPage,
  TrackersPage,
  TrainingPage,
  UsersPage,
} from './features';
import type { UserRole } from './types';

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
              <Routes>
                <Route path="/login" element={<LoginPage />} />
                <Route path="/dashboard" element={<Guard><DashboardPage /></Guard>} />
                <Route path="/erp" element={<Guard><OneUpErpPage /></Guard>} />
                <Route path="/products" element={<Guard><ProductsPage /></Guard>} />
                <Route path="/customers" element={<Guard><CustomersPage /></Guard>} />
                <Route path="/payments" element={<Guard roles={['ADMIN', 'ACCOUNTING']}><LegacyPaymentsRedirect /></Guard>} />
                <Route path="/payments/customer/:customerId" element={<Guard roles={['ADMIN', 'ACCOUNTING']}><CustomerPaymentPage /></Guard>} />
                <Route path="/payments/vault/:payId" element={<Guard roles={['ADMIN', 'ACCOUNTING']}><PaymentVaultPage /></Guard>} />
                <Route path="/trackers" element={<Guard><TrackersPage /></Guard>} />
                <Route path="/aging" element={<Guard><AgingReportPage /></Guard>} />
                <Route path="/credit-memos" element={<Guard><CreditMemosPage /></Guard>} />
                <Route path="/logs" element={<Guard><LogsPage /></Guard>} />
                <Route path="/training" element={<Guard><TrainingPage /></Guard>} />
                <Route path="/users" element={<Guard roles={['ADMIN']}><UsersPage /></Guard>} />
                <Route path="/junk-files" element={<Guard roles={['ADMIN']}><JunkFilesPage /></Guard>} />
                <Route path="/company-settings" element={<Guard roles={['ADMIN']}><CompanySettingsPage /></Guard>} />
                <Route path="*" element={<Guard><NotFoundPage /></Guard>} />
              </Routes>
              </BrowserRouter>
            </CompanySettingsProvider>
          </VaultRevealProvider>
        </AuthProvider>
      </ToastProvider>
    </ThemeProvider>
  );
};

export default App;
