/**
 * SFTP/SSH access: validation and request payload. Rules (contract `SshUserInput`):
 * at least one of key or password; password only if the operator allows it; own password at least `passwordMinLength`;
 * `shell: false` (SFTP only) is the default; the root is the environment (serviceId null) or one service.
 */
import type { S } from '@/api/types'

export type SshUserInput = S['SshUserInput']

export interface SftpForm {
  username: string
  /** 'sftp' = files only, 'ssh' = with shell (needs a fresh confirmation) */
  access: 'sftp' | 'ssh'
  usePassword: boolean
  /** 'generate' = the server creates a strong password and returns it once */
  passwordMode: 'generate' | 'own'
  password: string
  useKey: boolean
  publicKey: string
  /** '' = whole environment */
  serviceId: string
}

export interface SftpSettings { allowPasswordAuth: boolean; passwordMinLength: number; allowedKeyTypes: string[] }

export const DEFAULT_SFTP_SETTINGS: SftpSettings = { allowPasswordAuth: false, passwordMinLength: 16, allowedKeyTypes: ['ed25519', 'ecdsa', 'rsa'] }

export const USERNAME_RE = /^[a-z][a-z0-9_-]{2,31}$/

export function emptySftpForm(): SftpForm {
  return { username: '', access: 'sftp', usePassword: true, passwordMode: 'generate', password: '', useKey: false, publicKey: '', serviceId: '' }
}

const KEY_PREFIXES: Record<string, string[]> = {
  ed25519: ['ssh-ed25519', 'sk-ssh-ed25519@openssh.com'],
  ecdsa: ['ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521', 'sk-ecdsa-sha2-nistp256@openssh.com'],
  rsa: ['ssh-rsa'],
}

/** Key type of an OpenSSH public key line, or null when the prefix is none we accept. */
export function keyTypeOf(line: string): 'ed25519' | 'ecdsa' | 'rsa' | null {
  const prefix = line.trim().split(/\s+/)[0] ?? ''
  for (const [type, prefixes] of Object.entries(KEY_PREFIXES)) if (prefixes.includes(prefix)) return type as 'ed25519' | 'ecdsa' | 'rsa'
  return null
}

export type KeyProblem = 'empty' | 'prefix' | 'format' | 'type_not_allowed' | 'private_key'

/** Local plausibility check (the server validates for real: `ssh.key_invalid`). Never accepts a private key. */
export function keyProblem(line: string, allowed: readonly string[]): KeyProblem | null {
  const v = line.trim()
  if (!v) return 'empty'
  if (/BEGIN [A-Z ]*PRIVATE KEY/.test(v)) return 'private_key'
  if (v.includes('\n')) return 'format'
  const type = keyTypeOf(v)
  if (!type) return 'prefix'
  const parts = v.split(/\s+/)
  if (parts.length < 2 || !/^[A-Za-z0-9+/]+={0,3}$/.test(parts[1]) || parts[1].length < 40) return 'format'
  return allowed.includes(type) ? null : 'type_not_allowed'
}

export type SftpErrors = Partial<Record<'username' | 'auth' | 'password' | 'publicKey', string>>

/** Returns i18n keys per field; an empty object means valid. */
export function validateSftp(f: SftpForm, s: SftpSettings): SftpErrors {
  const e: SftpErrors = {}
  if (!USERNAME_RE.test(f.username)) e.username = 'sftp.err.username'
  const pw = f.usePassword && s.allowPasswordAuth
  if (!pw && !f.useKey) e.auth = 'sftp.err.auth_required'
  if (pw && f.passwordMode === 'own' && f.password.length < s.passwordMinLength) e.password = 'sftp.err.password_short'
  if (f.useKey) {
    const p = keyProblem(f.publicKey, s.allowedKeyTypes)
    if (p) e.publicKey = `sftp.err.key_${p}`
  }
  return e
}

/** Request body: `password` only for an own password (otherwise the server generates one); `publicKeys` only with a key. */
export function buildSftpPayload(f: SftpForm, s: SftpSettings): SshUserInput {
  const pw = f.usePassword && s.allowPasswordAuth
  const body: SshUserInput = { username: f.username.trim(), shell: f.access === 'ssh', passwordAuth: false, serviceId: f.serviceId || null }
  if (pw) {
    body.passwordAuth = true
    if (f.passwordMode === 'own') body.password = f.password
  }
  if (f.useKey) body.publicKeys = [{ publicKey: f.publicKey.trim() }]
  return body
}

/** Login name at the gateway: pattern from `GET …/ssh`, e.g. `<benutzer>@<umgebungs-slug>`. */
export function gatewayUser(pattern: string, username: string, envSlug: string): string {
  return pattern.replace('<benutzer>', username).replace('<umgebungs-slug>', envSlug)
}

export function slugFromExample(cmd: string | undefined): string | null {
  // The environment slug is not a field of the API, but part of `exampleCommand` (`sftp -P 2222 user@slug@host`).
  const last = cmd?.trim().split(/\s+/).pop() ?? ''
  const parts = last.split('@')
  return parts.length >= 3 ? parts.slice(1, -1).join('@') : null
}

/** `sftp -P <port> <login>@<host>`, where the login is already `<user>@<environment>` (see `gatewayUser`). */
export function sftpCommand(port: number, user: string, host: string): string {
  return `sftp -P ${port} ${user}@${host}`
}
