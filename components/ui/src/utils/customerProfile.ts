import { ApiError } from '@/composables/useApi'
import type { Customer } from '@/api/types'

/**
 * Billing profile of a customer (address and VAT ID, USt-IdNr.): form helpers shared by the customer dialog and the
 * customer's own "Rechnungsadresse" dialog. The server is the judge of the format (per EU country, see
 * control-plane `TaxProfile`); this side only normalizes the way the server does and catches the obvious mismatch early.
 */

/** ISO 3166-1 alpha-2, the same list as the control plane (a test compares both) */
export const COUNTRY_CODES = [
  'AD', 'AE', 'AF', 'AG', 'AI', 'AL', 'AM', 'AO', 'AQ', 'AR', 'AS', 'AT', 'AU', 'AW', 'AX', 'AZ', 'BA', 'BB', 'BD', 'BE', 'BF', 'BG', 'BH', 'BI', 'BJ', 'BL', 'BM', 'BN', 'BO', 'BQ', 'BR', 'BS', 'BT', 'BV', 'BW', 'BY', 'BZ',
  'CA', 'CC', 'CD', 'CF', 'CG', 'CH', 'CI', 'CK', 'CL', 'CM', 'CN', 'CO', 'CR', 'CU', 'CV', 'CW', 'CX', 'CY', 'CZ', 'DE', 'DJ', 'DK', 'DM', 'DO', 'DZ', 'EC', 'EE', 'EG', 'EH', 'ER', 'ES', 'ET', 'FI', 'FJ', 'FK', 'FM', 'FO', 'FR',
  'GA', 'GB', 'GD', 'GE', 'GF', 'GG', 'GH', 'GI', 'GL', 'GM', 'GN', 'GP', 'GQ', 'GR', 'GS', 'GT', 'GU', 'GW', 'GY', 'HK', 'HM', 'HN', 'HR', 'HT', 'HU', 'ID', 'IE', 'IL', 'IM', 'IN', 'IO', 'IQ', 'IR', 'IS', 'IT', 'JE', 'JM', 'JO', 'JP',
  'KE', 'KG', 'KH', 'KI', 'KM', 'KN', 'KP', 'KR', 'KW', 'KY', 'KZ', 'LA', 'LB', 'LC', 'LI', 'LK', 'LR', 'LS', 'LT', 'LU', 'LV', 'LY', 'MA', 'MC', 'MD', 'ME', 'MF', 'MG', 'MH', 'MK', 'ML', 'MM', 'MN', 'MO', 'MP', 'MQ', 'MR', 'MS', 'MT', 'MU', 'MV', 'MW', 'MX', 'MY', 'MZ',
  'NA', 'NC', 'NE', 'NF', 'NG', 'NI', 'NL', 'NO', 'NP', 'NR', 'NU', 'NZ', 'OM', 'PA', 'PE', 'PF', 'PG', 'PH', 'PK', 'PL', 'PM', 'PN', 'PR', 'PS', 'PT', 'PW', 'PY', 'QA', 'RE', 'RO', 'RS', 'RU', 'RW',
  'SA', 'SB', 'SC', 'SD', 'SE', 'SG', 'SH', 'SI', 'SJ', 'SK', 'SL', 'SM', 'SN', 'SO', 'SR', 'SS', 'ST', 'SV', 'SX', 'SY', 'SZ', 'TC', 'TD', 'TF', 'TG', 'TH', 'TJ', 'TK', 'TL', 'TM', 'TN', 'TO', 'TR', 'TT', 'TV', 'TW', 'TZ',
  'UA', 'UG', 'UM', 'US', 'UY', 'UZ', 'VA', 'VC', 'VE', 'VG', 'VI', 'VN', 'VU', 'WF', 'WS', 'XK', 'YE', 'YT', 'ZA', 'ZM', 'ZW',
] as const

/** Countries first that this panel's customers mostly live in (German-first), then the rest by localized name. */
const FIRST = ['DE', 'AT', 'CH']

