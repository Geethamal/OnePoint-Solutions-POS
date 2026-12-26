"use client";

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dmy, rs } from "@/lib/format";
import type { CustomerRow } from "@/lib/types";

type Sort = "spent" | "orders" | "last" | "name";

interface FindReport {
  bills_linked: number;
  new_customers: { name: string | null; phone: string; bills: number }[];
  bills_to_existing: number;
  bills_without_number: number;
  committed: boolean;
}

export default function CustomersPage() {
  const { user } = useAuth();
  const [rows, setRows] = useState<CustomerRow[] | null>(null);
  const [search, setSearch] = useState("");
  const [sort, setSort] = useState<Sort>("spent");
  const [error, setError] = useState("");
  const [showFind, setShowFind] = useState(false);

  const query = search.trim();
  const load = useCallback(() => {
    const p = new URLSearchParams({ sort });
    if (query) p.set("q", query);
    api.get<CustomerRow[]>(`/customers?${p}`).then(setRows).catch((e) => setError(errorMessage(e)));
  }, [sort, query]);
  useEffect(() => {
    const t = setTimeout(load, 250);
    return () => clearTimeout(t);
  }, [load]);

  if (user?.role !== "admin") return <p className="text-red-700">Only an admin can see the customer list.</p>;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="font-display text-2xl font-bold">Customers</h1>
        <button className="btn-secondary" onClick={() => setShowFind((s) => !s)}>Find customers in existing bills</button>
      </div>

      {showFind && <FindInBills onClose={() => setShowFind(false)} onDone={load} />}

      <div className="flex flex-wrap items-center gap-3">
        <input className="input max-w-sm" placeholder="Search name, phone or address…" value={search}
          onChange={(e) => setSearch(e.target.value)} maxLength={100} />
        <label className="flex items-center gap-2 text-sm">
          Sort by
          <select className="input w-auto py-1.5" value={sort} onChange={(e) => setSort(e.target.value as Sort)}>
            <option value="spent">Total spent</option>
            <option value="orders">Number of orders</option>
            <option value="last">Last order</option>
            <option value="name">Name</option>
          </select>
        </label>
      </div>

      {error && <p className="text-red-700">{error}</p>}
      {!rows && !error && <p className="text-gray-500">Loading…</p>}
      {rows && rows.length === 0 && (
        <div className="card text-sm text-gray-500">
          {query ? "No customer matches." : "No customers yet. They are added when a bill with a phone number is saved, or use “Find customers in existing bills”."}
        </div>
      )}
      {rows && rows.length > 0 && (
        <div className="card overflow-x-auto p-0">
          <table className="w-full text-sm">
            <thead className="border-b bg-gray-50 text-left text-xs text-gray-500 uppercase">
              <tr>
                <th className="px-3 py-2">Name</th>
                <th className="px-3 py-2">Phone</th>
                <th className="px-3 py-2 text-right">Orders</th>
                <th className="px-3 py-2 text-right">Total spent</th>
                <th className="px-3 py-2">Last order</th>
                <th className="px-3 py-2 text-right">Unpaid</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((c) => (
                <tr key={c.id} className="border-b last:border-0 hover:bg-gray-50">
                  <td className="px-3 py-2 font-semibold">
                    <Link className="text-brand hover:underline" href={`/customers/view?id=${c.id}`}>
                      {c.name ?? <span className="font-normal text-gray-400">No name</span>}
                    </Link>
                  </td>
                  <td className="px-3 py-2 whitespace-nowrap">{c.phone.split("\n")[0]}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{c.orders}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{rs(c.spent_cents)}</td>
                  <td className="px-3 py-2 whitespace-nowrap">{c.last_order ? dmy(c.last_order) : "–"}</td>
                  <td className={`px-3 py-2 text-right tabular-nums ${c.unpaid_cents > 0 ? "font-semibold text-amber-800" : ""}`}>
                    {c.unpaid_cents > 0 ? rs(c.unpaid_cents) : "–"}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {rows.length === 500 && <p className="p-3 text-xs text-gray-500">Showing the first 500. Search to find others.</p>}
        </div>
      )}
      <p className="text-xs text-gray-500">Total spent = money received on invoices that are not void.</p>
    </div>
  );
}

/** One-time: build customers from bills saved before the list existed. Preview first, then confirm. */
function FindInBills({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [report, setReport] = useState<FindReport | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  const run = useCallback(async (commit: boolean) => {
    setBusy(true);
    setError("");
    try {
      const r = await api.post<FindReport>("/customers/find-in-bills", { commit });
      setReport(r);
      if (commit) onDone();
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  }, [onDone]);

  useEffect(() => {
    let stale = false;
    api.post<FindReport>("/customers/find-in-bills", { commit: false })
      .then((r) => !stale && setReport(r))
      .catch((e) => !stale && setError(errorMessage(e)));
    return () => { stale = true; };
  }, []);

  const nothing = report && report.bills_linked === 0;

  return (
    <section className="card space-y-3 border-brand">
      <div className="flex items-center justify-between">
        <h2 className="font-display font-bold">Find customers in existing bills</h2>
        <button className="text-sm text-gray-500 hover:underline" onClick={onClose}>Close</button>
      </div>
      <p className="text-sm text-gray-600">
        Looks at invoices and quotations that are not linked to a customer yet, groups them by phone number and uses
        the newest bill&apos;s name and address. Bills are only linked; what they say is never changed.
      </p>
      {error && <p className="text-sm text-red-700">{error}</p>}
      {!report && !error && <p className="text-sm text-gray-500">Checking bills…</p>}

      {report && report.committed && (
        <p className="rounded-md bg-green-50 p-3 text-sm text-green-800">
          Done: {report.new_customers.length} customer{report.new_customers.length === 1 ? "" : "s"} added and{" "}
          {report.bills_linked} bill{report.bills_linked === 1 ? "" : "s"} linked.
        </p>
      )}

      {report && !report.committed && nothing && (
        <p className="text-sm text-gray-700">Nothing to do: every bill with a phone number is already linked to a customer.</p>
      )}

      {report && !report.committed && !nothing && (
        <>
          <ul className="list-disc pl-5 text-sm">
            <li><b>{report.new_customers.length}</b> new customer{report.new_customers.length === 1 ? "" : "s"} will be added</li>
            <li><b>{report.bills_linked}</b> bill{report.bills_linked === 1 ? "" : "s"} will be linked
              {report.bills_to_existing > 0 && <> ({report.bills_to_existing} to customers already in the list)</>}</li>
          </ul>
          {report.new_customers.length > 0 && (
            <div className="max-h-72 overflow-y-auto rounded-md border">
              <table className="w-full text-sm">
                <thead className="sticky top-0 border-b bg-gray-50 text-left text-xs text-gray-500 uppercase">
                  <tr><th className="px-3 py-1.5">Name</th><th className="px-3 py-1.5">Phone</th><th className="px-3 py-1.5 text-right">Bills</th></tr>
                </thead>
                <tbody>
                  {report.new_customers.map((c, i) => (
                    <tr key={i} className="border-b last:border-0">
                      <td className="px-3 py-1.5">{c.name ?? <span className="text-gray-400">No name</span>}</td>
                      <td className="px-3 py-1.5 whitespace-pre-line">{c.phone}</td>
                      <td className="px-3 py-1.5 text-right">{c.bills}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <div className="flex gap-2">
            <button className="btn-primary" disabled={busy} onClick={() => run(true)}>
              {busy ? "Saving…" : `Add ${report.new_customers.length} customer${report.new_customers.length === 1 ? "" : "s"} and link bills`}
            </button>
            <button className="btn-secondary" onClick={onClose}>Cancel</button>
          </div>
        </>
      )}
      {report && report.bills_without_number > 0 && (
        <p className="text-xs text-gray-500">
          {report.bills_without_number} bill{report.bills_without_number === 1 ? " has" : "s have"} a phone box without a full
          number (9+ digits) and stay{report.bills_without_number === 1 ? "s" : ""} as walk-in.
        </p>
      )}
    </section>
  );
}
