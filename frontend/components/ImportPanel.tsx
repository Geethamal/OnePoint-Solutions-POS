"use client";

import { useRef, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { dmy, money, rs } from "@/lib/format";
import { downloadXlsx, readSheet, type SheetData, type TemplateSheet } from "@/lib/sheet";

/** One row of the server's check report. */
interface ReportRow {
  row: number;
  errors: string[];
  warnings: string[];
  // expenses
  data?: { expense_date: string; item: string; category: string; quantity: string; amount_cents: number; payment_method: string | null } | null;
  /** What the sheet says, for rows with errors. */
  typed?: Record<string, string> | null;
  // stock
  action?: "new" | "restock";
  name?: string | null;
  sku?: string | null;
  quantity?: number | null;
  system_name?: string;
  before?: number;
  after?: number;
  unit?: string;
}

interface Report {
  ok: boolean;
  missing_columns: string[];
  column_errors: string[];
  ignored_columns: string[];
  rows: ReportRow[];
  summary: { count?: number; total_cents?: number; from?: string | null; to?: string | null;
             new_items?: number; restocks?: number; units_added?: number; price_changes?: number };
  imported?: number;
}

type Kind = "expenses" | "stock";

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? "" : "s"}`;

const TEMPLATES: Record<Kind, { file: string; sheets: TemplateSheet[] }> = {
  expenses: {
    file: "expenses-template.xlsx",
    sheets: [
      { name: "Expenses", widths: [12, 32, 18, 10, 12, 12, 24, 12],
        rows: [["Date", "Item", "Category", "Quantity", "Unit price", "Amount", "Description", "Paid by"]] },
      { name: "How to fill", widths: [14, 12, 70],
        rows: [
          ["Column", "Required", "What to enter"],
          ["Date", "Yes", "The day it was paid, e.g. 20.09.2026. Not a future date."],
          ["Item", "Yes", "What was bought, e.g. ORG CA 13A Socket Outlet"],
          ["Category", "Yes", "e.g. Electrical, Paint & repairs, Paper & ink, Rent"],
          ["Quantity", "No", "A number like 4 or 1.5. Empty = 1."],
          ["Unit price", "No", "Price for one, e.g. 700"],
          ["Amount", "Yes*", "What was actually paid, e.g. 2580 or 2,580.50. *If empty, it is Quantity x Unit price."],
          ["Description", "No", "Any note, e.g. 1L"],
          ["Paid by", "No", "Cash, Card or Bank (or empty)"],
          [],
          ["Example", "", ""],
          ["Date", "Item", "Category | Quantity | Unit price | Amount | Description | Paid by"],
          ["20.09.2026", "AP Cot", "Paint & repairs | 1 | 700 | 700 | 1L | Cash"],
          [],
          ["Tips", "", "Keep the column names in row 1. Put one expense per row on the first sheet. One file can hold many dates. Up to 500 rows."],
        ] },
    ],
  },
  stock: {
    file: "inventory-template.xlsx",
    sheets: [
      { name: "Inventory", widths: [12, 32, 16, 10, 12, 14, 10, 16],
        rows: [["Code", "Name", "Category", "Unit", "Cost price", "Selling price", "Quantity", "Low stock level"]] },
      { name: "How to fill", widths: [16, 12, 80],
        rows: [
          ["Column", "Required", "What to enter"],
          ["Code", "No", "Your item code (SKU). If it matches an item in the system, stock is added to that item."],
          ["Name", "Yes", "Item name. Without a code, a matching name (capitals and spaces ignored) adds stock to that item."],
          ["Category", "New items", "e.g. Paper, Stationery, Ink"],
          ["Unit", "No", "e.g. pcs, ream, box. Empty = pcs."],
          ["Cost price", "No", "What you pay for one, e.g. 1350"],
          ["Selling price", "New items", "What you sell one for, e.g. 1600"],
          ["Quantity", "Yes", "New item: opening stock. Existing item: how many you received (added to the stock)."],
          ["Low stock level", "No", "Warn when stock falls to this number. Empty = 0."],
          [],
          ["Example", "", ""],
          ["Code", "Name", "Category | Unit | Cost price | Selling price | Quantity | Low stock level"],
          ["A4-80", "A4 Paper Ream 80gsm", "Paper | ream | 1350 | 1600 | 20 | 5"],
          [],
          ["Tips", "", "Existing items keep their prices unless you tick 'Also update prices' when importing. Each item only once per file. Up to 500 rows."],
        ] },
    ],
  },
};

/** "Import from Excel" for Expenses or Inventory: template, choose file, server check, preview, import. Admin only. */
export function ImportPanel({ kind, onClose, onImported }: { kind: Kind; onClose: () => void; onImported: () => void }) {
  const [fileName, setFileName] = useState("");
  const [sheet, setSheet] = useState<SheetData | null>(null);
  const [report, setReport] = useState<Report | null>(null);
  const [updatePrices, setUpdatePrices] = useState(false);
  const [onlyProblems, setOnlyProblems] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [done, setDone] = useState("");
  const input = useRef<HTMLInputElement>(null);
  const endpoint = kind === "expenses" ? "/expenses/import" : "/stock/import";
  const noun = kind === "expenses" ? "expenses" : "items";

  async function check(data: SheetData, name: string, prices: boolean) {
    setBusy(true);
    setError("");
    try {
      setReport(await api.post<Report>(endpoint, { file_name: name, headers: data.headers, rows: data.rows, commit: false, update_prices: prices }));
    } catch (e) {
      setReport(null);
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  }

  async function choose(file: File | undefined) {
    if (!file) return;
    setDone("");
    setReport(null);
    setError("");
    setFileName(file.name);
    try {
      const data = await readSheet(file);
      setSheet(data);
      await check(data, file.name, updatePrices);
    } catch (e) {
      setSheet(null);
      setError(errorMessage(e));
    } finally {
      if (input.current) input.current.value = ""; // allow choosing the same (fixed) file again
    }
  }

  async function runImport() {
    if (!sheet || !report?.ok) return;
    setBusy(true);
    setError("");
    try {
      const r = await api.post<Report>(endpoint, { file_name: fileName, headers: sheet.headers, rows: sheet.rows, commit: true, update_prices: updatePrices });
      setDone(`Imported ${plural(r.imported ?? 0, kind === "expenses" ? "expense" : "item")} from ${fileName}.`);
      setReport(null);
      setSheet(null);
      onImported();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  }

  const errorRows = report?.rows.filter((r) => r.errors.length).length ?? 0;
  const warnRows = report?.rows.filter((r) => !r.errors.length && r.warnings.length).length ?? 0;
  const columnsBad = !!report && (report.missing_columns.length > 0 || report.column_errors.length > 0);
  const shown = (report?.rows ?? []).filter((r) => !onlyProblems || r.errors.length || r.warnings.length);
  const s = report?.summary;

  return (
    <section className="no-print card space-y-4 border-brand">
      <div className="flex flex-wrap items-center gap-3">
        <h2 className="font-display text-lg font-bold">Import {noun} from Excel</h2>
        <div className="flex-1" />
        <button className="btn-secondary" onClick={onClose}>Close</button>
      </div>

      <ol className="list-decimal space-y-1 pl-5 text-sm text-gray-700">
        <li>
          <button type="button" className="font-semibold text-brand underline" onClick={() => downloadXlsx(TEMPLATES[kind].file, TEMPLATES[kind].sheets)}>
            Download the template
          </button>{" "}
          and fill it in (the &ldquo;How to fill&rdquo; sheet explains each column).
        </li>
        <li>Choose the file (.xlsx or .csv). It is checked first; <b>nothing is saved yet</b>.</li>
        <li>If every row is OK, click <b>Import</b>. All rows are saved together, or none.</li>
      </ol>

      <div className="flex flex-wrap items-center gap-3">
        <label className="btn-primary cursor-pointer">
          {busy ? "Checking…" : sheet ? "Choose another file" : "Choose file"}
          <input ref={input} type="file" accept=".xlsx,.csv" className="hidden" disabled={busy}
            onChange={(e) => choose(e.target.files?.[0])} />
        </label>
        {fileName && <span className="text-sm text-gray-600">{fileName}</span>}
      </div>

      {error && <p className="rounded-md bg-red-50 p-3 text-sm text-red-800">{error}</p>}
      {done && <p className="rounded-md bg-green-50 p-3 text-sm font-semibold text-green-800">{done}</p>}

      {report && (
        <div className="space-y-3">
          {columnsBad && (
            <div className="rounded-md bg-red-50 p-3 text-sm text-red-800">
              <p className="font-semibold">The columns in row 1 are not right, so the rows were not checked.</p>
              {report.missing_columns.length > 0 && <p>Missing column(s): <b>{report.missing_columns.join(", ")}</b>. Use the names from the template.</p>}
              {report.column_errors.map((m) => <p key={m}>{m}</p>)}
            </div>
          )}
          {!columnsBad && report.column_errors.map((m) => <p key={m} className="rounded-md bg-red-50 p-3 text-sm text-red-800">{m}</p>)}
          {report.ignored_columns.length > 0 && (
            <p className="text-sm text-gray-600">Ignored column(s) (not used): {report.ignored_columns.join(", ")}</p>
          )}

          {!columnsBad && report.rows.length > 0 && (
            <>
              <div className="flex flex-wrap items-center gap-x-6 gap-y-1 text-sm">
                <span><b>{report.rows.length}</b> rows</span>
                <span className="text-green-700">{report.rows.length - errorRows - warnRows} OK</span>
                {warnRows > 0 && <span className="text-amber-700">{warnRows} with a warning</span>}
                {errorRows > 0 && <span className="font-semibold text-red-700">{errorRows} with errors</span>}
                {kind === "expenses" && s?.count ? <span>Total <b>{rs(s.total_cents ?? 0)}</b>{s.from && ` · ${dmy(s.from)} – ${dmy(s.to)}`}</span> : null}
                {kind === "stock" && <span>{plural(s?.new_items ?? 0, "new item")} · {plural(s?.restocks ?? 0, "restock")} · {plural(s?.units_added ?? 0, "unit")} added</span>}
                <label className="flex items-center gap-2"><input type="checkbox" checked={onlyProblems} onChange={(e) => setOnlyProblems(e.target.checked)} /> Show only rows with problems</label>
              </div>

              {kind === "stock" && (s?.price_changes ?? 0) > 0 && (
                <label className="flex items-center gap-2 rounded-md bg-amber-50 p-3 text-sm text-amber-900">
                  <input type="checkbox" checked={updatePrices} disabled={busy}
                    onChange={(e) => { setUpdatePrices(e.target.checked); if (sheet) check(sheet, fileName, e.target.checked); }} />
                  Also update prices to the file&apos;s values ({s?.price_changes === 1 ? "1 item has a different price" : `${s?.price_changes} items have different prices`}). Off = prices stay as they are.
                </label>
              )}

              <div className="max-h-[28rem] overflow-auto rounded-md border">
                <table className="w-full text-sm">
                  <thead className="sticky top-0 bg-gray-50 text-left text-xs uppercase text-gray-500">
                    {kind === "expenses" ? (
                      <tr><th className="px-2 py-2">Row</th><th className="px-2 py-2">Date</th><th className="px-2 py-2">Item</th><th className="px-2 py-2">Category</th>
                        <th className="px-2 py-2 text-right">Qty</th><th className="px-2 py-2 text-right">Amount</th><th className="px-2 py-2">Check</th></tr>
                    ) : (
                      <tr><th className="px-2 py-2">Row</th><th className="px-2 py-2">Code</th><th className="px-2 py-2">Name</th><th className="px-2 py-2">Action</th>
                        <th className="px-2 py-2 text-right">Stock</th><th className="px-2 py-2">Check</th></tr>
                    )}
                  </thead>
                  <tbody>
                    {shown.map((r) => (
                      <tr key={r.row} className={`border-t align-top ${r.errors.length ? "bg-red-50" : r.warnings.length ? "bg-amber-50" : ""}`}>
                        <td className="px-2 py-1.5 tabular-nums text-gray-500">{r.row}</td>
                        {kind === "expenses" ? (
                          <>
                            <td className="px-2 py-1.5 whitespace-nowrap">{r.data ? dmy(r.data.expense_date) : <i className="text-gray-500">{r.typed?.date}</i>}</td>
                            <td className="px-2 py-1.5">{r.data ? r.data.item : <i className="text-gray-500">{r.typed?.item}</i>}</td>
                            <td className="px-2 py-1.5">{r.data ? r.data.category : <i className="text-gray-500">{r.typed?.category}</i>}</td>
                            <td className="px-2 py-1.5 text-right tabular-nums">{r.data ? r.data.quantity : <i className="text-gray-500">{r.typed?.quantity}</i>}</td>
                            <td className="px-2 py-1.5 text-right tabular-nums">{r.data ? money(r.data.amount_cents) : <i className="text-gray-500">{r.typed?.amount}</i>}</td>
                          </>
                        ) : (
                          <>
                            <td className="px-2 py-1.5">{r.sku}</td>
                            <td className="px-2 py-1.5">{r.name}</td>
                            <td className="px-2 py-1.5 whitespace-nowrap">{r.action === "new" ? "New item" : r.action === "restock" ? "Add stock" : ""}</td>
                            <td className="px-2 py-1.5 whitespace-nowrap text-right tabular-nums">
                              {r.action && !r.errors.length ? `${r.before} → ${r.after}${r.action === "restock" ? ` (+${r.quantity})` : ""}` : ""}
                            </td>
                          </>
                        )}
                        <td className="px-2 py-1.5">
                          {r.errors.map((m) => <div key={m} className="text-red-700">✗ {m}</div>)}
                          {r.warnings.map((m) => <div key={m} className="text-amber-800">⚠ {m}</div>)}
                          {!r.errors.length && !r.warnings.length && <span className="text-green-700">✓</span>}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}

          {report.ok ? (
            <button className="btn-primary" disabled={busy} onClick={runImport}>
              {busy ? "Importing…" : kind === "expenses"
                ? `Import ${plural(s?.count ?? 0, "expense")} (${rs(s?.total_cents ?? 0)})`
                : `Import: ${plural(s?.new_items ?? 0, "new item")}, ${plural(s?.restocks ?? 0, "restock")}`}
            </button>
          ) : (
            <p className="text-sm font-semibold text-red-700">Fix the problems in the file, save it, then choose it again. Nothing has been saved.</p>
          )}
        </div>
      )}
    </section>
  );
}