/** Country select options with names in the UI language (`Intl.DisplayNames`); falls back to the code where unsupported. */
export function countryOptions(locale: string): { value: string; label: string }[] {
  let names: Intl.DisplayNames | null = null
  try { names = new Intl.DisplayNames([locale], { type: 'region' }) } catch { /* unsupported: show codes */ }
  const label = (code: string) => names?.of(code) ?? code
  const rest = COUNTRY_CODES.filter((c) => !FIRST.includes(c)).map((value) => ({ value, label: label(value) })).sort((a, b) => a.label.localeCompare(b.label, locale))
  return [...FIRST.map((value) => ({ value, label: label(value) })), ...rest]
}

/** Upper case, without spaces, dots, hyphens and slashes: the stored form (same rule as the server) */
export const normalizeVatId = (raw: string): string => raw.replace(/[\s.\-/]+/g, '').toUpperCase()

/** VAT prefix of an address country where the country has a national EU scheme (Greece: `EL`); `null` elsewhere */
const EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK']
export const vatPrefixOf = (country: string): string | null => (country === 'GR' ? 'EL' : EU.includes(country) ? country : null)

/** Quick check while typing: the number starts with another EU state's prefix than the address country. `null` = nothing to say (the server checks the format on save). */
export function vatPrefixMismatch(vatId: string, country: string): { vatPrefix: string; expected: string } | null {
  const expected = country ? vatPrefixOf(country) : null
  const vat = normalizeVatId(vatId)
  const given = vat.slice(0, 2)
  if (!expected || vat.length < 2 || !/^[A-Z]{2}$/.test(given)) return null
  const known = given === 'EL' || given === 'XI' || EU.includes(given)
  return known && given !== expected ? { vatPrefix: given, expected } : null
}

export const PROFILE_FIELDS = ['companyName', 'addressLine1', 'addressLine2', 'postalCode', 'city', 'region', 'country', 'vatId', 'billingEmail'] as const
export type ProfileField = typeof PROFILE_FIELDS[number]
export type ProfileForm = Record<ProfileField, string>

export const profileForm = (c?: Pick<Customer, ProfileField>): ProfileForm =>
  Object.fromEntries(PROFILE_FIELDS.map((f) => [f, c?.[f] ?? ''])) as ProfileForm

/**
 * Body fields of the profile. An empty field is `null` when editing (clears the stored value) and left out when creating.
 * A company name only goes with a company.
 */
export function profileBody(form: ProfileForm, opts: { creating: boolean; kind?: string }): Partial<Record<ProfileField, string | null>> {
  const out: Partial<Record<ProfileField, string | null>> = {}
  for (const f of PROFILE_FIELDS) {
    const v = form[f].trim()
    if (f === 'companyName' && opts.kind === 'person') { if (!opts.creating) out[f] = null; continue }
    if (v === '') { if (!opts.creating) out[f] = null; continue }
    out[f] = f === 'vatId' ? normalizeVatId(v) : f === 'country' ? v.toUpperCase() : v
  }
  return out
}

/** Whether any profile field is filled in */
export const hasProfile = (c: Pick<Customer, ProfileField>): boolean => PROFILE_FIELDS.some((f) => !!c[f])

/** The postal address as printed lines: name, street, "postal city", region, country name */
export function addressLines(c: Pick<Customer, ProfileField | 'name'>, locale: string): string[] {
  let country = c.country ?? ''
  try { country = c.country ? new Intl.DisplayNames([locale], { type: 'region' }).of(c.country) ?? c.country : '' } catch { /* keep the code */ }
  return [c.companyName || c.name, c.addressLine1, c.addressLine2, [c.postalCode, c.city].filter(Boolean).join(' '), c.region, country].filter((l): l is string => !!l)
}

/** Field of a VAT problem returned by the server (`customer.vat_*`), so the message can sit at the field instead of the dialog's footer */
export const isVatProblem = (e: unknown): boolean => e instanceof ApiError && e.problem.code.startsWith('customer.vat_')
