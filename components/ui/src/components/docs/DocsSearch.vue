<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Search } from 'lucide-vue-next'
import type { DocHit } from './docsData'

const props = defineProps<{ hits: DocHit[]; query: string }>()
const emit = defineEmits<{ 'update:query': [string]; pick: [DocHit] }>()
const { t } = useI18n()

const id = useId()
const active = ref(0)
const open = ref(false)
const listId = `${id}-list`
const optId = (i: number) => `${id}-opt-${i}`
const showList = computed(() => open.value && props.query.trim().length >= 2)

watch(() => props.hits, () => { active.value = 0 })

function onKey(e: KeyboardEvent) {
  if (e.key === 'ArrowDown') { e.preventDefault(); open.value = true; active.value = Math.min(active.value + 1, props.hits.length - 1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); active.value = Math.max(active.value - 1, 0) }
  else if (e.key === 'Enter' && showList.value && props.hits[active.value]) { e.preventDefault(); pick(props.hits[active.value]) }
  else if (e.key === 'Escape') open.value = false
}
function pick(h: DocHit) {
  open.value = false
  emit('pick', h)
}
function onInput(e: Event) {
  open.value = true
  emit('update:query', (e.target as HTMLInputElement).value)
}
function onBlur(e: FocusEvent) {
  // keep the list while the pointer is inside it (mousedown on an option)
  if (!(e.relatedTarget as HTMLElement | null)?.closest?.('.results')) open.value = false
}
</script>

<template>
  <div class="docs-search" role="search">
    <label class="box">
      <Search :size="16" aria-hidden="true" />
      <span class="sr">{{ t('docs.search.label') }}</span>
      <input
        type="search"
        role="combobox"
        autocomplete="off"
        :placeholder="t('docs.search.placeholder')"
        :value="query"
        aria-autocomplete="list"
        :aria-expanded="showList"
        :aria-controls="listId"
        :aria-activedescendant="showList && hits.length ? optId(active) : undefined"
        @input="onInput"
        @focus="open = true"
        @blur="onBlur"
        @keydown="onKey"
      />
    </label>
    <div v-if="showList" :id="listId" class="results" role="listbox" :aria-label="t('docs.search.results')">
      <p v-if="!hits.length" class="none" role="status">{{ t('docs.search.none') }}</p>
      <button
        v-for="(h, i) in hits"
        :id="optId(i)"
        :key="h.key"
        type="button"
        role="option"
        class="hit"
        :class="{ on: i === active }"
        :aria-selected="i === active"
        tabindex="-1"
        @mousedown.prevent="pick(h)"
        @mousemove="active = i"
      >
        <span class="title">{{ h.title }}<span v-if="h.heading" class="sep" aria-hidden="true"> / </span><span v-if="h.heading" class="head">{{ h.heading }}</span></span>
        <span class="snip"><template v-for="(p, j) in h.parts" :key="j"><mark v-if="p.hit">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></span>
      </button>
    </div>
  </div>
</template>

<style scoped>
.docs-search { position: relative; width: 100%; max-width: 34rem; }
.box { display: flex; align-items: center; gap: var(--sp-2); height: var(--control-h); padding: 0 var(--sp-3); background: var(--surface); border: 1px solid var(--border-strong); border-radius: var(--radius); color: var(--text-3); }
.box:focus-within { outline: 2px solid var(--focus); outline-offset: 1px; }
input { flex: 1; min-width: 0; border: 0; background: transparent; color: var(--text); font: inherit; outline: none; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.results { position: absolute; z-index: 20; inset-inline: 0; top: calc(100% + 4px); max-height: min(28rem, 70vh); overflow: auto; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow-2); padding: var(--sp-1); }
.none { margin: 0; padding: var(--sp-3); color: var(--text-2); font-size: var(--fs-s); }
.hit { display: flex; flex-direction: column; gap: 2px; width: 100%; text-align: left; padding: var(--sp-2) var(--sp-3); border: 0; border-radius: var(--radius-s); background: transparent; color: var(--text); font: inherit; cursor: pointer; }
.hit.on { background: var(--accent-soft); }
.title { font-weight: 650; font-size: var(--fs-s); }
.sep, .head { color: var(--text-2); font-weight: 500; }
.snip { color: var(--text-2); font-size: var(--fs-xs); line-height: 1.45; overflow-wrap: anywhere; }
mark { background: color-mix(in srgb, var(--warn) 25%, transparent); color: inherit; border-radius: 2px; padding: 0 1px; }
</style>
