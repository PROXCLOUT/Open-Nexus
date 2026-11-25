/** Validierung der öffentlichen Serveradresse (spiegelt `App\Node\PublicAddress` der Control Plane; der Server entscheidet verbindlich). */

const V4 = /^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$/
const HOST = /^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/

function v4Number(ip: string): number {
  return ip.split('.').reduce((n, part) => n * 256 + Number(part), 0)
}

/** Öffentliche IPv4: gültig und weder privat, Loopback, Link-Local, CGNAT, Dokumentation noch reserviert. */
export function isPublicIPv4(ip: string): boolean {
  if (!V4.test(ip) || ip.split('.').some((p) => p.length > 1 && p.startsWith('0'))) return false
  const n = v4Number(ip)
  const blocked: Array<[string, number]> = [
    ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24],
    ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 3],
  ]
  return !blocked.some(([base, bits]) => Math.floor(n / 2 ** (32 - bits)) === Math.floor(v4Number(base) / 2 ** (32 - bits)))
}

/** Die acht 16-Bit-Gruppen einer IPv6-Adresse (nach Auflösung von `::`); null bei ungültiger Schreibweise. */
function ipv6Groups(ip: string): number[] | null {
  if (!/^[0-9a-f:]+$/i.test(ip) || ip.includes(':::') || (ip.match(/::/g) ?? []).length > 1) return null
  const [head, tail] = ip.split('::')
  const h = head ? head.split(':') : []
  const tl = tail === undefined ? [] : tail ? tail.split(':') : []
  if (tail === undefined ? h.length !== 8 : h.length + tl.length > 7) return null
  const groups = [...h, ...Array(tail === undefined ? 0 : 8 - h.length - tl.length).fill('0'), ...tl]
  if (groups.length !== 8 || groups.some((g) => !/^[0-9a-f]{1,4}$/i.test(g))) return null
  return groups.map((g) => parseInt(g, 16))
}

/** Öffentliche (globale) IPv6: 2000::/3, ohne Dokumentationsbereich 2001:db8::/32. */
export function isPublicIPv6(ip: string): boolean {
  const g = ipv6Groups(ip.trim())
  if (!g) return false
  if (g[0] === 0x2001 && g[1] === 0x0db8) return false
  return (g[0] & 0xe000) === 0x2000
}

export function isHostname(h: string): boolean {
  return h.length <= 253 && HOST.test(h)
}

export type AddressField = 'publicIPv4' | 'publicIPv6' | 'publicHostname'

/** Fehlerart je Feld (leer ist erlaubt = Wert löschen); sonst `{}`. */
export function validateAddress(v: { publicIPv4: string; publicIPv6: string; publicHostname: string }): Partial<Record<AddressField, 'ipv4' | 'ipv6' | 'hostname'>> {
  const e: Partial<Record<AddressField, 'ipv4' | 'ipv6' | 'hostname'>> = {}
  const v4 = v.publicIPv4.trim()
  const v6 = v.publicIPv6.trim()
  const h = v.publicHostname.trim().toLowerCase().replace(/\.$/, '')
  if (v4 && !isPublicIPv4(v4)) e.publicIPv4 = 'ipv4'
  if (v6 && !isPublicIPv6(v6)) e.publicIPv6 = 'ipv6'
  if (h && !isHostname(h)) e.publicHostname = 'hostname'
  return e
}
