"use client";

import { useEffect, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { moneyInput, parseMoney } from "@/lib/format";
import type { Prices, Role, Shop } from "@/lib/types";
import { useSettings } from "@/lib/useSettings";

function useSaver() {
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);
  const [busy, setBusy] = useState(false);
  async function save(fn: () => Promise<unknown>, okText = "Saved.") {
    setBusy(true);
    setMsg(null);
    try {
      await fn();
      setMsg({ ok: true, text: okText });
    } catch (e) {
      setMsg({ ok: false, text: errorMessage(e) });
    } finally {
      setBusy(false);
    }
  }
  const view = msg && <p className={`text-sm ${msg.ok ? "text-green-700" : "text-red-700"}`} role="status">{msg.text}</p>;
  return { save, busy, view };
}

export default function SettingsPage() {
  const { user } = useAuth();
  const { settings, reload } = useSettings();
  if (user?.role !== "admin") return <p>Only an admin can open settings.</p>;
  if (!settings) return <p className="text-gray-500">Loading…</p>;
  return (
    <div className="max-w-4xl space-y-6">
      <h1 className="font-display text-2xl font-bold">Settings</h1>
      <ShopForm initial={settings.shop} />
      <PriceForm initial={settings.prices} examples={settings.prices_are_examples} onSaved={reload} />
      {settings.sequences && <NumberingForm initial={settings.sequences} />}
      <Users />
    </div>
  );
}

function ShopForm({ initial }: { initial: Shop }) {
  const [shop, setShop] = useState(initial);
  const { save, busy, view } = useSaver();
  const field = (k: keyof Shop, label: string, wide = false) => (
    <div className={wide ? "sm:col-span-2" : ""}>
      <label className="label" htmlFor={`shop-${k}`}>{label}</label>
      <input id={`shop-${k}`} className="input" value={shop[k]} onChange={(e) => setShop({ ...shop, [k]: e.target.value })} />
    </div>
  );
  return (
    <section className="card space-y-3">
      <h2 className="font-display text-lg font-bold">Shop details (printed on invoices)</h2>
      <div className="grid gap-3 sm:grid-cols-2">
        {field("name", "Shop name")}
        {field("tagline", "Tagline (e.g. PRINTING | SOFTWARE | STATIONERY)")}
        {field("address", "Address", true)}
        {field("phone", "Phone")}
        {field("email", "Email")}
        {field("social", "Social media (e.g. @yourshop)")}
        {field("invoice_footer", "Footer message (optional)")}
        {field("quotation_message", "Message on quotations (e.g. advance payment terms)")}
        <div className="sm:col-span-2">
          <label className="label" htmlFor="shop-bank">Bank details (one item per line)</label>
          <textarea id="shop-bank" className="input" rows={4} value={shop.bank_details}
            onChange={(e) => setShop({ ...shop, bank_details: e.target.value })} />
        </div>
      </div>
      <p className="text-xs text-gray-500">Logo: replace the file <code>logo.png</code> in the website folder (see the setup guide).</p>
      {view}
      <button className="btn-primary" disabled={busy} onClick={() => save(() => api.put("/settings/shop", shop))}>Save shop details</button>
    </section>
  );
}

