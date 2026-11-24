<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Info, Lock } from 'lucide-vue-next'
import { ApiError, api, errorMessage, query, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Drawer from '@/components/ui/Drawer.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import type { S } from '@/api/types'
import { canToggleRule, ruleTitle, toggledIds } from './wafUtils'

/** Rule catalog of the OWASP Core Rule Set: filter, explain and switch single rules off server-wide (`disabledRuleIds`; critical rules stay on). */
type Item = S['WafRuleCatalogItem']
const { t, te } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const manage = computed(() => can('waf.system.manage'))

const CATEGORIES = ['protocol', 'scanner', 'lfi', 'rfi', 'rce', 'php', 'xss', 'sqli', 'session', 'java', 'leakage', 'dos', 'generic']
const filters = ref<Record<string, string>>({ category: '', paranoia: '' })
const table = useTable<Item>((p) => unwrap(api.GET('/waf/rule-catalog', { params: { query: query({ page: p.page, perPage: p.perPage, q: p.q, sort: p.sort, category: p.category, paranoia: p.paranoia }) as never } })), { perPage: 25, filters, sort: 'id' })
const settings = useLoad(() => unwrap(api.GET('/system/waf')))

const categoryOptions = computed(() => CATEGORIES.map((c) => ({ value: c, label: t(`secwaf.cat.${c}`) })))
const paranoiaOptions = computed(() => [1, 2, 3, 4].map((n) => ({ value: String(n), label: t(`secwaf.paranoia.${n}`) })))
const columns = computed(() => [
  { key: 'id', label: t('secwaf.col.id'), sortable: true },
  { key: 'title', label: t('secwaf.col.title') },
  { key: 'category', label: t('secwaf.col.category'), hideSmall: true },
  { key: 'paranoia', label: t('secwaf.col.paranoia'), sortable: true },
  { key: 'severity', label: t('secwaf.col.severity'), hideSmall: true },
  { key: 'enabled', label: t('secwaf.col.enabled'), align: 'end' as const },
])
const title = (r: Item) => ruleTitle(r, te, t)
const category = (r: Item) => (te(`secwaf.cat.${r.category}`) ? t(`secwaf.cat.${r.category}`) : r.category)
const isOn = (r: Item) => r.enabled !== false
const tone = (s: string) => (s === 'critical' || s === 'error' ? 'danger' : s === 'warning' ? 'warn' : 'neutral')

const busyId = ref(0)
const message = ref('')
async function toggle(r: Item, on: boolean) {
  if (!canToggleRule(r) || !manage.value) return
  busyId.value = r.id
  message.value = ''
  try {
    if (!settings.data.value) await settings.reload()
    const cur = settings.data.value
    if (!cur) return
    settings.data.value = await unwrap(api.PATCH('/system/waf', { body: { version: cur.version ?? 0, changes: { disabledRuleIds: toggledIds(cur.disabledRuleIds ?? [], r.id, on) } } }))
    push(t(on ? 'secwaf.cat_rule.on' : 'secwaf.cat_rule.off', { id: r.id }))
    await table.reload()
  } catch (e) {
    message.value = e instanceof ApiError && e.problem.status === 409 ? t('secwaf.set.conflict') : errorMessage(e)
    await settings.reload()
    await table.reload()
  } finally { busyId.value = 0 }
}

const open = ref<Item | null>(null)
const explain = (r: Item) => (r.explainKey && te(r.explainKey) ? t(r.explainKey) : te(`secwaf.cat_explain.${r.category}`) ? t(`secwaf.cat_explain.${r.category}`) : t('secwaf.cat_explain.generic'))
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('secwaf.cat.intro') }}</p>
    <HelpDisclosure :text="t('secwaf.cat.help')" />
    <p v-if="message" class="err" role="alert">{{ message }}</p>
    <ListView :table="table" :columns="columns" :row-key="(r) => String(r.id)" :caption="t('secwaf.cat.title')" :empty-title="t('secwaf.cat.empty')" :empty-text="t('secwaf.cat.empty_hint')" :filtered="!!(filters.category || filters.paranoia)">
      <template #filters>
        <SelectField v-model="filters.category" class="flt" :label="t('secwaf.col.category')" :empty="t('common.all')" :options="categoryOptions" />
        <SelectField v-model="filters.paranoia" class="flt" :label="t('secwaf.col.paranoia')" :empty="t('common.all')" :options="paranoiaOptions" />
      </template>
      <template #cell-id="{ row }"><code>{{ row.id }}</code></template>
      <template #cell-title="{ row }">
        <Button variant="ghost" size="s" :icon="Info" :aria-label="t('secwaf.cat.explain_open', { id: row.id })" @click="open = row">{{ title(row) }}</Button>
      </template>
      <template #cell-category="{ row }">{{ category(row) }}</template>
      <template #cell-paranoia="{ row }"><Badge>{{ t('secwaf.paranoia.short', { n: row.paranoia }) }}</Badge></template>
      <template #cell-severity="{ row }"><Badge :tone="tone(row.severity)">{{ t(`secwaf.severity.${row.severity}`) }}</Badge></template>
      <template #cell-enabled="{ row }">
        <span v-if="!canToggleRule(row)" class="locked"><Lock :size="14" aria-hidden="true" /> {{ t('secwaf.cat.locked') }}</span>
        <Switch v-else :model-value="isOn(row)" :label="isOn(row) ? t('secwaf.cat.on') : t('secwaf.cat.off')" :disabled="!manage || busyId === row.id" @update:model-value="toggle(row, $event)" />
      </template>
    </ListView>

    <Drawer v-if="open" side="right" :title="t('secwaf.cat.drawer', { id: open.id })" @close="open = null">
      <div class="stack">
        <h3 class="h3">{{ title(open) }}</h3>
        <dl class="kv">
          <dt>{{ t('secwaf.col.category') }}</dt><dd>{{ category(open) }}</dd>
          <dt>{{ t('secwaf.col.paranoia') }}</dt><dd>{{ t(`secwaf.paranoia.${open.paranoia}`) }}</dd>
          <dt>{{ t('secwaf.col.severity') }}</dt><dd><Badge :tone="tone(open.severity)">{{ t(`secwaf.severity.${open.severity}`) }}</Badge></dd>
          <dt>{{ t('secwaf.col.enabled') }}</dt><dd>{{ canToggleRule(open) ? (isOn(open) ? t('secwaf.cat.on') : t('secwaf.cat.off')) : t('secwaf.cat.locked') }}</dd>
          <template v-if="open.tags?.length"><dt>{{ t('secwaf.cat.tags') }}</dt><dd><code v-for="tag in open.tags" :key="tag" class="tag">{{ tag }}</code></dd></template>
        </dl>
        <section class="stack-s">
          <h4 class="h4">{{ t('secwaf.cat.what') }}</h4>
          <p>{{ explain(open) }}</p>
          <h4 class="h4">{{ t('secwaf.cat.false_positive') }}</h4>
          <p>{{ t('secwaf.cat.false_positive_text') }}</p>
          <p v-if="!canToggleRule(open)" class="muted">{{ t('secwaf.cat.locked_text') }}</p>
        </section>
      </div>
    </Drawer>
  </div>
</template>

<style scoped>
.locked { display: inline-flex; align-items: center; gap: var(--sp-1); color: var(--text-2); font-size: var(--fs-s); }
.h3 { margin: 0; font-size: var(--fs-l, 1.1rem); }
.h4 { margin: 0; font-size: var(--fs); }
.tag { margin-right: var(--sp-1); }
.flt { min-width: 11rem; }
</style>
