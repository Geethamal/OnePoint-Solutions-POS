"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useEffect, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dmy, dmyTime, parseMoney, rs } from "@/lib/format";
import type { Doc, DocType } from "@/lib/types";
import { useSettings } from "@/lib/useSettings";
import { Choice } from "./Choice";
import { StatusBadge } from "./DocTable";
import { PrintA4 } from "./PrintA4";
import { PrintReceipt } from "./PrintReceipt";

/** Print using the A4 design or the 80 mm receipt. */
function printAs(kind: "a4" | "receipt") {
  const style = document.createElement("style");
  style.textContent = kind === "a4" ? "@page { size: A4; margin: 0; }" : "@page { size: 80mm auto; margin: 0; }";
  document.head.appendChild(style);
  document.body.dataset.print = kind;
  const cleanup = () => {
    style.remove();
    delete document.body.dataset.print;
    window.removeEventListener("afterprint", cleanup);
  };
  window.addEventListener("afterprint", cleanup);
  window.print();
}

export function DocumentView({ type }: { type: DocType }) {
  const params = useSearchParams();
  const router = useRouter();
  const id = Number(params.get("id"));
  const justSaved = params.get("new") === "1";
  const { user } = useAuth();
  const { settings } = useSettings();

  const [doc, setDoc] = useState<Doc | null>(null);
  const [error, setError] = useState("");
  const [panel, setPanel] = useState<"none" | "pay" | "void" | "convert">("none");
  const [amount, setAmount] = useState("");
  const [method, setMethod] = useState<"cash" | "card" | "bank">("cash");
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState("");
  const [changeDue, setChangeDue] = useState(0);

  const path = type === "invoice" ? "/invoices" : "/quotations";

  const validId = Number.isInteger(id) && id > 0;

  useEffect(() => {
    if (!validId) return;
    api.get<Doc>(`${path}/${id}`).then(setDoc).catch((e) => setError(errorMessage(e)));
  }, [id, path, validId]);

  if (!validId) return <p className="text-red-700">No document selected.</p>;

  async function run(action: () => Promise<void>) {
    setBusy(true);
    setActionError("");
    try {
      await action();
      setPanel("none");
      setAmount("");
      setReason("");
    } catch (e) {
      setActionError(errorMessage(e));
    } finally {
      setBusy(false);
    }
  }

  const amountCents = parseMoney(amount);

  const recordPayment = () =>
    run(async () => {
      const d = await api.post<Doc>(`/invoices/${id}/payments`, { amount_cents: amountCents, payment_method: method });
      setDoc(d);
      setChangeDue(d.change_due_cents ?? 0);
    });

  const voidInvoice = () =>
    run(async () => {
      setDoc(await api.post<Doc>(`/invoices/${id}/void`, { reason }));
    });

  const convert = () =>
    run(async () => {
      const inv = await api.post<Doc>(`/quotations/${id}/convert`, {
        paid_cents: amount.trim() === "" ? 0 : amountCents,
        payment_method: amount.trim() === "" ? null : method,
      });
      router.push(`/invoices/view?id=${inv.id}&new=1`);
    });

  if (error) return <p className="text-red-700">{error}</p>;
  if (!doc || !settings) return <p className="text-gray-500">Loading…</p>;

  const isInvoice = doc.type === "invoice";
  const canPay = isInvoice && doc.status === "unpaid";

  return (
    <div className="space-y-4">
      <div className="no-print flex flex-wrap items-center gap-3">
        <h1 className="font-display text-2xl font-bold">{isInvoice ? "Invoice" : "Quotation"} {doc.number}</h1>
        <StatusBadge status={doc.status} />
        <div className="flex-1" />
        <button className="btn-primary" onClick={() => printAs("a4")}>Print A4</button>
        <button className="btn-secondary" onClick={() => printAs("receipt")}>Print receipt</button>
        {canPay && <button className="btn-secondary" onClick={() => setPanel("pay")}>Record payment</button>}
        {!isInvoice && doc.status === "open" && <button className="btn-secondary" onClick={() => setPanel("convert")}>Convert to invoice</button>}
        {isInvoice && doc.status !== "void" && user?.role === "admin" && (
          <button className="btn-secondary text-red-700" onClick={() => setPanel("void")}>Void</button>
        )}
      </div>

      <div className="no-print space-y-2">
        {justSaved && <p className="rounded-md bg-green-50 p-3 text-sm font-semibold text-green-800">Saved.</p>}
        {isInvoice && doc.change_cents > 0 && justSaved && (
          <p className="rounded-md bg-green-100 p-3 text-lg font-bold text-green-900">Change to give: {rs(doc.change_cents)}</p>
        )}
        {changeDue > 0 && <p className="rounded-md bg-green-100 p-3 text-lg font-bold text-green-900">Change to give: {rs(changeDue)}</p>}
        {doc.status === "void" && (
          <p className="rounded-md bg-red-50 p-3 text-sm text-red-800">
            Voided by {doc.voided_by_name} on {dmyTime(doc.voided_at)}. Reason: {doc.void_reason}
          </p>
        )}
        {doc.quotation_number && (
          <p className="text-sm text-gray-600">From quotation <Link className="text-brand underline" href={`/quotations/view?id=${doc.quotation_id}`}>{doc.quotation_number}</Link></p>
        )}
        {doc.invoice_number && (
          <p className="text-sm text-gray-600">Converted to invoice <Link className="text-brand underline" href={`/invoices/view?id=${doc.invoice_id}`}>{doc.invoice_number}</Link></p>
        )}
        {doc.entered_at ? (
          <p className="text-xs text-gray-500">
            Old {isInvoice ? "invoice" : "quotation"} dated {dmy(doc.created_at)}, entered later on {dmyTime(doc.entered_at)} by {doc.created_by_name}
          </p>
        ) : (
          <p className="text-xs text-gray-500">Created {dmyTime(doc.created_at)} by {doc.created_by_name}</p>
        )}
      </div>

      {panel !== "none" && (
        <div className="no-print card max-w-lg space-y-3 border-brand">
          {(panel === "pay" || panel === "convert") && (
            <>
              <h2 className="font-display font-bold">
                {panel === "pay" ? `Record payment · balance ${rs(doc.balance_cents)}` : `Convert to invoice · total ${rs(doc.total_cents)}`}
              </h2>
              <Choice label="Payment method" value={method} onChange={setMethod}
                options={[{ value: "cash", label: "Cash" }, { value: "card", label: "Card" }, { value: "bank", label: "Bank transfer" }]} />
              <div>
                <label className="label" htmlFor="amt">Amount received (Rs.){panel === "convert" ? ", leave empty if not paid yet" : ""}</label>
                <div className="flex gap-2">
                  <input id="amt" className="input text-right" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
                  <button type="button" className="btn-secondary"
                    onClick={() => setAmount(((panel === "pay" ? doc.balance_cents : doc.total_cents) / 100).toFixed(2))}>Exact</button>
                </div>
              </div>
            </>
          )}
          {panel === "void" && (
            <>
              <h2 className="font-display font-bold text-red-700">Void invoice {doc.number}</h2>
              <p className="text-sm text-gray-600">The invoice stays on record marked VOID. Any stock items on it are put back into inventory.</p>
              <div>
                <label className="label" htmlFor="reason">Reason (required)</label>
                <input id="reason" className="input" value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} />
              </div>
            </>
          )}
          {actionError && <p className="text-sm text-red-700" role="alert">{actionError}</p>}
          <div className="flex gap-2">
            {panel === "pay" && <button className="btn-primary" disabled={busy || !amountCents} onClick={recordPayment}>Save payment</button>}
            {panel === "convert" && <button className="btn-primary" disabled={busy || (amount.trim() !== "" && amountCents === null)} onClick={convert}>Create invoice</button>}
            {panel === "void" && <button className="btn-danger" disabled={busy || reason.trim().length < 3} onClick={voidInvoice}>Void invoice</button>}
            <button className="btn-secondary" onClick={() => setPanel("none")}>Cancel</button>
          </div>
        </div>
      )}

      {doc.payments.length > 0 && (
        <div className="no-print text-sm text-gray-600">
          Payments: {doc.payments.map((p, i) => (
            <span key={i} className="mr-3">{rs(p.amount_cents)} {p.method} ({doc.entered_at && p.created_at.slice(11, 16) === "00:00" ? dmy(p.created_at) : dmyTime(p.created_at)}, {p.user_name})</span>
          ))}
        </div>
      )}

      <div className="overflow-x-auto pb-6">
        <PrintA4 doc={doc} shop={settings.shop} />
      </div>
      <PrintReceipt doc={doc} shop={settings.shop} />
    </div>
  );
}
