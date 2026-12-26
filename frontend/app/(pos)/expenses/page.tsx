"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Choice } from "@/components/Choice";
import { ImportPanel } from "@/components/ImportPanel";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dmy, isoDate, money, moneyInput, parseMoney, rs } from "@/lib/format";

interface Expense {
  id: number;
  expense_date: string;
  item: string;
  category: string;
  quantity: string;
  unit_price_cents: number | null;
  amount_cents: number;
  description: string | null;
  payment_method: "cash" | "card" | "bank" | null;
  status: "active" | "void";
  void_reason: string | null;
  created_by_name: string;
  voided_by_name: string | null;
}

interface ExpenseList {
  from: string;
  to: string;
  rows: Expense[];
  total_cents: number;
  categories: string[];
}

interface Row {
  key: number;
  item: string;
  category: string;
  qty: string;
  unit: string;
  amount: string;
  amountTouched: boolean; // typed by hand, so don't overwrite it from qty × unit price
  description: string;
}

const QTY_RE = /^\d{1,7}(\.\d{1,2})?$/;

function monthRange(d: Date): [string, string] {
  return [isoDate(new Date(d.getFullYear(), d.getMonth(), 1)), isoDate(new Date(d.getFullYear(), d.getMonth() + 1, 0))];
}

export default function ExpensesPage() {
  const { user } = useAuth();
  const isAdmin = user?.role === "admin";

  // ----- List -----
  const [month, setMonth] = useState(() => new Date());
  const [q, setQ] = useState("");
  const [data, setData] = useState<ExpenseList | null>(null);
  const [error, setError] = useState("");
  const [from, to] = monthRange(month);

  const load = useCallback(() => {
    const params = new URLSearchParams({ from, to });
    if (q.trim()) params.set("q", q.trim());
    api.get<ExpenseList>(`/expenses?${params}`).then((d) => { setData(d); setError(""); }).catch((e) => setError(errorMessage(e)));
  }, [from, to, q]);

  useEffect(() => {
    const t = setTimeout(load, 200);
    return () => clearTimeout(t);
  }, [load]);

  // Group by date like the paper sheet.
  const groups = useMemo(() => {
    const map = new Map<string, Expense[]>();
    for (const r of data?.rows ?? []) {
      if (!map.has(r.expense_date)) map.set(r.expense_date, []);
      map.get(r.expense_date)!.push(r);
    }
    return [...map.entries()];
  }, [data]);

  function shiftMonth(dir: -1 | 1) {
    setMonth((m) => new Date(m.getFullYear(), m.getMonth() + dir, 1));
  }

  // ----- Add form -----
  const nextKey = useRef(2);
  const blank = (key: number): Row => ({ key, item: "", category: "", qty: "1", unit: "", amount: "", amountTouched: false, description: "" });
  const [showForm, setShowForm] = useState(false);
  const [showImport, setShowImport] = useState(false);
  const [date, setDate] = useState(isoDate());
  const [method, setMethod] = useState<"" | "cash" | "card" | "bank">("cash");
  const [rows, setRows] = useState<Row[]>([blank(1)]);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState("");
  const [saved, setSaved] = useState("");

  function update(key: number, patch: Partial<Row>) {
    setRows((rs) =>
      rs.map((r) => {
        if (r.key !== key) return r;
        const n = { ...r, ...patch };
        // Fill the amount from quantity × unit price, unless the amount was typed by hand.
        if (!n.amountTouched && ("qty" in patch || "unit" in patch)) {
          const unit = parseMoney(n.unit);
          if (unit !== null && QTY_RE.test(n.qty)) n.amount = moneyInput(Math.round(unit * Number(n.qty)));
          else if (n.unit.trim() === "") n.amount = "";
        }
        return n;
      }),
    );
  }

  const lineProblems = rows.map((r) => {
    if (!r.item.trim()) return "item";
    if (!r.category.trim()) return "category";
    if (!QTY_RE.test(r.qty) || Number(r.qty) <= 0) return "quantity";
    if (r.unit.trim() !== "" && parseMoney(r.unit) === null) return "unit price";
    const a = parseMoney(r.amount);
    if (a === null || a <= 0) return "amount";
    return null;
  });
  const formTotal = rows.reduce((s, r) => s + (parseMoney(r.amount) ?? 0), 0);
  const canSave = !saving && rows.length > 0 && lineProblems.every((p) => p === null);

  async function save() {
    setSaving(true);
    setFormError("");
    try {
      const res = await api.post<{ created: number }>("/expenses", {
        expense_date: date,
        payment_method: method || null,
        lines: rows.map((r) => ({
          item: r.item,
          category: r.category,
          quantity: r.qty,
          unit_price_cents: r.unit.trim() === "" ? null : parseMoney(r.unit),
          amount_cents: parseMoney(r.amount),
          description: r.description,
        })),
      });
      setSaved(`Saved ${res.created} expense line${res.created > 1 ? "s" : ""} for ${dmy(date)} (${rs(formTotal)}).`);
      setRows([blank(nextKey.current++)]);
      const [y, m] = date.split("-").map(Number);
      setMonth(new Date(y, m - 1, 1));
      load();
    } catch (e) {
      setFormError(errorMessage(e));
    } finally {
      setSaving(false);
    }
  }

  async function voidExpense(e: Expense) {
    const reason = window.prompt(`Void "${e.item}" (${rs(e.amount_cents)})?\nIt stays on record marked VOID. Reason:`);
    if (!reason || reason.trim().length < 3) return;
    try {
      await api.post(`/expenses/${e.id}/void`, { reason });
      load();
    } catch (err) {
      setError(errorMessage(err));
    }
  }

  const categories = data?.categories ?? [];

  return (
    <div className="space-y-4">
      <div className="no-print flex flex-wrap items-center justify-between gap-3">
        <h1 className="font-display text-2xl font-bold">Expenses</h1>
        <div className="flex gap-2">
          <button className="btn-secondary" onClick={() => window.print()}>Print</button>
          {isAdmin && !showImport && <button className="btn-secondary" onClick={() => { setShowImport(true); setShowForm(false); }}>Import from Excel</button>}
          {!showForm && <button className="btn-primary" onClick={() => { setShowForm(true); setShowImport(false); setSaved(""); }}>Add expenses</button>}
        </div>
      </div>

      {showImport && <ImportPanel kind="expenses" onClose={() => setShowImport(false)} onImported={load} />}

      {saved && <p className="no-print rounded-md bg-green-50 p-3 text-sm font-semibold text-green-800">{saved}</p>}

      {showForm && (
        <div className="no-print card space-y-4 border-brand">
          <div className="flex flex-wrap items-end gap-4">
            <div>
              <label className="label" htmlFor="exp-date">Date</label>
              <input id="exp-date" type="date" className="input" value={date} max={isoDate()} onChange={(e) => setDate(e.target.value)} />
            </div>
            <Choice label="Paid by" value={method} onChange={setMethod}
              options={[{ value: "cash", label: "Cash" }, { value: "card", label: "Card" }, { value: "bank", label: "Bank" }, { value: "", label: "Not recorded" }]} />
          </div>

          <div className="overflow-x-auto">
            <table className="w-full min-w-[820px] text-sm">
              <thead className="text-left text-xs text-gray-500 uppercase">
                <tr>
                  <th className="pb-1 pr-2">#</th>
                  <th className="pb-1 pr-2">Item</th>
                  <th className="pb-1 pr-2">Category</th>
                  <th className="w-20 pb-1 pr-4 text-right">Qty</th>
                  <th className="w-28 pb-1 pr-4 text-right">Unit price</th>
                  <th className="w-28 pb-1 pr-4 text-right">Amount</th>
                  <th className="pb-1">Description</th>
                  <th className="w-8" />
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.key} className="align-top">
                    <td className="py-1 pr-2 pt-3 text-gray-500">{i + 1}</td>
                    <td className="py-1 pr-2">
                      <input className="input" value={r.item} maxLength={150} placeholder="e.g. Wall Filler" aria-label={`Item ${i + 1}`}
                        onChange={(e) => update(r.key, { item: e.target.value })} />
                    </td>
                    <td className="py-1 pr-2">
                      <input className="input" value={r.category} maxLength={50} list="exp-cats" placeholder="Choose or type" aria-label={`Category ${i + 1}`}
                        onChange={(e) => update(r.key, { category: e.target.value })} />
                    </td>
                    <td className="py-1 pr-2">
                      <input className="input text-right" inputMode="decimal" value={r.qty} aria-label={`Quantity ${i + 1}`}
                        onChange={(e) => update(r.key, { qty: e.target.value })} />
                    </td>
                    <td className="py-1 pr-2">
                      <input className="input text-right" inputMode="decimal" value={r.unit} placeholder="optional" aria-label={`Unit price ${i + 1}`}
                        onChange={(e) => update(r.key, { unit: e.target.value })} />
                    </td>
                    <td className="py-1 pr-2">
                      <input className="input text-right font-semibold" inputMode="decimal" value={r.amount} placeholder="0.00" aria-label={`Amount ${i + 1}`}
                        onChange={(e) => update(r.key, { amount: e.target.value, amountTouched: e.target.value !== "" })} />
                    </td>
                    <td className="py-1 pr-2">
                      <input className="input" value={r.description} maxLength={255} placeholder="e.g. 1L" aria-label={`Description ${i + 1}`}
                        onChange={(e) => update(r.key, { description: e.target.value })} />
                    </td>
                    <td className="py-1 pt-2 text-center">
                      {rows.length > 1 && (
                        <button type="button" aria-label="Remove line" onClick={() => setRows((rs) => rs.filter((x) => x.key !== r.key))}
                          className="rounded px-2 text-lg leading-none text-gray-400 hover:bg-red-50 hover:text-red-600">×</button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            <datalist id="exp-cats">{categories.map((c) => <option key={c} value={c} />)}</datalist>
          </div>

          <div className="flex flex-wrap items-center gap-3 border-t pt-3">
            <button type="button" className="btn-secondary" onClick={() => setRows((rs) => [...rs, blank(nextKey.current++)])}>+ Add line</button>
            <div className="flex-1 text-sm text-gray-600">
              {lineProblems.some((p) => p) &&
                `Line ${lineProblems.findIndex((p) => p) + 1}: check the ${lineProblems.find((p) => p)}.`}
            </div>
            <div className="font-display text-lg font-bold">Total {rs(formTotal)}</div>
            <button className="btn-primary" disabled={!canSave} onClick={save}>{saving ? "Saving…" : "Save expenses"}</button>
            <button className="btn-secondary" onClick={() => setShowForm(false)}>Close</button>
          </div>
          {formError && <p className="text-sm text-red-700" role="alert">{formError}</p>}
        </div>
      )}

      <div className="no-print flex flex-wrap items-center gap-2">
        <button className="btn-secondary px-3" onClick={() => shiftMonth(-1)} aria-label="Previous month">‹</button>
        <span className="min-w-40 text-center text-sm font-semibold">
          {month.toLocaleDateString("en-GB", { month: "long", year: "numeric" })}
        </span>
        <button className="btn-secondary px-3" onClick={() => shiftMonth(1)} aria-label="Next month">›</button>
        <input className="input ml-2 max-w-xs" placeholder="Search item, category…" value={q} onChange={(e) => setQ(e.target.value)} />
      </div>

      {error && <p className="text-sm text-red-700">{error}</p>}

      {data && (
        <div className="card overflow-x-auto p-0">
          <div className="hidden p-3 font-display font-bold print:block">
            Expenses {dmy(data.from)} – {dmy(data.to)}
          </div>
          <table className="w-full text-sm">
            <thead className="border-b bg-gray-50 text-left text-xs text-gray-500 uppercase">
              <tr>
                <th className="px-3 py-2">Date</th>
                <th className="px-3 py-2">#</th>
                <th className="px-3 py-2">Item</th>
                <th className="px-3 py-2">Category</th>
                <th className="px-3 py-2 text-right">Qty</th>
                <th className="px-3 py-2 text-right">Unit price</th>
                <th className="px-3 py-2 text-right">Amount</th>
                <th className="px-3 py-2">Description</th>
                {isAdmin && <th className="no-print px-3 py-2" />}
              </tr>
            </thead>
            <tbody>
              {groups.length === 0 && (
                <tr><td colSpan={9} className="px-3 py-6 text-center text-gray-400">No expenses in this month.</td></tr>
              )}
              {groups.map(([day, items]) => {
                const dayTotal = items.filter((e) => e.status === "active").reduce((s, e) => s + Number(e.amount_cents), 0);
                return [
                  ...items.map((e, i) => (
                    <tr key={e.id} className={`border-b ${e.status === "void" ? "text-gray-400 line-through" : ""}`}
                      title={e.status === "void" ? `Void: ${e.void_reason} (${e.voided_by_name})` : `Added by ${e.created_by_name}${e.payment_method ? `, paid by ${e.payment_method}` : ""}`}>
                      <td className="px-3 py-1.5 whitespace-nowrap">{i === 0 ? dmy(day) : ""}</td>
                      <td className="px-3 py-1.5 text-gray-500">{i + 1}</td>
                      <td className="px-3 py-1.5">{e.item}</td>
                      <td className="px-3 py-1.5 text-gray-600">{e.category}</td>
                      <td className="px-3 py-1.5 text-right tabular-nums">{Number(e.quantity)}</td>
                      <td className="px-3 py-1.5 text-right tabular-nums">{e.unit_price_cents === null ? "" : money(e.unit_price_cents)}</td>
                      <td className="px-3 py-1.5 text-right font-semibold tabular-nums">{money(e.amount_cents)}</td>
                      <td className="px-3 py-1.5">{e.description ?? ""}{e.status === "void" && <span className="ml-1 no-underline">(VOID)</span>}</td>
                      {isAdmin && (
                        <td className="no-print px-3 py-1.5 text-right">
                          {e.status === "active" && (
                            <button className="text-xs font-semibold text-red-700 hover:underline" onClick={() => voidExpense(e)}>Void</button>
                          )}
                        </td>
                      )}
                    </tr>
                  )),
                  <tr key={`${day}-total`} className="border-b-2 border-gray-300 bg-gray-50 text-xs">
                    <td colSpan={6} className="px-3 py-1 text-right text-gray-500">Total for {dmy(day)}</td>
                    <td className="px-3 py-1 text-right font-semibold tabular-nums">{money(dayTotal)}</td>
                    <td colSpan={isAdmin ? 2 : 1} />
                  </tr>,
                ];
              })}
            </tbody>
            <tfoot>
              <tr className="font-display text-base font-bold">
                <td colSpan={6} className="px-3 py-3">Total</td>
                <td className="px-3 py-3 text-right tabular-nums underline">{money(data.total_cents)}</td>
                <td colSpan={isAdmin ? 2 : 1} />
              </tr>
            </tfoot>
          </table>
        </div>
      )}
    </div>
  );
}
