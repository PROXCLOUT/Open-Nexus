import { createI18n } from 'vue-i18n'
import type { Locale } from '@/api/types'
import de from './de.json'
import en from './en.json'
import fr from './fr.json'
import es from './es.json'

/**
 * Feature areas keep their texts in `parts/<bereich>.<sprache>.json` (flat keys like the base files);
 * all parts are merged into the base file of the same language. Keys must stay unique across files.
 */
const partFiles = import.meta.glob('./parts/*.json', { eager: true, import: 'default' }) as Record<string, Record<string, string>>
function withParts(base: Record<string, string>, locale: string): Record<string, string> {
  const out = { ...base }
  for (const [file, messages] of Object.entries(partFiles)) if (file.endsWith(`.${locale}.json`)) Object.assign(out, messages)
  return out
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
  messages: { de: withParts(de, 'de'), en: withParts(en, 'en'), fr: withParts(fr, 'fr'), es: withParts(es, 'es') },
  datetimeFormats: { de: dateTime, en: dateTime, fr: dateTime, es: dateTime },
  numberFormats: { de: number, en: number, fr: number, es: number },
  missingWarn: false,
  fallbackWarn: false,
})

export function setLocale(locale: Locale) {
  i18n.global.locale.value = locale
  if (typeof document !== 'undefined') document.documentElement.lang = locale
  try { localStorage.setItem(LOCALE_KEY, locale) } catch { /* storage unavailable */ }
}
