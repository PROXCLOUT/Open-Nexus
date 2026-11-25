/**
 * Monaco Editor, self-hosted. This module is only imported dynamically (`import('./monacoSetup')`), so the editor, its
 * languages and its workers live in their own lazy chunks and the rest of the panel stays small.
 * Only the editor features and languages the panel needs are imported (not `editor.main`, which pulls in about 80 languages).
 * Workers are bundled by Vite (`?worker`): no CDN, no network access and no `eval` at runtime.
 */
import * as monaco from 'monaco-editor/editor/editor.api.js'

// Editor features (a subset of `editor.main`: find/replace, multi-cursor, folding, suggest, hover, format, rename, ...)
// the package exports map appends .js to deep paths, so the stylesheets are imported by file path
import '../../../node_modules/monaco-editor/esm/vs/base/browser/ui/codicons/codicon/codicon.css'
import '../../../node_modules/monaco-editor/esm/vs/base/browser/ui/codicons/codicon/codicon-modifiers.css'
import 'monaco-editor/editor/contrib/anchorSelect/browser/anchorSelect.js'
import 'monaco-editor/editor/contrib/bracketMatching/browser/bracketMatching.js'
import 'monaco-editor/editor/contrib/caretOperations/browser/caretOperations.js'
import 'monaco-editor/editor/contrib/caretOperations/browser/transpose.js'
import 'monaco-editor/editor/contrib/clipboard/browser/clipboard.js'
import 'monaco-editor/editor/contrib/codeAction/browser/codeActionContributions.js'
import 'monaco-editor/editor/browser/widget/codeEditor/codeEditorWidget.js'
import 'monaco-editor/editor/contrib/colorPicker/browser/colorPickerContribution.js'
import 'monaco-editor/editor/contrib/comment/browser/comment.js'
import 'monaco-editor/editor/contrib/contextmenu/browser/contextmenu.js'
import 'monaco-editor/editor/contrib/cursorUndo/browser/cursorUndo.js'
import 'monaco-editor/editor/contrib/dnd/browser/dnd.js'
import 'monaco-editor/editor/contrib/documentSymbols/browser/documentSymbols.js'
import 'monaco-editor/editor/contrib/find/browser/findController.js'
import 'monaco-editor/editor/contrib/folding/browser/folding.js'
import 'monaco-editor/editor/contrib/fontZoom/browser/fontZoom.js'
import 'monaco-editor/editor/contrib/format/browser/formatActions.js'
import 'monaco-editor/editor/contrib/gotoError/browser/gotoError.js'
import 'monaco-editor/editor/contrib/gotoSymbol/browser/goToCommands.js'
import 'monaco-editor/editor/contrib/gotoSymbol/browser/link/goToDefinitionAtPosition.js'
import 'monaco-editor/editor/standalone/browser/quickAccess/standaloneGotoLineQuickAccess.js'
import 'monaco-editor/editor/standalone/browser/quickAccess/standaloneCommandsQuickAccess.js'
import 'monaco-editor/editor/contrib/hover/browser/hoverContribution.js'
import 'monaco-editor/editor/contrib/indentation/browser/indentation.js'
import 'monaco-editor/editor/contrib/inlayHints/browser/inlayHintsContribution.js'
import 'monaco-editor/editor/contrib/insertFinalNewLine/browser/insertFinalNewLine.js'
import 'monaco-editor/editor/contrib/lineSelection/browser/lineSelection.js'
import 'monaco-editor/editor/contrib/linesOperations/browser/linesOperations.js'
import 'monaco-editor/editor/contrib/linkedEditing/browser/linkedEditing.js'
import 'monaco-editor/editor/contrib/links/browser/links.js'
import 'monaco-editor/editor/contrib/multicursor/browser/multicursor.js'
import 'monaco-editor/editor/contrib/parameterHints/browser/parameterHints.js'
import 'monaco-editor/editor/contrib/readOnlyMessage/browser/contribution.js'
import 'monaco-editor/editor/contrib/rename/browser/rename.js'
import 'monaco-editor/editor/contrib/semanticTokens/browser/documentSemanticTokens.js'
import 'monaco-editor/editor/contrib/semanticTokens/browser/viewportSemanticTokens.js'
import 'monaco-editor/editor/contrib/smartSelect/browser/smartSelect.js'
import 'monaco-editor/editor/contrib/snippet/browser/snippetController2.js'
import 'monaco-editor/editor/contrib/stickyScroll/browser/stickyScrollContribution.js'
import 'monaco-editor/editor/contrib/suggest/browser/suggestController.js'
import 'monaco-editor/editor/contrib/tokenization/browser/tokenization.js'
import 'monaco-editor/editor/contrib/unicodeHighlighter/browser/unicodeHighlighter.js'
import 'monaco-editor/editor/contrib/unusualLineTerminators/browser/unusualLineTerminators.js'
import 'monaco-editor/editor/contrib/wordHighlighter/browser/wordHighlighter.js'
import 'monaco-editor/editor/contrib/wordOperations/browser/wordOperations.js'
import 'monaco-editor/editor/contrib/wordPartOperations/browser/wordPartOperations.js'
import 'monaco-editor/editor/browser/coreCommands.js'
import 'monaco-editor/editor/common/standaloneStrings.js'

