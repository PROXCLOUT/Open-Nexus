<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Users, Package, Boxes, Globe, Server, LifeBuoy, Workflow, CheckCircle2, AlertTriangle, XCircle, Info, ShieldCheck, RefreshCw, Sparkles } from 'lucide-vue-next'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { usePolling } from '@/composables/usePolling'
import { eventText, formatDate, jobTypeLabel, safeLink } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Card from '@/components/ui/Card.vue'
import Meter from '@/components/ui/Meter.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import type { S } from '@/api/types'

const { t } = useI18n()
const { me, can, simple } = useAuth()

const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/overview')))
const nodes = useLoad(async () => (can('node.manage') ? (await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 8, sort: 'name' }) } }))).items : []))
usePolling(async () => { await reload() }, 30_000)

const operator = computed(() => data.value?.audience === 'operator')
const counts = computed(() => data.value?.counts ?? {})
const alertIcon = { info: Info, warning: AlertTriangle, critical: XCircle } as const
const alertTone = { info: 'info', warning: 'warn', critical: 'danger' } as const

function healthSentence(s: S['SubscriptionHealthSummary']) {
  const bad = s.servicesUnhealthy ?? 0
  if (s.status === 'suspended') return t('overview.sub_suspended', { name: s.name })
  if (s.status === 'provisioning') return t('overview.sub_provisioning', { name: s.name })
  if (s.health === 'healthy') return t('overview.sub_healthy', { name: s.name })
  if (s.health === 'unknown') return t('overview.sub_unknown', { name: s.name })
  return t('overview.sub_unhealthy', { name: s.name, count: bad })
}
const healthIcon = (h: string) => (h === 'healthy' ? CheckCircle2 : h === 'unknown' ? Info : h === 'down' ? XCircle : AlertTriangle)

const aiUsed = computed(() => (data.value?.ai?.tokensIn ?? 0) + (data.value?.ai?.tokensOut ?? 0))
const allGood = computed(() => !data.value?.alerts.length)
</script>

