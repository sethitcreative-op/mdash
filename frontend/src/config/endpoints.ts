export const API_ENDPOINTS = {
  auth: {
    login: '/api/login.php',
    session: '/api/session.php',
    logout: '/api/session.php?action=logout',
    changePassword: '/table_settings/change_user_password.php',
  },
  dashboard: {
    base: '/api/dashboard.php',
    updateGoal: '/api/dashboard.php?action=update_goal',
    roleAccess: '/api/role_access.php',
  },
  customers: {
    base: '/api/customers.php',
  },
  payments: {
    list: '/api/payments.php',
    reveal: '/table_settings/check_password.php',
    notes: '/table_settings/fetch_payment_notes.php',
    addNote: '/table_settings/add_payment_note.php',
    add: '/table_settings/add_payment.php',
    update: '/table_settings/update_payment.php',
    delete: '/table_settings/delete_payment.php',
    bulkPasswordReset: '/table_settings/set_all_passwords.php',
  },
  trackers: {
    list: '/api/trackers.php',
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
    adminOps: '/api/admin_ops.php',
    upload: '/table_settings/upload_credit_memo.php',
    delete: '/table_settings/delete_credit_memo_row.php',
  },
  chat: {
    roster: '/table_settings/get_users_unread_chat.php',
    unreadCount: '/table_settings/get_unread_count.php',
    messages: '/table_settings/fetch_convo.php',
    markRead: '/table_settings/mark_as_read.php',
    send: '/table_settings/send_message.php',
  },
  notifications: {
    list: '/table_settings/get_notifications.php',
    markRead: '/table_settings/mark_notification_read.php',
  },
  logs: {
    base: '/table_settings/get_log_entries.php',
  },
  adminOps: {
    base: '/api/admin_ops.php',
    addUser: '/table_settings/add_user.php',
    updateUser: '/table_settings/update_user_info.php',
  },
  erp: {
    api: '/table_settings/erp_api.php',
    commandSearch: '/table_settings/erp_command_search.php',
    pdf: '/table_settings/erp_so_pdf.php',
  },
} as const;
