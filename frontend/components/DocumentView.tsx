"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { useEffect, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { dmy, dmyTime, isoDate, parseMoney, rs } from "@/lib/format";
import type { Doc, DocType } from "@/lib/types";
import { useSettings } from "@/lib/useSettings";
import { Choice } from "./Choice";
import { StatusBadge } from "./DocTable";
import { PrintA4 } from "./PrintA4";
import { PrintReceipt } from "./PrintReceipt";

/**
 * The name the browser suggests when the bill is saved as a PDF: "INV-00127 - Customer".
 * It comes from the page title, so the title is changed while the print window is open.
 */
export function pdfName(doc: Doc): string {
  const customer = (doc.customer_name ?? "")
    .replace(/[^\p{L}\p{M}\p{N} .,&'()-]+/gu, " ") // letters (any language), digits and a few safe marks only
    .replace(/\s+/g, " ")
    .trim()
    .slice(0, 60);
  return `${doc.type === "invoice" ? "INV" : "QUO"}-${doc.number}${customer ? ` - ${customer}` : ""}`;
}

/** Print using the A4 design or the 80 mm receipt. */
function printAs(kind: "a4" | "receipt", fileName: string) {
  const oldTitle = document.title;
  document.title = fileName;
  const style = document.createElement("style");
  style.textContent = kind === "a4" ? "@page { size: A4; margin: 0; }" : "@page { size: 80mm auto; margin: 0; }";
  document.head.appendChild(style);
  document.body.dataset.print = kind;
  const cleanup = () => {
    style.remove();
    delete document.body.dataset.print;
    document.title = oldTitle;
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
  const [pdfHint, setPdfHint] = useState(false);
  const [panel, setPanel] = useState<"none" | "pay" | "void" | "convert" | "unpaid" | "undo" | "link">("none");
  const [paidOn, setPaidOn] = useState(() => isoDate());
  const [undoId, setUndoId] = useState<number | null>(null);
  const [useOld, setUseOld] = useState(false);
  const [oldNo, setOldNo] = useState("");
  const [oldDate, setOldDate] = useState(() => isoDate());
  const [linkNo, setLinkNo] = useState("");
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
      const d = await api.post<Doc>(`/invoices/${id}/payments`, {
        amount_cents: amountCents,
        payment_method: method,
        paid_on: user?.role === "admin" ? paidOn : undefined,
      });
      setDoc(d);
      setChangeDue(d.change_due_cents ?? 0);
    });

  const voidInvoice = () =>
    run(async () => {
      setDoc(await api.post<Doc>(`/invoices/${id}/void`, { reason }));
    });

  const markUnpaid = () =>
    run(async () => {
      setDoc(await api.post<Doc>(`/invoices/${id}/unpaid`, { reason }));
    });

  const undoPayment = () =>
    run(async () => {
      setDoc(await api.post<Doc>(`/payments/${undoId}/undo`, { reason }));
    });

  const linkInvoice = () =>
    run(async () => {
      setDoc(await api.post<Doc>(`/quotations/${id}/link`, { invoice_number: Number(linkNo) }));
    });

  const convert = () =>
    run(async () => {
      const inv = await api.post<Doc>(`/quotations/${id}/convert`, {
        paid_cents: amount.trim() === "" ? 0 : amountCents,
        payment_method: amount.trim() === "" ? null : method,
        ...(useOld ? { number: Number(oldNo), date: oldDate } : {}),
      });
      router.push(`/invoices/view?id=${inv.id}&new=1`);
    });

  if (error) return <p className="text-red-700">{error}</p>;
  if (!doc || !settings) return <p className="text-gray-500">Loading…</p>;

  const isInvoice = doc.type === "invoice";
  const isAdmin = user?.role === "admin";
  const canPay = isInvoice && doc.status === "unpaid";
  const activePayments = doc.payments.filter((p) => !p.undone_at);
  // Browsers can only make a PDF through the print window: show how, then open it.
  const downloadPdf = () => {
    setPdfHint(true);
    setTimeout(() => printAs("a4", pdfName(doc)), 50);
  };
  const openPanel = (p: typeof panel) => {
    setActionError("");
    setReason("");
    setPanel(p);
  };

  return (
    <div className="space-y-4">
      <div className="no-print flex flex-wrap items-center gap-3">
        <h1 className="font-display text-2xl font-bold">{isInvoice ? "Invoice" : "Quotation"} {doc.number}</h1>
        <StatusBadge status={doc.status} />
        <div className="flex-1" />
        <button className="btn-primary" onClick={() => printAs("a4", pdfName(doc))}>Print A4</button>
        <button className="btn-secondary" onClick={downloadPdf}>Download PDF</button>
        <button className="btn-secondary" onClick={() => printAs("receipt", pdfName(doc))}>Print receipt</button>
        {!isInvoice && doc.status === "open" && isAdmin && (
          <Link className="btn-secondary" href={`/quotations/edit?id=${doc.id}`}>Edit</Link>
        )}
        {canPay && <button className="btn-secondary" onClick={() => openPanel("pay")}>Record payment</button>}
        {canPay && isAdmin && (
          <button className="btn-secondary" onClick={() => { openPanel("pay"); setAmount((doc.balance_cents / 100).toFixed(2)); }}>
            Mark as paid
          </button>
        )}
        {isInvoice && isAdmin && doc.status !== "void" && activePayments.length > 0 && (
          <button className="btn-secondary" onClick={() => openPanel("unpaid")}>Mark as unpaid</button>
        )}
        {!isInvoice && doc.status === "open" && <button className="btn-secondary" onClick={() => openPanel("convert")}>Convert to invoice</button>}
        {!isInvoice && doc.status === "open" && isAdmin && (
          <button className="btn-secondary" onClick={() => openPanel("link")}>Link to existing invoice</button>
        )}
        {isInvoice && doc.status !== "void" && isAdmin && (
          <button className="btn-secondary text-red-700" onClick={() => openPanel("void")}>Void</button>
        )}
      </div>

      <div className="no-print space-y-2">
        {justSaved && <p className="rounded-md bg-green-50 p-3 text-sm font-semibold text-green-800">Saved.</p>}
        {pdfHint && (
          <p className="rounded-md border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900">
            To download: in the print window choose <strong>Save as PDF</strong> as the printer (Destination), then Save.
            The file is named <strong>{pdfName(doc)}.pdf</strong>. On a phone: Share → Print, then Share → Save to Files.
          </p>
        )}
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
              {panel === "pay" && isAdmin && (
                <div>
                  <label className="label" htmlFor="paidon">Paid on (today, or the day the money came in)</label>
                  <input id="paidon" type="date" className="input" max={isoDate()} min={doc.created_at.slice(0, 10)}
                    value={paidOn} onChange={(e) => setPaidOn(e.target.value)} />
                </div>
              )}
              {panel === "convert" && isAdmin && (
                <div className="space-y-2 rounded-md bg-gray-50 p-3">
                  <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={useOld} onChange={(e) => setUseOld(e.target.checked)} />
                    Use the invoice number and date from the paper/PDF bill
                  </label>
                  {useOld && (
                    <div className="grid grid-cols-2 gap-3">
                      <div>
                        <label className="label" htmlFor="oldno">Invoice no.</label>
                        <input id="oldno" className="input" inputMode="numeric" placeholder="e.g. 127" value={oldNo}
                          onChange={(e) => setOldNo(e.target.value.replace(/\D/g, "").slice(0, 7))} />
                      </div>
                      <div>
                        <label className="label" htmlFor="olddate">Invoice date</label>
                        <input id="olddate" type="date" className="input" max={isoDate()} min={doc.created_at.slice(0, 10)}
                          value={oldDate} onChange={(e) => setOldDate(e.target.value)} />
                      </div>
                    </div>
                  )}
                  {!useOld && <p className="text-xs text-gray-500">Otherwise the invoice gets the next number and today&apos;s date.</p>}
                </div>
              )}
            </>
          )}
          {(panel === "unpaid" || panel === "undo") && (
            <>
              <h2 className="font-display font-bold">
                {panel === "unpaid" ? `Mark invoice ${doc.number} as unpaid` : "Undo payment"}
              </h2>
              <p className="text-sm text-gray-600">
                {panel === "unpaid"
                  ? `All ${activePayments.length} payment(s) on this invoice are undone. They stay on record, crossed out, and no longer count in the reports.`
                  : "The payment stays on record, crossed out, and no longer counts in the invoice or the reports."}
              </p>
              <div>
                <label className="label" htmlFor="ureason">Reason (required)</label>
                <input id="ureason" className="input" value={reason} maxLength={255} placeholder="e.g. Recorded by mistake"
                  onChange={(e) => setReason(e.target.value)} />
              </div>
            </>
          )}
          {panel === "link" && (
            <>
              <h2 className="font-display font-bold">Link quotation {doc.number} to an existing invoice</h2>
              <p className="text-sm text-gray-600">
                For a quotation that was already turned into an invoice outside the system (e.g. both are old bills).
                Nothing new is created; the quotation is marked converted.
              </p>
              <div>
                <label className="label" htmlFor="linkno">Invoice no.</label>
                <input id="linkno" className="input" inputMode="numeric" placeholder="e.g. 127" value={linkNo}
                  onChange={(e) => setLinkNo(e.target.value.replace(/\D/g, "").slice(0, 7))} />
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
            {panel === "convert" && (
              <button className="btn-primary" onClick={convert}
                disabled={busy || (amount.trim() !== "" && amountCents === null) || (useOld && (oldNo === "" || Number(oldNo) < 1 || oldDate === ""))}>
                Create invoice
              </button>
            )}
            {panel === "unpaid" && <button className="btn-danger" disabled={busy || reason.trim().length < 3} onClick={markUnpaid}>Mark as unpaid</button>}
            {panel === "undo" && <button className="btn-danger" disabled={busy || reason.trim().length < 3} onClick={undoPayment}>Undo payment</button>}
            {panel === "link" && <button className="btn-primary" disabled={busy || linkNo === "" || Number(linkNo) < 1} onClick={linkInvoice}>Link</button>}
            {panel === "void" && <button className="btn-danger" disabled={busy || reason.trim().length < 3} onClick={voidInvoice}>Void invoice</button>}
            <button className="btn-secondary" onClick={() => setPanel("none")}>Cancel</button>
          </div>
        </div>
      )}

      {doc.payments.length > 0 && (
        <div className="no-print space-y-1 text-sm text-gray-600">
          <div className="font-semibold">Payments</div>
          {doc.payments.map((p) => (
            <div key={p.id} className="flex flex-wrap items-center gap-2">
              <span className={p.undone_at ? "text-gray-400 line-through" : ""}>
                {rs(p.amount_cents)} {p.method} ({p.created_at.slice(11, 19) === "00:00:00" ? dmy(p.created_at) : dmyTime(p.created_at)}, {p.user_name})
              </span>
              {p.undone_at && (
                <span className="text-xs text-red-700">undone by {p.undone_by_name} on {dmyTime(p.undone_at)}: {p.undo_reason}</span>
              )}
              {!p.undone_at && isAdmin && doc.status !== "void" && (
                <button className="text-xs text-red-700 underline" onClick={() => { openPanel("undo"); setUndoId(p.id); }}>Undo</button>
              )}
            </div>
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