<template>
  <PageHeader :title="t('overview.title', { name: me?.name ?? '' })" :subtitle="simple ? t('overview.subtitle.simple') : t('overview.subtitle')" />
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="8" @retry="reload">
    <div v-if="data" class="stack">
      <!-- Operator -->
      <template v-if="operator">
        <div class="grid tiles">
          <StatTile :label="t('nav.customers')" :value="counts.customers ?? 0" :icon="Users" to="/customers" />
          <StatTile :label="t('nav.subscriptions')" :value="counts.subscriptions ?? 0" :icon="Package" to="/subscriptions" />
          <StatTile :label="t('nav.services')" :value="counts.services ?? 0" :icon="Boxes" to="/services" />
          <StatTile :label="t('nav.domains')" :value="counts.domains ?? 0" :icon="Globe" to="/domains" />
          <StatTile
            :label="t('overview.servers_online')" :value="`${(counts.nodes ?? 0) - (counts.nodesOffline ?? 0)} / ${counts.nodes ?? 0}`" :icon="Server" to="/system/nodes"
            :tone="counts.nodesOffline ? 'danger' : undefined" :note="counts.nodesOffline ? t('overview.servers_offline', { count: counts.nodesOffline }) : t('overview.servers_all_online')"
          />
          <StatTile :label="t('overview.help_open')" :value="counts.openHelpRequests ?? 0" :icon="LifeBuoy" to="/help" :tone="counts.openHelpRequests ? 'warn' : undefined" />
          <StatTile :label="t('overview.approvals')" :value="counts.pendingApprovals ?? 0" :icon="Workflow" to="/automations?tab=approvals" :tone="counts.pendingApprovals ? 'warn' : undefined" />
        </div>

        <div class="cols-2">
          <Card :title="t('overview.alerts')">
            <p v-if="allGood" class="ok"><ShieldCheck :size="18" aria-hidden="true" /> {{ t('overview.all_good') }}</p>
            <ul v-else class="plain stack-s">
              <li v-for="(a, i) in data.alerts" :key="i" class="alert">
                <component :is="alertIcon[a.severity]" :size="18" aria-hidden="true" :class="`c-${alertTone[a.severity]}`" />
                <RouterLink v-if="safeLink(a.link)" :to="safeLink(a.link) as string">{{ eventText(a.key, a.params) }}</RouterLink>
                <span v-else>{{ eventText(a.key, a.params) }}</span>
              </li>
            </ul>
          </Card>

          <Card :title="t('overview.updates')">
            <p v-if="data.updates?.available" class="stack-s">
              <span class="row"><RefreshCw :size="18" aria-hidden="true" /> {{ t('update.available', { version: data.updates.available.version, channel: data.updates.channel }) }}
                <Badge v-if="data.updates.available.security" tone="danger">{{ t('updates.security') }}</Badge></span>
              <Button to="/system/updates" size="s">{{ t('overview.open_updates') }}</Button>
            </p>
            <p v-else class="ok"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('overview.up_to_date', { version: data.updates?.current ?? '' }) }}</p>
          </Card>
        </div>

        <Card :title="t('overview.servers')" flush>
          <template #actions><Button to="/system/nodes" size="s" variant="ghost">{{ t('common.show_all') }}</Button></template>
          <LoadState :loading="nodes.loading.value" :error="nodes.error.value" :ready="!!nodes.data.value">
            <ul v-if="nodes.data.value?.length" class="plain nodes">
              <li v-for="n in nodes.data.value" :key="n.id">
                <div class="n-head"><RouterLink :to="'/system/nodes'" class="entity-link">{{ n.name }}</RouterLink><StatusBadge kind="node" :value="n.status" /></div>
                <Meter v-if="n.memoryTotalMB" :label="t('servers.memory')" :value="n.memoryUsedMB ?? 0" :max="n.memoryTotalMB" :text="`${Math.round(((n.memoryUsedMB ?? 0) / n.memoryTotalMB) * 100)} %`" />
                <span class="small muted">{{ t('servers.cells_count', { count: n.cells ?? 0 }) }}</span>
              </li>
            </ul>
            <EmptyState v-else :icon="Server" :title="t('servers.empty')" />
          </LoadState>
        </Card>
      </template>

      <!-- Customer / developer -->
      <template v-else>
        <Card :title="t('overview.your_hosting')">
          <EmptyState v-if="!data.subscriptions?.length" :icon="Package" :title="t('overview.no_subscriptions')" :text="t('overview.no_subscriptions_hint')">
            <Button variant="primary" to="/help">{{ t('overview.ask_help') }}</Button>
          </EmptyState>
          <ul v-else class="plain stack">
            <li v-for="s in data.subscriptions" :key="s.id" class="sub">
              <component :is="healthIcon(s.health)" :size="22" aria-hidden="true" :class="s.health === 'healthy' ? 'c-ok' : s.health === 'down' ? 'c-danger' : s.health === 'unknown' ? 'c-info' : 'c-warn'" />
              <div class="sub-body">
                <RouterLink :to="`/subscriptions/${s.id}`" class="entity-link">{{ s.name }}</RouterLink>
                <p class="muted">{{ healthSentence(s) }}</p>
                <p class="small muted">
                  {{ s.lastRestoreTestAt ? t('overview.backup_verified', { date: formatDate(s.lastRestoreTestAt, 'short') }) : s.lastBackupAt ? t('overview.backup_unverified', { date: formatDate(s.lastBackupAt, 'short') }) : t('overview.no_backup') }}
                </p>
              </div>
            </li>
          </ul>
        </Card>

        <div class="cols-2">
          <Card v-if="data.ai" :title="t('overview.ai_usage')">
            <Meter :label="t('ai.usage.tokens')" :value="aiUsed" :max="data.ai.monthlyTokenQuota" :text="data.ai.monthlyTokenQuota ? `${aiUsed} / ${data.ai.monthlyTokenQuota}` : t('ai.usage.unlimited', { count: aiUsed })" />
            <p class="small muted top"><Sparkles :size="14" aria-hidden="true" /> {{ simple ? t('overview.ai_hint.simple') : t('overview.ai_hint') }}</p>
          </Card>
          <Card :title="t('overview.alerts')">
            <p v-if="allGood" class="ok"><ShieldCheck :size="18" aria-hidden="true" /> {{ simple ? t('overview.all_good.simple') : t('overview.all_good') }}</p>
            <ul v-else class="plain stack-s">
              <li v-for="(a, i) in data.alerts" :key="i" class="alert">
                <component :is="alertIcon[a.severity]" :size="18" aria-hidden="true" :class="`c-${alertTone[a.severity]}`" />
                <RouterLink v-if="safeLink(a.link)" :to="safeLink(a.link) as string">{{ eventText(a.key, a.params) }}</RouterLink>
                <span v-else>{{ eventText(a.key, a.params) }}</span>
              </li>
            </ul>
          </Card>
        </div>
      </template>

      <Card :title="t('overview.recent_jobs')" flush>
        <p v-if="!data.recentJobs.length" class="empty-note muted">{{ t('overview.no_jobs') }}</p>
        <ul v-else class="plain jobs">
          <li v-for="j in data.recentJobs" :key="j.id">
            <span class="truncate">{{ jobTypeLabel(j.type) }}</span>
            <StatusBadge kind="job" :value="j.status" />
            <time class="small muted nowrap" :datetime="j.createdAt">{{ formatDate(j.createdAt) }}</time>
          </li>
        </ul>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.tiles { grid-template-columns: repeat(auto-fill, minmax(min(100%, 12.5rem), 1fr)); }
.ok { display: flex; align-items: center; gap: var(--sp-2); color: var(--ok); margin: 0; font-weight: 600; }
.alert { display: flex; gap: var(--sp-2); align-items: flex-start; }
.c-ok { color: var(--ok); } .c-warn { color: var(--warn); } .c-danger { color: var(--danger); } .c-info { color: var(--info); }
.nodes { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 16rem), 1fr)); gap: var(--sp-4); padding: var(--sp-2) var(--sp-5) var(--sp-5); }
.nodes li { display: grid; gap: var(--sp-2); align-content: start; }
.n-head { display: flex; justify-content: space-between; gap: var(--sp-2); align-items: center; }
.sub { display: flex; gap: var(--sp-3); align-items: flex-start; }
.sub-body p { margin: 0; }
.sub-body { min-width: 0; }
.top { margin: var(--sp-3) 0 0; display: flex; gap: var(--sp-1); align-items: center; }
.jobs li { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; gap: var(--sp-3); align-items: center; padding: var(--sp-2) var(--sp-5); border-top: 1px solid var(--border); min-height: 3rem; }
.empty-note { padding: var(--sp-2) var(--sp-5) var(--sp-5); margin: 0; }
@media (max-width: 480px) { .jobs li { grid-template-columns: 1fr auto; } .jobs time { grid-column: 1 / -1; } }
</style>
