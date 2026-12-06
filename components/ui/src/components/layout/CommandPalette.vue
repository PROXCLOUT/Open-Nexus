<script setup lang="ts">
import { computed, onMounted, ref, useTemplateRef, watch, type Component } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { BookOpen, ScanEye, Search, Users, Package, FolderKanban, Boxes, Globe, Plus, Sun, Sparkles, CornerDownLeft } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { usePrefs } from '@/composables/usePrefs'
import { visibleNav } from '@/nav'
import { docsCommands } from '@/components/docs/docsData'
import Dialog from '@/components/ui/Dialog.vue'
import { impersonateRequest } from '@/composables/useImpersonation'
import { isImpersonating } from '@/api/impersonation'
import type { S } from '@/api/types'

interface Entry { id: string; label: string; hint: string; icon: Component; run: () => void; group: 'actions' | 'results' }

const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const router = useRouter()
const { capabilities, singleOwner, modules, can, isOperator, isTechnical } = useAuth()
const { theme, assistantOpen } = usePrefs()

const text = ref('')
const active = ref(0)
const remote = ref<S['SearchResult'][]>([])
const docHits = ref<{ id: string; title: string; subtitle: string; to: string }[]>([])
const input = useTemplateRef<HTMLInputElement>('input')
const typeIcon = { customer: Users, subscription: Package, project: FolderKanban, service: Boxes, domain: Globe } as const

function safe(link: string) { return link.startsWith('/') && !link.startsWith('//') ? link : '/' }
function go(to: string) { emit('close'); void router.push(to) }

const actions = computed<Entry[]>(() => {
  const list: Entry[] = visibleNav(capabilities.value, { singleOwner: singleOwner.value, modules: modules.value }).map((n) => ({
    id: `nav-${n.id}`, label: t(n.label), hint: t('palette.go'), icon: n.icon, group: 'actions' as const, run: () => go(n.to),
  }))
  if (!singleOwner.value && can('subscription.update')) list.push({ id: 'new-sub', label: t('palette.new_subscription'), hint: t('palette.create'), icon: Plus, group: 'actions', run: () => go('/subscriptions?new=1') })
  if (can('service.manage')) list.push({ id: 'new-svc', label: t('palette.new_service'), hint: t('palette.create'), icon: Plus, group: 'actions', run: () => go('/services/new') })
  if (!singleOwner.value && can('customer.create')) list.push({ id: 'new-cust', label: t('palette.new_customer'), hint: t('palette.create'), icon: Plus, group: 'actions', run: () => go('/customers?new=1') })
  if (can('domain.manage')) list.push({ id: 'new-dom', label: t('palette.add_domain'), hint: t('palette.create'), icon: Plus, group: 'actions', run: () => go('/domains?new=1') })
  list.push({ id: 'assistant', label: t('palette.open_assistant'), hint: t('palette.action'), icon: Sparkles, group: 'actions', run: () => { emit('close'); assistantOpen.value = true } })
  list.push({ id: 'theme', label: t('palette.toggle_theme'), hint: t('palette.action'), icon: Sun, group: 'actions', run: () => { theme.value = theme.value === 'dark' ? 'light' : 'dark'; emit('close') } })
  return list
})

const results = computed<Entry[]>(() => {
  const q = text.value.trim().toLowerCase()
  const acts = q ? actions.value.filter((a) => a.label.toLowerCase().includes(q)) : actions.value
  const found: Entry[] = remote.value.map((r) => ({
    id: `r-${r.type}-${r.id}`, label: r.title, hint: `${t(`palette.type.${r.type}`)} · ${r.subtitle}`, icon: typeIcon[r.type] ?? Search, group: 'results' as const, run: () => go(safe(r.link)),
  }))
  // Operators: "Als Kunde ansehen" next to every customer hit
  const imp: Entry[] = isOperator.value && !isImpersonating.value
    ? remote.value.filter((r) => r.type === 'customer').map((r) => ({
      id: `imp-${r.id}`, label: t('palette.impersonate', { name: r.title }), hint: t('palette.action'), icon: ScanEye, group: 'actions' as const, run: () => { emit('close'); impersonateRequest.value = r.id },
    }))
    : []
  const docs: Entry[] = docHits.value.map((d) => ({ id: d.id, label: d.title, hint: `${t('nav.docs')} · ${d.subtitle}`, icon: BookOpen, group: 'results' as const, run: () => go(d.to) }))
  return [...found, ...docs, ...imp, ...acts].slice(0, 16)
})

let timer: ReturnType<typeof setTimeout> | undefined
let seq = 0
watch(text, (v) => {
  active.value = 0
  clearTimeout(timer)
  const q = v.trim()
  if (q.length < 2) { remote.value = []; docHits.value = []; return }
  timer = setTimeout(async () => {
    const mine = ++seq
    void docsCommands(q, isTechnical.value, 4).then((d) => { if (mine === seq) docHits.value = d }).catch(() => { docHits.value = [] })
    try {
      const res = await unwrap(api.GET('/search', { params: { query: query({ q, perPage: 8 }) } }))
      if (mine === seq) remote.value = res.items
    } catch { if (mine === seq) remote.value = [] }
  }, 200)
})

onMounted(() => input.value?.focus())

function onKey(e: KeyboardEvent) {
  const n = results.value.length
  if (e.key === 'ArrowDown') { active.value = (active.value + 1) % Math.max(n, 1); e.preventDefault() }
  else if (e.key === 'ArrowUp') { active.value = (active.value - 1 + n) % Math.max(n, 1); e.preventDefault() }
  else if (e.key === 'Enter') { results.value[active.value]?.run(); e.preventDefault() }
}
</script>

<template>
  <Dialog :title="t('palette.title')" @close="emit('close')">
    <input
      ref="input" v-model="text" type="text" class="control" role="combobox" aria-expanded="true" aria-controls="palette-list" autocomplete="off"
      :aria-activedescendant="results[active] && `opt-${results[active].id}`" :aria-label="t('palette.placeholder')" :placeholder="t('palette.placeholder')" @keydown="onKey"
    />
    <ul id="palette-list" class="plain list" role="listbox" :aria-label="t('palette.title')">
      <li v-for="(r, i) in results" :id="`opt-${r.id}`" :key="r.id" role="option" :aria-selected="i === active" :class="{ active: i === active }" @click="r.run()" @mousemove="active = i">
        <component :is="r.icon" :size="16" aria-hidden="true" class="ic" />
        <span class="lbl truncate">{{ r.label }}</span>
        <span class="hint small faint truncate">{{ r.hint }}</span>
        <CornerDownLeft v-if="i === active" :size="14" aria-hidden="true" class="faint" />
      </li>
    </ul>
    <p v-if="!results.length" class="muted">{{ t('palette.none') }}</p>
    <p class="small faint foot"><kbd>↑</kbd> <kbd>↓</kbd> {{ t('palette.keys_move') }} · <kbd>{{ 'Enter' }}</kbd> {{ t('palette.keys_open') }} · <kbd>{{ 'Esc' }}</kbd> {{ t('common.close') }}</p>
  </Dialog>
</template>

<style scoped>
.list { display: grid; gap: 2px; max-height: 22rem; overflow: auto; }
li { display: grid; grid-template-columns: auto minmax(0, 1fr) auto auto; gap: var(--sp-3); align-items: center; min-height: var(--touch); padding: 0 var(--sp-3); border-radius: var(--radius); cursor: pointer; }
li.active { background: var(--accent-soft); }
.ic { color: var(--text-2); }
.hint { max-width: 14rem; }
.foot { margin: 0; }
</style>
