"use client";

import { useEffect, useMemo, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { dmy, isoDate, money, rs } from "@/lib/format";

interface Report {
  from: string;
  to: string;
  summary: { invoice_count: number; subtotal_cents: number; discount_cents: number; total_cents: number; outstanding_cents: number };
  voids: { count: number; total_cents: number };
  by_day: { day: string; invoice_count: number; total_cents: string | number }[];
  by_category: { category: string; quantity: string | number; total_cents: string | number }[];
  top_items: { description: string; quantity: string | number; total_cents: string | number }[];
  payments: { method: string; count: number; total_cents: string | number }[];
  quotations: { count: number; converted: number; total_cents: number };
  expenses: { total_cents: number; by_category: { category: string; count: number; total_cents: string | number }[] };
}

type Mode = "week" | "month" | "custom";

/** Monday–Sunday week or calendar month containing `anchor`. */
function rangeFor(mode: "week" | "month", anchor: Date): [string, string] {
  if (mode === "week") {
    const day = (anchor.getDay() + 6) % 7; // Monday = 0
    const start = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate() - day);
    const end = new Date(start.getFullYear(), start.getMonth(), start.getDate() + 6);
    return [isoDate(start), isoDate(end)];
  }
  const start = new Date(anchor.getFullYear(), anchor.getMonth(), 1);
  const end = new Date(anchor.getFullYear(), anchor.getMonth() + 1, 0);
  return [isoDate(start), isoDate(end)];
}

function eachDay(from: string, to: string): string[] {
  const days: string[] = [];
  const [y, m, d] = from.split("-").map(Number);
  const cur = new Date(y, m - 1, d);
  while (isoDate(cur) <= to && days.length < 400) {
    days.push(isoDate(cur));
    cur.setDate(cur.getDate() + 1);
  }
  return days;
}

const METHOD_LABEL: Record<string, string> = { cash: "Cash", card: "Card", bank: "Bank transfer" };

