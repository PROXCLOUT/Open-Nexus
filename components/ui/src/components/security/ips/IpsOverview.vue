<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowLeftRight, ShieldBan, Radio, Ban } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatCount, formatDate } from '@/utils/format'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import StatTile from '@/components/ui/StatTile.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import LoadState from '@/components/domain/LoadState.vue'
import DiagnosisCard from '@/components/domain/DiagnosisCard.vue'
import SecChart from '../SecChart.vue'
import { jailName } from './ipsFormat'

/** Overview: engine status per node, key figures, "new bans" chart, top jails/scenarios and the engine switch (plan, then confirm). */
const { t, te } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()
const range = ref<'24h' | '7d' | '30d'>('24h')
const status = useLoad(() => unwrap(api.GET('/system/intrusion-prevention/status')))
const stats = useLoad(() => unwrap(api.GET('/system/intrusion-prevention/stats', { params: { query: { range: range.value } } })))
const nodes = computed(() => status.data.value?.nodes ?? [])
const currentEngine = computed(() => nodes.value[0]?.engine ?? 'crowdsec')
const target = ref<'crowdsec' | 'fail2ban' | ''>('')
const switchTo = computed(() => (target.value || (currentEngine.value === 'crowdsec' ? 'fail2ban' : 'crowdsec')) as 'crowdsec' | 'fail2ban')
const engineOptions = computed(() => (['crowdsec', 'fail2ban'] as const).map((e) => ({ value: e, label: t(`ips.engine.${e}`) })))
const rangeOptions = computed(() => (['24h', '7d', '30d'] as const).map((r) => ({ value: r, label: t(`secips.range.${r}`) })))
const origins = ['local', 'community', 'manual', 'console'] as const
const labels = computed(() => (stats.data.value?.timeline ?? []).map((p) => {
  const d = new Date(p.t)
  return range.value === '24h' ? d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString(undefined, { day: '2-digit', month: '2-digit' })
}))
const series = computed(() => [{ label: t('secips.overview.new_bans'), values: (stats.data.value?.timeline ?? []).map((p) => p.bans) }])
const top = computed(() => stats.data.value?.topScenarios ?? [])
const topMax = computed(() => Math.max(1, ...top.value.map((x) => x.count)))
const sameEngine = computed(() => nodes.value.length > 0 && nodes.value.every((n) => n.engine === switchTo.value))

