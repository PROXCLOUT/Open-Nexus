// Deep imports into monaco-editor (side-effect imports, worker and NLS entry points) have no type declarations of their own.
declare module 'monaco-editor/editor/editor.api.js' {
  import * as monaco from 'monaco-editor'
  export = monaco
}
declare module 'monaco-editor/*'