// Syntax highlighting (each language body loads on first use as its own tiny chunk; the ids match `languages.ts`)
import 'monaco-editor/languages/definitions/php/register.js'
import 'monaco-editor/languages/definitions/mysql/register.js'
import 'monaco-editor/languages/definitions/html/register.js'
import 'monaco-editor/languages/definitions/css/register.js'
import 'monaco-editor/languages/definitions/scss/register.js'
import 'monaco-editor/languages/definitions/less/register.js'
import 'monaco-editor/languages/definitions/javascript/register.js'
import 'monaco-editor/languages/definitions/typescript/register.js'
import 'monaco-editor/languages/definitions/markdown/register.js'
import 'monaco-editor/languages/definitions/yaml/register.js'
import 'monaco-editor/languages/definitions/xml/register.js'
import 'monaco-editor/languages/definitions/shell/register.js'
import 'monaco-editor/languages/definitions/ini/register.js'
import 'monaco-editor/languages/definitions/dockerfile/register.js'
import 'monaco-editor/languages/definitions/python/register.js'
import 'monaco-editor/languages/definitions/go/register.js'
import 'monaco-editor/languages/definitions/rust/register.js'
import 'monaco-editor/languages/definitions/java/register.js'
import 'monaco-editor/languages/definitions/cpp/register.js'
import 'monaco-editor/languages/definitions/csharp/register.js'
import 'monaco-editor/languages/definitions/ruby/register.js'
import 'monaco-editor/languages/definitions/perl/register.js'
import 'monaco-editor/languages/definitions/lua/register.js'
import 'monaco-editor/languages/definitions/graphql/register.js'
// Language services (IntelliSense, validation, formatting) run in their own workers
import 'monaco-editor/languages/features/css/register.js'
import 'monaco-editor/languages/features/html/register.js'
import 'monaco-editor/languages/features/json/register.js'
import { JsxEmit, ModuleKind, ScriptTarget, javascriptDefaults, typescriptDefaults } from 'monaco-editor/languages/features/typescript/register.js'

import EditorWorker from 'monaco-editor/editor/editor.worker.js?worker'
import JsonWorker from 'monaco-editor/languages/features/json/json.worker.js?worker'
import CssWorker from 'monaco-editor/languages/features/css/css.worker.js?worker'
import HtmlWorker from 'monaco-editor/languages/features/html/html.worker.js?worker'
import TsWorker from 'monaco-editor/languages/features/typescript/ts.worker.js?worker'

type Env = { getWorker: (workerId: string, label: string) => Worker }
;(self as unknown as { MonacoEnvironment: Env }).MonacoEnvironment = {
  getWorker(_id, label) {
    switch (label) {
      case 'json': return new JsonWorker()
      case 'css': case 'scss': case 'less': return new CssWorker()
      case 'html': return new HtmlWorker()
      case 'typescript': case 'javascript': return new TsWorker()
      default: return new EditorWorker()
    }
  },
}

