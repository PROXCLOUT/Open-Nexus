<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Wrench, Check, Minus } from 'lucide-vue-next'
import { ABILITIES, LIMITS } from '@/composables/assistantSuggestions'

/**
 * "Tools" popover: what the assistant really can do. The list mirrors the backend (read-only data the server puts into the question, one plan
 * proposal); `available` says which entries work on the current page, the others are shown as "needs ...", never hidden and never promised.
 */
const props = defineProps<{ onService: boolean }>()
const { t } = useI18n()
const open = ref(false)
const root = ref<HTMLElement | null>(null)

function available(needs: string): boolean {
  return needs === 'always' || needs === 'mention' || props.onService
}

function outside(e: MouseEvent) {
  if (root.value && !root.value.contains(e.target as Node)) open.value = false
}
watch(open, (v) => {
  if (v) document.addEventListener('mousedown', outside)
  else document.removeEventListener('mousedown', outside)
})
onBeforeUnmount(() => document.removeEventListener('mousedown', outside))
</script>

<template>
  <div ref="root" class="tools" @keydown.esc.stop="open = false">
    <button type="button" class="trigger" :aria-expanded="open" aria-haspopup="dialog" aria-controls="asst-tools" @click="open = !open">
      <Wrench :size="14" aria-hidden="true" /> {{ t('assistant.tools') }}
    </button>
    <div v-if="open" id="asst-tools" class="pop" role="dialog" :aria-label="t('assistant.tools_title')">
      <h3>{{ t('assistant.tools_title') }}</h3>
      <p class="small muted">{{ t('assistant.tools_intro') }}</p>
      <ul class="plain list">
        <li v-for="a in ABILITIES" :key="a.id" :class="{ off: !available(a.needs) }">
          <Check :size="14" aria-hidden="true" />
          <span>{{ t(`assistant.ab.${a.id}`, { at: '@' }) }}<em v-if="!available(a.needs)" class="faint"> · {{ t('assistant.needs_service') }}</em></span>
        </li>
      </ul>
      <ul class="plain list limits">
        <li v-for="l in LIMITS" :key="l"><Minus :size="14" aria-hidden="true" /><span>{{ t(`assistant.limit.${l}`) }}</span></li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.tools { position: relative; }
.trigger { display: inline-flex; align-items: center; gap: var(--sp-1); font: inherit; font-size: var(--fs-s, 0.85rem); color: var(--text-2); background: transparent; border: 1px solid var(--border); border-radius: var(--radius); padding: 0.2rem 0.55rem; min-height: 1.9rem; cursor: pointer; }
.trigger:hover, .trigger[aria-expanded="true"] { color: var(--text); background: var(--surface-2); }
.pop { position: absolute; z-index: 20; top: calc(100% + 6px); left: 0; width: min(22rem, calc(100vw - 2rem)); background: var(--surface); border: 1px solid var(--border-strong); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); box-shadow: 0 8px 24px rgb(0 0 0 / 0.25); display: grid; gap: var(--sp-2); }
h3 { margin: 0; font-size: var(--fs); }
p { margin: 0; }
.list { display: grid; gap: var(--sp-2); }
.list li { display: flex; gap: var(--sp-2); align-items: baseline; font-size: 0.9rem; }
.list li svg { flex: none; transform: translateY(2px); color: var(--accent); }
.list li.off { color: var(--text-3); }
.list li.off svg { color: var(--text-3); }
.limits { border-top: 1px solid var(--border); padding-top: var(--sp-2); color: var(--text-2); }
.limits li svg { color: var(--text-3); }
em { font-style: normal; }
</style>