/** All prices are shown and typed in rupees, stored in cents. */
function PriceForm({ initial, examples, onSaved }: { initial: Prices; examples: boolean; onSaved: () => void }) {
  const toText = (o: Record<string, number>) => Object.fromEntries(Object.entries(o).map(([k, v]) => [k, moneyInput(v)]));
  const [paper, setPaper] = useState(toText(initial.print.paper));
  const [rates, setRates] = useState(toText(initial.print.rates));
  const [card, setCard] = useState(toText(initial.card));
  const [lam, setLam] = useState(toText(initial.lamination));
  const [leafA5, setLeafA5] = useState(toText(initial.leaflet.A5));
  const [leafA4, setLeafA4] = useState(toText(initial.leaflet.A4));
  const { save, busy, view } = useSaver();

  const rateLabels = { bw_single: "B&W one side", bw_double: "B&W both sides", colour_single: "Colour one side", colour_double: "Colour both sides" };

  function grid(values: Record<string, string>, set: (v: Record<string, string>) => void, labels: Record<string, string>, idPrefix = "p") {
    return (
      <div className="grid gap-3 sm:grid-cols-4">
        {Object.entries(labels).map(([k, label]) => (
          <div key={k}>
            <label className="label" htmlFor={`${idPrefix}-${k}`}>{label}</label>
            <input id={`${idPrefix}-${k}`} className={`input text-right ${parseMoney(values[k] ?? "") === null ? "border-red-400" : ""}`}
              inputMode="decimal" value={values[k] ?? ""} onChange={(e) => set({ ...values, [k]: e.target.value })} />
          </div>
        ))}
      </div>
    );
  }

  function toCents(o: Record<string, string>) {
    const out: Record<string, number> = {};
    for (const [k, v] of Object.entries(o)) {
      const c = parseMoney(v);
      if (c === null) throw new Error("Every price must be a number like 5 or 2.50");
      out[k] = c;
    }
    return out;
  }

  return (
    <section className="card space-y-4">
      <h2 className="font-display text-lg font-bold">Price list (Rs.)</h2>
      {examples && (
        <p className="rounded-md bg-amber-50 p-2 text-sm text-amber-900">These are example prices. Change them to your real prices and save.</p>
      )}
      <div>
        <h3 className="mb-1 font-semibold">Photocopy & printout: paper price per sheet</h3>
        {grid(paper, setPaper, { A4: "A4", A3: "A3", A5: "A5", Legal: "Legal" }, "paper")}
      </div>
      <div>
        <h3 className="mb-1 font-semibold">Photocopy & printout: print price per copy</h3>
        <p className="mb-2 text-xs text-gray-500">Price per copy = paper price + print price</p>
        {grid(rates, setRates, rateLabels, "rate")}
      </div>
      <div>
        <h3 className="mb-1 font-semibold">Business cards: price per card</h3>
        <p className="mb-2 text-xs text-gray-500">Price per card = base + each option chosen</p>
        {grid(card, setCard, {
          base: "Base price", double_side: "+ Both sides", full_colour: "+ Full colour", half_colour: "+ Half colour",
          lam_matt: "+ Matt lamination", lam_transparent: "+ Transparent lam.", corner_cut: "+ Corner cut",
        }, "card")}
      </div>
      <div>
        <h3 className="mb-1 font-semibold">Lamination: price per piece</h3>
        {grid(lam, setLam, { A3: "A3", A4: "A4", "4R": "4R", ID: "ID" }, "lam")}
      </div>
      <div>
        <h3 className="mb-1 font-semibold">Leaflets A5: price per leaflet</h3>
        {grid(leafA5, setLeafA5, rateLabels, "leafA5")}
      </div>
      <div>
        <h3 className="mb-1 font-semibold">Leaflets A4: price per leaflet</h3>
        <p className="mb-2 text-xs text-gray-500">Custom-size leaflets are priced by the cashier on the bill.</p>
        {grid(leafA4, setLeafA4, rateLabels, "leafA4")}
      </div>
      {view}
      <button className="btn-primary" disabled={busy} onClick={() => save(async () => {
        await api.put("/settings/prices", {
          print: { paper: toCents(paper), rates: toCents(rates) },
          card: toCents(card),
          lamination: toCents(lam),
          leaflet: { A5: toCents(leafA5), A4: toCents(leafA4) },
        });
        onSaved();
      }, "Prices saved.")}>Save prices</button>
    </section>
  );
}

function NumberingForm({ initial }: { initial: { invoice: number; quotation: number } }) {
  const [inv, setInv] = useState(String(initial.invoice));
  const [quo, setQuo] = useState(String(initial.quotation));
  const { save, busy, view } = useSaver();
  return (
    <section className="card space-y-3">
      <h2 className="font-display text-lg font-bold">Numbering</h2>
      <p className="text-sm text-gray-600">Continue from your old bill book. E.g. if your last invoice was 00117, enter 118.</p>
      <div className="grid max-w-md gap-3 sm:grid-cols-2">
        <div><label className="label" htmlFor="ninv">Next invoice number</label>
          <input id="ninv" className="input" inputMode="numeric" value={inv} onChange={(e) => setInv(e.target.value.replace(/\D/g, ""))} /></div>
        <div><label className="label" htmlFor="nquo">Next quotation number</label>
          <input id="nquo" className="input" inputMode="numeric" value={quo} onChange={(e) => setQuo(e.target.value.replace(/\D/g, ""))} /></div>
      </div>
      {view}
      <button className="btn-primary" disabled={busy}
        onClick={() => save(() => api.put("/settings/numbering", { invoice: Number(inv), quotation: Number(quo) }))}>Save numbering</button>
    </section>
  );
}

