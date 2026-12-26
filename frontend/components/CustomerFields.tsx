"use client";

import { useEffect, useState } from "react";
import { api, errorMessage } from "@/lib/api";
import { dmy, rs } from "@/lib/format";
import { phoneKey } from "@/lib/phone";
import type { TillCustomer } from "@/lib/types";

export interface CustomerInput {
  name: string;
  phone: string;
  address: string;
}

export const NO_CUSTOMER: CustomerInput = { name: "", phone: "", address: "" };

type Setter = React.Dispatch<React.SetStateAction<CustomerInput>>;

/**
 * Customer part of a new invoice/quotation: phone (looked up as it is typed), name, address,
 * a "Choose customer" search, and a summary of a returning customer's history to help decide a discount.
 * The bill is linked to the customer by the server when it is saved (by the phone number).
 */
export function CustomerFields({ value, onChange, children }: { value: CustomerInput; onChange: Setter; children?: React.ReactNode }) {
  const key = phoneKey(value.phone);
  const [found, setFound] = useState<{ key: string; customer: TillCustomer | null; error: string } | null>(null);
  const [picking, setPicking] = useState(false);

  // Look the phone number up once a full number is typed. Empty boxes are filled from the saved customer;
  // anything already typed is left alone (a "Use" link is offered instead).
  useEffect(() => {
    if (!key) return;
    let stale = false;
    const t = setTimeout(() => {
      api
        .get<TillCustomer | null>(`/customers/lookup?phone=${key}`)
        .then((c) => {
          if (stale) return;
          setFound({ key, customer: c, error: "" });
          if (c) {
            onChange((v) => phoneKey(v.phone) !== key ? v : {
              ...v,
              name: v.name.trim() ? v.name : c.name ?? "",
              address: v.address.trim() ? v.address : c.address ?? "",
            });
          }
        })
        .catch((e) => !stale && setFound({ key, customer: null, error: errorMessage(e) }));
    }, 400);
    return () => {
      stale = true;
      clearTimeout(t);
    };
  }, [key, onChange]);

  const match = key && found?.key === key ? found : null;
  const c = match?.customer ?? null;
  const set = (k: keyof CustomerInput) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => {
    const v = e.target.value;
    onChange((old) => ({ ...old, [k]: v }));
  };
  const nameDiffers = c?.name && value.name.trim() !== "" && value.name.trim() !== c.name;
  const addressDiffers = c?.address && value.address.trim() !== "" && value.address.trim() !== c.address;
  const anything = value.name !== "" || value.phone !== "" || value.address !== "";

  return (
    <div className="card space-y-3">
      <div className="flex items-center justify-between gap-2">
        <h2 className="font-display font-bold">Customer</h2>
        <div className="flex items-center gap-3">
          {anything && (
            <button type="button" className="text-sm text-gray-500 hover:underline" onClick={() => onChange(NO_CUSTOMER)}>Clear</button>
          )}
          <button type="button" className="btn-secondary px-3 py-1 text-sm" onClick={() => setPicking((p) => !p)}>
            Choose customer
          </button>
        </div>
      </div>

      {picking && (
        <CustomerSearch
          onClose={() => setPicking(false)}
          onPick={(picked) => {
            onChange({ name: picked.name ?? "", phone: picked.phone, address: picked.address ?? "" });
            const k = phoneKey(picked.phone);
            if (k) setFound({ key: k, customer: picked, error: "" });
            setPicking(false);
          }}
        />
      )}

      <div>
        <label className="label" htmlFor="cphone">Phone number(s)</label>
        <textarea id="cphone" className="input" rows={2} value={value.phone} maxLength={100}
          placeholder={"0701234567\n0771234567 (WhatsApp)"} onChange={set("phone")} />
      </div>
      <div>
        <label className="label" htmlFor="cname">Name</label>
        <input id="cname" className="input" value={value.name} maxLength={100}
          placeholder="Leave empty for walk-in" onChange={set("name")} />
        {nameDiffers && (
          <p className="mt-1 text-xs text-gray-600">
            Saved name: <b>{c.name}</b>{" "}
            <button type="button" className="text-brand hover:underline" onClick={() => onChange((v) => ({ ...v, name: c.name ?? "" }))}>Use</button>
          </p>
        )}
      </div>
      <div>
        <label className="label" htmlFor="caddr">Address (optional)</label>
        <textarea id="caddr" className="input" rows={2} value={value.address} maxLength={250} onChange={set("address")} />
        {addressDiffers && (
          <p className="mt-1 text-xs text-gray-600">
            Saved address: <b className="whitespace-pre-line">{c.address}</b>{" "}
            <button type="button" className="text-brand hover:underline" onClick={() => onChange((v) => ({ ...v, address: c.address ?? "" }))}>Use</button>
          </p>
        )}
      </div>

      {c && (
        <div className="space-y-1 rounded-md border border-green-200 bg-green-50 p-3 text-sm text-green-900">
          <div>
            <b>Returning customer</b> · {c.orders} order{c.orders === 1 ? "" : "s"}
            {c.spent_cents !== undefined && <> · {rs(c.spent_cents)} spent</>}
            {c.last_order && <> · last on {dmy(c.last_order)}</>}
          </div>
          <div className={c.unpaid_cents > 0 ? "font-semibold text-amber-800" : ""}>
            Unpaid: {c.unpaid_cents > 0 ? rs(c.unpaid_cents) : "none"}
          </div>
          {c.notes && <div className="whitespace-pre-line">Note: {c.notes}</div>}
          {(nameDiffers || addressDiffers) && (
            <div className="text-xs text-green-800">Saving this bill updates the customer&apos;s saved details to the ones above.</div>
          )}
        </div>
      )}
      {match && !c && !match.error && (
        <p className="text-xs text-gray-500">New customer: they will be saved with this bill.</p>
      )}
      {match?.error && <p className="text-xs text-red-700">{match.error}</p>}
      {value.phone.trim() !== "" && !key && (
        <p className="text-xs text-gray-500">Not a full phone number (9+ digits), so this customer won&apos;t be saved.</p>
      )}

      {children}
    </div>
  );
}

