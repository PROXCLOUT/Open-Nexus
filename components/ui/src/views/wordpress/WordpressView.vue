<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { AlertTriangle, ArrowUpCircle, Globe, Plus, RefreshCw, ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, query, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { useToasts } from '@/composables/useToasts'
import { viewOnly } from '@/api/impersonation'
import { formatDate } from '@/utils/format'
import { asCards, siteName, siteTone, sortSites, updateCount, vulnerabilityCount, waitForJob } from '@/utils/wordpress'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import HowItWorks from '@/components/ui/HowItWorks.vue'
import WordpressInstallDialog from './WordpressInstallDialog.vue'

/** WordPress sites of one environment: few sites as cards, many as a table; installing and re-reading the inventory. */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const router = useRouter()
const { push } = useToasts()

const { data: env } = useLoad(() => unwrap(api.GET('/environments/{environmentId}', { params: { path: { environmentId: props.id } } })))
useObjectContext(computed(() => env.value ? {
  name: env.value.name,
  subscriptionId: env.value.subscriptionId,
  trail: [{ type: 'subscription' as const, id: env.value.subscriptionId }, { type: 'project' as const, id: env.value.projectId }],
  crumbSection: 'environment.tab.wordpress',
  parent: { type: 'project' as const, id: env.value.projectId },
} : null))

const { data: sites, loading, error, reload } = useLoad(async () => sortSites((await unwrap(api.GET('/environments/{environmentId}/wordpress', { params: { path: { environmentId: props.id }, query: query({ perPage: 100, sort: 'path' }) } }))).items))
const manage = computed(() => can('wordpress.manage') && !viewOnly.value)
const installing = ref(false)
const scanning = ref(false)
const cards = computed(() => asCards(sites.value?.length ?? 0))

async function scan() {
  scanning.value = true
  try {
    const job = await unwrap(api.POST('/environments/{environmentId}/wordpress/scan', { params: { path: { environmentId: props.id } } }))
    const done = await waitForJob(() => unwrap(api.GET('/jobs/{jobId}', { params: { path: { jobId: job.id } } })))
    push(done.status === 'succeeded' ? t('wordpress.scan_done') : t('wordpress.scan_failed'), done.status === 'succeeded' ? 'ok' : 'danger')
    await reload()
  } catch (e) { push(errorMessage(e), 'danger') } finally { scanning.value = false }
}
const open = (id: string) => router.push(`/environments/${props.id}/wordpress/${id}`)
const summary = (s: { summaryKey?: { key: string; params?: Record<string, unknown> } }) => (s.summaryKey ? t(s.summaryKey.key, s.summaryKey.params ?? {}) : '')
const how = computed(() => [
  { id: 'find', label: t('wordpress.how.find'), icon: Globe },
  { id: 'update', label: t('wordpress.how.update'), icon: ArrowUpCircle },
  { id: 'protect', label: t('wordpress.how.protect'), icon: ShieldCheck },
])
</script>

<template>
  <PageHeader :title="t('wordpress.title')" :subtitle="simple ? t('wordpress.subtitle.simple') : t('wordpress.subtitle')">
    <Button :icon="RefreshCw" :busy="scanning" @click="scan">{{ t('wordpress.scan') }}</Button>
    <Button v-if="manage" variant="primary" :icon="Plus" @click="installing = true">{{ t('wordpress.install') }}</Button>
  </PageHeader>
  <LoadState :loading="loading" :error="error" :ready="!!sites" :lines="5" @retry="reload">
    <EmptyState v-if="sites && sites.length === 0" :icon="Globe" :title="t('wordpress.empty_title')" :text="simple ? t('wordpress.empty_text.simple') : t('wordpress.empty_text')">
      <Button v-if="manage" variant="primary" :icon="Plus" @click="installing = true">{{ t('wordpress.install') }}</Button>
      <Button :icon="RefreshCw" :busy="scanning" @click="scan">{{ t('wordpress.scan') }}</Button>
    </EmptyState>
    <div v-else-if="sites && cards" class="cards">
      <Card v-for="s in sites" :key="s.id" :title="siteName(s)">
        <template #actions><Badge :tone="siteTone(s)" dot>{{ t(`wordpress.state.${siteTone(s)}`) }}</Badge></template>
        <div class="stack">
          <p class="sum">{{ summary(s) }}</p>
          <dl class="facts">
            <div><dt>{{ t('wordpress.version') }}</dt><dd>{{ s.version }}<template v-if="s.updateVersion"> → {{ s.updateVersion }}</template></dd></div>
            <div><dt>{{ t('wordpress.updates') }}</dt><dd>{{ updateCount(s) }}</dd></div>
            <div><dt>{{ t('wordpress.vulnerabilities') }}</dt><dd>{{ vulnerabilityCount(s) }}</dd></div>
          </dl>
          <p v-if="s.maintenance?.enabled" class="small"><Badge tone="warn" :icon="AlertTriangle">{{ t('wordpress.maintenance_on') }}</Badge></p>
          <p class="small muted">{{ s.scannedAt ? t('wordpress.scanned', { when: formatDate(s.scannedAt) }) : t('wordpress.not_scanned') }}</p>
          <Button variant="primary" @click="open(s.id)">{{ t('wordpress.open') }}</Button>
        </div>
      </Card>
    </div>
    <Card v-else-if="sites" flush>
      <div class="wrap">
        <table>
          <caption class="sr-only">{{ t('wordpress.title') }}</caption>
          <thead>
            <tr>
              <th scope="col">{{ t('wordpress.site') }}</th>
              <th scope="col">{{ t('wordpress.status') }}</th>
              <th scope="col" class="hide">{{ t('wordpress.version') }}</th>
              <th scope="col">{{ t('wordpress.updates') }}</th>
              <th scope="col">{{ t('wordpress.vulnerabilities') }}</th>
              <th scope="col" class="hide">{{ t('wordpress.last_scan') }}</th>
              <th scope="col"><span class="sr-only">{{ t('common.actions') }}</span></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="s in sites" :key="s.id">
              <th scope="row"><strong>{{ siteName(s) }}</strong><br><code class="small">{{ s.path }}</code></th>
              <td><Badge :tone="siteTone(s)" dot>{{ t(`wordpress.state.${siteTone(s)}`) }}</Badge></td>
              <td class="hide">{{ s.version }}</td>
              <td>{{ updateCount(s) }}</td>
              <td>{{ vulnerabilityCount(s) }}</td>
              <td class="hide">{{ s.scannedAt ? formatDate(s.scannedAt) : '–' }}</td>
              <td class="end"><Button size="s" @click="open(s.id)">{{ t('wordpress.open') }}</Button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </Card>
    <HowItWorks v-if="sites && sites.length > 0" :steps="how" :label="t('wordpress.how.title')" />
  </LoadState>
  <WordpressInstallDialog v-if="installing" :environment-id="id" @close="installing = false" @installed="installing = false; reload()" />
</template>

<style scoped>
.cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(18rem, 1fr)); gap: var(--sp-4); margin-bottom: var(--sp-4); }
.sum { margin: 0; }
.facts { display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--sp-2); margin: 0; }
.facts dt { font-size: var(--fs-xs); color: var(--text-3); }
.facts dd { margin: 0; font-weight: 650; font-variant-numeric: tabular-nums; }
.wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 0.4rem var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: middle; }
thead th { font-size: var(--fs-s); background: var(--surface-2); }
tbody tr:last-child > * { border-bottom: 0; }
.end { text-align: right; }
@media (max-width: 720px) { .hide { display: none; } }
</style>
