"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { AuthProvider, useAuth } from "@/lib/auth";
import { LOGO_SRC, SHOP_NAME } from "@/lib/brand";

const NAV = [
  { href: "/invoices/new", label: "New invoice" },
  { href: "/invoices", label: "Invoices" },
  { href: "/quotations/new", label: "New quotation" },
  { href: "/quotations", label: "Quotations" },
  { href: "/customers", label: "Customers", admin: true },
  { href: "/inventory", label: "Inventory" },
  { href: "/expenses", label: "Expenses" },
  { href: "/reports", label: "Sales reports", admin: true },
  { href: "/settings", label: "Settings", admin: true },
];

function Shell({ children }: { children: React.ReactNode }) {
  const { user, loading, logout } = useAuth();
  const router = useRouter();
  const pathname = usePathname().replace(/\/$/, "") || "/";
  const [menuOpen, setMenuOpen] = useState(false);

  useEffect(() => {
    if (!loading && !user) router.replace("/login");
  }, [loading, user, router]);

  if (!user) {
    return <div className="flex min-h-screen items-center justify-center text-gray-500">Loading…</div>;
  }

  const items = NAV.filter((n) => !n.admin || user.role === "admin");

  return (
    <div className="min-h-screen md:flex">
      <header className="no-print flex items-center justify-between bg-brand px-4 py-2 text-white md:hidden">
        <span className="flex items-center gap-2">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={LOGO_SRC} alt="" className="h-9 w-auto rounded bg-white p-0.5" />
          <span className="font-display font-bold">{SHOP_NAME}</span>
        </span>
        <button className="rounded border border-white/40 px-3 py-1 text-sm" onClick={() => setMenuOpen((o) => !o)}>
          Menu
        </button>
      </header>

      <aside
        className={`no-print w-full shrink-0 bg-brand text-white md:sticky md:top-0 md:flex md:h-screen md:w-56 md:flex-col ${menuOpen ? "block" : "hidden md:flex"}`}
      >
        <div className="hidden px-4 py-4 md:block">
          <div className="rounded-lg bg-white p-2">
            {/* eslint-disable-next-line @next/next/no-img-element */}
            <img src={LOGO_SRC} alt={SHOP_NAME} className="mx-auto h-20 w-auto" />
          </div>
          <div className="mt-3 font-display text-lg leading-tight font-bold">{SHOP_NAME}</div>
          <div className="text-xs text-white/70">Point of sale</div>
          <div className="mt-2 h-1 w-10 rounded bg-accent" />
        </div>
        <nav className="flex-1 space-y-1 px-3 py-2">
          {items.map((n) => {
            const active = pathname === n.href;
            return (
              <Link key={n.href} href={n.href} onClick={() => setMenuOpen(false)}
                className={`block rounded-md px-3 py-2 text-sm font-semibold ${active ? "bg-white text-brand" : "text-white/85 hover:bg-white/10"}`}>
                {n.label}
              </Link>
            );
          })}
        </nav>
        <div className="border-t border-white/15 px-5 py-4 text-sm">
          <div className="font-semibold">{user.full_name}</div>
          <div className="text-xs text-white/70 capitalize">{user.role}</div>
          <button onClick={logout} className="mt-2 text-xs font-semibold text-accent hover:underline">Log out</button>
        </div>
      </aside>

      <main className="min-w-0 flex-1 p-4 md:p-6">{children}</main>
    </div>
  );
}

export default function PosLayout({ children }: { children: React.ReactNode }) {
  return (
    <AuthProvider>
      <Shell>{children}</Shell>
    </AuthProvider>
  );
}
