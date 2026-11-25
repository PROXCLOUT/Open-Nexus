<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, type Component } from 'vue'
import { useI18n } from 'vue-i18n'

export interface MenuItem { id: string; label: string; icon?: Component; shortcut?: string; danger?: boolean; disabled?: boolean; separatorBefore?: boolean }

/** Context menu at the pointer (desktop) or a bottom sheet (mobile); arrow keys, Enter, Esc, closes on outside click. */
const props = defineProps<{ items: MenuItem[]; x: number; y: number; sheet?: boolean; title?: string }>()
const emit = defineEmits<{ close: []; select: [id: string] }>()
const { t } = useI18n()
const el = useTemplateRef<HTMLElement>('el')
const pos = ref({ left: props.x, top: props.y })

function focusItem(delta: number) {
  const btns = [...(el.value?.querySelectorAll<HTMLButtonElement>('button[role="menuitem"]:not(:disabled)') ?? [])]
  if (!btns.length) return
  const i = btns.indexOf(document.activeElement as HTMLButtonElement)
  btns[(i + delta + btns.length) % btns.length]?.focus()
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'Escape') { e.preventDefault(); emit('close') }
  else if (e.key === 'ArrowDown') { e.preventDefault(); focusItem(1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); focusItem(-1) }
  else if (e.key === 'Tab') { e.preventDefault(); emit('close') }
}
function outside(e: Event) { if (!el.value?.contains(e.target as Node)) emit('close') }
const onResize = () => emit('close')

onMounted(async () => {
  await nextTick()
  const box = el.value
  if (box && !props.sheet) {
    // Keep the menu inside the viewport.
    const r = box.getBoundingClientRect()
    pos.value = { left: Math.max(8, Math.min(props.x, window.innerWidth - r.width - 8)), top: Math.max(8, Math.min(props.y, window.innerHeight - r.height - 8)) }
  }
  box?.querySelector<HTMLButtonElement>('button[role="menuitem"]:not(:disabled)')?.focus()
  document.addEventListener('pointerdown', outside, true)
  window.addEventListener('resize', onResize)
})
onBeforeUnmount(() => { document.removeEventListener('pointerdown', outside, true); window.removeEventListener('resize', onResize) })
</script>

<template>
  <Teleport to="body">
    <div v-if="sheet" class="scrim" @click="emit('close')" />
    <div ref="el" class="menu" :class="{ sheet }" role="menu" :aria-label="title ?? t('files.actions')" :style="sheet ? undefined : { left: `${pos.left}px`, top: `${pos.top}px` }" @keydown="onKey" @contextmenu.prevent>
      <p v-if="sheet && title" class="sheet-title">{{ title }}</p>
      <template v-for="it in items" :key="it.id">
        <hr v-if="it.separatorBefore" class="sep" role="separator" />
        <button type="button" role="menuitem" class="item" :class="{ danger: it.danger }" :disabled="it.disabled" @click="emit('select', it.id); emit('close')">
          <component :is="it.icon" v-if="it.icon" :size="16" aria-hidden="true" />
          <span class="lbl">{{ it.label }}</span>
          <kbd v-if="it.shortcut && !sheet">{{ it.shortcut }}</kbd>
        </button>
      </template>
    </div>
  </Teleport>
</template>

<style scoped>
.menu { position: fixed; z-index: 90; min-width: 15rem; max-width: calc(100vw - 16px); max-height: calc(100dvh - 16px); overflow: auto; padding: 4px; border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); box-shadow: var(--shadow-2); }
.item { all: unset; box-sizing: border-box; width: 100%; display: flex; align-items: center; gap: var(--sp-3); padding: 0.45rem var(--sp-3); border-radius: var(--radius-s); cursor: pointer; font-size: var(--fs); color: var(--text); }
.item:hover:not(:disabled), .item:focus-visible { background: var(--accent-soft); }
.item:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.item:disabled { opacity: 0.45; cursor: not-allowed; }
.item.danger { color: var(--danger); }
.item svg { flex: none; color: var(--text-2); }
.item.danger svg { color: var(--danger); }
.lbl { flex: 1; }
kbd { font: var(--fs-xs) var(--mono); color: var(--text-3); }
.sep { border: 0; border-top: 1px solid var(--border); margin: 4px 0; }
.scrim { position: fixed; inset: 0; z-index: 89; background: var(--scrim); }
.menu.sheet { left: 0; right: 0; bottom: 0; top: auto; max-width: none; min-width: 0; max-height: 75dvh; border-radius: var(--radius-l) var(--radius-l) 0 0; padding: var(--sp-2) var(--sp-3) calc(var(--sp-3) + env(safe-area-inset-bottom)); animation: up 0.18s ease-out; }
.sheet .item { min-height: var(--touch); }
.sheet-title { margin: 0; padding: var(--sp-2) var(--sp-3); font-weight: 600; color: var(--text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
@keyframes up { from { transform: translateY(1.5rem); opacity: 0; } to { transform: none; opacity: 1; } }
@media (prefers-reduced-motion: reduce) { .menu.sheet { animation: none; } }
</style>
