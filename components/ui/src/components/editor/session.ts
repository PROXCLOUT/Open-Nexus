/**
 * One Monaco editor instance behind a small, framework-free interface. Monaco itself is injected (`MonacoLike`), so this
 * file never imports it: it stays out of the main bundle and can be tested with a mock.
 */
import type * as Monaco from 'monaco-editor'

export type MonacoLike = Pick<typeof Monaco, 'KeyMod' | 'KeyCode'> & {
  editor: Pick<typeof Monaco.editor, 'create' | 'createModel' | 'setModelLanguage' | 'setTheme'>
}

export interface SessionOptions {
  parent: HTMLElement
  value: string
  language: string
  readOnly: boolean
  theme: string
  minimap: boolean
  wordWrap: boolean
  /** Text changed by the user (not by `setText`) */
  onChange: (text: string) => void
  /** Ctrl/Cmd+S in an editable editor */
  onSave: () => void
  onCursor?: (pos: { line: number; column: number; selected: number }) => void
  onEol?: (eol: 'LF' | 'CRLF') => void
}

export interface EditorSession {
  getText: () => string
  setText: (text: string) => void
  setLanguage: (id: string) => void
  setReadOnly: (ro: boolean) => void
  setMinimap: (on: boolean) => void
  setWordWrap: (on: boolean) => void
  setTheme: (name: string) => void
  setEol: (eol: 'LF' | 'CRLF') => void
  /** Runs a built-in editor action (`actions.find`, `editor.action.startFindReplace`, `editor.action.formatDocument`, ...) */
  run: (actionId: string) => Promise<void>
  focus: () => void
  layout: () => void
  destroy: () => void
}

export function createEditorSession(monaco: MonacoLike, o: SessionOptions): EditorSession {
  const model = monaco.editor.createModel(o.value, o.language)
  let readOnly = o.readOnly
  let applying = false
  const editor = monaco.editor.create(o.parent, {
    model,
    theme: o.theme,
    readOnly,
    automaticLayout: true,
    minimap: { enabled: o.minimap },
    wordWrap: o.wordWrap ? 'on' : 'off',
    fontFamily: 'ui-monospace, "SFMono-Regular", Menlo, Consolas, monospace',
    fontSize: 14,
    lineHeight: 22,
    tabSize: 2,
    scrollBeyondLastLine: false,
    renderWhitespace: 'selection',
    multiCursorModifier: 'alt',
    smoothScrolling: false,
    accessibilitySupport: 'auto',
    fixedOverflowWidgets: true,
  })

  const subs = [
    model.onDidChangeContent(() => { if (!applying) o.onChange(model.getValue()) }),
    editor.onDidChangeCursorPosition((e) => {
      const sel = editor.getSelection()
      o.onCursor?.({ line: e.position.lineNumber, column: e.position.column, selected: sel ? model.getValueInRange(sel).length : 0 })
    }),
    model.onDidChangeContent(() => o.onEol?.(model.getEOL() === '\r\n' ? 'CRLF' : 'LF')),
  ]
  editor.addCommand(monaco.KeyMod.CtrlCmd | monaco.KeyCode.KeyS, () => { if (!readOnly) o.onSave() })
  o.onEol?.(model.getEOL() === '\r\n' ? 'CRLF' : 'LF')

  return {
    getText: () => model.getValue(),
    setText: (text) => { applying = true; try { model.setValue(text) } finally { applying = false }; o.onEol?.(model.getEOL() === '\r\n' ? 'CRLF' : 'LF') },
    setLanguage: (id) => { monaco.editor.setModelLanguage(model, id) },
    setReadOnly: (ro) => { readOnly = ro; editor.updateOptions({ readOnly: ro }) },
    setMinimap: (on) => editor.updateOptions({ minimap: { enabled: on } }),
    setWordWrap: (on) => editor.updateOptions({ wordWrap: on ? 'on' : 'off' }),
    setTheme: (name) => monaco.editor.setTheme(name),
    setEol: (eol) => { model.setEOL(eol === 'CRLF' ? 1 : 0); o.onEol?.(eol) },
    run: async (id) => { await editor.getAction(id)?.run() },
    focus: () => editor.focus(),
    layout: () => editor.layout(),
    destroy: () => { subs.forEach((s) => s.dispose()); editor.dispose(); model.dispose() },
  }
}
