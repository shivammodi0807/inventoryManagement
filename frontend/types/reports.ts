export interface AuditLogReportItem {
  id: number;
  created_at: string;
  product_name: string;
  change_type: string;
  quantity_change: number;
  new_stock: number;
  reason: string | null;
  user_name: string;
}

export interface AuditLogsResponse {
  data: AuditLogReportItem[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface InventoryValuationReport {
  totals: {
    stock: number;
    cost_value: number;
    retail_value: number;
    potential_profit: number;
  };
  breakdown: {
    category_id?: number | null;
    category_name: string | null;
    total_stock: number;
    total_cost_value: number;
    total_retail_value: number;
  }[];
}

export interface LowStockReportItem {
  id: number;
  sku: string;
  name: string;
  total_stock: number;
  reorder_point: number;
  reorder_quantity: number;
  preferred_supplier?: string | null;
  status?: "out_of_stock" | "critical" | "warning" | "low";
  days_remaining?: number;
}

export interface InventoryForecastItem {
  id: number;
  sku: string;
  name: string;
  current_stock: number;
  ai_safety_stock: number | null;
  /** Inputs of the safety stock formula Z × √(LT × σd² + d² × σLT²). */
  safety_stock_inputs: {
    avg_daily_demand: number;
    demand_std_dev: number;
    lead_time_days: number;
    lead_time_std_dev_days: number;
  };
  ai_predicted_demand_30d: number;
  /** Which calculation produced the demand numbers for this product. */
  forecast_method: 'ai_model' | 'sales_average';
  /** Expected units sold in the next 30 days, from whichever method was used. */
  predicted_demand_30d: number;
  days_remaining: number;
  daily_velocity: number;
  estimated_stock_out: string;
  status: 'critical' | 'warning' | 'low' | 'out_of_stock' | 'healthy';
  chart_data: {
    date: string;
    demand: number;
    upper: number;
    lower: number;
  }[];
}

export interface SalesPerformanceReport {
  summary: {
    total_revenue: number;
    total_orders: number;
    avg_order_value: number;
  };
  daily_sales: {
    date: string;
    revenue: number;
  }[];
  top_products: {
    sku: string;
    name: string;
    units_sold: number;
    total_revenue: number | string;
  }[];
}

export interface SupplierPerformanceItem {
  id: number | string;
  name: string;
  total_orders: number;
  // null when the supplier has no received orders yet ("no_data")
  on_time_rate: number | null;
  fulfillment_rate: number | null;
  avg_lead_time: number | null;
  rating: number | null;
  status: string;
}

export interface SupplierPerformanceSummary {
  avg_reliability: number;
  fulfillment_rate: number;
  avg_lead_time: number;
  total_vendors: number;
}

export interface TopPerformerSupplier {
  id: number | string;
  name: string;
  rating: number;
}

export interface SupplierPerformanceReport {
  suppliers: SupplierPerformanceItem[];
  summary: SupplierPerformanceSummary;
  top_performers: TopPerformerSupplier[];
}
