export const API_ENDPOINTS = {
  auth: {
    login: '/api/login',
    session: '/api/session',
    logout: '/api/session?action=logout',
    changePassword: '/api/change_password',
  },
  dashboard: {
    base: '/api/dashboard',
    updateGoal: '/api/dashboard?action=update_goal',
    roleAccess: '/api/role_access',
  },
  customers: {
    base: '/api/customers',
  },
  payments: {
    list: '/api/payments',
    reveal: '/api/payments?action=reveal',
    notes: '/api/payments?action=notes',
    addNote: '/api/payments?action=add_note',
    add: '/api/payments?action=add',
    update: '/api/payments?action=update',
    delete: '/api/payments?action=delete',
    bulkPasswordReset: '/api/payments?action=bulk_password_reset',
    chargeHistory: '/api/payments?action=charge_history',
  },
  trackers: {
    list: '/api/trackers',
    updateMain: '/api/trackers?action=main_save',
    deleteMain: '/api/trackers?action=main_delete',
    processTracker: '/api/trackers?action=process_mutate',
    addTransaction: '/api/trackers?action=add_transaction',
    sendPaidEmail: '/api/trackers?action=send_paid_email',
    exportSalesOrdersCsv: '/api/trackers?action=export_csv&tab=sales_orders',
  },
  aging: {
    base: '/api/aging',
  },
  creditMemos: {
    adminOps: '/api/admin_ops',
    upload: '/api/credit_memos?action=upload',
    update: '/api/credit_memos?action=update',
    uploadIr: '/api/credit_memos?action=upload_ir',
    delete: '/api/credit_memos?action=delete',
  },
  notifications: {
    list: '/api/notifications',
    markRead: '/api/notifications?action=mark_read',
  },
  logs: {
    base: '/api/logs',
  },
  adminOps: {
    base: '/api/admin_ops',
    addUser: '/api/admin_ops?action=user_add',
    updateUser: '/api/admin_ops?action=user_update',
  },
  erp: {
    api: '/api/erp',
    commandSearch: '/api/erp_command_search',
    pdf: '/api/erp_pdf',
  },
  companySettings: {
    base: '/api/company_settings',
    logo: '/api/company_settings?action=logo',
  },
} as const;
