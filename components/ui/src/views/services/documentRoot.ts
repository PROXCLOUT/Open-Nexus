/**
 * Start directory of a website (`WebsiteSpec.documentRoot`): relative to `www`, `.` = `www` itself.
 * The same rules as the control plane (`App\Service\DocumentRoot`) and nexusd (`ValidDocumentRoot`).
 */
export const DOCUMENT_ROOT_MAX_DEPTH = 10
export const DOCUMENT_ROOT_EXAMPLES = ['public', 'web', '.'] as const

export type DocumentRootProblem = 'absolute' | 'parent' | 'depth' | 'chars' | 'length'
export type DocumentRootResult = { ok: true; value: string } | { ok: false; problem: DocumentRootProblem }

const SEGMENT = /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/

/** `''`, `/`, `.` and `./` mean `www`; `public/` and `./public` become `public`. Everything else that is not a clean relative path is refused. */
export function normalizeDocumentRoot(raw: string | null | undefined): DocumentRootResult {
  let path = (raw ?? '').trim()
  if (path === '' || path === '/' || path === '.' || path === './') return { ok: true, value: '.' }
  if (path.length > 255) return { ok: false, problem: 'length' }
  if (path.startsWith('/')) return { ok: false, problem: 'absolute' }
  if (path.startsWith('./')) path = path.slice(2)
  path = path.replace(/\/+$/, '')
  const segments = path.split('/')
  if (segments.length > DOCUMENT_ROOT_MAX_DEPTH) return { ok: false, problem: 'depth' }
  if (segments.includes('..')) return { ok: false, problem: 'parent' }
  if (!segments.every((s) => SEGMENT.test(s))) return { ok: false, problem: 'chars' }
  return { ok: true, value: segments.join('/') }
}

/** Message key of a problem (`services.document_root.err.<problem>`). */
export const documentRootErrorKey = (p: DocumentRootProblem) => `services.document_root.err.${p}`

/** Absolute path in the file manager (environment root) of a document root: `/www` or `/www/public`. */
export function filesPathOf(root: string): string {
  return root === '.' || root === '' ? '/www' : `/www/${root}`
}

/** Folder below `root` named `name`, as a document root. */
export function childRoot(root: string, name: string): string {
  return root === '.' || root === '' ? name : `${root}/${name}`
}

/** The folder above `root` (`.` stays `.`). */
export function parentRoot(root: string): string {
  const i = root.lastIndexOf('/')
  return i < 0 ? '.' : root.slice(0, i)
}
