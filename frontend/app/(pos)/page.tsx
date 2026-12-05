"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { isoDate, rs } from "@/lib/format";
import type { DocSummary } from "@/lib/types";
import { DocTable } from "@/components/DocTable";

export default function Home() {
  const [today, setToday] = useState<DocSummary[] | null>(null);
  const [error, setError] = useState("");

  useEffect(() => {
    const d = isoDate();
    api.get<DocSummary[]>(`/invoices?from=${d}&to=${d}`).then(setToday).catch((e) => setError(errorMessage(e)));
  }, []);

  const valid = (today ?? []).filter((d) => d.status !== "void");
  const total = valid.reduce((s, d) => s + Number(d.total_cents), 0);

  return (
    <div className="space-y-6">
      <div className="grid gap-3 sm:grid-cols-2">
        <Link href="/invoices/new" className="card block border-l-4 border-l-brand p-5 hover:shadow-md">
          <div className="font-display text-lg font-bold text-brand">New invoice</div>
          <div className="text-sm text-gray-500">Bill a customer and take payment</div>
        </Link>
        <Link href="/quotations/new" className="card block border-l-4 border-l-accent p-5 hover:shadow-md">
          <div className="font-display text-lg font-bold text-gray-800">New quotation</div>
          <div className="text-sm text-gray-500">Give a customer a price before the job</div>
        </Link>
      </div>

      <section>
        <div className="mb-2 flex items-baseline justify-between">
          <h2 className="font-display text-lg font-bold">Today&apos;s invoices</h2>
          {today && <span className="text-sm text-gray-600">{valid.length} invoices · {rs(total)}</span>}
        </div>
        {error && <p className="text-sm text-red-700">{error}</p>}
        {today && <DocTable type="invoice" docs={today} />}
      </section>
    </div>
  );
}
