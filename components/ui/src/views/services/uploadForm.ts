/**
 * Rules and calls of an app from an uploaded archive (`source.type: upload`): the form of the wizard, the check of the file
 * before it is sent, and the three calls (upload address, bytes to the relay with progress, look into the archive).
 * The control plane and nexusd have the last word; this keeps the button disabled while the input cannot be valid.
 */
import { api, unwrap, ApiError } from '@/composables/useApi'
import type { S } from '@/api/types'

export interface UploadForm {
  nodeVersion: '20' | '22' | '24'
  startCommand: string
  port: string
  health: string
  /** `KEY=value` per line; the three variables of the platform are refused (also by the server: `env.platform_managed`). */
  env: string
}

export const UPLOAD_NODE_VERSIONS = ['22', '24', '20'] as const
export const UPLOAD_PLATFORM_ENV = ['PORT', 'PUBLIC_URL', 'TRUST_PROXY'] as const
export const UPLOAD_START_PLACEHOLDER = 'node apps/server/dist/server.mjs'
export const UPLOAD_MAX_BYTES = 200 * 1024 * 1024

const START_SHAPE = /^(node|npm|npx)(\s+[A-Za-z0-9._:/@=,+-]{1,200}){0,31}$/
const ENV_KEY = /^[A-Za-z_][A-Za-z0-9_]{0,127}$/

export function archiveNameValid(name: string): boolean {
  return /\.(zip|tar\.gz|tgz)$/i.test(name) && name.length <= 255
}

/** Empty = detected in the archive. Same shape as the server: first word node, npm or npx, no shell characters. */
export function startCommandValid(cmd: string): boolean {
  const c = cmd.trim()
  if (c === '') return true
  return c.length <= 200 && START_SHAPE.test(c) && !/\s(-e|--eval|-p|--print|-i|--interactive)(\s|$)/.test(c) && !c.split(/\s+/).some((w) => w === '..' || w.includes('../'))
}

export interface EnvLine { key: string; value: string }

/** Parses the env editor: blank lines and `#` comments are skipped; `error` names the first bad line (1-based) or a forbidden key. */
export function parseEnvLines(text: string): { items: EnvLine[]; error: null | { line: number; reason: 'shape' | 'platform'; key: string } } {
  const items: EnvLine[] = []
  const lines = text.split(/\r?\n/)
  for (let i = 0; i < lines.length; i++) {
    const l = lines[i]!.trim()
    if (l === '' || l.startsWith('#')) continue
    const eq = l.indexOf('=')
    const key = eq > 0 ? l.slice(0, eq).trim() : ''
    if (!ENV_KEY.test(key)) return { items, error: { line: i + 1, reason: 'shape', key } }
    if ((UPLOAD_PLATFORM_ENV as readonly string[]).includes(key)) return { items, error: { line: i + 1, reason: 'platform', key } }
    items.push({ key, value: l.slice(eq + 1) })
  }
  return { items, error: null }
}

export function uploadFormValid(f: UploadForm): boolean {
  const port = Number(f.port)
  return Number.isInteger(port) && port >= 1 && port <= 65535 && startCommandValid(f.startCommand) && parseEnvLines(f.env).error === null
}

export function formatBytes(n: number): string {
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}

export type UploadInfo = S['ServiceUploadInfo']

export const uploadApi = {
  link: (serviceId: string, file: { name: string; size: number }) =>
    unwrap(api.POST('/services/{serviceId}/upload-link', { params: { path: { serviceId } }, body: { fileName: file.name, sizeBytes: file.size } })),

  inspect: (serviceId: string, uploadId: string) =>
    unwrap(api.GET('/services/{serviceId}/uploads/{uploadId}', { params: { path: { serviceId, uploadId } } })),

  /** Sends the raw bytes to the stream relay (XHR for the progress); returns the upload id for `inspect` and the deployment. */
  send: async (serviceId: string, file: File, onProgress: (fraction: number) => void, signal: AbortSignal): Promise<string> => {
    const link = await uploadApi.link(serviceId, file)
    await new Promise<void>((resolve, reject) => {
      const xhr = new XMLHttpRequest()
      xhr.open(link.method, link.url)
      xhr.setRequestHeader('Content-Type', 'application/octet-stream')
      xhr.upload.onprogress = (ev) => { if (ev.lengthComputable) onProgress(ev.loaded / ev.total) }
      xhr.onload = () => {
        if (xhr.status >= 200 && xhr.status < 300) { onProgress(1); resolve(); return }
        let code = 'error.unknown'
        try { code = (JSON.parse(xhr.responseText) as { error?: { code?: string } }).error?.code ?? code } catch { /* not JSON */ }
        reject(new ApiError({ type: 'about:blank', status: xhr.status, title: xhr.statusText, code }))
      }
      xhr.onerror = () => reject(new ApiError({ type: 'about:blank', status: 0, title: 'network', code: 'error.network' }))
      xhr.onabort = () => reject(new DOMException('aborted', 'AbortError'))
      signal.addEventListener('abort', () => xhr.abort(), { once: true })
      if (signal.aborted) { reject(new DOMException('aborted', 'AbortError')); return }
      xhr.send(file)
    })
    return link.uploadId
  },

  deploy: (serviceId: string, uploadId: string) =>
    unwrap(api.POST('/services/{serviceId}/deployments', { params: { path: { serviceId } }, body: { uploadId } })),
}
