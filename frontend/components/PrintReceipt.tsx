import { dmyTime, money } from "@/lib/format";
import type { Doc, Shop } from "@/lib/types";

/** 80 mm thermal receipt for quick counter sales. Only visible when printing. */
export function PrintReceipt({ doc, shop }: { doc: Doc; shop: Shop }) {
  const row = "flex justify-between gap-2";
  return (
    <div className="print-receipt text-black" style={{ width: "72mm", margin: "0 auto", fontSize: "9pt", fontFamily: "Arial, sans-serif", padding: "2mm 0" }}>
      <div className="text-center">
        <div className="font-bold" style={{ fontSize: "12pt" }}>{shop.name}</div>
        {shop.address && <div>{shop.address}</div>}
        {shop.phone && <div>{shop.phone}</div>}
      </div>
      <div className="my-2 border-t border-dashed border-black" />
      <div className={row}><span>{doc.type === "invoice" ? "Invoice" : "Quotation"} No</span><b>{doc.number}</b></div>
      <div className={row}><span>Date</span><span>{dmyTime(doc.created_at)}</span></div>
      <div className={row}><span>Cashier</span><span>{doc.created_by_name}</span></div>
      {doc.customer_name && <div className={row}><span>Customer</span><span>{doc.customer_name}</span></div>}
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
      {shop.invoice_footer && <div className="text-center">{shop.invoice_footer}</div>}
    </div>
  );
}
