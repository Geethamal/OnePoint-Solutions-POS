"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { Suspense, useCallback, useEffect, useState } from "react";
import { StatusBadge } from "@/components/DocTable";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dmy, docDate, money, rs } from "@/lib/format";
import { PREFILL_KEY } from "@/lib/phone";
import type { CustomerDetail } from "@/lib/types";

// The customer id comes from the address (?id=12), which is only known in the browser.
export default function Page() {
  return (
    <Suspense fallback={<p className="text-gray-500">Loading…</p>}>
      <CustomerView />
    </Suspense>
  );
}

function CustomerView() {
  const id = Number(useSearchParams().get("id"));
  const router = useRouter();
  const { user } = useAuth();
  const [c, setC] = useState<CustomerDetail | null>(null);
  const [error, setError] = useState("");
  const [editing, setEditing] = useState(false);
  const [form, setForm] = useState({ name: "", phone: "", address: "", notes: "" });
  const [formError, setFormError] = useState("");
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    api.get<CustomerDetail>(`/customers/${id}`).then(setC).catch((e) => setError(errorMessage(e)));
  }, [id]);
  useEffect(load, [load]);

  if (user?.role !== "admin") return <p className="text-red-700">Only an admin can see customer details.</p>;
  if (error) return <p className="text-red-700">{error}</p>;
  if (!c) return <p className="text-gray-500">Loading…</p>;

  const t = c.totals;

  function startEdit() {
    if (!c) return;
    setForm({ name: c.name ?? "", phone: c.phone, address: c.address ?? "", notes: c.notes ?? "" });
    setFormError("");
    setEditing(true);
  }

  async function save(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setFormError("");
    try {
      setC(await api.put<CustomerDetail>(`/customers/${id}`, form));
      setEditing(false);
    } catch (err) {
      setFormError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  }

  function newBill(type: "invoices" | "quotations") {
    if (!c) return;
    sessionStorage.setItem(PREFILL_KEY, JSON.stringify({ name: c.name ?? "", phone: c.phone, address: c.address ?? "" }));
    router.push(`/${type}/new`);
  }

  const set = (k: keyof typeof form) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) =>
    setForm({ ...form, [k]: e.target.value });

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link href="/customers" className="text-sm text-brand hover:underline">← Customers</Link>
          <h1 className="font-display text-2xl font-bold">{c.name ?? c.phone.split("\n")[0]}</h1>
        </div>
        <div className="flex flex-wrap gap-2">
          <button className="btn-primary" onClick={() => newBill("invoices")}>New invoice for this customer</button>
          <button className="btn-secondary" onClick={() => newBill("quotations")}>New quotation</button>
        </div>
      </div>

      <div className="grid gap-4 lg:grid-cols-[1fr_1fr]">
        {!editing ? (
          <div className="card space-y-2 text-sm">
            <div className="flex items-center justify-between">
              <h2 className="font-display font-bold">Details</h2>
              <button className="btn-secondary px-3 py-1 text-sm" onClick={startEdit}>Edit</button>
            </div>
            <Row label="Name">{c.name ?? <span className="text-gray-400">–</span>}</Row>
            <Row label="Phone"><span className="whitespace-pre-line">{c.phone}</span></Row>
            <Row label="Address"><span className="whitespace-pre-line">{c.address ?? <span className="text-gray-400">–</span>}</span></Row>
            <Row label="Notes"><span className="whitespace-pre-line">{c.notes ?? <span className="text-gray-400">–</span>}</span></Row>
            <p className="pt-1 text-xs text-gray-500">
              Added {dmy(c.created_at)} by {c.created_by_name}{c.updated_at && <> · last changed {dmy(c.updated_at)}</>}
            </p>
          </div>
        ) : (
          <form onSubmit={save} className="card space-y-3 border-brand">
            <h2 className="font-display font-bold">Edit details</h2>
            <div><label className="label" htmlFor="n">Name</label><input id="n" className="input" value={form.name} onChange={set("name")} maxLength={100} /></div>
            <div><label className="label" htmlFor="p">Phone number(s)</label><textarea id="p" className="input" rows={2} value={form.phone} onChange={set("phone")} maxLength={100} required /></div>
            <div><label className="label" htmlFor="a">Address</label><textarea id="a" className="input" rows={2} value={form.address} onChange={set("address")} maxLength={250} /></div>
            <div>
              <label className="label" htmlFor="no">Notes (not printed; shown when making a bill)</label>
              <textarea id="no" className="input" rows={2} value={form.notes} onChange={set("notes")} maxLength={500}
                placeholder="e.g. Regular customer – 5% off bulk orders" />
            </div>
            <p className="text-xs text-gray-500">Old bills keep the details they were printed with.</p>
            {formError && <p className="text-sm text-red-700">{formError}</p>}
            <div className="flex gap-2">
              <button className="btn-primary" disabled={busy}>{busy ? "Saving…" : "Save"}</button>
              <button type="button" className="btn-secondary" onClick={() => setEditing(false)}>Cancel</button>
            </div>
          </form>
        )}

        <div className="card grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
          <Stat label="Total spent" value={rs(t.spent_cents)} />
          <Stat label="Invoices" value={String(t.orders)} />
          <Stat label="Average order" value={rs(t.average_cents)} />
          <Stat label="Unpaid" value={t.unpaid_cents > 0 ? rs(t.unpaid_cents) : "None"} warn={t.unpaid_cents > 0} />
          <Stat label="First order" value={t.first_order ? dmy(t.first_order) : "–"} />
          <Stat label="Last order" value={t.last_order ? dmy(t.last_order) : "–"} />
          <Stat label="Quotations" value={t.quotations ? `${t.quotations} (${t.quotations_converted} became invoices)` : "0"} />
        </div>
      </div>

      <h2 className="font-display text-lg font-bold">Order history</h2>
      {c.documents.length === 0 ? (
        <div className="card text-sm text-gray-500">No bills yet.</div>
      ) : (
        <div className="card overflow-x-auto p-0">
          <table className="w-full text-sm">
            <thead className="border-b bg-gray-50 text-left text-xs text-gray-500 uppercase">
              <tr>
                <th className="px-3 py-2">Date</th>
                <th className="px-3 py-2">Bill</th>
                <th className="px-3 py-2 text-right">Total</th>
                <th className="px-3 py-2 text-right">Paid</th>
                <th className="px-3 py-2">Status</th>
              </tr>
            </thead>
            <tbody>
              {c.documents.map((d) => (
                <tr key={d.id} className="border-b last:border-0 hover:bg-gray-50">
                  <td className="px-3 py-2 whitespace-nowrap">{docDate(d)}</td>
                  <td className="px-3 py-2">
                    <Link className="font-semibold text-brand hover:underline" href={`/${d.type === "invoice" ? "invoices" : "quotations"}/view?id=${d.id}`}>
                      {d.type === "invoice" ? "Invoice" : "Quotation"} {d.number}
                    </Link>
                  </td>
                  <td className="px-3 py-2 text-right tabular-nums">{money(d.total_cents)}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{d.type === "invoice" && d.status !== "void" ? money(d.paid_cents) : "–"}</td>
                  <td className="px-3 py-2"><StatusBadge status={d.status} /></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}

function Row({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="grid grid-cols-[80px_1fr] gap-2">
      <span className="text-gray-500">{label}</span>
      <span>{children}</span>
    </div>
  );
}

function Stat({ label, value, warn = false }: { label: string; value: string; warn?: boolean }) {
  return (
    <div>
      <div className="text-xs text-gray-500 uppercase">{label}</div>
      <div className={`font-semibold ${warn ? "text-amber-800" : ""}`}>{value}</div>
    </div>
  );
}
