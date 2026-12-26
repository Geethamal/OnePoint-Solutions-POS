"use client";

import Link from "next/link";
import { useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dmy, money } from "@/lib/format";

interface ImportBill {
  row: number;
  type: "invoice" | "quotation";
  number: string;
  date: string | null;
  customer_name: string | null;
  line_count: number;
  total_cents: number | null;
  paid_cents: number;
  errors: string[];
}
interface ImportResult {
  bills: ImportBill[];
  bill_count: number;
  error_count: number;
  imported: boolean;
}

// Example rows: one row per bill line. Invoice 128 has two lines; bill details are only on its first row.
const TEMPLATE = [
  "type,number,date,customer_name,customer_details,description,category,quantity,unit_price,line_total,show_unit_price,discount,amount_paid,payment_method,notes,valid_until",
  'invoice,127,10.12.2026,Mr Sample Customer,"12, Main Road Pannipitiya | 0771234567",Ticket book 100 pages,Printing,1,,2500.00,no,,1250.00,cash,A 50% advance payment is required to confirm the work.,',
  "invoice,128,11.12.2026,ABC Stores,0112345678,A4 colour printouts,Printing,50,25.00,,,,1250.00,bank,,",
  "invoice,128,,,,Spiral binding,Binding,2,150.00,,,,,,,",
  "quotation,109,09.12.2026,XYZ School,0711234567,Bill books with numbering,Bill books,10,,15000.00,no,500.00,,,,23.12.2026",
].join("\r\n");

function downloadTemplate() {
  const url = URL.createObjectURL(new Blob(["﻿" + TEMPLATE + "\r\n"], { type: "text/csv;charset=utf-8" }));
  const a = document.createElement("a");
  a.href = url;
  a.download = "old-bills-template.csv";
  a.click();
  URL.revokeObjectURL(url);
}

