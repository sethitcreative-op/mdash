export const API_ENDPOINTS = {
  auth: {
    login: '/api/login',
    session: '/api/session',
    logout: '/api/session?action=logout',
    changePassword: '/table_settings/change_user_password.php',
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
    reveal: '/table_settings/check_password.php',
    notes: '/table_settings/fetch_payment_notes.php',
    addNote: '/table_settings/add_payment_note.php',
    add: '/table_settings/add_payment.php',
    update: '/table_settings/update_payment.php',
    delete: '/table_settings/delete_payment.php',
    bulkPasswordReset: '/table_settings/set_all_passwords.php',
    chargeHistory: '/table_settings/fetch_charge_history.php',
  },
  trackers: {
    list: '/api/trackers',
    updateMain: '/table_settings/update_tracker.php',
    deleteMain: '/table_settings/delete_tracker.php',
    processTracker: '/table_settings/fetch_process_tracker.php',
    addTransaction: '/table_settings/add_transaction.php',
    exportSalesOrdersCsv: '/table_settings/download_sales_orders_csv.php',
  },
  aging: {
    base: '/table_settings/fetch_aging_report.php',
  },
  creditMemos: {
    adminOps: '/api/admin_ops',
    upload: '/table_settings/upload_credit_memo.php',
    update: '/table_settings/update_credit_memo_row.php',
    uploadIr: '/table_settings/upload_incident_report.php',
    delete: '/table_settings/delete_credit_memo_row.php',
  },
  notifications: {
    list: '/table_settings/get_notifications.php',
    markRead: '/table_settings/mark_notification_read.php',
  },
  logs: {
    base: '/table_settings/get_log_entries.php',
  },
  adminOps: {
    base: '/api/admin_ops',
    addUser: '/table_settings/add_user.php',
    updateUser: '/table_settings/update_user_info.php',
  },
  erp: {
    api: '/table_settings/erp_api.php',
    commandSearch: '/table_settings/erp_command_search.php',
    pdf: '/table_settings/erp_so_pdf.php',
  },
  companySettings: {
    base: '/api/company_settings',
    logo: '/api/company_settings?action=logo',
  },
} as const;
