/** 32 hex characters in blocks of four, exactly as the installer prints them (the full value is 64 hex). */
export function fingerprintBlocks(fp?: string | null): string {
  return (fp ?? '').slice(0, 32).replace(/(.{4})(?=.)/g, '$1 ').trim()
}
