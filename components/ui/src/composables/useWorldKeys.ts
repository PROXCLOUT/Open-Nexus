import { onBeforeUnmount, onMounted } from 'vue'

export type EscapeStep = 'search' | 'selection' | 'ai' | 'back'
export interface EscapeState { searchOpen: boolean; hasSelection: boolean; aiOpen: boolean }

/** What Esc does first: close search, then clear the selection, then the AI panel, and only then leave the command center. */
export function escapeStep(s: EscapeState): EscapeStep {
  if (s.searchOpen) return 'search'
  if (s.hasSelection) return 'selection'
  if (s.aiOpen) return 'ai'
  return 'back'
}

const isTyping = (t: EventTarget | null) => typeof HTMLElement !== 'undefined' && t instanceof HTMLElement && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))

/**
 * Handles one key event. Open modal dialogs (plan, re-auth) own Esc themselves; Esc inside a text field only blurs it
 * (unless its popup is open). Returns the step taken, or null when the event was ignored.
 */
export function handleEscape(e: Pick<KeyboardEvent, 'key' | 'defaultPrevented' | 'ctrlKey' | 'metaKey' | 'altKey' | 'target' | 'preventDefault'>, state: EscapeState, on: Record<EscapeStep, () => void>, dialogOpen = false): EscapeStep | null {
  if (e.key !== 'Escape' || e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || dialogOpen) return null
  const step = escapeStep(state)
  if (isTyping(e.target) && step !== 'search') { (e.target as HTMLElement).blur(); return null }
  e.preventDefault()
  on[step]()
  return step
}

export function useWorldKeys(state: () => EscapeState, on: Record<EscapeStep, () => void>) {
  const onKey = (e: KeyboardEvent) => { handleEscape(e, state(), on, !!document.querySelector('dialog[open]')) }
  onMounted(() => window.addEventListener('keydown', onKey))
  onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
}
