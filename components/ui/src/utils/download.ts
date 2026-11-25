import { getToken } from '@/api/client'
import { errorMessage } from '@/composables/useApi'
import { i18n } from '@/i18n'

interface SaveFilePicker { (options: { suggestedName: string }): Promise<{ createWritable(): Promise<WritableStream<Uint8Array>> }> }

/** File name from `Content-Disposition: attachment; filename="…"`, never a path. */
export function fileNameOf(header: string | null, fallback: string): string {
  const m = /filename="?([^";]+)"?/i.exec(header ?? '')
  const name = (m?.[1] ?? '').split(/[\\/]/).pop() ?? ''
  return name.trim() || fallback
}

/**
 * Redeems a one-time download link (`DownloadLink.url`, valid for the person who asked: the bearer token goes along) and hands the file to the browser.
 * Where the browser can (File System Access API) the bytes stream straight to disk; otherwise they are collected into one blob (the server limits the size).
 * Returns the file name; throws with the problem `code` of the server answer.
 */
export async function saveDownload(url: string, fallbackName: string, fetchFn: typeof fetch = (...a) => fetch(...a), picker: SaveFilePicker | undefined = (globalThis as { showSaveFilePicker?: SaveFilePicker }).showSaveFilePicker): Promise<string> {
  const token = getToken()
  const res = await fetchFn(url, { headers: token ? { Authorization: `Bearer ${token}` } : {} })
  if (!res.ok || !res.body) {
    let code = 'download.unavailable'
    try { code = ((await res.json()) as { code?: string }).code ?? code } catch { /* not json */ }
    throw Object.assign(new Error(code), { code })
  }
  const name = fileNameOf(res.headers.get('Content-Disposition'), fallbackName)
  if (picker) {
    const handle = await picker({ suggestedName: name })
    await res.body.pipeTo(await handle.createWritable())
    return name
  }
  const href = URL.createObjectURL(await res.blob())
  const a = document.createElement('a')
  a.href = href
  a.download = name
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(href), 10_000)
  return name
}

/** Text for a failed download: the translated problem code of the stream, else the usual API error text. */
export function downloadError(err: unknown): string {
  const code = (err as { code?: unknown } | null)?.code
  return typeof code === 'string' && i18n.global.te(code) ? i18n.global.t(code) : errorMessage(err)
}
