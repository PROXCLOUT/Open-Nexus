import { onMounted, onUnmounted } from 'vue'
import { NAV } from '@/nav'

export interface ShortcutHandlers {
  palette: () => void
  go: (to: string) => void
  /** Items currently visible to the user, so `g x` never jumps to a hidden area. */
  allowed: () => Set<string>
}

function isTyping(target: EventTarget | null): boolean {
  const el = target as HTMLElement | null
  if (!el || !el.tagName) return false
  return ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) || el.isContentEditable
}

/** Resolves the second key of `g <key>` to a route, or undefined. */
export function resolveGoto(key: string, allowed: Set<string>): string | undefined {
  return NAV.find((n) => n.shortcut === key.toLowerCase() && allowed.has(n.id))?.to
}

/** Ctrl/Cmd+K opens the palette; `g` then a letter navigates (g c = Kunden, g s = Services, ...). */
export function useShortcuts(h: ShortcutHandlers) {
  let armedAt = 0

  function onKey(e: KeyboardEvent) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault()
      h.palette()
      return
    }
    if (e.ctrlKey || e.metaKey || e.altKey || isTyping(e.target)) return
    if (document.querySelector('dialog[open]')) return
    const now = Date.now()
    if (e.key === 'g') { armedAt = now; return }
    if (armedAt && now - armedAt < 1200) {
      armedAt = 0
      const to = resolveGoto(e.key, h.allowed())
      if (to) { e.preventDefault(); h.go(to) }
    }
  }

  onMounted(() => window.addEventListener('keydown', onKey))
  onUnmounted(() => window.removeEventListener('keydown', onKey))
}
