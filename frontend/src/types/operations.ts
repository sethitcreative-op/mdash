export interface NotificationItem {
  notif_id: number;
  type: string;
  title: string;
  message: string;
  link: string;
  is_read: number;
  date: string;
  created_by?: string;
  formatted_us_time?: string;
}

export interface DashboardData {
  filter_type: string;
  selected_month: string;
  selected_year?: string;
  selected_date?: string;
  available_years?: number[];
  start_date: string;
  end_date: string;
  total_sales: number;
  total_orders: number;
  total_collection: number;
  uncollected_amount: number;
  sales_goal: number;
  goal_remaining: number;
  goal_percent: number;
  collection_percent: number;
  credit_memo_count: number;
  credit_memo_amount: number;
  credit_memo_percent: number;
  pharmacy_cm_breakdown: { name: string; amount: number }[];
  top_pharmacies: { name: string; order_count: number; sales: number }[];
  chart_labels: string[];
  sales_trend: number[];
  orders_trend: number[];
  collection_trend: number[];
  counters: {
    open_invoices: number;
    pending_process: number;
    active_customers: number;
  };
}
