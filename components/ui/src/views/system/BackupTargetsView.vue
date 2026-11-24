<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Cloud, Server, Network, HardDrive, Database, Repeat, Boxes, Folder, Plus, ShieldCheck, DatabaseBackup, AlertTriangle } from 'lucide-vue-next'
import { api, unwrap, query, useLoad } from '@/composables/useApi'
import { typeInfo } from '@/utils/backupTargets'
import { formatBytes, formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import StatTile from '@/components/ui/StatTile.vue'
import BackupTargetWizard from '@/components/backup/BackupTargetWizard.vue'
import BackupTargetDrawer from '@/components/backup/BackupTargetDrawer.vue'
import BackupPoliciesPanel from '@/components/backup/BackupPoliciesPanel.vue'
import type { S } from '@/api/types'

/** "Sicherungsziele" (operator, route `system-backup-targets`): few targets as cards, wizard to add, below the policies, runs and restore tests. */
const { t } = useI18n()
const icons = { Cloud, Server, Network, HardDrive, Database, Repeat, Boxes, Folder }
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/system/backup-targets', { params: { query: query({ perPage: 50, sort: 'name' }) } })))
const overview = useLoad(() => unwrap(api.GET('/storage/overview', { params: { query: query({ perPage: 1 }) } })).catch(() => undefined))
const wizard = ref(false)
const selected = ref<S['BackupTarget']>()
const items = computed(() => data.value?.items ?? [])
const tone = (s: string) => (s === 'ok' ? 'ok' : s === 'unreachable' ? 'danger' : 'warn')
const panel = ref<InstanceType<typeof BackupPoliciesPanel>>()
function changed() { void reload(); void overview.reload(); void panel.value?.reload() }
</script>

<template>
  <PageHeader :title="t('backuptargets.title')" :subtitle="t('backuptargets.subtitle')">
    <Button variant="primary" :icon="Plus" @click="wizard = true">{{ t('backuptargets.add') }}</Button>
  </PageHeader>

  <LoadState :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <div class="stack">
      <div v-if="overview.data.value" class="tiles">
        <StatTile :label="t('backuptargets.tile_used')" :value="formatBytes(overview.data.value.totals?.usedBytes)" />
        <StatTile :label="t('backuptargets.tile_targets')" :value="String(overview.data.value.totals?.targets ?? items.length)" />
        <StatTile :label="t('backuptargets.tile_failing')" :value="String(overview.data.value.totals?.failingTargets ?? 0)" />
        <StatTile :label="t('backuptargets.tile_321')" :value="String(overview.data.value.totals?.policiesViolatingRule321 ?? 0)" />
      </div>

      <EmptyState v-if="!items.length" :icon="DatabaseBackup" :title="t('backuptargets.empty')" :text="t('backuptargets.empty_hint')">
        <Button variant="primary" :icon="Plus" @click="wizard = true">{{ t('backuptargets.add') }}</Button>
      </EmptyState>
      <ul v-else class="cards" role="list" :aria-label="t('backuptargets.title')">
        <li v-for="x in items" :key="x.id">
          <Card>
            <div class="head">
              <component :is="icons[typeInfo(x.type).icon]" :size="22" aria-hidden="true" />
              <h2><button type="button" class="open" @click="selected = x">{{ x.name }}</button></h2>
              <Badge :tone="tone(x.status)" dot>{{ t(`backuptargets.tstatus_${x.status}`) }}</Badge>
            </div>
            <p class="row"><Badge>{{ t(`backuptargets.type_${x.type}`) }}</Badge>
              <Badge v-if="x.notRecommendedForSystemBackups" tone="warn">{{ t('backuptargets.not_recommended') }}</Badge>
              <Badge v-if="x.customerSelectable" tone="info">{{ t('backuptargets.for_customers') }}</Badge></p>
            <dl class="facts">
              <dt>{{ t('backuptargets.used') }}</dt><dd>{{ formatBytes(x.usedBytes) }} · {{ t('backuptargets.snapshots', { n: x.snapshotCount ?? 0 }) }}</dd>
              <dt>{{ t('backuptargets.last_test') }}</dt><dd>{{ formatDate(x.lastTestAt) }}</dd>
              <dt>{{ t('backuptargets.policies') }}</dt><dd>{{ x.usedByPolicies ?? 0 }}</dd>
            </dl>
            <p v-if="x.capabilities.delete" class="small warnline"><AlertTriangle :size="14" aria-hidden="true" /> {{ t('backuptargets.can_delete') }}</p>
            <p v-else class="small okline"><ShieldCheck :size="14" aria-hidden="true" /> {{ t('backuptargets.append_only_ok') }}</p>
            <template #actions><Button size="s" @click="selected = x">{{ t('backuptargets.details') }}</Button></template>
          </Card>
        </li>
      </ul>

      <BackupPoliciesPanel ref="panel" />
    </div>
  </LoadState>

  <BackupTargetWizard v-if="wizard" @close="wizard = false; changed()" @changed="changed" />
  <BackupTargetDrawer v-if="selected" :target="selected" @close="selected = undefined" @changed="changed" />
</template>

<style scoped>
.tiles { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); }
.cards { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-4); grid-template-columns: repeat(auto-fill, minmax(20rem, 1fr)); }
.head { display: flex; gap: var(--sp-2); align-items: center; }
.head h2 { flex: 1; margin: 0; font-size: 1.05rem; }
.open { background: none; border: 0; padding: 0; font: inherit; font-weight: 600; color: inherit; cursor: pointer; text-align: left; }
.open:hover, .open:focus-visible { text-decoration: underline; }
.facts { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-3); margin: var(--sp-2) 0; }
.facts dt { color: var(--text-2); }
.facts dd { margin: 0; }
.warnline { color: var(--warn); display: flex; gap: var(--sp-1); align-items: center; margin: 0; }
.okline { color: var(--ok); display: flex; gap: var(--sp-1); align-items: center; margin: 0; }
</style>
