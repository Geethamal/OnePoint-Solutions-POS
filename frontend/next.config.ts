import type { NextConfig } from "next";
import { PHASE_DEVELOPMENT_SERVER } from "next/constants";

// Production build (`npm run build`): plain HTML/JS files in `out/` to upload to cPanel's public_html.
// Development (`npm run dev`): requests to /api/... are passed on to the PHP server on port 8000,
// so the browser sees one site, exactly like on the live server.
// (Static export does not support cacheComponents / partialPrefetching, so they are off.)
export default function config(phase: string): NextConfig {
  const base: NextConfig = {
    images: { unoptimized: true },
    turbopack: {
      rules: {
        "*.css": {
          loaders: ["@tailwindcss/turbopack"],
          as: "*.css",
        },
      },
    },
  };

  if (phase === PHASE_DEVELOPMENT_SERVER) {
    return {
      ...base,
      async rewrites() {
        return [{ source: "/api/:path*", destination: "http://127.0.0.1:8000/api/:path*" }];
      },
    };
  }

  return { ...base, output: "export", trailingSlash: true };
}
