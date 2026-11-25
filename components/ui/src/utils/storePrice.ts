import { formatMoney } from '@/utils/money'
import type { S } from '@/api/types'

export type ListingPricing = S['StoreItemListingPricing']

export interface PriceBadge {
  /** i18n key and params of the main text */
  key: string
  params: Record<string, string>
  tone: 'ok' | 'info' | 'neutral'
  /** the normal price, shown struck through next to a "free" text (entitled customers) */
  struck: string | null
}

/** The amount with its period, e.g. "19,00 € / Monat". */
export const priceText = (p: ListingPricing): { key: string; params: Record<string, string> } => ({
  key: `store.price.${p.interval ?? 'once'}`, params: { amount: formatMoney(p.amount, p.currency) },
})

/**
 * What a store card shows: "Kostenlos" for free entries, "Kostenlos in Ihrem Paket" with the normal price struck through for a paid entry the
 * customer is entitled to, otherwise the price. Entries without `pricing` (image catalog) are free.
 */
export function priceBadge(p: ListingPricing | undefined): PriceBadge {
  if (!p || p.type === 'free') return { key: 'store.price.free', params: {}, tone: 'ok', struck: null }
  const normal = priceText(p)
  if (p.free) {
    const key = p.freeReason === 'plan' ? 'store.price.free_plan' : p.freeReason === 'operator' ? 'store.price.free_operator' : p.freeReason === 'everyone' ? 'store.price.free' : 'store.price.free_customer'
    return { key, params: {}, tone: 'ok', struck: normal.params.amount }
  }
  return { ...normal, tone: 'info', struck: null }
}
