"use client";

import { useCallback, useEffect, useState } from "react";
import { api } from "./api";
import type { Settings } from "./types";

/** Price list + shop details from the server. */
export function useSettings() {
  const [settings, setSettings] = useState<Settings | null>(null);
  const [error, setError] = useState("");

  const reload = useCallback(() => {
    api.get<Settings>("/settings").then(setSettings).catch((e) => setError(e.message));
  }, []);

  useEffect(reload, [reload]);
  return { settings, error, reload };
}
