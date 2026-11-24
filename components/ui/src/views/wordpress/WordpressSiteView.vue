<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { AlertTriangle, ArrowUpCircle, History, KeyRound, LayoutDashboard, Palette, Puzzle, RefreshCw, Replace, ShieldCheck, Wrench } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { useToasts } from '@/composables/useToasts'
import { viewOnly } from '@/api/impersonation'
import { formatDate } from '@/utils/format'
import { hardeningCounts, isTab, siteName, siteTone, updateCount, vulnerabilityCount, waitForJob, type Tab } from '@/utils/wordpress'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Tabs, { type TabItem } from '@/components/ui/Tabs.vue'
import SiteComponents from './SiteComponents.vue'
import SiteSecurity from './SiteSecurity.vue'
import SiteUpdates from './SiteUpdates.vue'
import SiteLog from './SiteLog.vue'
import PasswordDialog from './PasswordDialog.vue'
import SearchReplaceDialog from './SearchReplaceDialog.vue'

/** One WordPress site: overview, plugins, themes, security, updates and log. Explains every state in plain words. */
const props = defineProps<{ id: string; installId: string }>()
const { t, te } = useI18n()
const { can, simple } = useAuth()
const route = useRoute()
const router = useRouter()
const { push } = useToasts()

const { data: env } = useLoad(() => unwrap(api.GET('/environments/{environmentId}', { params: { path: { environmentId: props.id } } })))
const { data: site, loading, error, reload } = useLoad(() => unwrap(api.GET('/environments/{environmentId}/wordpress/{installId}', { params: { path: { environmentId: props.id, installId: props.installId } } })))
useObjectContext(computed(() => env.value ? {
  name: env.value.name,
  subscriptionId: env.value.subscriptionId,
  trail: [{ type: 'subscription' as const, id: env.value.subscriptionId }, { type: 'project' as const, id: env.value.projectId }],
  crumbSection: 'environment.tab.wordpress',
  parent: { type: 'project' as const, id: env.value.projectId },
} : null))

const manage = computed(() => can('wordpress.manage') && !viewOnly.value)
const tab = ref<Tab>(isTab(route.query.tab) ? route.query.tab : 'overview')
const busy = ref('')
const password = ref(false)
const replacing = ref(false)

const items = computed<TabItem[]>(() => [
  { id: 'overview', label: t('wordpress.tab.overview'), icon: LayoutDashboard },
  { id: 'plugins', label: t('wordpress.tab.plugins'), icon: Puzzle, badge: site.value?.updatesAvailable?.plugins },
  { id: 'themes', label: t('wordpress.tab.themes'), icon: Palette, badge: site.value?.updatesAvailable?.themes },
  { id: 'security', label: t('wordpress.tab.security'), icon: ShieldCheck, badge: site.value ? hardeningCounts(site.value).open + vulnerabilityCount(site.value) : 0 },
  { id: 'updates', label: t('wordpress.tab.updates'), icon: ArrowUpCircle, badge: site.value ? updateCount(site.value) : 0 },
  { id: 'log', label: t('wordpress.tab.log'), icon: History },
])
function select(id: string) { tab.value = id as Tab; void router.replace({ query: { ...route.query, tab: id } }) }

/** Quick actions end within seconds: start, wait for the job, say what happened, read the site again. */
async function run(key: string, start: () => Promise<{ id: string }>, ok: string) {
  busy.value = key
  try {
    const job = await start()
    const done = await waitForJob(() => unwrap(api.GET('/jobs/{jobId}', { params: { path: { jobId: job.id } } })))
    if (done.status === 'succeeded') push(ok)
    else push(done.error?.code && te(done.error.code) ? t(done.error.code, done.error.params ?? {}) : t('wordpress.action_failed'), 'danger')
    await reload()
  } catch (e) { push(errorMessage(e), 'danger') } finally { busy.value = '' }
}
const path = () => ({ params: { path: { environmentId: props.id, installId: props.installId } } })
const maintenance = (enabled: boolean) => run('maintenance', () => unwrap(api.POST('/environments/{environmentId}/wordpress/{installId}/maintenance', { ...path(), body: { enabled, maxMinutes: 120 } })), t(enabled ? 'wordpress.maintenance_enabled' : 'wordpress.maintenance_disabled'))
const rescan = () => run('scan', () => unwrap(api.POST('/environments/{environmentId}/wordpress/scan', { params: { path: { environmentId: props.id } } })), t('wordpress.scan_done'))
const summary = computed(() => (site.value?.summaryKey ? t(site.value.summaryKey.key, site.value.summaryKey.params ?? {}) : ''))
</script>