export default function ReportsPage() {
  const [mode, setMode] = useState<Mode>("week");
  const [anchor, setAnchor] = useState(() => new Date());
  const [customFrom, setCustomFrom] = useState(isoDate());
  const [customTo, setCustomTo] = useState(isoDate());
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState("");

  const [from, to] = mode === "custom" ? [customFrom, customTo] : rangeFor(mode, anchor);

  useEffect(() => {
    if (!from || !to) return;
    api.get<Report>(`/reports/sales?from=${from}&to=${to}`)
      .then((r) => { setReport(r); setError(""); })
      .catch((e) => setError(errorMessage(e)));
  }, [from, to]);

  function shift(dir: -1 | 1) {
    const a = new Date(anchor);
    if (mode === "week") a.setDate(a.getDate() + 7 * dir);
    else a.setMonth(a.getMonth() + dir, 1);
    setAnchor(a);
  }

  const days = useMemo(() => {
    if (!report) return [];
    const map = new Map(report.by_day.map((d) => [d.day, d]));
    return eachDay(report.from, report.to).map((day) => ({
      day,
      total: Number(map.get(day)?.total_cents ?? 0),
      count: Number(map.get(day)?.invoice_count ?? 0),
    }));
  }, [report]);

  const s = report?.summary;
  const received = (report?.payments ?? []).reduce((t, p) => t + Number(p.total_cents), 0);

  return (
    <div className="space-y-5">
      <h1 className="font-display text-2xl font-bold">Sales reports</h1>

      {/* Filters: one row */}
      <div className="no-print flex flex-wrap items-center gap-2">
        {(["week", "month", "custom"] as Mode[]).map((m) => (
          <button key={m} className={`choice ${mode === m ? "choice-on" : ""}`}
            onClick={() => { setMode(m); setAnchor(new Date()); }}>
            {m === "week" ? "Weekly" : m === "month" ? "Monthly" : "Custom dates"}
          </button>
        ))}
        <div className="mx-2 h-6 w-px bg-gray-300" />
        {mode !== "custom" ? (
          <>
            <button className="btn-secondary px-3" onClick={() => shift(-1)} aria-label="Previous">‹</button>
            <span className="min-w-48 text-center text-sm font-semibold">
              {mode === "month"
                ? anchor.toLocaleDateString("en-GB", { month: "long", year: "numeric" })
                : `${dmy(from)} – ${dmy(to)}`}
            </span>
            <button className="btn-secondary px-3" onClick={() => shift(1)} aria-label="Next">›</button>
          </>
        ) : (
          <>
            <input type="date" className="input w-auto" value={customFrom} onChange={(e) => setCustomFrom(e.target.value)} />
            <span>to</span>
            <input type="date" className="input w-auto" value={customTo} onChange={(e) => setCustomTo(e.target.value)} />
          </>
        )}
        <div className="flex-1" />
        <button className="btn-secondary" onClick={() => window.print()}>Print</button>
      </div>

      {error && <p className="text-sm text-red-700">{error}</p>}

      {report && s && (
        <>
          <p className="hidden text-sm print:block">Period: {dmy(report.from)} – {dmy(report.to)}</p>

          {/* Headline numbers */}
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Stat label="Total sales" value={rs(s.total_cents)} note={`${s.invoice_count} invoices`} big />
            <Stat label="Money received" value={rs(received)} note="Payments taken in this period" />
            <Stat label="Unpaid balances" value={rs(s.outstanding_cents)} note="Still owed on these invoices" />
            <Stat label="Discounts given" value={rs(s.discount_cents)} note={`Voided: ${report.voids.count} (${rs(report.voids.total_cents)})`} />
          </div>

          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Stat label="Expenses" value={rs(report.expenses.total_cents)} note="Recorded on the Expenses page" />
            <Stat label="Sales minus expenses" value={rs(s.total_cents - report.expenses.total_cents)}
              note="Before the cost of stock sold" big />
          </div>

          <div className="card">
            <h2 className="mb-1 font-display font-bold">Sales by day</h2>
            <p className="mb-3 text-xs text-gray-500">Invoice totals per day, after discounts, void invoices excluded</p>
            <DayChart days={days} />
          </div>

          <div className="grid gap-4 lg:grid-cols-2">
            <TableCard title="By category" note="Before invoice discounts"
              head={["Category", "Qty", "Sales"]}
              rows={report.by_category.map((c) => [c.category, String(c.quantity), money(c.total_cents)])} />
            <TableCard title="Money received by payment method"
              head={["Method", "Payments", "Amount"]}
              rows={report.payments.map((p) => [METHOD_LABEL[p.method] ?? p.method, String(p.count), money(p.total_cents)])} />
            <TableCard title="Top 10 items"
              head={["Item", "Qty", "Sales"]}
              rows={report.top_items.map((t) => [t.description, String(t.quantity), money(t.total_cents)])} />
            <TableCard title="Expenses by category" empty="No expenses in this period."
              head={["Category", "Lines", "Amount"]}
              rows={report.expenses.by_category.map((c) => [c.category, String(c.count), money(c.total_cents)])} />
            <TableCard title="Daily breakdown"
              head={["Date", "Invoices", "Sales"]}
              rows={days.filter((d) => d.count > 0).map((d) => [dmy(d.day), String(d.count), money(d.total)])} />
          </div>

          <p className="text-sm text-gray-600">
            Quotations in this period: <b>{report.quotations.count}</b> worth {rs(report.quotations.total_cents)},
            of which <b>{report.quotations.converted}</b> became invoices.
          </p>
        </>
      )}
    </div>
  );
}

function Stat({ label, value, note, big }: { label: string; value: string; note: string; big?: boolean }) {
  return (
    <div className={`card ${big ? "border-l-4 border-l-brand" : ""}`}>
      <div className="text-xs font-semibold tracking-wide text-gray-500 uppercase">{label}</div>
      <div className="mt-1 font-display text-2xl font-bold tabular-nums">{value}</div>
      <div className="mt-1 text-xs text-gray-500">{note}</div>
    </div>
  );
}

