"use client";

import { useCallback, useEffect, useState } from "react";
import { Choice } from "@/components/Choice";
import { ImportPanel } from "@/components/ImportPanel";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dmyTime, money, moneyInput, parseMoney } from "@/lib/format";
import type { StockItem } from "@/lib/types";

interface Movement {
  id: number;
  change_qty: number;
  quantity_after: number;
  reason: string;
  note: string | null;
  created_at: string;
  document_number: string | null;
  user_name: string;
}

const EMPTY = { sku: "", name: "", category: "", unit: "pcs", cost: "", price: "", low: "0", qty: "0" };

export default function InventoryPage() {
  const { user } = useAuth();
  const isAdmin = user?.role === "admin";
  const [items, setItems] = useState<StockItem[] | null>(null);
  const [search, setSearch] = useState("");
  const [onlyLow, setOnlyLow] = useState(false);
  const [showInactive, setShowInactive] = useState(false);
  const [error, setError] = useState("");

  // Panels: add/edit form, stock adjustment, history
  const [editing, setEditing] = useState<StockItem | "new" | null>(null);
  const [form, setForm] = useState(EMPTY);
  const [active, setActive] = useState(true);
  const [adjusting, setAdjusting] = useState<StockItem | null>(null);
  const [adjReason, setAdjReason] = useState<"purchase" | "adjustment">("purchase");
  const [adjQty, setAdjQty] = useState("");
  const [adjNote, setAdjNote] = useState("");
  const [history, setHistory] = useState<{ item: StockItem; rows: Movement[] } | null>(null);
  const [busy, setBusy] = useState(false);
  const [showImport, setShowImport] = useState(false);
  const [formError, setFormError] = useState("");
  const [categories, setCategories] = useState<string[]>([]);
  const [newCategory, setNewCategory] = useState<string | null>(null);

  const load = useCallback(() => {
    api.get<StockItem[]>(`/stock${showInactive ? "?all=1" : ""}`).then(setItems).catch((e) => setError(errorMessage(e)));
  }, [showInactive]);
  useEffect(load, [load]);
  const loadCategories = useCallback(() => {
    api.get<string[]>("/stock/categories").then(setCategories).catch((e) => setError(errorMessage(e)));
  }, []);
  useEffect(loadCategories, [loadCategories]);

  async function addCategory() {
    const name = (newCategory ?? "").trim();
    if (!name) return;
    setBusy(true);
    setFormError("");
    try {
      const res = await api.post<{ name: string; categories: string[] }>("/stock/categories", { name });
      setCategories(res.categories);
      setForm((f) => ({ ...f, category: res.name }));
      setNewCategory(null);
    } catch (err) {
      setFormError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  }

  function openEdit(item: StockItem | "new") {
    setEditing(item);
    setAdjusting(null);
    setHistory(null);
    setFormError("");
    setNewCategory(null);
    if (item === "new") {
      setForm(EMPTY);
      setActive(true);
    } else {
      setForm({
        sku: item.sku ?? "", name: item.name, category: item.category, unit: item.unit,
        cost: moneyInput(item.cost_cents), price: moneyInput(item.price_cents), low: String(item.low_stock_level), qty: "0",
      });
      setActive(item.is_active);
    }
  }

  async function saveItem(e: React.FormEvent) {
    e.preventDefault();
    const price = parseMoney(form.price);
    const cost = form.cost.trim() === "" ? 0 : parseMoney(form.cost);
    if (price === null || cost === null) {
      setFormError("Enter prices like 120 or 35.50");
      return;
    }
    const body = {
      sku: form.sku, name: form.name, category: form.category, unit: form.unit,
      cost_cents: cost, price_cents: price, low_stock_level: Number(form.low) || 0,
    };
    setBusy(true);
    setFormError("");
    try {
      if (editing === "new") {
        await api.post("/stock", { ...body, quantity: Number(form.qty) || 0 });
      } else if (editing) {
        await api.put(`/stock/${editing.id}`, { ...body, is_active: active });
      }
      setEditing(null);
      load();
      loadCategories();
    } catch (err) {
      setFormError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  }

  async function saveAdjust(e: React.FormEvent) {
    e.preventDefault();
    if (!adjusting) return;
    setBusy(true);
    setFormError("");
    try {
      await api.post(`/stock/${adjusting.id}/adjust`, { reason: adjReason, change: Number(adjQty), note: adjNote });
      setAdjusting(null);
      setAdjQty("");
      setAdjNote("");
      load();
    } catch (err) {
      setFormError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  }

  async function openHistory(item: StockItem) {
    setEditing(null);
    setAdjusting(null);
    try {
      setHistory({ item, rows: await api.get<Movement[]>(`/stock/${item.id}/movements`) });
    } catch (err) {
      setError(errorMessage(err));
    }
  }

  const shown = (items ?? []).filter(
    (i) => (!onlyLow || i.is_low) && `${i.name} ${i.sku ?? ""} ${i.category}`.toLowerCase().includes(search.toLowerCase()),
  );
  const lowCount = (items ?? []).filter((i) => i.is_low && i.is_active).length;
  const set = (k: keyof typeof EMPTY) => (e: React.ChangeEvent<HTMLInputElement>) => setForm({ ...form, [k]: e.target.value });

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="font-display text-2xl font-bold">Inventory</h1>
        {isAdmin && (
          <div className="flex gap-2">
            {!showImport && <button className="btn-secondary" onClick={() => { setShowImport(true); setEditing(null); }}>Import from Excel</button>}
            <button className="btn-primary" onClick={() => { setShowImport(false); openEdit("new"); }}>Add stock item</button>
          </div>
        )}
      </div>

      {isAdmin && showImport && <ImportPanel kind="stock" onClose={() => setShowImport(false)} onImported={load} />}

      {lowCount > 0 && (
        <p className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">
          <b>{lowCount}</b> item{lowCount > 1 ? "s are" : " is"} at or below the low-stock level.
        </p>
      )}

      {editing && (
        <form onSubmit={saveItem} className="card max-w-2xl space-y-3 border-brand">
          <h2 className="font-display font-bold">{editing === "new" ? "New stock item" : `Edit ${editing.name}`}</h2>
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="sm:col-span-2"><label className="label">Name</label><input className="input" value={form.name} onChange={set("name")} required maxLength={150} /></div>
            <div>
              <label className="label">Category</label>
              {newCategory === null ? (
                <div className="flex gap-2">
                  <select className="input" value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value })} required>
                    <option value="">Choose a category…</option>
                    {(categories.includes(form.category) || !form.category ? categories : [form.category, ...categories]).map((c) => (
                      <option key={c} value={c}>{c}</option>
                    ))}
                  </select>
                  {isAdmin && (
                    <button type="button" className="btn-secondary px-3 text-lg leading-none" title="Add a new category" aria-label="Add a new category" onClick={() => setNewCategory("")}>+</button>
                  )}
                </div>
              ) : (
                <div className="flex gap-2">
                  <input
                    className="input" autoFocus maxLength={50} placeholder="New category name"
                    value={newCategory}
                    onChange={(e) => setNewCategory(e.target.value)}
                    onKeyDown={(e) => {
                      if (e.key === "Enter") { e.preventDefault(); addCategory(); }
                      if (e.key === "Escape") setNewCategory(null);
                    }}
                  />
                  <button type="button" className="btn-primary" disabled={busy || !newCategory.trim()} onClick={addCategory}>Add</button>
                  <button type="button" className="btn-secondary" onClick={() => setNewCategory(null)}>Cancel</button>
                </div>
              )}
            </div>
            <div><label className="label">Code / SKU (optional)</label><input className="input" value={form.sku} onChange={set("sku")} maxLength={50} /></div>
            <div><label className="label">Selling price (Rs.)</label><input className="input text-right" inputMode="decimal" value={form.price} onChange={set("price")} required /></div>
            <div><label className="label">Cost price (Rs.)</label><input className="input text-right" inputMode="decimal" value={form.cost} onChange={set("cost")} /></div>
            <div><label className="label">Unit</label><input className="input" value={form.unit} onChange={set("unit")} required maxLength={20} placeholder="pcs, ream, box" /></div>
            <div><label className="label">Warn when stock is at or below</label><input className="input text-right" inputMode="numeric" value={form.low} onChange={set("low")} /></div>
            {editing === "new" && (
              <div><label className="label">Opening quantity</label><input className="input text-right" inputMode="numeric" value={form.qty} onChange={set("qty")} /></div>
            )}
            {editing !== "new" && (
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} /> Active (can be sold)</label>
            )}
          </div>
          {formError && <p className="text-sm text-red-700">{formError}</p>}
          <div className="flex gap-2">
            <button className="btn-primary" disabled={busy}>Save</button>
            <button type="button" className="btn-secondary" onClick={() => setEditing(null)}>Cancel</button>
          </div>
        </form>
      )}

      {adjusting && (
        <form onSubmit={saveAdjust} className="card max-w-lg space-y-3 border-brand">
          <h2 className="font-display font-bold">Change stock: {adjusting.name} (now {adjusting.quantity} {adjusting.unit})</h2>
          <Choice label="Type" value={adjReason} onChange={setAdjReason}
            options={[{ value: "purchase", label: "Stock in (purchase)" }, { value: "adjustment", label: "Correction" }]} />
          <div>
            <label className="label">{adjReason === "purchase" ? "Quantity received" : "Change (use minus for less, e.g. -3)"}</label>
            <input className="input text-right" inputMode="numeric" value={adjQty} onChange={(e) => setAdjQty(e.target.value.replace(/[^\d-]/g, ""))} required />
          </div>
          <div>
            <label className="label">Note {adjReason === "adjustment" ? "(required: why?)" : "(optional: supplier, bill no.)"}</label>
            <input className="input" value={adjNote} onChange={(e) => setAdjNote(e.target.value)} maxLength={255} />
          </div>
          {formError && <p className="text-sm text-red-700">{formError}</p>}
          <div className="flex gap-2">
            <button className="btn-primary" disabled={busy || !/^-?\d+$/.test(adjQty)}>Save</button>
            <button type="button" className="btn-secondary" onClick={() => setAdjusting(null)}>Cancel</button>
          </div>
        </form>
      )}

      {history && (
        <div className="card space-y-2 border-brand">
          <div className="flex items-center justify-between">
            <h2 className="font-display font-bold">Stock history: {history.item.name}</h2>
            <button className="btn-secondary" onClick={() => setHistory(null)}>Close</button>
          </div>
          <div className="max-h-80 overflow-auto">
            <table className="w-full text-sm">
              <thead className="text-left text-xs text-gray-500 uppercase">
                <tr><th className="py-1">When</th><th>Change</th><th>After</th><th>Reason</th><th>Invoice</th><th>Note</th><th>By</th></tr>
              </thead>
              <tbody>
                {history.rows.map((m) => (
                  <tr key={m.id} className="border-t">
                    <td className="py-1 whitespace-nowrap">{dmyTime(m.created_at)}</td>
                    <td className={m.change_qty < 0 ? "text-red-700" : "text-green-700"}>{m.change_qty > 0 ? "+" : ""}{m.change_qty}</td>
                    <td>{m.quantity_after}</td>
                    <td className="capitalize">{m.reason}</td>
                    <td>{m.document_number ?? ""}</td>
                    <td>{m.note ?? ""}</td>
                    <td>{m.user_name}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      <div className="flex flex-wrap items-center gap-4">
        <input className="input max-w-xs" placeholder="Search…" value={search} onChange={(e) => setSearch(e.target.value)} />
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={onlyLow} onChange={(e) => setOnlyLow(e.target.checked)} /> Low stock only</label>
        {isAdmin && <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={showInactive} onChange={(e) => setShowInactive(e.target.checked)} /> Show inactive</label>}
      </div>

      {error && <p className="text-sm text-red-700">{error}</p>}
      {items && (
        <div className="card overflow-x-auto p-0">
          <table className="w-full text-sm">
            <thead className="border-b bg-gray-50 text-left text-xs text-gray-500 uppercase">
              <tr>
                <th className="px-3 py-2">Item</th>
                <th className="px-3 py-2">Category</th>
                <th className="px-3 py-2 text-right">In stock</th>
                <th className="px-3 py-2 text-right">Price</th>
                {isAdmin && <th className="px-3 py-2 text-right">Cost</th>}
                {isAdmin && <th className="px-3 py-2" />}
              </tr>
            </thead>
            <tbody>
              {shown.length === 0 && <tr><td colSpan={6} className="px-3 py-6 text-center text-gray-400">No items.</td></tr>}
              {shown.map((i) => (
                <tr key={i.id} className={`border-b last:border-0 ${i.is_active ? "" : "text-gray-400"}`}>
                  <td className="px-3 py-2">
                    <div className="font-semibold">{i.name}</div>
                    {i.sku && <div className="text-xs text-gray-500">{i.sku}</div>}
                  </td>
                  <td className="px-3 py-2">{i.category}</td>
                  <td className={`px-3 py-2 text-right font-semibold tabular-nums ${i.is_low ? "text-red-700" : ""}`}>
                    {i.quantity} {i.unit}{i.is_low && <span className="ml-1 text-xs">(low)</span>}
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">{money(i.price_cents)}</td>
                  {isAdmin && <td className="px-3 py-2 text-right text-gray-500 tabular-nums">{money(i.cost_cents)}</td>}
                  {isAdmin && (
                    <td className="space-x-2 px-3 py-2 text-right whitespace-nowrap">
                      <button className="text-xs font-semibold text-brand hover:underline"
                        onClick={() => { setAdjusting(i); setEditing(null); setHistory(null); setFormError(""); setAdjReason("purchase"); }}>Stock in / adjust</button>
                      <button className="text-xs font-semibold text-brand hover:underline" onClick={() => openEdit(i)}>Edit</button>
                      <button className="text-xs font-semibold text-brand hover:underline" onClick={() => openHistory(i)}>History</button>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
