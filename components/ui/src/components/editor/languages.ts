/**
 * Language detection for the code editor. Pure (no Monaco import), so it stays in the main bundle and is cheap to test.
 * Ids are Monaco language ids; every id listed here is registered in `monacoSetup.ts`.
 */
export interface EditorLanguage { id: string; label: string }

export const LANGUAGES: readonly EditorLanguage[] = [
  { id: 'plaintext', label: 'Text' },
  { id: 'php', label: 'PHP' },
  { id: 'mysql', label: 'MySQL' },
  { id: 'html', label: 'HTML' },
  { id: 'css', label: 'CSS' },
  { id: 'scss', label: 'SCSS' },
  { id: 'less', label: 'Less' },
  { id: 'javascript', label: 'JavaScript' },
  { id: 'typescript', label: 'TypeScript' },
  { id: 'json', label: 'JSON' },
  { id: 'markdown', label: 'Markdown' },
  { id: 'yaml', label: 'YAML' },
  { id: 'xml', label: 'XML' },
  { id: 'shell', label: 'Shell' },
  { id: 'ini', label: 'INI / Config' },
  { id: 'dockerfile', label: 'Dockerfile' },
  { id: 'python', label: 'Python' },
  { id: 'go', label: 'Go' },
  { id: 'rust', label: 'Rust' },
  { id: 'java', label: 'Java' },
  { id: 'c', label: 'C' },
  { id: 'cpp', label: 'C++' },
  { id: 'csharp', label: 'C#' },
  { id: 'ruby', label: 'Ruby' },
  { id: 'perl', label: 'Perl' },
  { id: 'lua', label: 'Lua' },
  { id: 'graphql', label: 'GraphQL' },
]

const BY_EXT: Record<string, string> = {
  php: 'php', phtml: 'php', php3: 'php', php4: 'php', php5: 'php', php7: 'php', phps: 'php', inc: 'php',
  sql: 'mysql', mysql: 'mysql',
  html: 'html', htm: 'html', xhtml: 'html', twig: 'html', vue: 'html',
  css: 'css', scss: 'scss', sass: 'scss', less: 'less',
  js: 'javascript', mjs: 'javascript', cjs: 'javascript', jsx: 'javascript',
  ts: 'typescript', mts: 'typescript', cts: 'typescript', tsx: 'typescript',
  json: 'json', jsonc: 'json', map: 'json', webmanifest: 'json',
  md: 'markdown', markdown: 'markdown',
  yml: 'yaml', yaml: 'yaml',
  xml: 'xml', svg: 'xml', xsd: 'xml', xsl: 'xml', xslt: 'xml', rss: 'xml', atom: 'xml', plist: 'xml',
  sh: 'shell', bash: 'shell', zsh: 'shell', env: 'ini',
  ini: 'ini', conf: 'ini', cfg: 'ini', toml: 'ini', properties: 'ini', htaccess: 'ini', htpasswd: 'ini', service: 'ini', timer: 'ini', desktop: 'ini',
  py: 'python', go: 'go', rs: 'rust', java: 'java',
  c: 'c', h: 'c', cpp: 'cpp', cc: 'cpp', cxx: 'cpp', hpp: 'cpp', hh: 'cpp',
  cs: 'csharp', rb: 'ruby', pl: 'perl', pm: 'perl', lua: 'lua', graphql: 'graphql', gql: 'graphql',
}

/** File names without a usable extension. */
const BY_NAME: Record<string, string> = {
  '.htaccess': 'ini', '.htpasswd': 'ini', '.env': 'ini', '.editorconfig': 'ini', '.gitconfig': 'ini',
  '.bashrc': 'shell', '.profile': 'shell', '.zshrc': 'shell', '.bash_profile': 'shell',
  caddyfile: 'plaintext', makefile: 'plaintext',
  'composer.lock': 'json', '.babelrc': 'json', '.eslintrc': 'json', '.prettierrc': 'json',
}

/** Monaco language id for a file name; `plaintext` when unknown. */
export function detectLanguage(fileName: string): string {
  const n = fileName.split('/').pop()!.toLowerCase()
  if (BY_NAME[n]) return BY_NAME[n]
  if (n === 'dockerfile' || n.startsWith('dockerfile.') || n.endsWith('.dockerfile')) return 'dockerfile'
  if (n.startsWith('.env.')) return 'ini'
  const dot = n.lastIndexOf('.')
  return dot >= 0 ? (BY_EXT[n.slice(dot + 1)] ?? 'plaintext') : 'plaintext'
}

export function languageLabel(id: string): string {
  return LANGUAGES.find((l) => l.id === id)?.label ?? id
}

/** Languages for which Monaco has a document formatter (JSON/CSS/SCSS/Less/HTML via the language services, JS/TS built in). */
const FORMATTABLE = new Set(['json', 'css', 'scss', 'less', 'html', 'javascript', 'typescript'])
export function canFormat(id: string): boolean { return FORMATTABLE.has(id) }