function TableCard({ title, note, head, rows, empty = "No sales in this period." }: { title: string; note?: string; head: string[]; rows: string[][]; empty?: string }) {
  return (
    <div className="card">
      <h2 className="font-display font-bold">{title}</h2>
      {note && <p className="text-xs text-gray-500">{note}</p>}
      <table className="mt-2 w-full text-sm">
        <thead className="text-left text-xs text-gray-500 uppercase">
          <tr>{head.map((h, i) => <th key={h} className={`py-1 ${i > 0 ? "text-right" : ""}`}>{h}</th>)}</tr>
        </thead>
        <tbody>
          {rows.length === 0 && <tr><td colSpan={head.length} className="py-3 text-gray-400">{empty}</td></tr>}
          {rows.map((r, i) => (
            <tr key={i} className="border-t">
              {r.map((c, j) => <td key={j} className={`py-1.5 ${j > 0 ? "text-right tabular-nums" : ""}`}>{c}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** Single-series bar chart: thin bars, rounded tops, light grid, hover tooltip. */
function DayChart({ days }: { days: { day: string; total: number; count: number }[] }) {
  const [hover, setHover] = useState<number | null>(null);
  const max = Math.max(...days.map((d) => d.total), 0);
  if (max === 0) return <p className="py-8 text-center text-sm text-gray-400">No sales in this period.</p>;

  // A "nice" top value for the axis.
  const step = Math.pow(10, Math.floor(Math.log10(max)));
  const top = Math.ceil(max / step) * step;
  const W = 800, H = 220, left = 64, bottom = 24, plotH = H - bottom - 8;
  const slot = (W - left) / days.length;
  const barW = Math.max(2, Math.min(28, slot - 2));
  const ticks = [0, 0.5, 1].map((f) => top * f);
  const labelEvery = Math.ceil(days.length / 12);

  return (
    <div className="relative">
      <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="img" aria-label="Sales by day bar chart">
        {ticks.map((t) => {
          const y = 8 + plotH - (t / top) * plotH;
          return (
            <g key={t}>
              <line x1={left} x2={W} y1={y} y2={y} stroke="#e5e7eb" strokeWidth={1} />
              <text x={left - 8} y={y + 4} textAnchor="end" fontSize={11} fill="#6b7280">{(t / 100).toLocaleString("en-US")}</text>
            </g>
          );
        })}
        {days.map((d, i) => {
          const h = (d.total / top) * plotH;
          const x = left + i * slot + (slot - barW) / 2;
          const y = 8 + plotH - h;
          const r = Math.min(4, barW / 2, h);
          return (
            <g key={d.day} onMouseEnter={() => setHover(i)} onMouseLeave={() => setHover(null)}>
              {/* Bigger invisible hit target */}
              <rect x={left + i * slot} y={8} width={slot} height={plotH} fill="transparent" />
              {h > 0 && (
                <path
                  d={`M${x},${8 + plotH} V${y + r} Q${x},${y} ${x + r},${y} H${x + barW - r} Q${x + barW},${y} ${x + barW},${y + r} V${8 + plotH} Z`}
                  fill="#1500a6" opacity={hover === null || hover === i ? 1 : 0.55} />
              )}
              {i % labelEvery === 0 && (
                <text x={left + i * slot + slot / 2} y={H - 6} textAnchor="middle" fontSize={11} fill="#6b7280">{d.day.slice(8, 10)}</text>
              )}
            </g>
          );
        })}
        <line x1={left} x2={W} y1={8 + plotH} y2={8 + plotH} stroke="#9ca3af" strokeWidth={1} />
      </svg>
      {hover !== null && (
        <div className="pointer-events-none absolute top-0 rounded-md border bg-white px-3 py-2 text-xs shadow-md"
          style={{ left: `${((left + hover * slot + slot / 2) / W) * 100}%`, transform: "translateX(-50%)" }}>
          <div className="font-semibold">{dmy(days[hover].day)}</div>
          <div>{rs(days[hover].total)} · {days[hover].count} invoices</div>
        </div>
      )}
    </div>
  );
}
