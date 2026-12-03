/**
 * Form rules of an app with runtime `binary` (`BinarySettings`): a prebuilt release program that nexusd downloads into the cell, verifies by
 * SHA-256 and runs. The same rules as the control plane (`App\Hosting\Runtime\BinarySpec`) and nexusd (`ops.BinaryDeploy.Validate`); the server
 * has the last word, this only keeps the button disabled while the form cannot be valid.
 */
export interface BinaryForm {
  url: string
  sha256: string
  archive: 'none' | 'tar.gz' | 'zip'
  entrypoint: string
  args: string
  tls: boolean
  port: string
  health: string
}

export const BINARY_MAX_ARGS = 64
export const BINARY_MAX_ARG_LENGTH = 512

const URL_FORBIDDEN = /[\s\x00-\x1f\x7f\\'"`$;|&<>]/ // eslint-disable-line no-control-regex
const ENTRY = /^[A-Za-z0-9._+-]+(\/[A-Za-z0-9._+-]+){0,9}$/
const SHA256 = /^[0-9a-f]{64}$/

/** One argument per line; empty lines are dropped. No shell: every line is exactly one argument. */
export function binaryArgs(text: string): string[] {
  return text.split(/\r?\n/).filter((l) => l !== '')
}

export function binaryUrlValid(url: string): boolean {
  const u = url.trim()
  if (u.length === 0 || u.length > 500 || u.startsWith('-') || URL_FORBIDDEN.test(u)) return false
  try {
    const parsed = new URL(u)
    return parsed.protocol === 'https:' && parsed.hostname !== '' && parsed.username === '' && parsed.password === ''
  } catch {
    return false
  }
}

export function binaryShaValid(sha: string): boolean {
  return SHA256.test(sha.trim().toLowerCase())
}

export function binaryEntryValid(archive: BinaryForm['archive'], entrypoint: string): boolean {
  const e = entrypoint.trim()
  if (e === '') return archive === 'none' // the file keeps a default name
  if (!ENTRY.test(e) || e.length > 200 || e.includes('..') || e.startsWith('./')) return false
  return archive !== 'none' || !e.includes('/')
}

export function binaryArgsValid(text: string): boolean {
  const args = binaryArgs(text)
  return args.length <= BINARY_MAX_ARGS && args.every((a) => a.length <= BINARY_MAX_ARG_LENGTH && !a.includes('\0'))
}

export function binaryValid(f: BinaryForm): boolean {
  const port = Number(f.port)
  return binaryUrlValid(f.url) && binaryShaValid(f.sha256) && binaryEntryValid(f.archive, f.entrypoint) && binaryArgsValid(f.args) && Number.isInteger(port) && port >= 1 && port <= 65535
}
