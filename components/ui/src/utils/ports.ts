/** Helpers of the "Öffentliche Ports" panel (service ports). The server checks everything again; this only keeps the form honest. */

export interface PortField { value: number | null; error: 'format' | null }

/** A TCP/UDP port typed into a field: whole number 1 to 65535. Empty is fine when the field is optional. */
export function parsePortField(text: string, required: boolean): PortField {
  const s = text.trim()
  if (s === '') return { value: null, error: required ? 'format' : null }
  if (!/^\d{1,5}$/.test(s)) return { value: null, error: 'format' }
  const n = Number(s)
  return n >= 1 && n <= 65535 ? { value: n, error: null } : { value: null, error: 'format' }
}

/** What a player or client types: `host:port`; without a public name of the node only the number. */
export function portAddress(p: { address?: string | null; publicPort: number }): string {
  return p.address ?? String(p.publicPort)
}
