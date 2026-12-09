import React from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { AuthProvider, useAuth } from './context/AuthContext';
import { ThemeProvider } from './context/ThemeContext';
import { ToastProvider } from './context/ToastContext';
import { AppShell } from './components';
import {
  AgingReportPage,
  ChatPage,
  CreditMemosPage,
  CustomersPage,
  DashboardPage,
  JunkFilesPage,
  LoginPage,
  LogsPage,
  OneUpErpPage,
  PaymentsPage,
  TrackersPage,
  TrainingPage,
  UsersPage,
} from './features';
import type { UserRole } from './types';

const Guard: React.FC<{ roles?: UserRole[]; children: React.ReactNode }> = ({ roles, children }) => {
  const { authenticated, loading, user } = useAuth();

  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-slate-50 dark:bg-slate-950 text-sm text-slate-500 dark:text-slate-400 font-medium">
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
<<<<<<< HEAD
    <ToastProvider>
      <AuthProvider>
        <BrowserRouter>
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
=======
    <ThemeProvider>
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
    </ThemeProvider>
>>>>>>> 7c144f78e6f89137ececea27b9e38a550ad3f00e
  );
};

export default App;
