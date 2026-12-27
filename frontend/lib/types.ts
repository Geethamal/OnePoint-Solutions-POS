export type Role = "admin" | "cashier";

export interface User {
  id: number;
  username: string;
  full_name: string;
  role: Role;
}

export interface Prices {
  print: {
    paper: Record<"A4" | "A3" | "A5" | "Legal", number>;
    rates: Record<"bw_single" | "bw_double" | "colour_single" | "colour_double", number>;
  };
  card: Record<"base" | "double_side" | "full_colour" | "half_colour" | "lam_matt" | "lam_transparent" | "corner_cut", number>;
  lamination: Record<"A3" | "A4" | "4R" | "ID", number>;
  leaflet: Record<"A5" | "A4", Record<"bw_single" | "bw_double" | "colour_single" | "colour_double", number>>;
}

export interface Shop {
  name: string;
  tagline: string;
  address: string;
  phone: string;
  email: string;
  social: string;
  bank_details: string;
  invoice_footer: string;
  /** Printed on quotations only, e.g. the advance payment terms. */
  quotation_message: string;
}

export interface Settings {
  prices: Prices;
  prices_are_examples: boolean;
  shop: Shop;
  custom_categories: string[];
  sequences: { invoice: number; quotation: number } | null;
}

/** A line as the cashier builds it (sent to the server, which prices it). */
export type LineInput =
  | { kind: "print"; service: "photocopy" | "printout"; size: string; sides: "single" | "double"; colour: "bw" | "colour"; quantity: number }
  | { kind: "card"; sides: "single" | "double"; colour: "full" | "half"; lamination: "none" | "matt" | "transparent"; corner_cut: boolean; quantity: number }
  | { kind: "lamination"; size: string; quantity: number }
  | { kind: "leaflet"; size: "A5" | "A4" | "Custom"; custom_size?: string; unit_price_cents?: number; price_by?: "unit" | "total"; total_cents?: number; show_unit_price?: boolean; sides: "single" | "double"; colour: "bw" | "colour"; quantity: number }
  | { kind: "item"; stock_item_id: number; quantity: number }
  /** A line already on the quotation being edited: kept at its quoted price (only the quantity can change). */
  | { kind: "keep"; line_id: number; quantity: number }
  | { kind: "custom"; description: string; category: string; unit_price_cents?: number; price_by?: "unit" | "total"; total_cents?: number; show_unit_price?: boolean; quantity: number };

export interface PricedLine {
  kind: LineInput["kind"];
  category: string;
  description: string;
  quantity: number;
  unit_price_cents: number;
  /** "total" = staff typed the line total; the unit price is worked out from it. */
  price_by: "unit" | "total";
  /** false = print "-" instead of the unit price. */
  show_unit_price: boolean;
  line_total_cents: number;
  stock_item_id: number | null;
}

export interface Preview {
  lines: PricedLine[];
  subtotal_cents: number;
  discount_cents: number;
  total_cents: number;
}

export type DocType = "invoice" | "quotation";
export type DocStatus = "paid" | "unpaid" | "void" | "open" | "converted";

export interface DocSummary {
  id: number;
  number: string;
  status: DocStatus;
  customer_name: string | null;
  customer_phone: string | null;
  total_cents: number;
  paid_cents: number;
  valid_until: string | null;
  created_at: string;
  /** Set when an admin entered an old paper/PDF bill afterwards; created_at is then the bill's own date. */
  entered_at: string | null;
  created_by_name: string;
}

export interface DocLine extends PricedLine {
  id: number;
  line_no: number;
}

export interface Doc extends DocSummary {
  type: DocType;
  customer_address: string | null;
  customer_id: number | null;
  notes: string | null;
  subtotal_cents: number;
  discount_cents: number;
  tendered_cents: number;
  change_cents: number;
  balance_cents: number;
  void_reason: string | null;
  voided_by_name: string | null;
  voided_at: string | null;
  quotation_id: number | null;
  quotation_number: string | null;
  invoice_id: number | null;
  invoice_number: string | null;
  lines: DocLine[];
  payments: {
    id: number;
    amount_cents: number;
    method: string;
    created_at: string;
    user_name: string;
    /** Set when an admin undid this payment (it then no longer counts). */
    undone_at: string | null;
    undo_reason: string | null;
    undone_by_name: string | null;
  }[];
  change_due_cents?: number;
}

export interface StockItem {
  id: number;
  sku: string | null;
  name: string;
  category: string;
  unit: string;
  cost_cents: number;
  price_cents: number;
  quantity: number;
  low_stock_level: number;
  is_active: boolean;
  is_low: boolean;
}

/** A saved customer as seen while making a bill. spent_cents is only sent to admins. */
export interface TillCustomer {
  id: number;
  name: string | null;
  phone: string;
  address: string | null;
  notes: string | null;
  orders: number;
  unpaid_cents: number;
  last_order: string | null;
  spent_cents?: number;
}

/** A row on the Customers tab (admin). */
export interface CustomerRow {
  id: number;
  name: string | null;
  phone: string;
  address: string | null;
  orders: number;
  spent_cents: number;
  unpaid_cents: number;
  last_order: string | null;
}

/** One customer's page (admin). */
export interface CustomerDetail {
  id: number;
  name: string | null;
  phone: string;
  address: string | null;
  notes: string | null;
  created_at: string;
  created_by_name: string;
  updated_at: string | null;
  totals: {
    orders: number;
    spent_cents: number;
    unpaid_cents: number;
    average_cents: number;
    quotations: number;
    quotations_converted: number;
    first_order: string | null;
    last_order: string | null;
  };
  documents: {
    id: number;
    type: DocType;
    number: string;
    status: DocStatus;
    total_cents: number;
    paid_cents: number;
    created_at: string;
    entered_at: string | null;
  }[];
}
