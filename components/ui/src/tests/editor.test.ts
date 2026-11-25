import { describe, expect, it, vi } from 'vitest'
import { LANGUAGES, canFormat, detectLanguage } from '../components/editor/languages'
import { createEditorSession, type MonacoLike } from '../components/editor/session'

describe('editor language detection', () => {
  it('maps file names to Monaco language ids', () => {
    const cases: Record<string, string> = {
      'index.php': 'php', 'view.phtml': 'php', 'dump.sql': 'mysql', 'a.mysql': 'mysql',
      'index.html': 'html', 'a.htm': 'html', 'page.twig': 'html', 'App.vue': 'html',
      'a.css': 'css', 'a.scss': 'scss', 'a.sass': 'scss', 'a.less': 'less',
      'a.js': 'javascript', 'a.mjs': 'javascript', 'a.cjs': 'javascript', 'a.jsx': 'javascript', 'a.ts': 'typescript', 'a.tsx': 'typescript',
      'a.json': 'json', 'a.jsonc': 'json', 'README.md': 'markdown', 'a.yml': 'yaml', 'a.yaml': 'yaml', 'a.xml': 'xml', 'logo.svg': 'xml',
      'deploy.sh': 'shell', 'a.bash': 'shell', '.env': 'ini', '.env.production': 'ini', 'Dockerfile': 'dockerfile', 'Dockerfile.dev': 'dockerfile',
      'nginx.conf': 'ini', 'php.ini': 'ini', 'Cargo.toml': 'ini', '.htaccess': 'ini', 'Caddyfile': 'plaintext',
      'a.py': 'python', 'main.go': 'go', 'lib.rs': 'rust', 'A.java': 'java', 'a.c': 'c', 'a.cpp': 'cpp', 'a.cs': 'csharp', 'a.rb': 'ruby',
      'a.pl': 'perl', 'a.lua': 'lua', 'a.graphql': 'graphql', 'notes.txt': 'plaintext', 'LICENSE': 'plaintext',
      'wp-content/themes/x/Style.CSS': 'css', '/var/www/index.php': 'php',
    }
    for (const [name, lang] of Object.entries(cases)) expect(detectLanguage(name), name).toBe(lang)
  })

  it('only offers languages in the picker that detection can return, each once', () => {
    const ids = LANGUAGES.map((l) => l.id)
    expect(new Set(ids).size).toBe(ids.length)
    for (const n of ['a.php', 'a.sql', 'a.scss', 'a.ts', 'a.sh', 'a.ini', 'Dockerfile', 'a.graphql']) expect(ids).toContain(detectLanguage(n))
  })

  it('knows which languages can be formatted', () => {
    for (const l of ['json', 'css', 'scss', 'html', 'javascript', 'typescript']) expect(canFormat(l), l).toBe(true)
    for (const l of ['php', 'mysql', 'shell', 'plaintext']) expect(canFormat(l), l).toBe(false)
  })
})

/** A minimal Monaco stand-in: one model with a value, one editor that records its options and commands. */
function fakeMonaco() {
  const model = {
    value: '', eol: '\n',
    getValue() { return this.value }, setValue(v: string) { this.value = v; contentCb.forEach((f) => f()) },
    getEOL() { return this.eol }, setEOL(k: number) { this.eol = k === 1 ? '\r\n' : '\n'; contentCb.forEach((f) => f()) },
    getValueInRange: () => '', dispose: vi.fn(),
    onDidChangeContent: (f: () => void) => { contentCb.push(f); return { dispose: vi.fn() } },
  }
  const contentCb: Array<() => void> = []
  const commands: Array<{ key: number; run: () => void }> = []
  const editor = {
    options: {} as Record<string, unknown>,
    updateOptions(o: Record<string, unknown>) { Object.assign(this.options, o) },
    addCommand: (key: number, run: () => void) => { commands.push({ key, run }) },
    onDidChangeCursorPosition: () => ({ dispose: vi.fn() }), getSelection: () => null, dispose: vi.fn(),
    getAction: () => ({ run: vi.fn(async () => undefined) }), focus: vi.fn(), layout: vi.fn(),
  }
  const monaco = {
    KeyMod: { CtrlCmd: 2048 }, KeyCode: { KeyS: 49 },
    editor: {
      createModel: vi.fn((v: string) => { model.value = v; return model }),
      create: vi.fn((_el: unknown, o: Record<string, unknown>) => { Object.assign(editor.options, o); return editor }),
      setModelLanguage: vi.fn(), setTheme: vi.fn(),
    },
  }
  return { monaco: monaco as unknown as MonacoLike, model, editor, commands, mock: monaco }
}

const opts = (over: Partial<Parameters<typeof createEditorSession>[1]> = {}) => ({
  parent: {} as HTMLElement, value: 'a', language: 'php', readOnly: false, theme: 'nexus', minimap: false, wordWrap: false,
  onChange: vi.fn(), onSave: vi.fn(), ...over,
})

describe('editor session', () => {
  it('Ctrl/Cmd+S emits save', () => {
    const f = fakeMonaco()
    const o = opts()
    createEditorSession(f.monaco, o)
    expect(f.commands).toHaveLength(1)
    expect(f.commands[0]!.key).toBe(2048 | 49)
    f.commands[0]!.run()
    expect(o.onSave).toHaveBeenCalledTimes(1)
  })

  it('respects read-only: option set, save does not fire, switchable at runtime', () => {
    const f = fakeMonaco()
    const o = opts({ readOnly: true })
    const s = createEditorSession(f.monaco, o)
    expect(f.editor.options.readOnly).toBe(true)
    f.commands[0]!.run()
    expect(o.onSave).not.toHaveBeenCalled()
    s.setReadOnly(false)
    expect(f.editor.options.readOnly).toBe(false)
    f.commands[0]!.run()
    expect(o.onSave).toHaveBeenCalledTimes(1)
  })

  it('reports edits but not programmatic setText, and creates the model with the language', () => {
    const f = fakeMonaco()
    const o = opts()
    const s = createEditorSession(f.monaco, o)
    expect(f.mock.editor.createModel).toHaveBeenCalledWith('a', 'php')
    s.setText('b')
    expect(o.onChange).not.toHaveBeenCalled()
    expect(s.getText()).toBe('b')
    f.model.setValue('c') // user typing
    expect(o.onChange).toHaveBeenCalledWith('c')
  })

  it('switches language, wrap, minimap and line endings', () => {
    const f = fakeMonaco()
    const onEol = vi.fn()
    const s = createEditorSession(f.monaco, opts({ onEol }))
    s.setLanguage('scss')
    expect(f.mock.editor.setModelLanguage).toHaveBeenCalledWith(f.model, 'scss')
    s.setWordWrap(true)
    s.setMinimap(true)
    expect(f.editor.options.wordWrap).toBe('on')
    expect(f.editor.options.minimap).toEqual({ enabled: true })
    s.setEol('CRLF')
    expect(f.model.eol).toBe('\r\n')
    expect(onEol).toHaveBeenLastCalledWith('CRLF')
  })
})
