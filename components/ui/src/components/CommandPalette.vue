<script setup lang="ts">
import { computed, onMounted, ref, useTemplateRef } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { api, unwrap } from '@/composables/useApi'
import Dialog from './Dialog.vue'

interface Entry { id: string; label: string; hint: string; to: string }

const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const router = useRouter()

const query = ref('')
const active = ref(0)
const entries = ref<Entry[]>([{ id: 'home', label: t('workbench.palette.projects'), hint: t('workbench.palette.action'), to: '/workbench' }])
const input = useTemplateRef<HTMLInputElement>('input')

const results = computed(() => {
  const q = query.value.trim().toLowerCase()
  return entries.value.filter((e) => e.label.toLowerCase().includes(q)).slice(0, 12)
})

onMounted(async () => {
  input.value?.focus()
  try {
    const projects = await unwrap(api.GET('/projects'))
    const list: Entry[] = projects.map((p) => ({ id: `p-${p.id}`, label: p.name, hint: t('workbench.palette.project'), to: `/workbench/projects/${p.id}` }))
    const sites = await Promise.all(projects.map((p) => unwrap(api.GET('/projects/{projectId}/sites', { params: { path: { projectId: p.id } } }))))
    for (const s of sites.flat()) list.push({ id: `s-${s.id}`, label: s.name, hint: t('workbench.palette.site'), to: `/workbench/sites/${s.id}` })
    entries.value.push(...list)
  } catch { /* palette still offers static entries */ }
})

function go(entry?: Entry) {
  if (!entry) return
  emit('close')
  void router.push(entry.to)
}

function onKey(e: KeyboardEvent) {
  if (e.key === 'ArrowDown') { active.value = Math.min(active.value + 1, results.value.length - 1); e.preventDefault() }
  else if (e.key === 'ArrowUp') { active.value = Math.max(active.value - 1, 0); e.preventDefault() }
  else if (e.key === 'Enter') go(results.value[active.value])
}
</script>

<template>
  <Dialog :title="t('workbench.palette.title')" @close="emit('close')">
    <input
      ref="input" v-model="query" type="text" role="combobox" aria-expanded="true" aria-controls="palette-list"
      :aria-activedescendant="results[active] && `opt-${results[active].id}`"
      :aria-label="t('workbench.palette.placeholder')" :placeholder="t('workbench.palette.placeholder')"
      @input="active = 0" @keydown="onKey"
    />
    <ul id="palette-list" class="list" role="listbox">
      <li v-for="(r, i) in results" :id="`opt-${r.id}`" :key="r.id" role="option" :aria-selected="i === active" :class="{ active: i === active }" @click="go(r)">
        {{ r.label }} <span class="muted">{{ r.hint }}</span>
      </li>
    </ul>
    <p v-if="!results.length" class="muted">{{ t('workbench.palette.none') }}</p>
  </Dialog>
</template>

<style scoped>
input { margin-bottom: .75rem; }
li { cursor: pointer; display: flex; justify-content: space-between; gap: 1rem; }
li.active { border-color: var(--primary); box-shadow: inset 0 0 0 1px var(--primary); }
</style>
