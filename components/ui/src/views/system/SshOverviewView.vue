<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { KeyRound, LayoutGrid, TerminalSquare, Terminal, UserCheck, UserX } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import type { S } from '@/api/types'

/** Operator overview: all SSH/SFTP logins across subscriptions and the state of the gateway. Read only; changes happen in the subscription. */
const { t, d } = useI18n()
const overview = ref<S['SshOverview'] | null>(null)
const table = useTable<S['SshOverviewUser']>(async (p) => {
  const res = await unwrap(api.GET('/system/ssh', { params: { query: query(p) } }))
  overview.value = res
  return res
}, { sort: 'username' })

const columns = computed(() => [
  { key: 'username', label: t('sshops.col.user'), sortable: true },
  { key: 'place', label: t('sshops.col.place') },
  { key: 'access', label: t('sshops.col.access'), hideSmall: true },
  { key: 'status', label: t('sshops.col.status') },
  { key: 'lastLoginAt', label: t('sshops.col.last_login'), sortable: true, hideSmall: true },
])
const gateway = computed(() => overview.value?.gateway)
const totals = computed(() => overview.value?.totals)
const statusTone = { active: 'ok', disabled: 'neutral', provisioning: 'info', error: 'danger' } as const
</script>

<template>
  <PageHeader :title="t('sshops.title')" :subtitle="t('sshops.subtitle')">
    <Button to="/system/settings" :icon="LayoutGrid">{{ t('hub.all_settings') }}</Button>
  </PageHeader>
  <StepIntro :what="t('sshops.intro')" :next="t('sshops.intro_next')" class="gap" />

  <div v-if="totals" class="tiles">
    <StatTile :label="t('sshops.tile.users')" :value="totals.users" :icon="TerminalSquare" />
    <StatTile :label="t('sshops.tile.enabled')" :value="totals.enabled" :icon="UserCheck" />
    <StatTile :label="t('sshops.tile.shell')" :value="totals.shell" :icon="Terminal" :note="t('sshops.tile.shell_note')" :tone="totals.shell > 0 ? 'warn' : undefined" />
    <StatTile :label="t('sshops.tile.password')" :value="totals.passwordAuth" :icon="KeyRound" :note="t('sshops.tile.password_note')" />
    <StatTile :label="t('sshops.tile.never')" :value="totals.neverLoggedIn" :icon="UserX" :note="t('sshops.tile.never_note')" />
  </div>

  <Card v-if="gateway" :title="t('sshops.gateway.title')" class="gap">
    <div class="gw">
      <div>
        <Badge :tone="gateway.enabled ? 'ok' : 'warn'" dot>{{ gateway.enabled ? t('sshops.gateway.on') : t('sshops.gateway.off') }}</Badge>
      </div>
      <dl class="facts">
        <div><dt>{{ t('sshops.gateway.address') }}</dt><dd class="mono">{{ gateway.host }}:{{ gateway.port }}</dd></div>
        <div><dt>{{ t('sshops.gateway.key_types') }}</dt><dd class="mono">{{ gateway.allowedKeyTypes.join(', ') }}</dd></div>
        <div><dt>{{ t('sshops.gateway.passwords') }}</dt><dd>{{ gateway.allowPasswordAuth ? t('sshops.yes') : t('sshops.no') }}</dd></div>
        <div><dt>{{ t('sshops.gateway.ftp') }}</dt><dd>{{ gateway.ftp === 'ftps' ? t('sshops.gateway.ftps') : t('sshops.gateway.ftp_off') }}</dd></div>
      </dl>
      <ul class="nodes" :aria-label="t('sshops.gateway.nodes')">
        <li v-for="n in gateway.nodes" :key="n.id">
          <span>{{ n.name }}</span>
          <Badge :tone="n.configured ? 'ok' : 'neutral'">{{ n.configured ? t('sshops.gateway.configured') : t('sshops.gateway.not_yet') }}</Badge>
        </li>
      </ul>
      <p v-if="gateway.hostKeyFingerprints.length" class="small muted">{{ t('sshops.gateway.fingerprints') }} <code v-for="f in gateway.hostKeyFingerprints" :key="f" class="fp">{{ f }}</code></p>
    </div>
  </Card>

  <ListView
    :table="table" :columns="columns" :row-key="(u) => u.id" :caption="t('sshops.title')" :empty-title="t('sshops.empty')" :empty-text="t('sshops.empty_hint')" :empty-icon="TerminalSquare"
    :row-to="(u) => `/environments/${u.environmentId}/sftp`"
  >
    <template #cell-username="{ row }"><strong class="mono">{{ row.username }}</strong></template>
    <template #cell-place="{ row }">
      <RouterLink :to="`/subscriptions/${row.subscriptionId}`">{{ row.subscriptionName }}</RouterLink>
      <span class="small muted block">{{ row.customerName }} · {{ row.projectName }} / {{ row.environmentName }}</span>
    </template>
    <template #cell-access="{ row }">
      <span class="chips">
        <Badge>{{ row.shell ? t('sshops.access.shell') : t('sshops.access.sftp') }}</Badge>
        <Badge>{{ t('sshops.access.keys', { n: row.keyCount }) }}</Badge>
        <Badge v-if="row.passwordAuth" tone="warn">{{ t('sshops.access.password') }}</Badge>
      </span>
    </template>
    <template #cell-status="{ row }"><Badge :tone="statusTone[row.status]" dot>{{ t(`sshops.status.${row.status}`) }}</Badge></template>
    <template #cell-lastLoginAt="{ row }">{{ row.lastLoginAt ? d(new Date(row.lastLoginAt), 'short') : t('sshops.never') }}</template>
  </ListView>
</template>

<style scoped>
.gap { margin-bottom: var(--sp-4); }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(10.5rem, 1fr)); gap: var(--sp-3); margin-bottom: var(--sp-4); }
.gw { display: grid; gap: var(--sp-3); }
.facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: var(--sp-3); margin: 0; }
.facts dt { color: var(--text-2); font-size: var(--fs-s); }
.facts dd { margin: 0; }
.nodes { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: var(--sp-2) var(--sp-4); }
.nodes li { display: inline-flex; gap: var(--sp-2); align-items: center; }
.fp { margin-right: var(--sp-2); overflow-wrap: anywhere; }
.block { display: block; }
.chips { display: inline-flex; flex-wrap: wrap; gap: var(--sp-1); }
</style>
