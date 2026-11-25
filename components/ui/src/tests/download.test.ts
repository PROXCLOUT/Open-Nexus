import { describe, expect, it } from 'vitest'
import { fileNameOf, saveDownload } from '../utils/download'

describe('browser download of a one-time link', () => {
  it('takes the file name from the header and never a path', () => {
    expect(fileNameOf('attachment; filename="backup-ABC123.tar.gz"', 'x')).toBe('backup-ABC123.tar.gz')
    expect(fileNameOf('attachment; filename="../../etc/passwd"', 'x')).toBe('passwd')
    expect(fileNameOf(null, 'fallback.tar.gz')).toBe('fallback.tar.gz')
  })

  it('streams to disk where the browser allows it and reports the problem code otherwise', async () => {
    const written: string[] = []
    const picker = async (o: { suggestedName: string }) => ({
      createWritable: async () => new WritableStream<Uint8Array>({ write(c) { written.push(`${o.suggestedName}:${new TextDecoder().decode(c)}`) } }),
    })
    const ok = async () => new Response('abc', { status: 200, headers: { 'Content-Disposition': 'attachment; filename="e.tar.gz"' } })
    expect(await saveDownload('/api/v1/downloads/x', 'f', ok as unknown as typeof fetch, picker)).toBe('e.tar.gz')
    expect(written).toEqual(['e.tar.gz:abc'])

    const gone = async () => new Response(JSON.stringify({ code: 'download.expired' }), { status: 404 })
    await expect(saveDownload('/api/v1/downloads/x', 'f', gone as unknown as typeof fetch, picker)).rejects.toMatchObject({ code: 'download.expired' })
  })
})
