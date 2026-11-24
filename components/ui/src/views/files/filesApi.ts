/**
 * Thin typed wrappers around the file endpoints of one environment (optionally narrowed to one service root).
 * Errors are thrown as `ApiError` (see `unwrap`); the callers translate `problem.code`.
 */
import { api, unwrap } from '@/composables/useApi'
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

  /** Binary upload (multipart). The relay may not exist yet: callers treat 404/501/415 as "not available yet". */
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
