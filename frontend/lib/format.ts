// Money is handled as whole cents (integers) everywhere. These helpers convert for display and input.

/** 720000 -> "7,200.00" */
export function money(cents: number | string | null | undefined): string {
  const n = Number(cents ?? 0);
  const neg = n < 0;
  const abs = Math.abs(Math.round(n));
  const whole = Math.floor(abs / 100).toLocaleString("en-US");
  const frac = String(abs % 100).padStart(2, "0");
  return `${neg ? "-" : ""}${whole}.${frac}`;
}

/** "Rs. 7,200.00" */
export function rs(cents: number | string | null | undefined): string {
  return `Rs. ${money(cents)}`;
}

/** "7,200.50" or "7200.5" -> 720050. Returns null if it is not a valid amount. */
export function parseMoney(text: string): number | null {
  const s = text.replace(/[,\s]/g, "").replace(/^rs\.?/i, "");
  if (s === "") return null;
  const m = /^(\d{1,8})(?:\.(\d{0,2}))?$/.exec(s);
  if (!m) return null;
  return Number(m[1]) * 100 + Number((m[2] ?? "").padEnd(2, "0"));
}

/** cents -> text for an input box: 60000 -> "600.00" */
export function moneyInput(cents: number | null | undefined): string {
  if (cents === null || cents === undefined) return "";
  return (cents / 100).toFixed(2);
}

/** "2026-12-04 14:05:00" or "2026-12-04" -> "04.12.2026" (shop's bill-book style) */
export function dmy(value: string | null | undefined): string {
  if (!value) return "";
  const [y, m, d] = value.slice(0, 10).split("-");
  return `${d}.${m}.${y}`;
}

/** "2026-12-04 14:05:00" -> "04.12.2026 14:05" */
export function dmyTime(value: string | null | undefined): string {
  if (!value) return "";
  return `${dmy(value)} ${value.slice(11, 16)}`;
}

/** A bill's date: with the time for bills made in the system, date only for old bills entered later. */
export function docDate(doc: { created_at: string; entered_at: string | null }): string {
  return doc.entered_at ? dmy(doc.created_at) : dmyTime(doc.created_at);
}

/** Today as YYYY-MM-DD in the browser's (shop's) time zone. */
export function isoDate(d: Date = new Date()): string {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${y}-${m}-${day}`;
}
