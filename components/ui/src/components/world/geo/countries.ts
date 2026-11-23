/** [ISO 3166-1 alpha-2, ISO numeric, centroid lat, centroid lon]; used for live events (country only) and demo data. */
const TABLE: [string, string, number, number][] = [
  ['US', '840', 39.8, -98.6], ['CA', '124', 56.1, -106.3], ['MX', '484', 23.6, -102.5], ['BR', '076', -10.8, -52.9], ['AR', '032', -34.6, -63.6],
  ['CL', '152', -35.7, -71.5], ['CO', '170', 4.6, -74.3], ['PE', '604', -9.2, -75], ['VE', '862', 7.1, -66.2],
  ['GB', '826', 54, -2.5], ['IE', '372', 53.2, -8.1], ['FR', '250', 46.6, 2.4], ['DE', '276', 51.2, 10.4], ['NL', '528', 52.2, 5.5],
  ['BE', '056', 50.6, 4.7], ['CH', '756', 46.8, 8.2], ['AT', '040', 47.6, 14.1], ['IT', '380', 42.8, 12.5], ['ES', '724', 40.2, -3.6],
  ['PT', '620', 39.6, -8], ['PL', '616', 52.1, 19.4], ['CZ', '203', 49.8, 15.5], ['SE', '752', 62.8, 16.7], ['NO', '578', 61.4, 8.7],
  ['FI', '246', 64.5, 26.3], ['DK', '208', 56, 10], ['RO', '642', 45.9, 25], ['BG', '100', 42.7, 25.2], ['GR', '300', 39.1, 22.9],
  ['HU', '348', 47.2, 19.4], ['UA', '804', 49, 31.4], ['BY', '112', 53.7, 28], ['RU', '643', 61.5, 99], ['TR', '792', 39, 35.2],
  ['LT', '440', 55.3, 23.9], ['LV', '428', 56.9, 24.9], ['EE', '233', 58.7, 25.5], ['RS', '688', 44, 20.8], ['HR', '191', 45.1, 15.5],
  ['SK', '703', 48.7, 19.5], ['CN', '156', 35, 103], ['JP', '392', 36.5, 138], ['KR', '410', 36.5, 127.9], ['IN', '356', 22.9, 79.6],
  ['PK', '586', 29.9, 69.4], ['BD', '050', 23.8, 90.3], ['ID', '360', -2.2, 117.3], ['VN', '704', 16.2, 106.3], ['TH', '764', 15.1, 101],
  ['SG', '702', 1.35, 103.8], ['MY', '458', 3.8, 102.3], ['PH', '608', 12.5, 122.7], ['TW', '158', 23.7, 121], ['HK', '344', 22.3, 114.2],
  ['KZ', '398', 48.2, 67.3], ['IR', '364', 32.6, 54.3], ['IQ', '368', 33, 43.7], ['SA', '682', 24.2, 44.5], ['IL', '376', 31.4, 35],
  ['AE', '784', 23.9, 54.3], ['EG', '818', 26.5, 29.8], ['ZA', '710', -29, 24.7], ['NG', '566', 9.6, 8.1], ['KE', '404', 0.2, 37.9],
  ['MA', '504', 31.8, -7.1], ['DZ', '012', 28.2, 2.6], ['ET', '231', 8.6, 39.6], ['AU', '036', -25.7, 134.5], ['NZ', '554', -41.8, 172.5],
]

const BY_A2 = new Map(TABLE.map(([a2, num, lat, lon]) => [a2, { a2, num, lat, lon }]))
export const COUNTRY_CODES = TABLE.map((r) => r[0])

/** Centroid of a country or undefined when unknown. */
export function centroid(a2: string | null | undefined): { lat: number; lon: number } | undefined {
  const c = a2 ? BY_A2.get(a2.toUpperCase()) : undefined
  return c ? { lat: c.lat, lon: c.lon } : undefined
}
/** ISO numeric id (as used by the map shapes) of an alpha-2 code. */
export function numericOf(a2: string | null | undefined): string | undefined {
  return a2 ? BY_A2.get(a2.toUpperCase())?.num : undefined
}

/** Localized country name; `–` for unknown/grouped. */
export function countryName(a2: string | null | undefined, locale: string): string {
  if (!a2 || a2 === 'XX') return '–'
  try { return new Intl.DisplayNames([locale], { type: 'region' }).of(a2.toUpperCase()) ?? a2 } catch { return a2 }
}
