"use client";

import { useState } from "react";
import { dmy, money } from "@/lib/format";
import type { Doc, Shop } from "@/lib/types";

/**
 * A4 invoice/quotation in the shop's own design (blue & yellow corners, spaced title).
 * The logo is the file frontend/public/logo.png — replace it with the shop's logo.
 */
export function PrintA4({ doc, shop }: { doc: Doc; shop: Shop }) {
  const [hasLogo, setHasLogo] = useState(true);
  const isInvoice = doc.type === "invoice";
  const title = isInvoice ? "INVOICE" : "QUOTATION";
  const showTotal = isInvoice || doc.discount_cents > 0;

  return (
    // One A4 sheet: a column whose items area stretches to fill the page, so short and normal bills
    // always fit on one page. Only very long bills (about 15+ lines) continue onto a second page.
    <div className="print-a4 relative mx-auto flex flex-col overflow-hidden bg-white text-[#3b3b3b] shadow-lg"
      style={{ width: "210mm", minHeight: "297mm", fontFamily: "var(--font-montserrat), Arial, sans-serif" }}>
      {/* Corner shapes */}
      <svg className="pointer-events-none absolute inset-0 h-full w-full" viewBox="0 0 924 1308" preserveAspectRatio="none" aria-hidden>
        <polygon points="300,0 552,0 822,196" fill="#ffcd05" />
        <polygon points="548,0 924,0 924,272" fill="#1500a6" />
        <polygon points="196,1243 358,1183 718,1308 604,1308 300,1214 214,1243" fill="#ffcd05" />
        <polygon points="0,1252 144,1215 372,1308 0,1308" fill="#1500a6" />
      </svg>

      {doc.status === "void" && (
        <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
          <span className="-rotate-30 border-8 border-red-500/60 px-8 text-[90pt] font-bold tracking-widest text-red-500/50">VOID</span>
        </div>
      )}

      <div className="relative flex flex-1 flex-col" style={{ padding: "12mm 20mm 48mm 20mm" }}>
        {/* Header */}
        <div className="flex items-end gap-3" style={{ width: "125mm" }}>
          {hasLogo && (
            // eslint-disable-next-line @next/next/no-img-element
            <img src="/logo.png" alt="" style={{ height: "24mm", width: "auto" }} onError={() => setHasLogo(false)} />
          )}
          <div className="pb-1">
            <div className="font-bold text-black" style={{ fontFamily: "var(--font-poppins)", fontSize: "17pt", lineHeight: 1.05 }}>
              {shop.name.toUpperCase()}
            </div>
            {shop.tagline && <div style={{ fontSize: "7pt", letterSpacing: "0.18em" }}>{shop.tagline.toUpperCase()}</div>}
            {shop.address && <div style={{ fontSize: "9pt", letterSpacing: "0.04em" }}>{shop.address}</div>}
          </div>
        </div>
        <div className="border-b border-[#555]" style={{ width: "133mm", marginTop: "4mm", marginLeft: "-5mm" }} />

        {/* Title */}
        <div className="flex items-center gap-4" style={{ marginTop: "8mm" }}>
          <h1 style={{ fontSize: "33pt", fontWeight: 300, letterSpacing: "0.3em" }}>{title}</h1>
          <div className="flex-1 border-b border-[#555]" />
        </div>

        {/* Customer and number */}
        <div className="flex justify-between" style={{ marginTop: "9mm", fontSize: "10pt", padding: "0 2mm" }}>
          <div>
            <div className="font-bold" style={{ letterSpacing: "0.04em" }}>ISSUED TO:</div>
            <div className="whitespace-pre-line" style={{ letterSpacing: "0.04em" }}>
              {doc.customer_name ?? "Cash customer"}
              {doc.customer_address ? `\n${doc.customer_address}` : ""}
              {doc.customer_phone ? `\n${doc.customer_phone}` : ""}
            </div>
          </div>
          <table className="self-start" style={{ letterSpacing: "0.04em" }}>
            <tbody>
              <tr>
                <td className="pr-6 text-right font-bold">{isInvoice ? "INVOICE NO:" : "QUOTATION NO:"}</td>
                <td className="text-right font-bold">{doc.number}</td>
              </tr>
              <tr>
                <td className="pr-6 text-right">DATE:</td>
                <td className="text-right">{dmy(doc.created_at)}</td>
              </tr>
              {!isInvoice && doc.valid_until && (
                <tr>
                  <td className="pr-6 text-right">VALID UNTIL:</td>
                  <td className="text-right">{dmy(doc.valid_until)}</td>
                </tr>
              )}
            </tbody>
          </table>
        </div>

        {/* Items */}
        <div style={{ marginTop: "9mm", flex: "1 0 30mm", marginLeft: "-3mm", marginRight: "-3mm" }}>
          {/* Fixed widths for the number columns, so a long description wraps instead of squeezing them together. */}
          <table className="w-full table-fixed" style={{ fontSize: "10pt", letterSpacing: "0.04em" }}>
            <colgroup>
              <col />
              <col style={{ width: "32mm" }} />
              <col style={{ width: "22mm" }} />
              <col style={{ width: "38mm" }} />
            </colgroup>
            <thead>
              <tr className="border-b border-[#555]">
                <th className="pb-2 pt-2 pl-[5mm] text-left font-normal">DESCRIPTION</th>
                <th className="py-2 text-center font-normal whitespace-nowrap">UNIT PRICE</th>
                <th className="py-2 text-center font-normal">QTY</th>
                <th className="py-2 pr-[3mm] text-right font-normal">TOTAL</th>
              </tr>
            </thead>
            <tbody>
              <tr aria-hidden><td colSpan={4} style={{ height: "2mm" }} /></tr>
              {doc.lines.map((l) => (
                <tr key={l.id}>
                  <td className="pt-1 pr-[3mm] pl-[6mm] break-words">{l.description}</td>
                  <td className="pt-1 text-center tabular-nums">{l.show_unit_price ? money(l.unit_price_cents) : "-"}</td>
                  <td className="pt-1 text-center tabular-nums">{l.quantity}</td>
                  <td className="pt-1 pr-[3mm] text-right tabular-nums">{money(l.line_total_cents)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        {/* Totals */}
        <div className="border-t border-[#555]" style={{ marginLeft: "-3mm", marginRight: "-3mm", fontSize: "10pt", letterSpacing: "0.04em" }}>
          <div className="flex justify-between pt-3" style={{ padding: "3mm 3mm 0 3mm" }}>
            <span className={showTotal ? "" : "font-bold"}>SUBTOTAL</span>
            <span className={`tabular-nums ${showTotal ? "" : "font-bold underline"}`}>{money(doc.subtotal_cents)}</span>
          </div>
          {doc.discount_cents > 0 && (
            <div className="flex justify-end gap-6 pt-1" style={{ paddingRight: "3mm" }}>
              <span>Discount</span><span className="tabular-nums">-{money(doc.discount_cents)}</span>
            </div>
          )}
          {showTotal && (
            <div className="flex justify-end gap-6 pt-1 font-bold" style={{ paddingRight: "3mm" }}>
              <span>TOTAL</span><span className="tabular-nums">{money(doc.total_cents)}</span>
            </div>
          )}
          {isInvoice && doc.status !== "void" && doc.balance_cents > 0 && (
            <>
              <div className="flex justify-end gap-6 pt-1" style={{ paddingRight: "3mm" }}>
                <span>Paid</span><span className="tabular-nums">{money(doc.paid_cents)}</span>
              </div>
              <div className="flex justify-end gap-6 pt-1 font-bold" style={{ paddingRight: "3mm" }}>
                <span>BALANCE DUE</span><span className="tabular-nums">{money(doc.balance_cents)}</span>
              </div>
            </>
          )}
        </div>

        {doc.notes && (
          <div className="whitespace-pre-line" style={{ marginTop: "6mm", fontSize: "9pt" }}>{doc.notes}</div>
        )}
        {!isInvoice && shop.quotation_message && (
          <div className="font-semibold" style={{ marginTop: "5mm", fontSize: "10pt", letterSpacing: "0.02em" }}>{shop.quotation_message}</div>
        )}
        {shop.invoice_footer && <div style={{ marginTop: "4mm", fontSize: "9pt" }}>{shop.invoice_footer}</div>}
      </div>

      {/* Bank details (bottom left) and contacts (bottom right) */}
      {shop.bank_details && (
        <div className="absolute whitespace-pre-line" style={{ left: "16mm", bottom: "26mm", fontSize: "10pt", letterSpacing: "0.04em", lineHeight: 1.45 }}>
          {shop.bank_details}
        </div>
      )}
      <div className="absolute space-y-1 text-right" style={{ right: "8mm", bottom: "5mm", fontSize: "10.5pt", fontFamily: "var(--font-poppins)" }}>
        {shop.phone && (
          <div className="flex items-center justify-end gap-2">
            <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden><circle cx="12" cy="12" r="12" fill="#222" />
              <path d="M8.6 6.5c.3-.3.8-.3 1 0l1.4 1.9c.2.3.2.7-.1 1l-.8.8c.6 1.3 1.6 2.3 2.9 2.9l.8-.8c.3-.3.7-.3 1-.1l1.9 1.4c.3.3.3.7 0 1l-1 1c-.5.5-1.3.7-2 .4-2.8-1-5-3.2-6-6-.3-.7-.1-1.5.4-2z" fill="#fff" /></svg>
            {shop.phone}
          </div>
        )}
        {shop.email && (
          <div className="flex items-center justify-end gap-2">
            <svg width="22" height="16" viewBox="0 0 22 16" aria-hidden><rect width="22" height="16" rx="1" fill="#222" />
              <path d="M1 1.5l10 7.5 10-7.5" stroke="#fff" strokeWidth="1.6" fill="none" /></svg>
            {shop.email}
          </div>
        )}
        {shop.social && <div>{shop.social}</div>}
      </div>
    </div>
  );
}
