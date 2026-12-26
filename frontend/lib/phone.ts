/**
 * The first phone number in a phone box as a 9-digit key, the same way the server matches customers
 * (app/lib/customers.php phone_keys): 0771234567, 077 123 4567 and +94 77 123 4567 all give 771234567.
 * Null when there is no number with at least 9 digits.
 */
export function phoneKey(text: string): string | null {
  for (const run of text.match(/\+?\d[\d\s\-.()]*\d/g) ?? []) {
    const digits = run.replace(/\D/g, "");
    if (digits.length < 9) continue;
    const take = digits.startsWith("94") && digits.length >= 11 ? 11 : digits.startsWith("0") && digits.length >= 10 ? 10 : Math.min(digits.length, 10);
    return digits.slice(0, take).slice(-9);
  }
  return null;
}

/** Where the Customers page leaves a customer for "New invoice/quotation for this customer". */
export const PREFILL_KEY = "pos-new-bill-customer";
