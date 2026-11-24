import { createI18n } from 'vue-i18n'
import type { Locale } from '@/api/types'

/**
 * Each language is its own chunk (`bundle.<lang>.ts`: base file plus `parts/<area>.<lang>.json`, keys unique across files).
 * Only the active language is loaded before the first render; English (fallback for gaps) only when a key is missing.
 */
const loaders: Record<Locale, () => Promise<{ default: Record<string, string> }>> = {
  de: () => import('./bundle.de'),
  en: () => import('./bundle.en'),
  fr: () => import('./bundle.fr'),
  es: () => import('./bundle.es'),
}

export const LOCALES: Locale[] = ['de', 'en', 'fr', 'es']
const LOCALE_KEY = 'nexus.locale'

const dateTime = {
  short: { dateStyle: 'medium' },
  long: { dateStyle: 'medium', timeStyle: 'short' },
  time: { timeStyle: 'medium' },
} as const
const number = { decimal: { maximumFractionDigits: 1 }, compact: { notation: 'compact', maximumFractionDigits: 1 } } as const

export function isLocale(value: unknown): value is Locale {
  return LOCALES.includes(value as Locale)
}

function initialLocale(): Locale {
  try {
    const stored = localStorage.getItem(LOCALE_KEY)
    if (isLocale(stored)) return stored
  } catch { /* storage unavailable */ }
  const browser = typeof navigator === 'undefined' ? '' : navigator.language.slice(0, 2)
  return isLocale(browser) ? browser : 'en'
}

export const i18n = createI18n({
  legacy: false,
  locale: initialLocale(),
  fallbackLocale: 'en',
  // Message files are flat ({"a.b": "…"}) so that `a.b` and `a.b.simple` can coexist; resolve keys literally.
  messageResolver: (messages: unknown, path: string) => (messages as Record<string, string>)[path] ?? null,
  messages: {},
  datetimeFormats: { de: dateTime, en: dateTime, fr: dateTime, es: dateTime },
  numberFormats: { de: number, en: number, fr: number, es: number },
  // English is the complete fallback, but only fetched when a key is really missing in the active language.
  missing: (_locale: string, key: string) => { void loadLocale('en').catch(() => {}); return key },
  missingWarn: false,
  fallbackWarn: false,
})

const loading = new Map<Locale, Promise<void>>()

/** Loads the messages of a language once. */
export function loadLocale(locale: Locale): Promise<void> {
  let p = loading.get(locale)
  if (!p) {
    p = loaders[locale]().then((m) => { i18n.global.setLocaleMessage(locale, m.default) })
    p.catch(() => loading.delete(locale))
    loading.set(locale, p)
  }
  return p
}

/** Loads the active language before the first render; English (fallback) only on demand, see `missing`. */
export async function initI18n(): Promise<void> {
  const locale = i18n.global.locale.value as Locale
  await loadLocale(locale)
  if (typeof document !== 'undefined') document.documentElement.lang = locale
}

/** Switches the language; the messages are loaded first, so the UI never shows raw keys. */
export async function setLocale(locale: Locale): Promise<void> {
  await loadLocale(locale)
  i18n.global.locale.value = locale
  if (typeof document !== 'undefined') document.documentElement.lang = locale
  try { localStorage.setItem(LOCALE_KEY, locale) } catch { /* storage unavailable */ }
}
