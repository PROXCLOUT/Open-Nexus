<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Pencil, ShieldMinus } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Drawer from '@/components/ui/Drawer.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import WafSiteDialog from './WafSiteDialog.vue'
import WafSiteExclusions from './WafSiteExclusions.vue'
import type { S } from '@/api/types'

/** All websites with their WAF mode, paranoia level and CRS version; edit one (effective value and origin shown) and manage its exclusions. */
type Domain = S['Domain']
type Waf = S['SiteWaf']
const { t } = useI18n()
const { can } = useAuth()
const manage = computed(() => can('waf.manage'))

const table = useTable<Domain>((p) => unwrap(api.GET('/domains', { params: { query: query({ page: p.page, perPage: p.perPage, q: p.q, sort: p.sort }) as never } })), { perPage: 20, sort: 'hostname' })
const wafs = ref<Record<string, Waf | 'error'>>({})
async function loadWafs(items: Domain[]) {
  await Promise.all(items.map(async (d) => {
    try { wafs.value[d.id] = await unwrap(api.GET('/sites/{domainId}/waf', { params: { path: { domainId: d.id } } })) } catch { wafs.value[d.id] = 'error' }
  }))
}
watch(() => table.items.value, (items) => { void loadWafs(items) }, { immediate: true })

const columns = computed(() => [
  { key: 'hostname', label: t('secwaf.col.site'), sortable: true },
  { key: 'mode', label: t('secwaf.col.mode') },
  { key: 'paranoia', label: t('secwaf.col.paranoia'), hideSmall: true },
  { key: 'crs', label: t('secwaf.col.crs'), hideSmall: true },
  { key: 'exclusions', label: t('secwaf.col.exclusions'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const waf = (d: Domain): Waf | undefined => { const w = wafs.value[d.id]; return w && w !== 'error' ? w : undefined }
const tone = (m: string) => (m === 'block' ? 'ok' : m === 'detect' ? 'warn' : 'danger')

const editing = ref<{ domain: Domain; waf: Waf } | null>(null)
const exclusions = ref<Domain | null>(null)
function reloadOne(d: Domain) { void loadWafs([d]) }
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('secwaf.sites.intro') }}</p>
    <HelpDisclosure :text="t('secwaf.sites.help')" />
    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('secwaf.sites.title')" :empty-title="t('secwaf.sites.empty')" :empty-text="t('secwaf.sites.empty_hint')">
      <template #cell-hostname="{ row }"><strong>{{ row.hostname }}</strong></template>
      <template #cell-mode="{ row }">
        <template v-if="waf(row)">
          <Badge :tone="tone(waf(row)!.effective.mode)">{{ t(`secwaf.mode.${waf(row)!.effective.mode}`) }}</Badge>
          <span v-if="waf(row)!.effective.inheritedFrom === 'server'" class="muted from">{{ t('secwaf.site.from_server_short') }}</span>
        </template>
        <span v-else class="muted">{{ wafs[row.id] === 'error' ? t('secwaf.sites.unavailable') : '…' }}</span>
      </template>
      <template #cell-paranoia="{ row }">{{ waf(row) ? waf(row)!.effective.paranoia : '–' }}</template>
      <template #cell-crs="{ row }">{{ waf(row)?.effective.crsVersion ?? '–' }}</template>
      <template #cell-exclusions="{ row }">{{ waf(row)?.exclusionCount ?? 0 }}</template>
      <template #cell-actions="{ row }">
        <div class="row end">
          <Button v-if="manage && waf(row)" size="s" :icon="Pencil" @click="editing = { domain: row, waf: waf(row)! }">{{ t('common.edit') }}</Button>
          <Button size="s" variant="ghost" :icon="ShieldMinus" @click="exclusions = row">{{ t('secwaf.sites.exclusions') }}</Button>
        </div>
      </template>
    </ListView>

    <WafSiteDialog v-if="editing" :domain-id="editing.domain.id" :hostname="editing.domain.hostname" :waf="editing.waf" @close="editing = null" @saved="reloadOne(editing.domain)" />
    <Drawer v-if="exclusions" side="right" :title="t('secwaf.sites.exclusions_of', { host: exclusions.hostname })" @close="exclusions = null">
      <WafSiteExclusions :domain-id="exclusions.id" @changed="reloadOne(exclusions!)" />
    </Drawer>
  </div>
</template>

<style scoped>
.from { margin-left: var(--sp-2); font-size: var(--fs-s); }
</style>
