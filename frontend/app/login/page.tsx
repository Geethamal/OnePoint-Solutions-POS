"use client";

import { useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { api, errorMessage, setCsrf } from "@/lib/api";
import { LOGO_SRC, SHOP_NAME } from "@/lib/brand";

export default function LoginPage() {
  const router = useRouter();
  const [username, setUsername] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  // Get a CSRF token first; if already logged in, go straight in.
  useEffect(() => {
    api
      .get<{ user: unknown; csrf: string }>("/auth/me")
      .then((res) => {
        setCsrf(res.csrf);
        if (res.user) router.replace("/");
      })
      .catch((e) => setError(errorMessage(e)));
  }, [router]);

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      const res = await api.post<{ csrf: string }>("/auth/login", { username, password });
      setCsrf(res.csrf);
      router.replace("/");
    } catch (err) {
      setError(errorMessage(err));
      setBusy(false);
    }
  }

  return (
    <main className="flex min-h-screen items-center justify-center p-4">
      <form onSubmit={submit} className="card w-full max-w-sm space-y-4 p-6">
        <div className="text-center">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src={LOGO_SRC} alt="" className="mx-auto h-28 w-auto" />
          <h1 className="mt-3 font-display text-xl font-bold text-brand">{SHOP_NAME}</h1>
          <p className="text-sm text-gray-500">Sign in to the point of sale</p>
        </div>
        <div>
          <label className="label" htmlFor="username">Username</label>
          <input id="username" className="input" autoComplete="username" value={username}
            onChange={(e) => setUsername(e.target.value)} required autoFocus />
        </div>
        <div>
          <label className="label" htmlFor="password">Password</label>
          <input id="password" type="password" className="input" autoComplete="current-password" value={password}
            onChange={(e) => setPassword(e.target.value)} required />
        </div>
        {error && <p className="rounded-md bg-red-50 p-2 text-sm text-red-700" role="alert">{error}</p>}
        <button className="btn-primary w-full" disabled={busy}>{busy ? "Signing in…" : "Sign in"}</button>
      </form>
    </main>
  );
}