// IntelliSense without project files: JS and TS know the DOM and modern ECMAScript, JSX is accepted.
const compilerOptions = { target: ScriptTarget.ESNext, allowNonTsExtensions: true, allowJs: true, jsx: JsxEmit.Preserve, module: ModuleKind.ESNext, lib: ['es2022', 'dom'] }
typescriptDefaults.setCompilerOptions(compilerOptions)
javascriptDefaults.setCompilerOptions(compilerOptions)

export { monaco }

// ── Theme from the design tokens ─────────────────────────────────────────────────────────────────

/** Name of the theme that follows the panel (`nexus`; re-defined whenever light/dark changes). */
export const THEME = 'nexus'

function token(style: CSSStyleDeclaration, name: string, fallback: string): string {
  const v = style.getPropertyValue(name).trim()
  if (/^#[0-9a-f]{6}$/i.test(v)) return v
  if (/^#[0-9a-f]{3}$/i.test(v)) return `#${[...v.slice(1)].map((c) => c + c).join('')}`
  return fallback
}

function luminance(hex: string): number {
  const [r, g, b] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
  return 0.2126 * r! + 0.7152 * g! + 0.0722 * b!
}

const bare = (c: string) => c.slice(1)

/** (Re)defines the `nexus` theme from the current CSS tokens and returns whether it is dark. */
export function applyTheme(root: HTMLElement = document.documentElement): boolean {
  const s = getComputedStyle(root)
  const surface = token(s, '--surface', '#ffffff')
  const dark = luminance(surface) < 0.5
  const text = token(s, '--text', dark ? '#e6eaf2' : '#111722')
  const text3 = token(s, '--text-3', dark ? '#8d98ad' : '#596377')
  const accent = token(s, '--accent', '#2257c9')
  const ok = token(s, '--ok', '#0b7035')
  const warn = token(s, '--warn', '#8a5200')
  const danger = token(s, '--danger', '#c0262d')
  const info = token(s, '--info', accent)
  const border = token(s, '--border', dark ? '#2a3140' : '#e0e5ec')
  const surface2 = token(s, '--surface-2', surface)
  const surface3 = token(s, '--surface-3', surface2)
  monaco.editor.defineTheme(THEME, {
    base: dark ? 'vs-dark' : 'vs',
    inherit: true,
    rules: [
      { token: 'comment', foreground: bare(text3), fontStyle: 'italic' },
      { token: 'keyword', foreground: bare(accent) },
      { token: 'string', foreground: bare(ok) },
      { token: 'number', foreground: bare(warn) },
      { token: 'regexp', foreground: bare(ok) },
      { token: 'type', foreground: bare(info) },
      { token: 'tag', foreground: bare(info) },
      { token: 'attribute.name', foreground: bare(info) },
      { token: 'delimiter', foreground: bare(text3) },
      { token: 'invalid', foreground: bare(danger) },
    ],
    colors: {
      'editor.background': surface,
      'editor.foreground': text,
      'editorLineNumber.foreground': text3,
      'editorLineNumber.activeForeground': text,
      'editorCursor.foreground': accent,
      'editor.selectionBackground': `${accent}47`,
      'editor.inactiveSelectionBackground': `${accent}26`,
      'editor.lineHighlightBackground': `${accent}12`,
      'editor.lineHighlightBorder': '#00000000',
      'editorGutter.background': surface2,
      'editorIndentGuide.background1': border,
      'editorWidget.background': surface2,
      'editorWidget.border': border,
      'editorSuggestWidget.background': surface2,
      'editorSuggestWidget.border': border,
      'editorSuggestWidget.selectedBackground': surface3,
      'editorHoverWidget.background': surface2,
      'editorHoverWidget.border': border,
      'input.background': surface,
      'input.foreground': text,
      'input.border': border,
      focusBorder: accent,
      'minimap.background': surface2,
      'scrollbarSlider.background': `${text3}40`,
      'scrollbarSlider.hoverBackground': `${text3}66`,
      'editorError.foreground': danger,
      'editorWarning.foreground': warn,
      'editorInfo.foreground': info,
    },
  })
  return dark
}
