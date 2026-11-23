import { i18n } from '@/i18n'

/** Amounts arrive in the smallest currency unit (cent); the provider computes them, the panel only formats. */
export function formatMoney(minor: number | null | undefined, currency: string | null | undefined): string {
  if (minor == null || !currency) return '–'
  try {
    return new Intl.NumberFormat(i18n.global.locale.value, { style: 'currency', currency: currency.toUpperCase() }).format(minor / 100)
  } catch {
    return `${(minor / 100).toFixed(2)} ${currency.toUpperCase()}`
  }
}

/** Hosted pages (Stripe Checkout/Portal, invoices) are only followed when the API returned an https address. */
export function safeHttps(url: string | null | undefined): string | undefined {
  if (!url) return undefined
  try { return new URL(url).protocol === 'https:' ? url : undefined } catch { return undefined }
}

/** Leaves the panel for a hosted page of the payment provider. Returns false if the address is not acceptable. */
export function openHosted(url: string | null | undefined): boolean {
  const safe = safeHttps(url)
  if (!safe) return false
  window.location.assign(safe)
  return true
}
