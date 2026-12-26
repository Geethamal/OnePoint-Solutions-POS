"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import type { DocSummary, DocType } from "@/lib/types";
import { DocTable } from "./DocTable";

/** Searchable list of invoices or quotations. */
export function DocList({ type }: { type: DocType }) {
  const { user } = useAuth();
  const [q, setQ] = useState("");
  const [status, setStatus] = useState("");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [docs, setDocs] = useState<DocSummary[] | null>(null);
  const [error, setError] = useState("");

  useEffect(() => {
    const params = new URLSearchParams();
    if (q.trim()) params.set("q", q.trim());
    if (status) params.set("status", status);
    if (from) params.set("from", from);
    if (to) params.set("to", to);
    const t = setTimeout(() => {
      api
        .get<DocSummary[]>(`/${type === "invoice" ? "invoices" : "quotations"}?${params}`)
        .then((d) => {
          setDocs(d);
          setError("");
        })
        .catch((e) => setError(errorMessage(e)));
    }, 250);
    return () => clearTimeout(t);
  }, [q, status, from, to, type]);

  const statuses = type === "invoice" ? ["paid", "unpaid", "void"] : ["open", "converted"];

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="font-display text-2xl font-bold">{type === "invoice" ? "Invoices" : "Quotations"}</h1>
        <div className="flex gap-2">
          {user?.role === "admin" && (
            <>
              <Link href="/import" className="btn-secondary">Import CSV</Link>
              <Link href={type === "invoice" ? "/invoices/old" : "/quotations/old"} className="btn-secondary">
                Enter old {type}
              </Link>
            </>
          )}
          <Link href={type === "invoice" ? "/invoices/new" : "/quotations/new"} className="btn-primary">
            New {type}
          </Link>
        </div>
      </div>
      <div className="card grid gap-3 sm:grid-cols-4">
        <div>
          <label className="label" htmlFor="q">Search</label>
          <input id="q" className="input" placeholder="Number, name or phone" value={q} onChange={(e) => setQ(e.target.value)} />
        </div>
        <div>
          <label className="label" htmlFor="st">Status</label>
          <select id="st" className="input capitalize" value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">All</option>
            {statuses.map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
        </div>
        <div>
          <label className="label" htmlFor="from">From</label>
          <input id="from" type="date" className="input" value={from} onChange={(e) => setFrom(e.target.value)} />
        </div>
        <div>
          <label className="label" htmlFor="to">To</label>
          <input id="to" type="date" className="input" value={to} onChange={(e) => setTo(e.target.value)} />
        </div>
      </div>
      {error && <p className="text-sm text-red-700">{error}</p>}
      {docs ? <DocTable type={type} docs={docs} /> : !error && <p className="text-gray-500">Loading…</p>}
      {docs?.length === 300 && <p className="text-xs text-gray-500">Showing the latest 300. Narrow the dates to see older ones.</p>}
    </div>
  );
}
