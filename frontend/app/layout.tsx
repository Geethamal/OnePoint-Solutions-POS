import type { Metadata } from "next";
import { Montserrat, Poppins } from "next/font/google";
import { LOGO_SRC, SHOP_NAME } from "@/lib/brand";
import "./globals.css";

// Fonts are downloaded at build time and served from our own site (no requests to Google at runtime).
const montserrat = Montserrat({ variable: "--font-montserrat", subsets: ["latin"] });
const poppins = Poppins({ variable: "--font-poppins", subsets: ["latin"], weight: ["400", "600", "700"] });

export const metadata: Metadata = {
  title: `${SHOP_NAME} POS`,
  icons: { icon: LOGO_SRC },
  description: "Invoices, quotations, inventory and sales",
  robots: { index: false, follow: false },
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html lang="en" className={`${montserrat.variable} ${poppins.variable} h-full antialiased`}>
      <body className="min-h-full">{children}</body>
    </html>
  );
}
