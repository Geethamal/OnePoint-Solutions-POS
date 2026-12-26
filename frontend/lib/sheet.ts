// Reading and writing simple spreadsheets in the browser, for the Excel/CSV imports.
//
// Reading: only the FIRST sheet, only cell VALUES (a formula's last saved result; formulas are never run).
// Every cell becomes plain text; dates become YYYY-MM-DD. The server checks everything again.
// An .xlsx file is a zip of XML files: fflate unzips it (with size limits), the browser's XML parser reads it.
import { strToU8, unzipSync, zipSync } from "fflate";

export interface SheetData {
  headers: string[];
  /** rows[i] is sheet row i + 2 (row 1 holds the headers). Empty rows are kept as [] so row numbers match Excel. */
  rows: string[][];
}

export const MAX_FILE_BYTES = 5 * 1024 * 1024;
const MAX_PART_BYTES = 40 * 1024 * 1024; // refuse "zip bombs": no single part may unpack bigger than this
const MAX_COLUMNS = 40;
const MAX_ROWS = 2000;

export async function readSheet(file: File): Promise<SheetData> {
  if (file.size > MAX_FILE_BYTES) throw new Error("The file is too big (maximum 5 MB).");
  const name = file.name.toLowerCase();
  const bytes = new Uint8Array(await file.arrayBuffer());
  let grid: string[][];
  if (name.endsWith(".xlsx")) grid = readXlsx(bytes);
  else if (name.endsWith(".csv")) grid = readCsv(new TextDecoder("utf-8").decode(bytes));
  else throw new Error("Choose an Excel file (.xlsx) or a CSV file (.csv).");

  if (grid.length > MAX_ROWS + 1) throw new Error(`The sheet has too many rows (maximum ${MAX_ROWS}).`);
  const trimmed = grid.map((r) => {
    const row = r.slice(0, MAX_COLUMNS).map((c) => c.trim());
    while (row.length && row[row.length - 1] === "") row.pop();
    return row;
  });
  const [headers = [], ...rows] = trimmed;
  if (headers.length === 0) throw new Error("The first row of the sheet must hold the column names.");
  return { headers, rows };
}

// ------------------------------------------------------------------ .xlsx

function readXlsx(bytes: Uint8Array): string[][] {
  let files: Record<string, Uint8Array>;
  try {
    files = unzipSync(bytes, {
      filter: (f) => {
        if (f.originalSize > MAX_PART_BYTES) throw new Error("too big");
        return /^xl\/(workbook\.xml|_rels\/workbook\.xml\.rels|sharedStrings\.xml|styles\.xml|worksheets\/[^/]+\.xml)$/.test(f.name);
      },
    });
  } catch {
    throw new Error("This file could not be opened as an Excel file. Save it again as .xlsx and retry.");
  }
  const xml = (path: string): Document | null => {
    const data = files[path];
    if (!data) return null;
    const doc = new DOMParser().parseFromString(new TextDecoder("utf-8").decode(data), "application/xml");
    if (doc.getElementsByTagName("parsererror").length) throw new Error("This Excel file is damaged.");
    return doc;
  };
  const all = (node: Document | Element, tag: string) => Array.from(node.getElementsByTagNameNS("*", tag));

  // First sheet → its file inside the zip
  const workbook = xml("xl/workbook.xml");
  const rels = xml("xl/_rels/workbook.xml.rels");
  const first = workbook && all(workbook, "sheet")[0];
  if (!first || !rels) throw new Error("This Excel file has no sheets.");
  const relId = first.getAttributeNS("http://schemas.openxmlformats.org/officeDocument/2006/relationships", "id")
    ?? first.getAttribute("r:id");
  const target = all(rels, "Relationship").find((r) => r.getAttribute("Id") === relId)?.getAttribute("Target") ?? "";
  const sheetPath = target.startsWith("/") ? target.slice(1) : "xl/" + target.replace(/^\.\//, "");
  const sheet = xml(sheetPath);
  if (!sheet) throw new Error("The first sheet of this Excel file could not be read.");

  // Shared texts (most text cells point into this list)
  const shared = all(xml("xl/sharedStrings.xml") ?? new Document(), "si").map((si) =>
    all(si, "t").filter((t) => (t.parentNode as Element | null)?.localName !== "rPh").map((t) => t.textContent ?? "").join(""),
  );

  // Which cell styles are dates (Excel stores dates as day numbers with a date format)
  const styles = xml("xl/styles.xml");
  const customFormats = new Map<string, string>();
  if (styles) for (const f of all(styles, "numFmt")) customFormats.set(f.getAttribute("numFmtId") ?? "", f.getAttribute("formatCode") ?? "");
  const cellXfs = styles ? all(styles, "cellXfs")[0] : undefined;
  const dateStyle = (cellXfs ? Array.from(cellXfs.children) : []).map((xf) => {
    const id = Number(xf.getAttribute("numFmtId") ?? 0);
    if ((id >= 14 && id <= 22) || (id >= 45 && id <= 47) || (id >= 27 && id <= 36) || (id >= 50 && id <= 58)) return true;
    const code = (customFormats.get(String(id)) ?? "").replace(/"[^"]*"|\[[^\]]*\]|\\./g, "").toLowerCase();
    return /[dmy]/.test(code) && !/^general$/.test(code);
  });

  const grid: string[][] = [];
  for (const row of all(sheet, "row")) {
    const r = Number(row.getAttribute("r") ?? grid.length + 1) - 1;
    if (!(r >= 0 && r <= MAX_ROWS)) continue;
    const cells: string[] = [];
    for (const c of Array.from(row.children).filter((e) => e.localName === "c")) {
      const col = columnIndex(c.getAttribute("r") ?? "") ?? cells.length;
      if (col >= MAX_COLUMNS) continue;
      const type = c.getAttribute("t") ?? "n";
      const v = Array.from(c.children).find((e) => e.localName === "v")?.textContent ?? "";
      let text: string;
      if (type === "s") text = shared[Number(v)] ?? "";
      else if (type === "inlineStr") text = all(c, "t").map((t) => t.textContent ?? "").join("");
      else if (type === "b") text = v === "1" ? "TRUE" : "FALSE";
      else if (type === "e") text = v; // e.g. #REF! : the server will refuse it with a clear message
      else if (type === "n" && v !== "" && dateStyle[Number(c.getAttribute("s") ?? 0)]) text = excelDate(Number(v));
      else text = v;
      while (cells.length < col) cells.push("");
      cells[col] = text;
    }
    while (grid.length < r) grid.push([]);
    grid[r] = cells;
  }
  return grid;
}

/** "C12" → 2 */
function columnIndex(ref: string): number | null {
  const m = /^([A-Z]+)\d+$/.exec(ref);
  if (!m) return null;
  return [...m[1]].reduce((n, ch) => n * 26 + ch.charCodeAt(0) - 64, 0) - 1;
}

/** Excel day number → YYYY-MM-DD (time of day ignored). */
function excelDate(serial: number): string {
  const d = new Date(Date.UTC(1899, 11, 30) + Math.floor(serial) * 86400000);
  return d.toISOString().slice(0, 10);
}

// ------------------------------------------------------------------ .csv

function readCsv(text: string): string[][] {
  text = text.replace(/^﻿/, "");
  const firstLine = text.split(/\r?\n/, 1)[0] ?? "";
  const delimiter = [",", ";", "\t"].reduce((best, d) => (firstLine.split(d).length > firstLine.split(best).length ? d : best), ",");
  const rows: string[][] = [];
  let row: string[] = [];
  let cell = "";
  let quoted = false;
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (quoted) {
      if (ch === '"' && text[i + 1] === '"') { cell += '"'; i++; }
      else if (ch === '"') quoted = false;
      else cell += ch;
    } else if (ch === '"' && cell === "") quoted = true;
    else if (ch === delimiter) { row.push(cell); cell = ""; }
    else if (ch === "\n" || ch === "\r") {
      if (ch === "\r" && text[i + 1] === "\n") i++;
      row.push(cell); rows.push(row); row = []; cell = "";
      if (rows.length > MAX_ROWS + 1) break;
    } else cell += ch;
  }
  if (cell !== "" || row.length) { row.push(cell); rows.push(row); }
  return rows;
}

