"use client";

import { useEffect, useRef, useState } from "react";
import { api } from "@/lib/api";
import { money, parseMoney, rs } from "@/lib/format";
import type { LineInput, Preview, Settings, StockItem } from "@/lib/types";
import { Choice } from "./Choice";

type Tab = "custom" | "photocopy" | "printout" | "leaflet" | "card" | "lamination" | "item";

const TABS: { id: Tab; label: string }[] = [
  { id: "custom", label: "Typed item" },
  { id: "photocopy", label: "Photocopy" },
  { id: "printout", label: "Printout" },
  { id: "leaflet", label: "Leaflets" },
  { id: "card", label: "Business cards" },
  { id: "lamination", label: "Lamination" },
  { id: "item", label: "Stock item" },
];

/** Panel for adding one line to a bill. Shows the server-calculated price before adding. */
export function LineBuilder({ settings, onAdd, typedOnly = false }: {
  settings: Settings;
  onAdd: (line: LineInput) => void;
  /** Old bills: only typed items (prices exactly as on the paper bill). */
  typedOnly?: boolean;
}) {
  const [tab, setTab] = useState<Tab>("custom");
  const [qty, setQty] = useState("1");

  // Typed item
  const [desc, setDesc] = useState("");
  const [category, setCategory] = useState(settings.custom_categories[0] ?? "Other");
  const [price, setPrice] = useState("");
  // Typed prices (typed item, custom-size leaflet): price each, or total for the line
  const [priceBy, setPriceBy] = useState<"unit" | "total">("unit");
  const [totalText, setTotalText] = useState("");
  const [showUnit, setShowUnit] = useState(false);
  // Print
  const [size, setSize] = useState("A4");
  const [sides, setSides] = useState<"single" | "double">("single");
  const [colour, setColour] = useState<"bw" | "colour">("bw");
  // Leaflets (shares sides/colour with print)
  const [leafSize, setLeafSize] = useState<"A5" | "A4" | "Custom">("A4");
  const [leafCustomSize, setLeafCustomSize] = useState("");
  const [leafPrice, setLeafPrice] = useState("");
  // Cards
  const [cardSides, setCardSides] = useState<"single" | "double">("single");
  const [cardColour, setCardColour] = useState<"full" | "half">("full");
  const [lam, setLam] = useState<"none" | "matt" | "transparent">("none");
  const [corner, setCorner] = useState(false);
  // Lamination
  const [lamSize, setLamSize] = useState("A4");
  // Stock
  const [stock, setStock] = useState<StockItem[]>([]);
  const [stockSearch, setStockSearch] = useState("");
  const [stockId, setStockId] = useState<number | null>(null);

  const descRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (tab === "item" && stock.length === 0) api.get<StockItem[]>("/stock").then(setStock).catch(() => {});
  }, [tab, stock.length]);

  const quantity = /^\d+$/.test(qty) ? Number(qty) : 0;
  const totalCents = parseMoney(totalText);

  /** The price part of a typed line, or null if not filled in correctly. */
  function typedPrice(unitText: string) {
    if (priceBy === "total") {
      return totalCents === null ? null : { price_by: "total" as const, total_cents: totalCents, show_unit_price: showUnit };
    }
    const cents = parseMoney(unitText);
    return cents === null ? null : { price_by: "unit" as const, unit_price_cents: cents };
  }

  function buildLine(): LineInput | null {
    if (quantity < 1) return null;
    switch (tab) {
      case "custom": {
        const p = typedPrice(price);
        if (!desc.trim() || p === null) return null;
        return { kind: "custom", description: desc.trim(), category, ...p, quantity };
      }
      case "photocopy":
      case "printout":
        return { kind: "print", service: tab, size, sides, colour, quantity };
      case "leaflet": {
        if (leafSize !== "Custom") return { kind: "leaflet", size: leafSize, sides, colour, quantity };
        const p = typedPrice(leafPrice);
        if (!leafCustomSize.trim() || p === null) return null;
        return { kind: "leaflet", size: "Custom", custom_size: leafCustomSize.trim(), ...p, sides, colour, quantity };
      }
      case "card":
        return { kind: "card", sides: cardSides, colour: cardColour, lamination: lam, corner_cut: corner, quantity };
      case "lamination":
        return { kind: "lamination", size: lamSize, quantity };
      case "item":
        return stockId ? { kind: "item", stock_item_id: stockId, quantity } : null;
    }
  }

  const line = buildLine();
  const lineKey = JSON.stringify(line);

  // Ask the server for this line's price (debounced).
  const needsQuote = line !== null && line.kind !== "custom";
  const [quoted, setQuoted] = useState<{ key: string; unit: number; total: number; error: string } | null>(null);
  useEffect(() => {
    if (!needsQuote) return;
    const t = setTimeout(() => {
      api
        .post<Preview>("/documents/preview", { lines: [line] })
        .then((p) => setQuoted({ key: lineKey, unit: p.lines[0].unit_price_cents, total: p.lines[0].line_total_cents, error: "" }))
        .catch((e) => setQuoted({ key: lineKey, unit: 0, total: 0, error: e.message }));
    }, 200);
    return () => clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [lineKey]);
  const fresh = needsQuote && quoted?.key === lineKey ? quoted : null;
  const quote = fresh && !fresh.error ? fresh : null;
  const quoteError = fresh?.error ?? "";

  function add(e?: React.FormEvent) {
    e?.preventDefault();
    if (!line) return;
    onAdd(line);
    setQty("1");
    if (tab === "custom") {
      setDesc("");
      setPrice("");
      setTotalText("");
      descRef.current?.focus();
    }
  }

  const customCents = parseMoney(price);

  /** Unit price and total price boxes with a "Price by" switch. The box not being typed in is grey and works itself out. */
  function priceFields(unitText: string, setUnitText: (v: string) => void, unitLabel: string, id: string) {
    const unitCents = parseMoney(unitText);
    const byTotal = priceBy === "total";
    const shownUnit = byTotal
      ? (totalCents !== null && quantity > 0 ? money(Math.round(totalCents / quantity)) : "")
      : unitText;
    const shownTotal = byTotal ? totalText : (unitCents !== null && quantity > 0 ? money(unitCents * quantity) : "");
    const off = "disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500";
    return (
      <div className="space-y-3 sm:col-span-6">
        <Choice label="Price by" value={priceBy} onChange={setPriceBy}
          options={[{ value: "unit", label: "Unit price" }, { value: "total", label: "Total price" }]} />
        <div className="grid gap-3 sm:grid-cols-6">
          <div className="sm:col-span-2">
            <label className="label" htmlFor={`${id}-unit`}>{unitLabel}</label>
            <input id={`${id}-unit`} className={`input text-right ${off}`} inputMode="decimal" placeholder="0.00"
              value={shownUnit} disabled={byTotal} onChange={(e) => setUnitText(e.target.value)} />
            {!byTotal && unitText && unitCents === null && <p className="mt-1 text-xs text-red-600">Enter an amount like 600 or 70.50</p>}
          </div>
          <div className="sm:col-span-2">
            <label className="label" htmlFor={`${id}-total`}>Total price (Rs.)</label>
            <input id={`${id}-total`} className={`input text-right ${off}`} inputMode="decimal" placeholder="0.00"
              value={shownTotal} disabled={!byTotal} onChange={(e) => setTotalText(e.target.value)} />
            {byTotal && totalText && totalCents === null && <p className="mt-1 text-xs text-red-600">Enter an amount like 1000 or 750.50</p>}
          </div>
          {byTotal && (
            <label className="flex items-center gap-2 self-end pb-2 text-sm sm:col-span-2">
              <input type="checkbox" className="h-4 w-4" checked={showUnit} onChange={(e) => setShowUnit(e.target.checked)} />
              Show unit price on printed bill
            </label>
          )}
        </div>
      </div>
    );
  }
  const filteredStock = stock.filter((s) =>
    `${s.name} ${s.sku ?? ""} ${s.category}`.toLowerCase().includes(stockSearch.toLowerCase()),
  );

  return (
    <form onSubmit={add} className="card space-y-4">
      <div className="flex flex-wrap gap-1 border-b pb-3">
        {TABS.filter((t) => !typedOnly || t.id === "custom").map((t) => (
          <button key={t.id} type="button" onClick={() => setTab(t.id)}
            className={`rounded-md px-3 py-1.5 text-sm font-semibold ${tab === t.id ? "bg-accent text-gray-900" : "text-gray-600 hover:bg-gray-100"}`}>
            {t.label}
          </button>
        ))}
      </div>

      {tab === "custom" && (
        <div className="grid gap-3 sm:grid-cols-6">
          <div className="sm:col-span-3">
            <label className="label" htmlFor="desc">Description</label>
            <input id="desc" ref={descRef} className="input" value={desc} maxLength={200}
              placeholder="e.g. A4 B/W Bill book with numbering" onChange={(e) => setDesc(e.target.value)} autoFocus />
          </div>
          <div className="sm:col-span-3">
            <label className="label" htmlFor="cat">Category</label>
            <select id="cat" className="input" value={category} onChange={(e) => setCategory(e.target.value)}>
              {settings.custom_categories.map((c) => <option key={c}>{c}</option>)}
            </select>
          </div>
          {priceFields(price, setPrice, "Unit price (Rs.)", "price")}
        </div>
      )}

      {(tab === "photocopy" || tab === "printout") && (
        <div className="grid gap-4 sm:grid-cols-3">
          <Choice label="Paper size" value={size} onChange={setSize}
            options={["A4", "A3", "A5", "Legal"].map((s) => ({ value: s, label: s }))} />
          <Choice label="Sides" value={sides} onChange={setSides}
            options={[{ value: "single", label: "One side" }, { value: "double", label: "Both sides" }]} />
          <Choice label="Colour" value={colour} onChange={setColour}
            options={[{ value: "bw", label: "Black & white" }, { value: "colour", label: "Colour" }]} />
        </div>
      )}

      {tab === "leaflet" && (
        <div className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-3">
            <Choice label="Size" value={leafSize} onChange={setLeafSize}
              options={[{ value: "A5", label: "A5" }, { value: "A4", label: "A4" }, { value: "Custom", label: "Custom" }]} />
            <Choice label="Sides" value={sides} onChange={setSides}
              options={[{ value: "single", label: "One side" }, { value: "double", label: "Both sides" }]} />
            <Choice label="Colour" value={colour} onChange={setColour}
              options={[{ value: "bw", label: "Black & white" }, { value: "colour", label: "Colour" }]} />
          </div>
          {leafSize === "Custom" && (
            <div className="grid gap-3 sm:grid-cols-6">
              <div className="sm:col-span-3">
                <label className="label" htmlFor="leafsize">Custom size</label>
                <input id="leafsize" className="input" value={leafCustomSize} maxLength={50}
                  placeholder="e.g. DL 99×210mm" onChange={(e) => setLeafCustomSize(e.target.value)} />
              </div>
              {priceFields(leafPrice, setLeafPrice, "Price per leaflet (Rs.)", "leafprice")}
            </div>
          )}
        </div>
      )}

      {tab === "card" && (
        <div className="grid gap-4 sm:grid-cols-2">
          <Choice label="Sides" value={cardSides} onChange={setCardSides}
            options={[{ value: "single", label: "One side" }, { value: "double", label: "Both sides" }]} />
          <Choice label="Colour" value={cardColour} onChange={setCardColour}
            options={[{ value: "full", label: "Full colour" }, { value: "half", label: "Half colour" }]} />
          <Choice label="Lamination" value={lam} onChange={setLam}
            options={[{ value: "none", label: "None" }, { value: "matt", label: "Matt" }, { value: "transparent", label: "Transparent" }]} />
          <Choice label="Corner cut" value={corner ? "yes" : "no"} onChange={(v) => setCorner(v === "yes")}
            options={[{ value: "no", label: "No" }, { value: "yes", label: "Yes" }]} />
        </div>
      )}

      {tab === "lamination" && (
        <Choice label="Size" value={lamSize} onChange={setLamSize}
          options={["A3", "A4", "4R", "ID"].map((s) => ({ value: s, label: s }))} />
      )}

      {tab === "item" && (
        <div className="space-y-2">
          <input className="input" placeholder="Search stock by name or code…" value={stockSearch}
            onChange={(e) => setStockSearch(e.target.value)} />
          <div className="max-h-56 overflow-y-auto rounded-md border">
            {filteredStock.length === 0 && <div className="p-3 text-sm text-gray-500">No stock items found.</div>}
            {filteredStock.map((s) => (
              <button key={s.id} type="button" onClick={() => setStockId(s.id)} disabled={s.quantity <= 0}
                className={`flex w-full items-center justify-between border-b px-3 py-2 text-left text-sm last:border-0 disabled:opacity-40 ${stockId === s.id ? "bg-brand/10" : "hover:bg-gray-50"}`}>
                <span>
                  <span className="font-semibold">{s.name}</span>
                  <span className="ml-2 text-xs text-gray-500">{s.category}</span>
                </span>
                <span className="text-right tabular-nums">
                  {rs(s.price_cents)}
                  <span className={`ml-3 text-xs ${s.is_low ? "text-red-600" : "text-gray-500"}`}>{s.quantity} {s.unit} left</span>
                </span>
              </button>
            ))}
          </div>
        </div>
      )}

      <div className="flex flex-wrap items-end gap-3 border-t pt-3">
        <div className="w-28">
          <label className="label" htmlFor="qty">Quantity</label>
          <input id="qty" className="input text-right" inputMode="numeric" value={qty}
            onChange={(e) => setQty(e.target.value.replace(/\D/g, ""))} onFocus={(e) => e.target.select()} />
        </div>
        <div className="min-w-40 flex-1 text-sm">
          {tab === "custom" && priceBy === "total" && totalCents !== null && quantity > 0 && (
            <span>Total for {quantity} = <b>{rs(totalCents)}</b></span>
          )}
          {tab === "custom" && priceBy === "unit" && customCents !== null && quantity > 0 && (
            <span>{money(customCents)} × {quantity} = <b>{rs(customCents * quantity)}</b></span>
          )}
          {tab !== "custom" && quote && (
            <span>{money(quote.unit)} each × {quantity} = <b>{rs(quote.total)}</b></span>
          )}
          {quoteError && <span className="text-red-600">{quoteError}</span>}
        </div>
        <button className="btn-primary" disabled={!line}>Add to bill</button>
      </div>
    </form>
  );
}
