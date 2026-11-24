import type { S } from '@/api/types'

export type BillingRow = NonNullable<S['BillingOverview']['subscriptions']>[number]

/** Failed payments: subscriptions the provider reports as `past_due` or `unpaid` (including those already paused for it). */
export const isLate = (r: Pick<BillingRow, 'status'>): boolean => r.status === 'past_due' || r.status === 'unpaid'

/** Late ones first by the day the grace period ends (the most urgent on top), then by customer. */
export function lateSubscriptions(rows: BillingRow[]): BillingRow[] {
  return rows.filter(isLate).sort((a, b) => (a.graceEndsAt ?? '9999').localeCompare(b.graceEndsAt ?? '9999') || a.customerName.localeCompare(b.customerName))
}

/** Rows of the customer table; `onlyLate` narrows it to the failed payments. */
export function billingRows(rows: BillingRow[], onlyLate: boolean): BillingRow[] {
  return onlyLate ? lateSubscriptions(rows) : rows
}