/** Search saved customers by part of a name or phone number (at most 20 results). */
function CustomerSearch({ onPick, onClose }: { onPick: (c: TillCustomer) => void; onClose: () => void }) {
  const [q, setQ] = useState("");
  const [result, setResult] = useState<{ q: string; rows: TillCustomer[]; error: string } | null>(null);
  const term = q.trim();

  useEffect(() => {
    if (term.length < 2) return;
    let stale = false;
    const t = setTimeout(() => {
      api
        .get<TillCustomer[]>(`/customers/search?q=${encodeURIComponent(term)}`)
        .then((rows) => !stale && setResult({ q: term, rows, error: "" }))
        .catch((e) => !stale && setResult({ q: term, rows: [], error: errorMessage(e) }));
    }, 300);
    return () => {
      stale = true;
      clearTimeout(t);
    };
  }, [term]);

  const current = term.length >= 2 && result?.q === term ? result : null;

  return (
    <div className="space-y-2 rounded-md border border-brand/30 bg-brand/5 p-3">
      <div className="flex gap-2">
        <input className="input" autoFocus placeholder="Type a name or phone number" value={q} maxLength={50}
          onChange={(e) => setQ(e.target.value)} onKeyDown={(e) => e.key === "Escape" && onClose()} />
        <button type="button" className="btn-secondary" onClick={onClose}>Close</button>
      </div>
      {term.length < 2 && <p className="text-xs text-gray-500">Type at least 2 letters or digits.</p>}
      {current?.error && <p className="text-xs text-red-700">{current.error}</p>}
      {current && !current.error && current.rows.length === 0 && (
        <p className="text-xs text-gray-500">No saved customer matches. Type the details below; they are saved with the bill.</p>
      )}
      {current && current.rows.length > 0 && (
        <ul className="max-h-64 divide-y overflow-y-auto rounded-md border bg-white">
          {current.rows.map((c) => (
            <li key={c.id}>
              <button type="button" className="block w-full px-3 py-2 text-left hover:bg-gray-50" onClick={() => onPick(c)}>
                <span className="font-semibold">{c.name ?? <span className="text-gray-400">No name</span>}</span>
                <span className="ml-2 text-sm text-gray-600">{c.phone.split("\n")[0]}</span>
                <span className="block text-xs text-gray-500">
                  {c.orders} order{c.orders === 1 ? "" : "s"}
                  {c.unpaid_cents > 0 && <span className="text-amber-700"> · unpaid {rs(c.unpaid_cents)}</span>}
                  {c.address && <> · {c.address.split("\n")[0]}</>}
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
      {current && current.rows.length === 20 && <p className="text-xs text-gray-500">Showing the first 20. Type more to narrow it down.</p>}
    </div>
  );
}
