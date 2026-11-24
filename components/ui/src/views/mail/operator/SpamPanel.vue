<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldAlert, Bug, RefreshCw } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { sharePercent, spamTotals } from '@/utils/mailadmin'
import SelectField from '@/components/ui/SelectField.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Button from '@/components/ui/Button.vue'
import SpamStatsChart from './SpamStatsChart.vue'
import type { S } from '@/api/types'

const props = defineProps<{ servers: S['MailServer'][] }>()
const { t, n } = useI18n()

const serverId = ref('')
const days = ref('14')
const stats = ref<S['MailSpamStats']>()
const error = ref('')
const serverOptions = computed(() => props.servers.map((s) => ({ value: s.id, label: s.name })))
const dayOptions = computed(() => ['7', '14', '30'].map((d) => ({ value: d, label: t('mailadmin.spam.days_n', { days: Number(d) }) })))
const totals = computed(() => spamTotals(stats.value?.days ?? []))

const external = computed(() => props.servers.find((s) => s.id === serverId.value)?.type === 'external-provider')

async function load() {
  if (!serverId.value || external.value) return
  try {
    stats.value = await unwrap(api.GET('/mail/servers/{mailServerId}/spam/stats', { params: { path: { mailServerId: serverId.value }, query: { days: Number(days.value) } } }))
    error.value = ''
  } catch (e) { error.value = errorMessage(e) }
}
watch(() => props.servers, (s) => { if (!serverId.value && s.length) serverId.value = (s.find((x) => x.isDefault) ?? s[0]).id }, { immediate: true })
watch([serverId, days], load, { immediate: true })
const pct = (v: number) => `${n(sharePercent(v, totals.value.total))} %`
</script>

<template>
  <div class="stack">
    <div class="filters">
      <SelectField v-model="serverId" :label="t('mailadmin.field.server')" :hint="t('mailadmin.spam.server_hint')" :example="t('mailadmin.spam.server_example')" :options="serverOptions" />
      <SelectField v-model="days" :label="t('mailadmin.spam.period')" :hint="t('mailadmin.spam.period_hint')" :example="t('mailadmin.spam.period_example')" :options="dayOptions" />
    </div>
    <EmptyState v-if="!servers.length" :icon="ShieldAlert" :title="t('mailadmin.empty.no_servers')" :text="t('mailadmin.empty.no_servers_hint')" />
    <EmptyState v-else-if="external" :icon="ShieldAlert" :title="t('mailadmin.spam.external')" :text="t('mailadmin.spam.external_hint')" />
    <p v-else-if="error" class="err" role="alert">{{ error }} <Button size="s" :icon="RefreshCw" @click="load">{{ t('common.retry') }}</Button></p>
    <Skeleton v-else-if="!stats" :lines="5" />
    <template v-else>
      <div class="tiles">
        <StatTile :label="t('mailadmin.spam.share')" :value="pct(totals.spam)" :note="t('mailadmin.spam.share_note', { spam: n(totals.spam), total: n(totals.total) })" :icon="ShieldAlert" :tone="sharePercent(totals.spam, totals.total) > 50 ? 'warn' : undefined" />
        <StatTile :label="t('mailadmin.spam.viruses')" :value="n(totals.virus)" :note="t('mailadmin.spam.viruses_note', { days: stats.days.length })" :icon="Bug" :tone="totals.virus > 0 ? 'danger' : 'ok'" />
      </div>
      <EmptyState v-if="totals.total === 0" :icon="ShieldAlert" :title="t('mailadmin.spam.empty')" :text="t('mailadmin.spam.empty_hint')" />
      <SpamStatsChart v-else :days="stats.days" />
    </template>
  </div>
</template>

<style scoped>
.filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: var(--sp-3); max-width: 40rem; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: var(--sp-3); }
</style>
