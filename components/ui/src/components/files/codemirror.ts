/**
 * CodeMirror 6 setup. This module is only imported dynamically (`import('./codemirror')`), so the editor lives in its
 * own lazy chunk and the rest of the panel stays small. Colors come from the design tokens, so the editor follows the
 * light/dark theme without a second theme object.
 */
import { Compartment, EditorState, type Extension } from '@codemirror/state'
import { EditorView, drawSelection, dropCursor, highlightActiveLine, highlightActiveLineGutter, highlightSpecialChars, keymap, lineNumbers, rectangularSelection } from '@codemirror/view'
import { defaultKeymap, history, historyKeymap, indentWithTab } from '@codemirror/commands'
import { HighlightStyle, StreamLanguage, bracketMatching, foldGutter, foldKeymap, indentOnInput, syntaxHighlighting } from '@codemirror/language'
import { highlightSelectionMatches, openSearchPanel, searchKeymap } from '@codemirror/search'
import { tags as t } from '@lezer/highlight'
import type { LangId } from '@/views/files/filePath'

const highlight = HighlightStyle.define([
  { tag: [t.keyword, t.operatorKeyword, t.modifier, t.controlKeyword], color: 'var(--accent)' },
  { tag: [t.string, t.special(t.string), t.regexp], color: 'var(--ok)' },
  { tag: [t.number, t.bool, t.null, t.atom], color: 'var(--warn)' },
  { tag: [t.comment, t.lineComment, t.blockComment], color: 'var(--text-3)', fontStyle: 'italic' },
  { tag: [t.typeName, t.className, t.tagName, t.propertyName, t.definition(t.variableName)], color: 'var(--info)' },
  { tag: [t.function(t.variableName), t.labelName, t.attributeName], color: 'var(--info)' },
  { tag: [t.heading, t.strong], fontWeight: '700' },
  { tag: t.emphasis, fontStyle: 'italic' },
  { tag: [t.link, t.url], color: 'var(--accent)', textDecoration: 'underline' },
  { tag: t.invalid, color: 'var(--danger)' },
])

const theme = EditorView.theme({
  '&': { color: 'var(--text)', backgroundColor: 'var(--surface)', fontSize: '0.875rem', height: '100%' },
  '&.cm-focused': { outline: '2px solid var(--accent)', outlineOffset: '-2px' },
  '.cm-scroller': { fontFamily: 'var(--mono)', lineHeight: '1.55' },
  '.cm-content': { caretColor: 'var(--accent)' },
  '.cm-cursor, .cm-dropCursor': { borderLeftColor: 'var(--accent)' },
  '.cm-gutters': { backgroundColor: 'var(--surface-2)', color: 'var(--text-3)', border: 'none', borderRight: '1px solid var(--border)' },
  '.cm-activeLine': { backgroundColor: 'color-mix(in srgb, var(--accent) 7%, transparent)' },
  '.cm-activeLineGutter': { backgroundColor: 'color-mix(in srgb, var(--accent) 12%, transparent)', color: 'var(--text)' },
  '&.cm-focused .cm-selectionBackground, .cm-selectionBackground, ::selection': { backgroundColor: 'color-mix(in srgb, var(--accent) 28%, transparent)' },
  '.cm-selectionMatch': { backgroundColor: 'color-mix(in srgb, var(--warn) 25%, transparent)' },
  '.cm-searchMatch': { backgroundColor: 'color-mix(in srgb, var(--warn) 30%, transparent)', outline: '1px solid var(--warn)' },
  '.cm-searchMatch.cm-searchMatch-selected': { backgroundColor: 'color-mix(in srgb, var(--accent) 35%, transparent)' },
  '.cm-panels': { backgroundColor: 'var(--surface-2)', color: 'var(--text)', borderColor: 'var(--border)' },
  '.cm-panels-bottom': { borderTop: '1px solid var(--border)' },
  '.cm-panels-top': { borderBottom: '1px solid var(--border)' },
  '.cm-panel input, .cm-panel button, .cm-panel label': { fontFamily: 'var(--font)', fontSize: '0.8125rem' },
  '.cm-panel input[type=text]': { backgroundColor: 'var(--surface)', color: 'var(--text)', border: '1px solid var(--border-strong)', borderRadius: 'var(--radius-s)', padding: '0.2rem 0.4rem' },
  '.cm-panel button': { backgroundColor: 'var(--surface-3)', color: 'var(--text)', border: '1px solid var(--border-strong)', borderRadius: 'var(--radius-s)', backgroundImage: 'none', padding: '0.2rem 0.55rem' },
  '.cm-foldPlaceholder': { backgroundColor: 'var(--surface-3)', border: 'none', color: 'var(--text-2)' },
})

