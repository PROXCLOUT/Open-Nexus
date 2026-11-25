/** Loads Monaco once (own lazy chunk). Monaco's own texts (find widget, menus) follow the panel language; English is built in. */
type Setup = typeof import('./monacoSetup')
let pending: Promise<Setup> | null = null

export function loadMonaco(locale: string): Promise<Setup> {
  // The message tables must be in place before the editor modules are evaluated.
  pending ??= (async () => {
    // Vite needs literal specifiers, so each language is spelled out; other locales stay English
    try {
      if (locale === 'de') await import('monaco-editor/nls/lang/de.js')
      else if (locale === 'fr') await import('monaco-editor/nls/lang/fr.js')
      else if (locale === 'es') await import('monaco-editor/nls/lang/es.js')
    } catch { /* English */ }
    return import('./monacoSetup')
  })()
  pending.catch(() => { pending = null })
  return pending
}
