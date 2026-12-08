import React from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { AuthProvider, useAuth } from './context/AuthContext';
import { ToastProvider } from './context/ToastContext';
import { AppShell } from './components/AppShell';
import { LoginPage } from './pages/LoginPage';
import { DashboardPage } from './pages/DashboardPage';
import { OneUpErpPage } from './pages/erp/OneUpErpPage';
import { CustomersPage } from './pages/CustomersPage';
import { PaymentsPage } from './pages/PaymentsPage';
import { TrackersPage } from './pages/TrackersPage';
import { AgingReportPage } from './pages/AgingReportPage';
import { CreditMemosPage } from './pages/CreditMemosPage';
import { ChatPage } from './pages/ChatPage';
import { TrainingPage } from './pages/TrainingPage';
import { LogsPage } from './pages/LogsPage';
import { UsersPage } from './pages/UsersPage';
import { JunkFilesPage } from './pages/JunkFilesPage';
import type { UserRole } from './types';

const Guard: React.FC<{ roles?: UserRole[]; children: React.ReactNode }> = ({ roles, children }) => {
  const { authenticated, loading, user } = useAuth();

  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-slate-50 text-sm text-slate-500 font-medium">
        Loading MDash session...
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
    <ToastProvider>
      <AuthProvider>
        <BrowserRouter basename="/app">
          <Routes>
            <Route path="/login" element={<LoginPage />} />
            <Route path="/dashboard" element={<Guard><DashboardPage /></Guard>} />
            <Route path="/erp" element={<Guard><OneUpErpPage /></Guard>} />
            <Route path="/customers" element={<Guard><CustomersPage /></Guard>} />
            <Route path="/payments" element={<Guard><PaymentsPage /></Guard>} />
            <Route path="/trackers" element={<Guard><TrackersPage /></Guard>} />
            <Route path="/aging" element={<Guard><AgingReportPage /></Guard>} />
            <Route path="/credit-memos" element={<Guard><CreditMemosPage /></Guard>} />
            <Route path="/chat" element={<Guard><ChatPage /></Guard>} />
            <Route path="/logs" element={<Guard><LogsPage /></Guard>} />
            <Route path="/training" element={<Guard roles={['ADMIN', 'EMPLOYEE']}><TrainingPage /></Guard>} />
            <Route path="/users" element={<Guard roles={['ADMIN']}><UsersPage /></Guard>} />
            <Route path="/junk-files" element={<Guard roles={['ADMIN']}><JunkFilesPage /></Guard>} />
            <Route path="*" element={<Navigate to="/dashboard" replace />} />
          </Routes>
        </BrowserRouter>
      </AuthProvider>
    </ToastProvider>
  );
};

export default App;
