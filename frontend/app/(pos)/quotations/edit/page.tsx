"use client";

import { useSearchParams } from "next/navigation";
import { Suspense, useEffect, useState } from "react";
import { DocumentEditor } from "@/components/DocumentEditor";
import { api, errorMessage } from "@/lib/api";
import type { Doc } from "@/lib/types";

/** Admin: change an open quotation (?id=12). The server checks the role and the status again on save. */
function EditQuotation() {
  const id = Number(useSearchParams().get("id"));
  const [doc, setDoc] = useState<Doc | null>(null);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!id) return;
    api.get<Doc>(`/quotations/${id}`).then(setDoc).catch((e) => setError(errorMessage(e)));
  }, [id]);

  if (!id) return <p className="text-red-700">No quotation chosen.</p>;
  if (error) return <p className="text-red-700">{error}</p>;
  if (!doc) return <p className="text-gray-500">Loading…</p>;
  if (doc.status !== "open") return <p className="text-red-700">Only open quotations can be edited. This one is {doc.status}.</p>;
  return <DocumentEditor type="quotation" edit={doc} />;
}

export default function Page() {
  return (
    <Suspense fallback={<p className="text-gray-500">Loading…</p>}>
      <EditQuotation />
    </Suspense>
  );
}