interface StaffUser { id: number; username: string; full_name: string; role: Role; is_active: boolean }

function Users() {
  const { user: me } = useAuth();
  const [users, setUsers] = useState<StaffUser[]>([]);
  const [form, setForm] = useState({ username: "", full_name: "", role: "cashier" as Role, password: "" });
  const [resetFor, setResetFor] = useState<StaffUser | null>(null);
  const [newPassword, setNewPassword] = useState("");
  const { save, busy, view } = useSaver();

  const load = () => { api.get<StaffUser[]>("/users").then(setUsers).catch(() => {}); };
  useEffect(load, []);

  return (
    <section className="card space-y-4">
      <h2 className="font-display text-lg font-bold">Staff accounts</h2>
      <table className="w-full text-sm">
        <thead className="text-left text-xs text-gray-500 uppercase"><tr><th className="py-1">Name</th><th>Username</th><th>Role</th><th>Status</th><th /></tr></thead>
        <tbody>
          {users.map((u) => (
            <tr key={u.id} className={`border-t ${u.is_active ? "" : "text-gray-400"}`}>
              <td className="py-2">{u.full_name}</td>
              <td>{u.username}</td>
              <td className="capitalize">{u.role}</td>
              <td>{u.is_active ? "Active" : "Disabled"}</td>
              <td className="space-x-3 text-right">
                <button className="text-xs font-semibold text-brand hover:underline" onClick={() => { setResetFor(u); setNewPassword(""); }}>Reset password</button>
                {u.id !== me?.id && (
                  <button className="text-xs font-semibold text-brand hover:underline"
                    onClick={() => save(async () => { await api.put(`/users/${u.id}`, { is_active: !u.is_active }); load(); })}>
                    {u.is_active ? "Disable" : "Enable"}
                  </button>
                )}
              </td>
            </tr>
          ))}
        </tbody>
      </table>

      {resetFor && (
        <div className="flex flex-wrap items-end gap-2 rounded-md bg-gray-50 p-3">
          <div className="flex-1">
            <label className="label" htmlFor="newpw">New password for {resetFor.full_name} (at least 10 characters)</label>
            <input id="newpw" type="password" className="input" autoComplete="new-password" value={newPassword} onChange={(e) => setNewPassword(e.target.value)} />
          </div>
          <button className="btn-primary" disabled={busy || newPassword.length < 10}
            onClick={() => save(async () => { await api.put(`/users/${resetFor.id}`, { password: newPassword }); setResetFor(null); }, "Password changed.")}>Save</button>
          <button className="btn-secondary" onClick={() => setResetFor(null)}>Cancel</button>
        </div>
      )}

      <form className="grid gap-3 border-t pt-4 sm:grid-cols-5"
        onSubmit={(e) => { e.preventDefault(); save(async () => { await api.post("/users", form); setForm({ username: "", full_name: "", role: "cashier", password: "" }); load(); }, "Account created."); }}>
        <div className="sm:col-span-5 font-semibold">Add a staff member</div>
        <input className="input" placeholder="Full name" value={form.full_name} onChange={(e) => setForm({ ...form, full_name: e.target.value })} required />
        <input className="input" placeholder="Username" value={form.username} onChange={(e) => setForm({ ...form, username: e.target.value })} required />
        <select className="input" value={form.role} onChange={(e) => setForm({ ...form, role: e.target.value as Role })}>
          <option value="cashier">Cashier</option><option value="admin">Admin</option>
        </select>
        <input className="input" type="password" placeholder="Password (10+ chars)" autoComplete="new-password" value={form.password}
          onChange={(e) => setForm({ ...form, password: e.target.value })} required />
        <button className="btn-primary" disabled={busy}>Add</button>
      </form>
      {view}
    </section>
  );
}
