import { ref, watch } from 'vue'

export type ThemeChoice = 'system' | 'light' | 'dark'
export type Density = 'comfortable' | 'compact'

function read(key: string): string | null {
  try { return localStorage.getItem(key) } catch { return null }
}
function write(key: string, value: string) {
  try { localStorage.setItem(key, value) } catch { /* storage unavailable: preference lasts until reload */ }
}

const storedTheme = read('nexus.theme')
const theme = ref<ThemeChoice>(storedTheme === 'light' || storedTheme === 'dark' ? storedTheme : 'system')
const sidebarCollapsed = ref(read('nexus.sidebar') === 'collapsed')
const density = ref<Density>(read('nexus.density') === 'compact' ? 'compact' : 'comfortable')
const simpleMode = ref(read('nexus.simple') === '1')
const assistantOpen = ref(false)

export function applyTheme(choice: ThemeChoice) {
  if (typeof document === 'undefined') return
  const root = document.documentElement
  if (choice === 'system') root.removeAttribute('data-theme')
  else root.setAttribute('data-theme', choice)
}

watch(theme, (v) => { write('nexus.theme', v); applyTheme(v) }, { immediate: true })
function applyDensity(d: Density) {
  if (typeof document !== 'undefined') document.documentElement.setAttribute('data-density', d)
}
watch(density, (v) => { write('nexus.density', v); applyDensity(v) }, { immediate: true })
watch(sidebarCollapsed, (v) => write('nexus.sidebar', v ? 'collapsed' : 'open'))
watch(simpleMode, (v) => write('nexus.simple', v ? '1' : '0'))

/** Per-viewer interface preferences (kept in the browser, never on the server). */
export function usePrefs() {
  return { theme, density, sidebarCollapsed, simpleMode, assistantOpen }
}