<template>
  <PageHeader :title="site ? siteName(site) : t('wordpress.title')" :subtitle="site?.path">
    <Button :icon="RefreshCw" :busy="busy === 'scan'" @click="rescan">{{ t('wordpress.scan') }}</Button>
  </PageHeader>
  <LoadState :loading="loading" :error="error" :ready="!!site" :lines="5" @retry="reload">
    <div v-if="site" class="stack">
      <Card>
        <div class="state">
          <Badge :tone="siteTone(site)" dot>{{ t(`wordpress.state.${siteTone(site)}`) }}</Badge>
          <p class="sum">{{ summary }}</p>
        </div>
        <p class="small muted">{{ site.scannedAt ? t('wordpress.scanned', { when: formatDate(site.scannedAt) }) : t('wordpress.not_scanned') }}</p>
      </Card>
      <Tabs :items="items" :model-value="tab" :label="t('wordpress.tabs')" @update:model-value="select" />

      <div v-if="tab === 'overview'" class="stack" role="tabpanel">
        <div class="tiles">
          <StatTile :label="t('wordpress.version')" :value="site.version" :note="site.updateVersion ? t('wordpress.version_new', { v: site.updateVersion }) : t('wordpress.version_current')" />
          <StatTile :label="t('wordpress.updates')" :value="updateCount(site)" :tone="updateCount(site) ? 'warn' : 'ok'" :note="t('wordpress.updates_note')" />
          <StatTile :label="t('wordpress.vulnerabilities')" :value="vulnerabilityCount(site)" :tone="vulnerabilityCount(site) ? 'danger' : 'ok'" :note="t('wordpress.vulnerabilities_note')" />
          <StatTile :label="t('wordpress.hardening_open')" :value="hardeningCounts(site).open" :tone="hardeningCounts(site).open ? 'warn' : 'ok'" :note="t('wordpress.hardening_note')" />
        </div>
        <Card :title="t('wordpress.about')">
          <dl class="details">
            <div><dt>{{ t('wordpress.site_url') }}</dt><dd><a :href="site.siteUrl" rel="noopener noreferrer" target="_blank">{{ site.siteUrl }}</a></dd></div>
            <div><dt>{{ t('wordpress.path') }}</dt><dd><code>{{ site.path }}</code></dd></div>
            <div><dt>{{ t('wordpress.locale') }}</dt><dd>{{ site.locale }}</dd></div>
            <div><dt>{{ t('wordpress.multisite') }}</dt><dd>{{ site.multisite ? t('wordpress.yes') : t('wordpress.no') }}</dd></div>
            <div><dt>{{ t('wordpress.files_check') }}</dt><dd>{{ t(`wordpress.checksums.${site.checksums ?? 'unknown'}`) }}</dd></div>
          </dl>
          <p class="small muted">{{ simple ? t('wordpress.files_check_help.simple') : t('wordpress.files_check_help') }}</p>
        </Card>
        <Card :title="t('wordpress.maintenance')">
          <p>{{ simple ? t('wordpress.maintenance_help.simple') : t('wordpress.maintenance_help') }}</p>
          <p v-if="site.maintenance?.enabled" class="small"><Badge tone="warn" :icon="AlertTriangle">{{ t('wordpress.maintenance_on') }}</Badge> <span v-if="site.maintenance.endsAt">{{ t('wordpress.maintenance_until', { when: formatDate(site.maintenance.endsAt) }) }}</span></p>
          <Button v-if="manage" :icon="Wrench" :busy="busy === 'maintenance'" @click="maintenance(!site.maintenance?.enabled)">{{ site.maintenance?.enabled ? t('wordpress.maintenance_off') : t('wordpress.maintenance_on_action') }}</Button>
        </Card>
        <Card v-if="manage" :title="t('wordpress.tools')">
          <div class="tools">
            <div>
              <h3>{{ t('wordpress.password') }}</h3>
              <p class="small">{{ t('wordpress.password_help') }}</p>
              <Button :icon="KeyRound" @click="password = true">{{ t('wordpress.password_action') }}</Button>
            </div>
            <div>
              <h3>{{ t('wordpress.replace') }}</h3>
              <p class="small">{{ t('wordpress.replace_help') }}</p>
              <Button :icon="Replace" @click="replacing = true">{{ t('wordpress.replace_action') }}</Button>
            </div>
          </div>
        </Card>
      </div>
      <SiteComponents v-else-if="tab === 'plugins'" kind="plugin" :site="site" :environment-id="id" :manage="manage" @changed="reload" />
      <SiteComponents v-else-if="tab === 'themes'" kind="theme" :site="site" :environment-id="id" :manage="manage" @changed="reload" />
      <SiteSecurity v-else-if="tab === 'security'" :site="site" :environment-id="id" :manage="manage" @changed="reload" />
      <SiteUpdates v-else-if="tab === 'updates'" :site="site" :environment-id="id" :manage="manage" @changed="reload" />
      <SiteLog v-else :site="site" />
    </div>
  </LoadState>
  <PasswordDialog v-if="password" :environment-id="id" :install-id="installId" @close="password = false" />
  <SearchReplaceDialog v-if="replacing" :environment-id="id" :install-id="installId" :site-url="site?.siteUrl ?? ''" @close="replacing = false" @done="replacing = false; reload()" />
</template>

<style scoped>
.state { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.sum { margin: 0; font-weight: 600; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: var(--sp-3); }
.details { display: grid; gap: var(--sp-2); margin: 0 0 var(--sp-3); }
.details > div { display: grid; grid-template-columns: minmax(9rem, 14rem) 1fr; gap: var(--sp-3); }
.details dt { color: var(--text-3); }
.details dd { margin: 0; overflow-wrap: anywhere; }
.tools { display: grid; grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); gap: var(--sp-5); }
.tools h3 { margin: 0 0 var(--sp-1); font-size: var(--fs); }
</style>