function reloadAll() { void status.reload(); void stats.reload() }
function switchEngine() {
  confirmPlan({
    title: t('secips.switch.title', { engine: t(`ips.engine.${switchTo.value}`) }),
    request: (confirm) => api.POST('/system/intrusion-prevention/engine', { body: { confirm, engine: switchTo.value } }),
    onDone: () => { push(t('secips.switch.done')); reloadAll() },
  })
}
const barKey = (s: string) => (te(`secips.jail.${s}`) ? t(`secips.jail.${s}`) : jailName(s, s))
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('secips.overview.what')" :next="t('secips.overview.next')" />

    <Card :title="t('secips.overview.engine_title')">
      <LoadState :loading="status.loading.value" :error="status.error.value" @retry="status.reload">
        <p v-if="!nodes.length" class="muted">{{ t('secips.overview.no_nodes') }}</p>
        <ul v-else class="nodes">
          <li v-for="n in nodes" :key="n.nodeId" class="node">
            <div class="row">
              <strong>{{ n.nodeName || n.nodeId }}</strong>
              <Badge tone="info" :icon="ShieldBan">{{ t(`ips.engine.${n.engine}`) }}</Badge>
              <span v-if="n.version" class="muted small">{{ t('secips.overview.version', { version: n.version }) }}</span>
              <StatusBadge kind="ips" :value="n.healthy ? 'healthy' : 'unhealthy'" />
            </div>
            <dl class="facts">
              <div><dt>{{ t('secips.overview.active_bans') }}</dt><dd>{{ n.activeDecisions ?? 0 }}</dd></div>
              <div>
                <dt>{{ t('secips.overview.bouncers') }}</dt>
                <dd>
                  <template v-if="n.bouncers?.length"><Badge v-for="b in n.bouncers" :key="b" tone="neutral" :icon="Radio">{{ t(`secips.bouncer.${b}`) }}</Badge></template>
                  <template v-else>–</template>
                </dd>
              </div>
              <div v-if="n.engine === 'crowdsec'"><dt>{{ t('secips.overview.community_sync') }}</dt><dd>{{ formatDate(n.lastCommunitySyncAt) }}</dd></div>
              <div v-if="n.engine === 'crowdsec'"><dt>{{ t('secips.overview.console') }}</dt><dd>{{ n.consoleEnrolled ? t('secips.yes') : t('secips.no') }}</dd></div>
            </dl>
            <DiagnosisCard v-if="n.diagnosis" :diagnosis="n.diagnosis" compact @done="reloadAll" />
          </li>
        </ul>
        <HelpDisclosure :text="t('secips.overview.engine_help')" />
      </LoadState>
    </Card>

    <div class="rangebar">
      <SelectField v-model="range" :label="t('secips.range.label')" :options="rangeOptions" :hint="t('secips.range.hint')" @update:model-value="stats.reload" />
    </div>
    <LoadState :loading="stats.loading.value" :error="stats.error.value" @retry="stats.reload">
      <div v-if="stats.data.value" class="tiles">
        <StatTile :label="t('secips.overview.active_bans_total')" :value="formatCount(stats.data.value.activeBans)" :icon="Ban" :note="t('secips.overview.active_note')" />
        <StatTile :label="t('secips.overview.blocked')" :value="formatCount(stats.data.value.blockedConnections ?? 0)" :icon="ShieldBan" :note="t('secips.overview.blocked_note')" />
        <StatTile v-for="o in origins" :key="o" :label="t('secips.overview.new_from', { origin: t(`ips.origin.${o}`) })" :value="formatCount(stats.data.value.newBans?.[o] ?? 0)" :note="t(`secips.origin_help.${o}`)" />
      </div>
    </LoadState>

    <Card :title="t('secips.overview.chart_title')">
      <SecChart :labels="labels" :series="series" :caption="t('secips.overview.chart_caption', { range: t(`secips.range.${range}`) })" :empty="t('secips.overview.chart_empty')" />
    </Card>

    <Card :title="t('secips.overview.top_title')">
      <p v-if="!top.length" class="muted">{{ t('secips.overview.top_empty') }}</p>
      <ol v-else class="top">
        <li v-for="s in top" :key="s.scenario">
          <span class="nm">{{ barKey(s.scenario) }}</span>
          <span class="bar" aria-hidden="true"><span :style="{ width: `${(s.count / topMax) * 100}%` }" /></span>
          <span class="cnt">{{ s.count }}</span>
        </li>
      </ol>
    </Card>

    <Card :title="t('secips.switch.card_title')">
      <p>{{ t('secips.switch.intro') }}</p>
      <ul class="expl">
        <li><strong>{{ t('secips.switch.stays_title') }}</strong> {{ t('secips.switch.stays') }}</li>
        <li><strong>{{ t('secips.switch.lost_title') }}</strong> {{ t(`secips.switch.lost_${currentEngine}`) }}</li>
        <li><strong>{{ t('secips.switch.gap_title') }}</strong> {{ t('secips.switch.gap') }}</li>
      </ul>
      <div class="switchrow">
        <SelectField v-model="target" :label="t('secips.switch.target')" :options="engineOptions" :hint="t('secips.switch.target_hint')" :help="t('ips.engine.help')" :empty="t(`ips.engine.${switchTo}`)" />
        <Button variant="primary" :icon="ArrowLeftRight" :disabled="sameEngine || !nodes.length" @click="switchEngine">{{ t('secips.switch.button') }}</Button>
      </div>
    </Card>
  </div>
</template>

<style scoped>
.nodes { list-style: none; padding: 0; margin: 0 0 var(--sp-3); display: grid; gap: var(--sp-4); }
.node { display: grid; gap: var(--sp-3); }
.row { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.facts { display: flex; flex-wrap: wrap; gap: var(--sp-5); margin: 0; }
.facts dt { font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-3); }
.facts dd { margin: 0; display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: var(--sp-4); }
.rangebar { max-width: 16rem; }
.top { list-style: none; padding: 0; margin: 0; display: grid; gap: var(--sp-2); }
.top li { display: grid; grid-template-columns: minmax(8rem, 14rem) 1fr 3rem; gap: var(--sp-3); align-items: center; }
.bar { height: 0.6rem; background: var(--surface-2); border-radius: 99px; overflow: hidden; }
.bar span { display: block; height: 100%; background: var(--series-1); border-radius: 99px; }
.cnt { text-align: right; font-variant-numeric: tabular-nums; }
.expl { padding-left: var(--sp-5); display: grid; gap: var(--sp-2); }
.switchrow { display: flex; gap: var(--sp-4); align-items: flex-end; flex-wrap: wrap; }
.small { font-size: var(--fs-sm); }
@media (max-width: 600px) { .top li { grid-template-columns: 1fr 3rem; } .top .bar { grid-column: 1 / -1; } }
</style>
