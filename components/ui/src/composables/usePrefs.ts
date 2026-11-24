import { computed, ref, watch } from 'vue'

export type ThemeChoice = 'system' | 'light' | 'dark'
export type Density = 'comfortable' | 'compact'

function read(key: string): string | null {
  try { return localStorage.getItem(key) } catch { return null }
}
function write(key: string, value: string) {
  try { localStorage.setItem(key, value) } catch { /* storage unavailable: preference lasts until reload */ }
}

const storedTheme = read('nexus.theme')
const theme = ref<ThemeChoice>(storedTheme === 'light' || storedTheme === 'dark' || storedTheme === 'system' ? storedTheme : 'dark')
const sidebarCollapsed = ref(read('nexus.sidebar') === 'collapsed')
const density = ref<Density>(read('nexus.density') === 'compact' ? 'compact' : 'comfortable')
// null = never chosen: the default depends on the role (see `simpleByDefault`) and is set after sign-in.
const storedSimple = read('nexus.simple')
const simplePref = ref<boolean | null>(storedSimple === '1' ? true : storedSimple === '0' ? false : null)
const simpleDefault = ref(false)
const simpleMode = computed<boolean>({
  get: () => simplePref.value ?? simpleDefault.value,
  set: (v) => { simplePref.value = v },
})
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
// Simple view: marker for CSS (touch targets of at least 44 px, see base.css).
watch(simpleMode, (v) => { if (typeof document !== 'undefined') document.documentElement.toggleAttribute('data-simple', v) }, { immediate: true })
watch(sidebarCollapsed, (v) => write('nexus.sidebar', v ? 'collapsed' : 'open'))
watch(simplePref, (v) => { if (v !== null) write('nexus.simple', v ? '1' : '0') })

/** Per-viewer interface preferences (kept in the browser, never on the server). */
export function usePrefs() {
  return { theme, density, sidebarCollapsed, simpleMode, simplePref, simpleDefault, assistantOpen }
}
