/** Size of a database in MB as a short text (MB below 1 GB, otherwise GB with one decimal), formatted for the locale. */
export function formatMB(mb: number, locale: string): string {
  const nf = (n: number, digits: number) => new Intl.NumberFormat(locale, { maximumFractionDigits: digits }).format(n)
  return mb >= 1024 ? `${nf(mb / 1024, 1)} GB` : `${nf(mb, 0)} MB`
}
