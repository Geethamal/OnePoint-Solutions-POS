"use client";

import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { isoDate, money, parseMoney, rs } from "@/lib/format";
import type { Doc, DocType, LineInput, Preview } from "@/lib/types";
import { useSettings } from "@/lib/useSettings";
import { Choice } from "./Choice";
import { LineBuilder } from "./LineBuilder";

type Method = "cash" | "card" | "bank";

/**
 * Build a new invoice or quotation. All totals shown here come from the server.
 * old = an admin entering an old paper/PDF bill: its own number and date, typed items only.
 */
export function DocumentEditor({ type, old = false }: { type: DocType; old?: boolean }) {
  const router = useRouter();
  const { user } = useAuth();
  const { settings, error: settingsError } = useSettings();
  const [oldNumber, setOldNumber] = useState("");
  const [oldDate, setOldDate] = useState(() => isoDate());

  const [lines, setLines] = useState<{ key: number; input: LineInput }[]>([]);
  const nextKey = useRef(1);
  const [customerName, setCustomerName] = useState("");
  const [customerPhone, setCustomerPhone] = useState("");
  const [notes, setNotes] = useState("");
  const [discount, setDiscount] = useState("");
  const [paid, setPaid] = useState("");
  const [method, setMethod] = useState<Method>("cash");
  const [validUntil, setValidUntil] = useState(() => (old ? "" : isoDate(new Date(Date.now() + 14 * 86400000))));

  const [result, setResult] = useState<{ key: string; preview: Preview | null; error: string } | null>(null);
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState("");

  const discountCents = discount.trim() === "" ? 0 : parseMoney(discount);
  const paidCents = paid.trim() === "" ? 0 : parseMoney(paid);
  const inputs = lines.map((l) => l.input);
  const previewKey = JSON.stringify([inputs, discountCents]);

  const canPreview = inputs.length > 0 && discountCents !== null;

  // Recalculate totals on the server whenever the bill changes.
  useEffect(() => {
    if (!canPreview) return;
    const t = setTimeout(() => {
      api
        .post<Preview>("/documents/preview", { lines: inputs, discount_cents: discountCents })
        .then((p) => setResult({ key: previewKey, preview: p, error: "" }))
        .catch((e) => setResult({ key: previewKey, preview: null, error: errorMessage(e) }));
    }, 250);
    return () => clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [previewKey]);

  // Only trust a result that matches the bill as it is right now.
  const current = canPreview && result?.key === previewKey ? result : null;
  const preview = current?.preview ?? null;
  const previewError = current?.error ?? "";

  function addLine(input: LineInput) {
    setLines((ls) => [...ls, { key: nextKey.current++, input }]);
  }
  function removeLine(key: number) {
    setLines((ls) => ls.filter((l) => l.key !== key));
  }
  function setLineQty(key: number, q: string) {
    const n = Math.max(1, Math.min(100000, Number(q.replace(/\D/g, "")) || 1));
    setLines((ls) => ls.map((l) => (l.key === key ? { ...l, input: { ...l.input, quantity: n } } : l)));
  }

  const total = preview?.total_cents ?? 0;
  const change = type === "invoice" && paidCents !== null && method === "cash" ? Math.max(0, paidCents - total) : 0;
  const balance = paidCents !== null ? Math.max(0, total - paidCents) : total;
  const upToDate = preview !== null && preview.lines.length === lines.length;
  const oldOk = !old || (/^\d{1,7}$/.test(oldNumber.trim()) && Number(oldNumber) > 0 && oldDate !== "" && oldDate <= isoDate());
  const canSave = lines.length > 0 && upToDate && discountCents !== null && paidCents !== null && oldOk && !saving;

  async function save() {
    setSaving(true);
    setSaveError("");
    const body: Record<string, unknown> = {
      lines: inputs,
      discount_cents: discountCents,
      customer_name: customerName,
      customer_phone: customerPhone,
      notes,
    };
    if (old) {
      body.number = Number(oldNumber);
      body.date = oldDate;
    }
    if (type === "invoice") {
      body.paid_cents = paidCents;
      body.payment_method = paidCents ? method : null;
    } else {
      body.valid_until = validUntil;
    }
    try {
      const doc = await api.post<Doc>(`${type === "invoice" ? "/invoices" : "/quotations"}${old ? "/old" : ""}`, body);
      router.push(`/${type === "invoice" ? "invoices" : "quotations"}/view?id=${doc.id}&new=1`);
    } catch (e) {
      setSaveError(errorMessage(e));
      setSaving(false);
    }
  }

  if (settingsError) return <p className="text-red-700">{settingsError}</p>;
  if (!settings) return <p className="text-gray-500">Loading…</p>;
  if (old && user?.role !== "admin") return <p className="text-red-700">Only an admin can enter old bills.</p>;

  const word = type === "invoice" ? "invoice" : "quotation";
  const nextNumber = settings.sequences?.[type];

  return (
    <div className="space-y-4">
      <h1 className="font-display text-2xl font-bold">{old ? `Enter old ${word}` : `New ${word}`}</h1>

      {old && (
        <p className="rounded-md border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900">
          Type the bill exactly as on the paper or PDF copy: its number, date, customer and each line with its price.
          Stock is not changed. It counts in the reports on its own date.
        </p>
      )}

      {!old && settings.prices_are_examples && (
        <p className="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
          The price list still has <b>example prices</b>. An admin should set the real prices in Settings.
        </p>
      )}

      <div className="grid gap-4 xl:grid-cols-[1fr_380px]">
        <div className="space-y-4">
          <LineBuilder settings={settings} onAdd={addLine} typedOnly={old} />

          <div className="card overflow-x-auto p-0">
            <table className="w-full text-sm">
              <thead className="border-b bg-gray-50 text-left text-xs text-gray-500 uppercase">
                <tr>
                  <th className="px-3 py-2">Description</th>
                  <th className="px-3 py-2 text-right">Unit price</th>
                  <th className="w-24 px-3 py-2 text-right">Qty</th>
                  <th className="px-3 py-2 text-right">Total</th>
                  <th className="w-10" />
                </tr>
              </thead>
              <tbody>
                {lines.length === 0 && (
                  <tr><td colSpan={5} className="px-3 py-6 text-center text-gray-400">No items yet. Add items above.</td></tr>
                )}
                {lines.map((l, i) => {
                  const p = upToDate ? preview?.lines[i] : undefined;
                  return (
                    <tr key={l.key} className="border-b last:border-0">
                      <td className="px-3 py-2">{p?.description ?? "…"}</td>
                      <td className="px-3 py-2 text-right tabular-nums">
                        {p && (p.show_unit_price ? money(p.unit_price_cents) : (
                          <span className="text-gray-400" title="Typed as a total. The printed bill shows - here.">{money(p.unit_price_cents)}<br /><span className="text-[11px]">prints as -</span></span>
                        ))}
                      </td>
                      <td className="px-3 py-2 text-right">
                        <input className="input py-1 text-right" inputMode="numeric" value={l.input.quantity}
                          aria-label="Quantity" onChange={(e) => setLineQty(l.key, e.target.value)} />
                      </td>
                      <td className="px-3 py-2 text-right font-semibold tabular-nums">{p ? money(p.line_total_cents) : ""}</td>
                      <td className="px-2 py-2 text-center">
                        <button type="button" onClick={() => removeLine(l.key)} aria-label="Remove line"
                          className="rounded px-2 text-lg leading-none text-gray-400 hover:bg-red-50 hover:text-red-600">×</button>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
          {previewError && <p className="text-sm text-red-700">{previewError}</p>}
        </div>

        <div className="space-y-4">
          {old && (
            <div className="card space-y-3 border-brand">
              <h2 className="font-display font-bold">Old {word}</h2>
              <div className="grid grid-cols-2 gap-3">
                <div>
                  <label className="label" htmlFor="oldno">{type === "invoice" ? "Invoice" : "Quotation"} no.</label>
                  <input id="oldno" className="input" inputMode="numeric" placeholder="e.g. 127" value={oldNumber}
                    onChange={(e) => setOldNumber(e.target.value.replace(/\D/g, "").slice(0, 7))} />
                </div>
                <div>
                  <label className="label" htmlFor="olddate">Date on the bill</label>
                  <input id="olddate" type="date" className="input" max={isoDate()} value={oldDate}
                    onChange={(e) => setOldDate(e.target.value)} />
                </div>
              </div>
              {nextNumber !== undefined && oldNumber !== "" && Number(oldNumber) >= nextNumber && (
                <p className="text-xs text-amber-800">
                  New {word}s will continue from {String(Number(oldNumber) + 1).padStart(5, "0")} after this.
                </p>
              )}
            </div>
          )}

          <div className="card space-y-3">
            <h2 className="font-display font-bold">Customer</h2>
            <div>
              <label className="label" htmlFor="cname">Name</label>
              <input id="cname" className="input" value={customerName} maxLength={100}
                placeholder="Leave empty for walk-in" onChange={(e) => setCustomerName(e.target.value)} />
            </div>
            <div>
              <label className="label" htmlFor="cphone">Phone number(s)</label>
              <textarea id="cphone" className="input" rows={2} value={customerPhone} maxLength={100}
                placeholder={"0701234567\n0771234567 (WhatsApp)"} onChange={(e) => setCustomerPhone(e.target.value)} />
            </div>
            <div>
              <label className="label" htmlFor="notes">Notes (printed)</label>
              <textarea id="notes" className="input" rows={2} value={notes} maxLength={500}
                onChange={(e) => setNotes(e.target.value)} />
            </div>
            {type === "quotation" && (
              <div>
                <label className="label" htmlFor="valid">Valid until{old && " (empty = 14 days after the date)"}</label>
                <input id="valid" type="date" className="input" value={validUntil} onChange={(e) => setValidUntil(e.target.value)} />
              </div>
            )}
          </div>

          <div className="card space-y-3">
            <div className="flex justify-between text-sm"><span>Subtotal</span><span className="tabular-nums">{rs(preview?.subtotal_cents ?? 0)}</span></div>
            <div className="flex items-center justify-between gap-3 text-sm">
              <label htmlFor="disc">Discount (Rs.)</label>
              <input id="disc" className="input w-32 py-1 text-right" inputMode="decimal" value={discount} placeholder="0.00"
                onChange={(e) => setDiscount(e.target.value)} />
            </div>
            {discountCents === null && <p className="text-xs text-red-600">Enter an amount like 100 or 50.00</p>}
            <div className="flex justify-between border-t pt-3 font-display text-xl font-bold">
              <span>Total</span><span className="tabular-nums">{rs(total)}</span>
            </div>

            {type === "invoice" && (
              <div className="space-y-3 border-t pt-3">
                <Choice label="Payment method" value={method} onChange={setMethod}
                  options={[{ value: "cash", label: "Cash" }, { value: "card", label: "Card" }, { value: "bank", label: "Bank transfer" }]} />
                <div>
                  <label className="label" htmlFor="paid">{old ? "Amount paid on that bill (Rs.)" : "Amount received (Rs.)"}</label>
                  <div className="flex gap-2">
                    <input id="paid" className="input text-right" inputMode="decimal" value={paid} placeholder="0.00"
                      onChange={(e) => setPaid(e.target.value)} />
                    <button type="button" className="btn-secondary whitespace-nowrap" disabled={!preview}
                      onClick={() => setPaid((total / 100).toFixed(2))}>Exact</button>
                  </div>
                  {paidCents === null && <p className="mt-1 text-xs text-red-600">Enter an amount like 5000</p>}
                </div>
                {!old && change > 0 && (
                  <div className="flex justify-between rounded-md bg-green-50 p-2 font-bold text-green-800">
                    <span>Change to give</span><span>{rs(change)}</span>
                  </div>
                )}
                {preview && balance > 0 && (
                  <div className="flex justify-between rounded-md bg-amber-50 p-2 text-sm font-semibold text-amber-900">
                    <span>Balance due (unpaid)</span><span>{rs(balance)}</span>
                  </div>
                )}
              </div>
            )}

            {saveError && <p className="rounded-md bg-red-50 p-2 text-sm text-red-700" role="alert">{saveError}</p>}
            <button type="button" className="btn-primary w-full py-3 text-base" disabled={!canSave} onClick={save}>
              {saving ? "Saving…" : `Save ${old ? "old " : ""}${word}`}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
