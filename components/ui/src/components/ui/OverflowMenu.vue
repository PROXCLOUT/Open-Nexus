<script setup lang="ts">
import { onBeforeUnmount, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Ellipsis } from 'lucide-vue-next'

/** "Weitere Aktionen": disclosure with the secondary actions of a page; the slot holds buttons (stacked, full width). Esc and outside click close it. */
const { t } = useI18n()
const open = ref(false)
const root = ref<HTMLElement | null>(null)
const id = useId()

function outside(e: MouseEvent) { if (!root.value?.contains(e.target as Node)) open.value = false }
watch(open, (o) => {
  if (o) document.addEventListener('click', outside)
  else document.removeEventListener('click', outside)
})
onBeforeUnmount(() => document.removeEventListener('click', outside))
</script>

<template>
  <div ref="root" class="more" @keydown.esc="open = false">
    <button type="button" class="trigger ovm-trigger" :aria-expanded="open" :aria-controls="id" :aria-label="t('list.more_actions')" :title="t('list.more_actions')" @click="open = !open">
      <Ellipsis :size="18" aria-hidden="true" />
    </button>
    <div v-show="open" :id="id" class="panel" role="group" :aria-label="t('list.more_actions')" @click="open = false"><slot /></div>
  </div>
</template>

<style scoped>
.more { position: relative; }
.trigger { display: inline-grid; place-items: center; width: var(--control-h); height: var(--control-h); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text); cursor: pointer; }
.trigger:hover { background: var(--surface-2); }
.panel { position: absolute; right: 0; top: calc(100% + var(--sp-1)); z-index: 30; display: grid; gap: var(--sp-1); min-width: 13rem; padding: var(--sp-2); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); box-shadow: var(--shadow-2); }
.panel :deep(.btn), .panel :deep(button), .panel :deep(a) { width: 100%; justify-content: flex-start; }
</style>

<style>
/* Not scoped on purpose: in a scoped block `:global([data-simple]) .trigger` compiles to `[data-simple]` alone
   and would size the <html> element. */
[data-simple] .ovm-trigger { width: var(--touch); height: var(--touch); }
</style>
