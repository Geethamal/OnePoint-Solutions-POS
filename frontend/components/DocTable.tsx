import Link from "next/link";
import { docDate, money } from "@/lib/format";
import type { DocStatus, DocSummary, DocType } from "@/lib/types";

const STATUS_STYLE: Record<DocStatus, string> = {
  paid: "bg-green-100 text-green-800",
  unpaid: "bg-amber-100 text-amber-800",
  void: "bg-red-100 text-red-700 line-through",
  open: "bg-blue-100 text-blue-800",
  converted: "bg-gray-200 text-gray-700",
};

export function StatusBadge({ status }: { status: DocStatus }) {
  return <span className={`rounded px-2 py-0.5 text-xs font-semibold uppercase ${STATUS_STYLE[status]}`}>{status}</span>;
}

export function DocTable({ type, docs }: { type: DocType; docs: DocSummary[] }) {
  if (docs.length === 0) {
    return <div className="card text-sm text-gray-500">Nothing here yet.</div>;
  }
  const base = type === "invoice" ? "/invoices" : "/quotations";
  return (
    <div className="card overflow-x-auto p-0">
      <table className="w-full text-sm">
        <thead className="border-b bg-gray-50 text-left text-xs text-gray-500 uppercase">
          <tr>
            <th className="px-3 py-2">No.</th>
            <th className="px-3 py-2">Date</th>
            <th className="px-3 py-2">Customer</th>
            <th className="px-3 py-2 text-right">Total</th>
            {type === "invoice" && <th className="px-3 py-2 text-right">Balance</th>}
            <th className="px-3 py-2">Status</th>
            <th className="px-3 py-2">By</th>
          </tr>
        </thead>
        <tbody>
          {docs.map((d) => (
            <tr key={d.id} className="border-b last:border-0 hover:bg-gray-50">
              <td className="px-3 py-2 font-semibold">
                <Link className="text-brand hover:underline" href={`${base}/view?id=${d.id}`}>{d.number}</Link>
              </td>
              <td className="px-3 py-2 whitespace-nowrap">
                {docDate(d)}
                {d.entered_at && <span className="ml-1 rounded bg-gray-100 px-1 text-[10px] text-gray-500 uppercase" title="Old bill entered later">old</span>}
              </td>
              <td className="px-3 py-2">{d.customer_name ?? <span className="text-gray-400">Walk-in</span>}</td>
              <td className="px-3 py-2 text-right tabular-nums">{money(d.total_cents)}</td>
              {type === "invoice" && (
                <td className="px-3 py-2 text-right tabular-nums">
                  {d.status === "void" ? "–" : money(Math.max(0, Number(d.total_cents) - Number(d.paid_cents)))}
                </td>
              )}
              <td className="px-3 py-2"><StatusBadge status={d.status} /></td>
              <td className="px-3 py-2 text-gray-500">{d.created_by_name}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
