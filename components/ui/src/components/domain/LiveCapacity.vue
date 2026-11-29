<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { AlertTriangle, XCircle, Server, RefreshCw } from 'lucide-vue-next'
import Button from '@/components/ui/Button.vue'
import { useLiveMetrics, levelOf, type MetricId } from '@/composables/useLiveMetrics'
import Sparkline from '@/components/ui/Sparkline.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'

/**
 * Per server: current CPU / RAM / disk as a large mono value, a single-hue sparkline of the last ~5 minutes and, from 80 %
 * (warning) and 95 % (critical), icon + word + colour. One series per sparkline, so no legend: the row label names it.
 */
const { t } = useI18n()
const { nodes, source, error, loaded, retry } = useLiveMetrics()
const METRICS: MetricId[] = ['cpu', 'memory', 'disk']
</script>

<template>
  <section class="live" :aria-label="t('live.title')">
    <header class="head">
      <h2>{{ t('live.title') }}</h2>
      <span class="mode small"><span class="pulse" aria-hidden="true" /> {{ t(`live.mode.${source}`) }}</span>
    </header>
    <div v-if="error && !nodes.length" class="loaderr" role="alert">
      <p class="err">{{ t('live.error') }}</p>
      <Button size="s" :icon="RefreshCw" data-test="live-retry" @click="retry">{{ t('common.reload') }}</Button>
    </div>
    <EmptyState v-else-if="loaded && !nodes.length" :icon="Server" :title="t('live.empty')" />
    <ul v-else class="plain tiles">
      <li v-for="n in nodes" :key="n.id" class="tile" :class="{ off: !n.online }">
        <div class="top">
          <RouterLink to="/system/nodes" class="entity-link">{{ n.name }}</RouterLink>
          <span class="small muted mono">{{ t('servers.cells_count', { count: n.cells }) }}</span>
          <StatusBadge kind="node" :value="n.online ? 'online' : 'offline'" />
        </div>
        <dl class="rows">
          <div v-for="m in METRICS" :key="m" class="row2" :class="`lv-${levelOf(n.now[m])}`">
            <dt>{{ t(`live.${m}`) }}</dt>
            <dd class="val mono">{{ n.now[m] == null ? '–' : `${n.now[m]} %` }}</dd>
            <dd class="spark">
              <Sparkline v-if="n.history[m].length > 1" :points="n.history[m]" :width="96" :height="28" :label="t('live.trend', { label: t(`live.${m}`), value: n.now[m] ?? 0 })" />
            </dd>
            <dd class="lvl small">
              <template v-if="levelOf(n.now[m]) === 'critical'"><XCircle :size="14" aria-hidden="true" /> {{ t('live.level.critical') }}</template>
              <template v-else-if="levelOf(n.now[m]) === 'warning'"><AlertTriangle :size="14" aria-hidden="true" /> {{ t('live.level.warning') }}</template>
              <template v-else-if="n.now[m] == null"><span class="faint">{{ t('live.none') }}</span></template>
            </dd>
          </div>
        </dl>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.loaderr { display: flex; align-items: center; gap: var(--sp-3); flex-wrap: wrap; }
.loaderr p { margin: 0; }
.live { display: grid; gap: var(--sp-3); min-width: 0; }
.head { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); }
.mode { display: inline-flex; align-items: center; gap: var(--sp-2); color: var(--text-2); font-family: var(--mono-accent); }
.tiles { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fill, minmax(min(100%, 19rem), 1fr)); }
.tile { display: grid; gap: var(--sp-3); padding: var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); box-shadow: var(--hl), var(--shadow-1); min-width: 0; }
.tile.off { opacity: 0.7; }
.top { display: flex; align-items: center; gap: var(--sp-3); }
.top .entity-link { margin-right: auto; }
.rows { margin: 0; display: grid; gap: var(--sp-2); }
.row2 { display: grid; grid-template-columns: 5.5rem 4.5rem 1fr auto; align-items: center; gap: var(--sp-2); }
dt { color: var(--text-2); font-size: var(--fs-s); }
dd { margin: 0; }
.val { font-size: var(--fs-l); font-weight: 650; font-variant-numeric: tabular-nums; text-align: right; }
.spark { justify-self: end; min-width: 0; --series-1: var(--accent); }
.lvl { display: inline-flex; align-items: center; gap: 0.25rem; min-width: 4.75rem; font-weight: 650; }
.lv-warning { --series-1: var(--warn); color: var(--warn); }
.lv-critical { --series-1: var(--danger); color: var(--danger); }
.lv-warning dt, .lv-critical dt { color: var(--text-2); }
@media (max-width: 480px) { .row2 { grid-template-columns: 5.75rem 3.75rem 1fr; } .lvl { min-width: 0; } .lvl { grid-column: 1 / -1; min-height: 0; } .lvl:empty { display: none; } }
</style>