/** Admin: import old invoices and quotations from a CSV file. Check first, then import all at once. */
export default function ImportPage() {
  const { user } = useAuth();
  const [fileName, setFileName] = useState("");
  const [csv, setCsv] = useState("");
  const [result, setResult] = useState<ImportResult | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [dragging, setDragging] = useState(false);

  if (user?.role !== "admin") return <p className="text-red-700">Only an admin can import old bills.</p>;

  async function chooseFile(file: File | undefined) {
    setResult(null);
    setError("");
    setCsv("");
    setFileName(file?.name ?? "");
    if (!file) return;
    if (/\.(xlsx|xlsm|xls|ods|numbers)$/i.test(file.name)) {
      setError('This is a spreadsheet file, not a CSV. In Excel: File → Save As → choose "CSV UTF-8 (Comma delimited) (*.csv)" → Save. In Google Sheets: File → Download → Comma-separated values (.csv). Then choose that .csv file.');
      return;
    }
    if (file.size > 900_000) {
      setError("The file is too big. Split it into smaller files (at most 1000 bills each).");
      return;
    }
    const text = await file.text();
    if (text.includes("\u0000")) {
      setError("This doesn't look like a CSV text file. Save it as CSV UTF-8 and choose it again.");
      return;
    }
    if (text.trim() === "") {
      setError("The file is empty.");
      return;
    }
    setCsv(text);
  }

  async function send(dryRun: boolean) {
    setBusy(true);
    setError("");
    try {
      setResult(await api.post<ImportResult>("/documents/import", { csv, dry_run: dryRun }));
    } catch (e) {
      setError(errorMessage(e));
    }
    setBusy(false);
  }

  const ok = result !== null && !result.imported && result.error_count === 0 && result.bill_count > 0;

  return (
    <div className="max-w-5xl space-y-4">
      <h1 className="font-display text-2xl font-bold">Import old invoices and quotations (CSV)</h1>

      <div className="card space-y-3 text-sm">
        <p>
          <b>1.</b> Download the template, open it in Excel or Google Sheets and replace the example rows with your old bills.
          Use <b>one row per bill line</b>. A bill with 3 items has 3 rows with the same type and number; its date, customer,
          payment and notes only need to be on its first row.
        </p>
        <ul className="ml-5 list-disc space-y-1 text-gray-600">
          <li><b>type</b>: invoice or quotation. <b>date</b>: like 10.12.2026 (day first).</li>
          <li><b>customer_details</b>: address and phone numbers, separated by <code>|</code>.</li>
          <li>Each line has <b>unit_price</b> (price each) <i>or</i> <b>line_total</b> (total for the line). With line_total,
            <b> show_unit_price</b> = yes prints the price each, otherwise the bill shows <code>-</code>.</li>
          <li><b>category</b>: Printing, Photos, ID cards, Banners, Binding, Bill books, IT services, Stationery or Other (empty = Other).</li>
          <li><b>amount_paid</b> + <b>payment_method</b> (cash, card or bank): invoices only. Counted in reports on the bill&apos;s date.</li>
          <li>Save as <b>CSV UTF-8</b>. Stock is not changed. New bills continue numbering after the highest number imported.</li>
        </ul>
        <button type="button" className="btn-secondary" onClick={downloadTemplate}>Download template</button>
      </div>

      <div className="card space-y-3">
        <p className="text-sm"><b>2.</b> Choose your file and check it. Nothing is saved yet.</p>
        <label
          htmlFor="csvfile"
          className={`flex cursor-pointer flex-col items-center gap-2 rounded-lg border-2 border-dashed p-6 text-center text-sm ${dragging ? "border-brand bg-blue-50" : "border-gray-300 hover:border-brand hover:bg-gray-50"}`}
          onDragOver={(e) => { e.preventDefault(); setDragging(true); }}
          onDragLeave={() => setDragging(false)}
          onDrop={(e) => { e.preventDefault(); setDragging(false); chooseFile(e.dataTransfer.files[0]); }}
        >
          <span className="btn-secondary pointer-events-none">Choose CSV file</span>
          <span className="text-gray-500">or drag the file here</span>
          {fileName && (
            <span className={csv ? "font-semibold text-green-700" : "font-semibold text-red-700"}>
              {csv ? "Selected: " : "Not usable: "}{fileName}
            </span>
          )}
        </label>
        {/* No "accept" filter: some computers and phones grey out .csv files with it. The file is checked after choosing. */}
        <input id="csvfile" type="file" className="sr-only"
          onChange={(e) => { chooseFile(e.target.files?.[0]); e.target.value = ""; }} />
        <button type="button" className="btn-primary" disabled={!csv || busy} onClick={() => send(true)}>
          {busy ? "Working…" : "Check file"}
        </button>
      </div>

      {error && <p className="rounded-md bg-red-50 p-3 text-sm text-red-700" role="alert">{error}</p>}

      {result && (
        <div className="space-y-3">
          {result.imported ? (
            <p className="rounded-md bg-green-50 p-3 font-semibold text-green-800">
              Imported {result.bill_count} bill(s). See them under <Link className="underline" href="/invoices">Invoices</Link> and{" "}
              <Link className="underline" href="/quotations">Quotations</Link>.
            </p>
          ) : result.error_count > 0 ? (
            <p className="rounded-md bg-red-50 p-3 text-sm text-red-800">
              {result.error_count} of {result.bill_count} bill(s) have problems (shown in red). Fix them in the file, save it,
              choose it again and check again. Nothing is imported until every bill is OK.
            </p>
          ) : (
            <p className="rounded-md bg-green-50 p-3 text-sm text-green-800">
              All {result.bill_count} bill(s) are OK. Compare a few totals with your paper/PDF bills, then import.
            </p>
          )}

          <div className="card overflow-x-auto p-0">
            <table className="w-full text-sm">
              <thead className="border-b bg-gray-50 text-left text-xs text-gray-500 uppercase">
                <tr>
                  <th className="px-3 py-2">Row</th>
                  <th className="px-3 py-2">Type</th>
                  <th className="px-3 py-2">No.</th>
                  <th className="px-3 py-2">Date</th>
                  <th className="px-3 py-2">Customer</th>
                  <th className="px-3 py-2 text-right">Lines</th>
                  <th className="px-3 py-2 text-right">Total</th>
                  <th className="px-3 py-2 text-right">Paid</th>
                  <th className="px-3 py-2">Check</th>
                </tr>
              </thead>
              <tbody>
                {result.bills.map((b) => (
                  <tr key={`${b.type}-${b.row}`} className={`border-b last:border-0 align-top ${b.errors.length ? "bg-red-50" : ""}`}>
                    <td className="px-3 py-2 text-gray-500">{b.row}</td>
                    <td className="px-3 py-2 capitalize">{b.type}</td>
                    <td className="px-3 py-2 font-semibold">{b.number}</td>
                    <td className="px-3 py-2 whitespace-nowrap">{b.date ? dmy(b.date) : ""}</td>
                    <td className="px-3 py-2">{b.customer_name ?? <span className="text-gray-400">Walk-in</span>}</td>
                    <td className="px-3 py-2 text-right">{b.line_count}</td>
                    <td className="px-3 py-2 text-right tabular-nums">{b.total_cents === null ? "" : money(b.total_cents)}</td>
                    <td className="px-3 py-2 text-right tabular-nums">{b.type === "invoice" ? money(b.paid_cents) : ""}</td>
                    <td className="px-3 py-2">
                      {b.errors.length === 0 ? <span className="text-green-700">OK</span> : (
                        <ul className="space-y-1 text-red-700">{b.errors.map((e, i) => <li key={i}>{e}</li>)}</ul>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {ok && (
            <button type="button" className="btn-primary" disabled={busy}
              onClick={() => window.confirm(`Import ${result.bill_count} bill(s)? This can't be undone (bills can only be voided).`) && send(false)}>
              {busy ? "Importing…" : `3. Import ${result.bill_count} bill(s)`}
            </button>
          )}
        </div>
      )}
    </div>
  );
}