/** Language by id; plain text has none. Loaded on demand so each language is its own tiny chunk. */
export async function loadLanguage(id: LangId): Promise<Extension> {
  switch (id) {
    case 'php': return (await import('@codemirror/lang-php')).php()
    case 'javascript': return (await import('@codemirror/lang-javascript')).javascript({ jsx: true })
    case 'typescript': return (await import('@codemirror/lang-javascript')).javascript({ typescript: true, jsx: true })
    case 'css': return (await import('@codemirror/lang-css')).css()
    case 'html': return (await import('@codemirror/lang-html')).html()
    case 'json': return (await import('@codemirror/lang-json')).json()
    case 'yaml': return (await import('@codemirror/lang-yaml')).yaml()
    case 'markdown': return (await import('@codemirror/lang-markdown')).markdown()
    case 'sql': return (await import('@codemirror/lang-sql')).sql()
    case 'shell': return StreamLanguage.define((await import('@codemirror/legacy-modes/mode/shell')).shell)
    // .htaccess has no CodeMirror mode of its own: the nginx mode highlights directives, comments and strings the same way
    case 'apache': return StreamLanguage.define((await import('@codemirror/legacy-modes/mode/nginx')).nginx)
    case 'ini': return StreamLanguage.define((await import('@codemirror/legacy-modes/mode/properties')).properties)
    default: return []
  }
}

export interface EditorHandle {
  getText: () => string
  setText: (text: string) => void
  setLanguage: (id: LangId) => Promise<void>
  setReadOnly: (ro: boolean) => void
  openSearch: () => void
  focus: () => void
  destroy: () => void
}

export interface EditorOptions {
  parent: HTMLElement
  doc: string
  lang: LangId
  readOnly: boolean
  onChange: (text: string) => void
  onSave: () => void
  /** Texts of the search panel (the default panel is English only) */
  phrases?: Record<string, string>
}

export async function createEditor(o: EditorOptions): Promise<EditorHandle> {
  const language = new Compartment()
  const readOnly = new Compartment()
  const lang = await loadLanguage(o.lang)
  const saveKey = { key: 'Mod-s', preventDefault: true, run: () => { o.onSave(); return true } }
  const view = new EditorView({
    parent: o.parent,
    state: EditorState.create({
      doc: o.doc,
      extensions: [
        lineNumbers(), foldGutter(), highlightActiveLineGutter(), highlightSpecialChars(), history(), drawSelection(), dropCursor(),
        indentOnInput(), bracketMatching(), rectangularSelection(), highlightActiveLine(), highlightSelectionMatches(),
        syntaxHighlighting(highlight), theme,
        EditorState.phrases.of(o.phrases ?? {}),
        keymap.of([saveKey, indentWithTab, ...defaultKeymap, ...searchKeymap, ...historyKeymap, ...foldKeymap]),
        language.of(lang),
        readOnly.of([EditorState.readOnly.of(o.readOnly), EditorView.editable.of(!o.readOnly)]),
        EditorView.updateListener.of((u) => { if (u.docChanged) o.onChange(u.state.doc.toString()) }),
      ],
    }),
  })
  return {
    getText: () => view.state.doc.toString(),
    setText: (text) => view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: text } }),
    setLanguage: async (id) => view.dispatch({ effects: language.reconfigure(await loadLanguage(id)) }),
    setReadOnly: (ro) => view.dispatch({ effects: readOnly.reconfigure([EditorState.readOnly.of(ro), EditorView.editable.of(!ro)]) }),
    openSearch: () => { openSearchPanel(view) },
    focus: () => view.focus(),
    destroy: () => view.destroy(),
  }
}
