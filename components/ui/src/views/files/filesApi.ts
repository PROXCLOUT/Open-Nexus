/**
 * Thin typed wrappers around the file endpoints of one environment (optionally narrowed to one service root).
 * Errors are thrown as `ApiError` (see `unwrap`); the callers translate `problem.code`.
 */
import { api, unwrap, ApiError } from '@/composables/useApi'
import type { S } from '@/api/types'

export interface FileScope { environmentId: string; serviceId?: string | null }

export type FileOpInput = S['FileOpInput']
/** Op body without the generated defaults (`recursive`, `overwrite`, `confirm` are filled in below) and without `serviceId` (from the scope). */
export type FileOpBody = Pick<FileOpInput, 'op'> & Partial<Omit<FileOpInput, 'op' | 'serviceId'>>
const DEFAULTS = { recursive: false, overwrite: false, confirm: false }

const p = (s: FileScope) => ({ environmentId: s.environmentId })
const svc = (s: FileScope) => (s.serviceId ? { serviceId: s.serviceId } : {})

export const filesApi = {
  list: (s: FileScope, path: string) =>
    unwrap(api.GET('/environments/{environmentId}/files', { params: { path: p(s), query: { path, ...svc(s) } } })),

  read: (s: FileScope, path: string) =>
    unwrap(api.GET('/environments/{environmentId}/files/content', { params: { path: p(s), query: { path, ...svc(s) } } })),

  /** `expectedMtime: null` = new file; a mismatch gives `409 files.conflict`. */
  save: (s: FileScope, path: string, content: string, expectedMtime: string | null) =>
    unwrap(api.PUT('/environments/{environmentId}/files/content', { params: { path: p(s) }, body: { path, content, expectedMtime, serviceId: s.serviceId ?? null } })),

  /** Immediate operations (mkdir, move, copy, chmod, single-file delete, extract, compress); returns the result or a Plan. */
  op: (s: FileScope, body: FileOpBody) =>
    unwrap(api.POST('/environments/{environmentId}/files/ops', { params: { path: p(s) }, body: { ...DEFAULTS, ...body, serviceId: s.serviceId ?? null } })),

  /** Request for the plan/confirm dialog: `confirm: false` returns the plan, `true` starts the job. */
  opRequest: (s: FileScope, body: Omit<FileOpBody, 'confirm'>) => (confirm: boolean) =>
    api.POST('/environments/{environmentId}/files/ops', { params: { path: p(s) }, body: { ...DEFAULTS, ...body, serviceId: s.serviceId ?? null, confirm } }),

  download: (s: FileScope, path: string) =>
    unwrap(api.POST('/environments/{environmentId}/files/download', { params: { path: p(s) }, body: { path, serviceId: s.serviceId ?? null } })),

  /** Address for a binary upload through the stream relay (`409 files.stream_unavailable`: no relay set up). */
  uploadLink: (s: FileScope, dir: string, name: string, overwrite: boolean, sizeBytes: number) =>
    unwrap(api.POST('/environments/{environmentId}/files/upload-link', { params: { path: p(s) }, body: { path: dir, name, overwrite, sizeBytes, serviceId: s.serviceId ?? null } })),

  /**
   * Binary upload: the raw bytes go to the stream relay (never through the control plane); without a relay the multipart
   * endpoint is the fallback (text only: the callers treat 404/501/415 as "not available yet").
   */
  uploadBinary: async (s: FileScope, dir: string, file: File, overwrite: boolean) => {
    let link: Awaited<ReturnType<typeof filesApi.uploadLink>>
    try {
      link = await filesApi.uploadLink(s, dir, file.name, overwrite, file.size)
    } catch (e) {
      if (e instanceof ApiError && e.problem.code === 'files.stream_unavailable') return filesApi.upload(s, dir, file, overwrite)
      throw e
    }
    const res = await fetch(link.url, { method: link.method, headers: { 'Content-Type': 'application/octet-stream' }, body: file })
    if (!res.ok) {
      const body = (await res.json().catch(() => null)) as { error?: { code?: string } } | null
      throw new ApiError({ type: 'about:blank', status: res.status, title: res.statusText, code: body?.error?.code ?? 'error.unknown' })
    }
  },

  /**
   * Binary upload with progress and cancel (XHR, because `fetch` has no upload progress). Same route as `uploadBinary`:
   * relay link first, multipart (no progress) when no relay is set up.
   */
  uploadTracked: async (s: FileScope, dir: string, file: File, overwrite: boolean, onProgress: (fraction: number) => void, signal: AbortSignal) => {
    let link: Awaited<ReturnType<typeof filesApi.uploadLink>>
    try {
      link = await filesApi.uploadLink(s, dir, file.name, overwrite, file.size)
    } catch (e) {
      if (e instanceof ApiError && e.problem.code === 'files.stream_unavailable') { await filesApi.upload(s, dir, file, overwrite); onProgress(1); return }
      throw e
    }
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
  },

  /** Multipart upload (text only; the fallback of `uploadBinary`). */
  upload: (s: FileScope, dir: string, file: File, overwrite: boolean) => {
    const fd = new FormData()
    fd.append('path', dir)
    fd.append('overwrite', String(overwrite))
    if (s.serviceId) fd.append('serviceId', s.serviceId)
    fd.append('file', file, file.name)
    return unwrap(api.POST('/environments/{environmentId}/files/upload', {
      params: { path: p(s) },
      body: undefined as never,
      bodySerializer: () => fd,
    }))
  },
}

/** Heads-up: the response of an op is either the result or a Plan (folders and several paths on delete). */
export function isPlan(r: unknown): r is S['Plan'] {
  return typeof r === 'object' && r !== null && 'steps' in r
}
