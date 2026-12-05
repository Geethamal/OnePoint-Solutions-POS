import { Suspense } from "react";
import { DocumentView } from "@/components/DocumentView";

// The document id comes from the address (?id=12), which is only known in the browser.
export default function Page() {
  return (
    <Suspense fallback={<p className="text-gray-500">Loading…</p>}>
      <DocumentView type="quotation" />
    </Suspense>
  );
}