// ------------------------------------------------------------------ templates (.xlsx)

export interface TemplateSheet {
  name: string;
  rows: string[][];
  /** Column widths in characters. */
  widths?: number[];
}

/** Builds a small .xlsx file (text cells, first row bold) and starts the download. */
export function downloadXlsx(fileName: string, sheets: TemplateSheet[]) {
  const esc = (s: string) => s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  const col = (i: number) => (i >= 26 ? String.fromCharCode(64 + Math.floor(i / 26)) : "") + String.fromCharCode(65 + (i % 26));
  const ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
  const rns = 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
  const files: Record<string, Uint8Array> = {
    "[Content_Types].xml": strToU8(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>${sheets.map((_, i) => `<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>`).join("")}</Types>`),
    "_rels/.rels": strToU8(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>`),
    "xl/workbook.xml": strToU8(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook ${ns} ${rns}><sheets>${sheets.map((s, i) => `<sheet name="${esc(s.name)}" sheetId="${i + 1}" r:id="rId${i + 1}"/>`).join("")}</sheets></workbook>`),
    "xl/_rels/workbook.xml.rels": strToU8(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${sheets.map((_, i) => `<Relationship Id="rId${i + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${i + 1}.xml"/>`).join("")}<Relationship Id="rId${sheets.length + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>`),
    "xl/styles.xml": strToU8(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet ${ns}><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`),
  };
  sheets.forEach((s, i) => {
    const cols = s.widths ? `<cols>${s.widths.map((w, j) => `<col min="${j + 1}" max="${j + 1}" width="${w}" customWidth="1"/>`).join("")}</cols>` : "";
    const rows = s.rows.map((r, ri) => `<row r="${ri + 1}">${r.map((v, ci) =>
      `<c r="${col(ci)}${ri + 1}" t="inlineStr"${ri === 0 ? ' s="1"' : ""}><is><t xml:space="preserve">${esc(v)}</t></is></c>`).join("")}</row>`).join("");
    files[`xl/worksheets/sheet${i + 1}.xml`] = strToU8(`<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet ${ns}><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>${cols}<sheetData>${rows}</sheetData></worksheet>`);
  });
  const blob = new Blob([zipSync(files)], { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" });
  const url = URL.createObjectURL(blob);
  const a = document.createElement("a");
  a.href = url;
  a.download = fileName;
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
