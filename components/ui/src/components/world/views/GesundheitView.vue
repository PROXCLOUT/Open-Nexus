<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CircleAlert, CircleCheck, CircleHelp, ShieldCheck, TriangleAlert } from 'lucide-vue-next'
import { useWorld } from '@/composables/useWorld'
import DataState from '../DataState.vue'

/** Health: monitors/uptime, certificates by expiry, backups (last success, restore tests) and node health. Status = icon + text. */
const w = useWorld()
const { t, locale } = useI18n()
const h = computed(() => w.health.data.value)
const days = (iso: string | null) => (iso ? Math.floor((Date.parse(iso) - Date.now()) / 86_400_000) : null)
const ago = (iso: string) => {
  const d = (Date.now() - Date.parse(iso)) / 3_600_000
  return d < 1 ? t('cc.health.minutes_ago', { n: Math.max(1, Math.round(d * 60)) }) : d < 48 ? t('cc.health.hours_ago', { n: Math.round(d) }) : t('cc.health.days_ago', { n: Math.round(d / 24) })
}
const monitors = computed(() => [...(h.value?.monitors ?? [])].sort((a, b) => rank(a.status) - rank(b.status)))
const rank = (s: string) => (s === 'down' ? 0 : s === 'degraded' ? 1 : s === 'unknown' ? 2 : 3)
const certs = computed(() => (h.value?.certs ?? []).filter((c) => c.notAfter).map((c) => ({ ...c, d: days(c.notAfter)! })).sort((a, b) => a.d - b.d).slice(0, 10))
const mTone = (s: string) => (s === 'down' ? 'critical' : s === 'degraded' ? 'warning' : s === 'up' ? 'ok' : 'unknown')
const cTone = (d: number) => (d < 7 ? 'critical' : d < 21 ? 'warning' : 'ok')
const icon = (tone: string) => (tone === 'critical' ? CircleAlert : tone === 'warning' ? TriangleAlert : tone === 'ok' ? CircleCheck : CircleHelp)
const upCount = computed(() => monitors.value.filter((m) => m.status === 'up').length)
const pct = (n: number | null) => (n == null ? '–' : `${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 2 }).format(n)} %`)
const backupTone = (b: NonNullable<typeof h.value>['backups'][number]) => (b.status === 'failed' || b.restoreTestResult === 'failed' ? 'critical' : b.restoreTestResult === null ? 'warning' : 'ok')
</script>

<template>
  <div class="cc-page">
    <DataState :source="w.health.source.value" @retry="w.health.reload()">
      <div class="cc-grid">
        <section class="cc-panel" :aria-label="t('cc.health.monitors')">
          <h2>{{ t('cc.health.monitors') }} <span class="cc-mono sum">{{ upCount }}/{{ monitors.length }} {{ t('cc.health.up') }}</span></h2>
          <p v-if="!monitors.length" class="cc-muted">{{ t('cc.empty') }}</p>
          <div v-for="m in monitors" :key="m.id" class="cc-row">
            <span class="cc-status" :class="mTone(m.status)"><component :is="icon(mTone(m.status))" :size="14" aria-hidden="true" />{{ m.name }}<small class="cc-muted">{{ t(`cc.health.mon.${m.status}`) }}</small></span>
            <span class="cc-mono">{{ pct(m.uptime24h) }}</span>
          </div>
        </section>

        <section class="cc-panel" :aria-label="t('cc.health.certs')">
          <h2>{{ t('cc.health.certs') }}</h2>
          <p v-if="!certs.length" class="cc-muted">{{ t('cc.empty') }}</p>
          <div v-for="c in certs" :key="c.id" class="cc-row">
            <span class="cc-status" :class="cTone(c.d)"><component :is="icon(cTone(c.d))" :size="14" aria-hidden="true" />{{ c.host }}</span>
            <span class="cc-mono">{{ t('cc.health.in_days', { n: c.d }) }}</span>
          </div>
        </section>

        <section class="cc-panel" :aria-label="t('cc.health.backups')">
          <h2><ShieldCheck :size="14" aria-hidden="true" />{{ t('cc.health.backups') }}</h2>
          <p v-if="!(h?.backups ?? []).length" class="cc-muted">{{ t('cc.empty') }}</p>
          <div v-for="b in h?.backups ?? []" :key="b.id" class="bk">
            <span class="cc-status" :class="backupTone(b)"><component :is="icon(backupTone(b))" :size="14" aria-hidden="true" />{{ b.label }}</span>
            <span class="cc-muted small">{{ t('cc.health.last_backup', { ago: ago(b.createdAt) }) }} · {{ t(`cc.health.restore.${b.restoreTestResult ?? 'none'}`) }}</span>
          </div>
        </section>

        <section class="cc-panel" :aria-label="t('cc.health.nodes')">
          <h2>{{ t('cc.health.nodes') }}</h2>
          <div v-for="n in h?.nodes ?? []" :key="n.id" class="cc-row">
            <button type="button" class="cc-link" @click="w.select({ type: 'server', id: n.id })"><span class="cc-status" :class="n.status !== 'online' ? 'critical' : n.healthy === false ? 'warning' : 'ok'"><component :is="icon(n.status !== 'online' ? 'critical' : n.healthy === false ? 'warning' : 'ok')" :size="14" aria-hidden="true" />{{ n.name }}</span></button>
            <span class="cc-muted small">{{ n.status !== 'online' ? t('cc.health.node.offline') : n.healthy === false ? t('cc.health.node.degraded') : t('cc.health.node.ok') }}<template v-if="n.uptimeSeconds"> · {{ t('cc.health.uptime_days', { n: Math.floor(n.uptimeSeconds / 86400) }) }}</template></span>
          </div>
        </section>
      </div>
    </DataState>
  </div>
</template>

<style scoped>
.sum { margin-left: auto; text-transform: none; letter-spacing: 0; }
.bk { display: grid; gap: 2px; padding: var(--sp-2) 0; border-bottom: 1px solid var(--border); font-size: var(--fs-s); }
.bk:last-child { border-bottom: 0; }
.small { font-size: var(--fs-xs); }
small { font-size: var(--fs-xs); margin-left: 6px; }
</style>
