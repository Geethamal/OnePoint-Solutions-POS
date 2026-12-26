"use client";

import { useState } from "react";
import { docDate, money } from "@/lib/format";
import { LOGO_SRC } from "@/lib/brand";
import type { Doc, Shop } from "@/lib/types";

/** 80 mm thermal receipt for quick counter sales. Only visible when printing. */
export function PrintReceipt({ doc, shop }: { doc: Doc; shop: Shop }) {
  const row = "flex justify-between gap-2";
  const [hasLogo, setHasLogo] = useState(true);
  return (
    <div className="print-receipt text-black" style={{ width: "72mm", margin: "0 auto", fontSize: "9pt", fontFamily: "Arial, sans-serif", padding: "2mm 0" }}>
      <div className="text-center">
        {hasLogo && (
          <>
            {/* Thermal printers print black only, and light colours (the yellow) would fade away.
                This filter turns every coloured part of the logo solid black and keeps white as white. */}
            <svg width="0" height="0" className="absolute" aria-hidden>
              <filter id="receipt-logo-bw" colorInterpolationFilters="sRGB">
                <feColorMatrix type="matrix" values="0.3 0.59 0.11 0 0  0.3 0.59 0.11 0 0  0.3 0.59 0.11 0 0  0 0 0 1 0" />
                <feComponentTransfer>
                  <feFuncR type="discrete" tableValues="0 0 0 0 0 0 0 0 0 1" />
                  <feFuncG type="discrete" tableValues="0 0 0 0 0 0 0 0 0 1" />
                  <feFuncB type="discrete" tableValues="0 0 0 0 0 0 0 0 0 1" />
                </feComponentTransfer>
              </filter>
            </svg>
            {/* eslint-disable-next-line @next/next/no-img-element */}
            <img src={LOGO_SRC} alt="" onError={() => setHasLogo(false)}
              style={{ height: "18mm", width: "auto", margin: "0 auto 1.5mm", filter: "url(#receipt-logo-bw)" }} />
          </>
        )}
        <div className="font-bold" style={{ fontSize: "12pt" }}>{shop.name}</div>
        {shop.address && <div>{shop.address}</div>}
        {shop.phone && <div>{shop.phone}</div>}
      </div>
      <div className="my-2 border-t border-dashed border-black" />
      <div className={row}><span>{doc.type === "invoice" ? "Invoice" : "Quotation"} No</span><b>{doc.number}</b></div>
      <div className={row}><span>Date</span><span>{docDate(doc)}</span></div>
      <div className={row}><span>Cashier</span><span>{doc.created_by_name}</span></div>
      {doc.customer_name && <div className={row}><span>Customer</span><span>{doc.customer_name}</span></div>}
      {doc.customer_address && <div className="whitespace-pre-line text-right">{doc.customer_address}</div>}
      {doc.status === "void" && <div className="mt-1 text-center font-bold">*** VOID ***</div>}
      <div className="my-2 border-t border-dashed border-black" />
      {doc.lines.map((l) => (
        <div key={l.id} className="mb-1">
          <div>{l.description}</div>
          <div className={row}>
            <span>{l.quantity} × {l.show_unit_price ? money(l.unit_price_cents) : "-"}</span>
            <span>{money(l.line_total_cents)}</span>
          </div>
        </div>
      ))}
      <div className="my-2 border-t border-dashed border-black" />
      <div className={row}><span>Subtotal</span><span>{money(doc.subtotal_cents)}</span></div>
      {doc.discount_cents > 0 && <div className={row}><span>Discount</span><span>-{money(doc.discount_cents)}</span></div>}
      <div className={`${row} font-bold`} style={{ fontSize: "11pt" }}><span>TOTAL</span><span>{money(doc.total_cents)}</span></div>
      {doc.type === "invoice" && (
        <>
          {doc.tendered_cents > 0 && <div className={row}><span>Received</span><span>{money(doc.tendered_cents)}</span></div>}
          {doc.change_cents > 0 && <div className={row}><span>Change</span><span>{money(doc.change_cents)}</span></div>}
          {doc.balance_cents > 0 && <div className={`${row} font-bold`}><span>Balance due</span><span>{money(doc.balance_cents)}</span></div>}
        </>
      )}
      <div className="my-2 border-t border-dashed border-black" />
      {doc.type === "quotation" && shop.quotation_message && <div className="mb-1 text-center font-bold">{shop.quotation_message}</div>}
      {shop.invoice_footer && <div className="text-center">{shop.invoice_footer}</div>}
    </div>
  );
}
