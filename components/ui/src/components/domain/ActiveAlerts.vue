<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, XCircle, Info, Check, ChevronRight, ShieldCheck, RefreshCw } from 'lucide-vue-next'
import { useNotifications } from '@/composables/useNotifications'
import { usePolling } from '@/composables/usePolling'
import { useToasts } from '@/composables/useToasts'
import { errorMessage } from '@/composables/useApi'
import { eventText, formatDate, safeLink } from '@/utils/format'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import type { Notification } from '@/api/types'

/**
 * "Aktive Meldungen": operator notifications, critical first, filter chips, acknowledge = mark read. Refreshes every 15 s
 * (SSE later). The monitoring incident endpoints (`/alert-rules`, incidents) feed the same list once the backend answers them.
 */
const { t, locale } = useI18n()
const { items, refresh, markRead } = useNotifications()
const { push } = useToasts()
const failed = ref(false)
const filter = ref<'all' | 'critical' | 'monitoring' | 'security' | 'updates'>('all')
async function reload() { try { await refresh(); failed.value = false } catch { failed.value = true } }
usePolling(async () => {
  if (typeof document !== 'undefined' && document.visibilityState === 'hidden') return
  await reload()
}, 15_000)

const icon = { critical: XCircle, warning: AlertTriangle, info: Info } as const
const tone = { critical: 'danger', warning: 'warn', info: 'info' } as const
const rank = { critical: 0, warning: 1, info: 2 }

function topic(n: Notification): 'monitoring' | 'security' | 'updates' {
  const k = n.key.toLowerCase()
  if (/secur|finding|quarantine|rule|mfa|login/.test(k)) return 'security'
  if (/update|upgrade|version|release/.test(k)) return 'updates'
  return 'monitoring'
}
const open = computed(() => items.value.filter((n) => !n.readAt).sort((a, b) => rank[a.severity] - rank[b.severity] || b.createdAt.localeCompare(a.createdAt)))
const shown = computed(() => open.value.filter((n) => filter.value === 'all' || (filter.value === 'critical' ? n.severity === 'critical' : topic(n) === filter.value)))
const chips = computed(() => (['all', 'critical', 'monitoring', 'security', 'updates'] as const).map((id) => ({
  id, count: id === 'all' ? open.value.length : id === 'critical' ? open.value.filter((n) => n.severity === 'critical').length : open.value.filter((n) => topic(n) === id).length,
})))

function ago(iso: string): string {
  const s = Math.round((Date.parse(iso) - Date.now()) / 1000)
  const rtf = new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' })
  const abs = Math.abs(s)
  if (abs < 60) return rtf.format(s, 'second')
  if (abs < 3600) return rtf.format(Math.round(s / 60), 'minute')
  if (abs < 86400) return rtf.format(Math.round(s / 3600), 'hour')
  return rtf.format(Math.round(s / 86400), 'day')
}
async function ack(n: Notification) {
  try { await markRead(n.id) } catch (e) { push(errorMessage(e), 'danger') }
}
</script>

<template>
  <section class="alerts" :aria-label="t('mon.title')">
    <header class="head">
      <h2>{{ t('mon.title') }}</h2>
      <Badge v-if="open.length" :tone="open.some((n) => n.severity === 'critical') ? 'danger' : 'warn'">{{ open.length }}</Badge>
    </header>
    <div class="chips" role="group" :aria-label="t('mon.filters')">
      <button v-for="c in chips" :key="c.id" type="button" class="chip" :aria-pressed="filter === c.id" @click="filter = c.id">
        {{ t(`mon.filter.${c.id}`) }}<span v-if="c.count" class="n mono">{{ c.count }}</span>
      </button>
    </div>
    <div v-if="failed && !items.length" class="loaderr" role="alert">
      <p class="err">{{ t('mon.error') }}</p>
      <Button size="s" :icon="RefreshCw" data-test="alerts-retry" @click="reload">{{ t('common.reload') }}</Button>
    </div>
    <div v-else-if="!shown.length" class="calm">
      <ShieldCheck :size="22" aria-hidden="true" />
      <strong>{{ t('mon.calm') }}</strong>
      <span class="small muted">{{ t('mon.calm_hint') }}</span>
    </div>
    <ul v-else class="plain list" aria-live="polite">
      <li v-for="n in shown" :key="n.id" class="item" :class="`s-${n.severity}`">
        <component :is="icon[n.severity]" :size="18" aria-hidden="true" class="ic" />
        <div class="body">
          <p class="text">{{ eventText(n.key, n.params) }}</p>
          <p class="meta small">
            <Badge :tone="tone[n.severity]">{{ t(`mon.sev.${n.severity}`) }}</Badge>
            <time :datetime="n.createdAt" :title="formatDate(n.createdAt, 'long')" class="muted">{{ ago(n.createdAt) }}</time>
            <RouterLink v-if="safeLink(n.link)" :to="safeLink(n.link) as string" class="cause">{{ t('mon.cause') }} <ChevronRight :size="14" aria-hidden="true" /></RouterLink>
          </p>
        </div>
        <Button size="s" :icon="Check" :aria-label="t('mon.ack_label', { text: eventText(n.key, n.params) })" @click="ack(n)">{{ t('mon.ack') }}</Button>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.loaderr { display: flex; align-items: center; gap: var(--sp-3); flex-wrap: wrap; }
.loaderr p { margin: 0; }
.alerts { display: grid; gap: var(--sp-3); align-content: start; padding: var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); box-shadow: var(--hl), var(--shadow-1); min-width: 0; }
.head { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-3); }
.chips { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
.chip { display: inline-flex; align-items: center; gap: var(--sp-2); min-height: 2rem; padding: 0 var(--sp-3); border: 1px solid var(--border); border-radius: 999px; background: transparent; color: var(--text-2); font-size: var(--fs-s); font-weight: 600; cursor: pointer; transition: background var(--ease), border-color var(--ease), color var(--ease); }
.chip:hover { color: var(--text); border-color: var(--border-strong); }
.chip[aria-pressed="true"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
.n { font-size: var(--fs-xs); font-variant-numeric: tabular-nums; }
.list { display: grid; gap: 2px; max-height: 26rem; overflow: auto; }
.item { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: var(--sp-3); align-items: start; padding: var(--sp-3) 0; border-top: 1px solid var(--border); }
.item:first-child { border-top: 0; }
.ic { margin-top: 2px; }
.s-critical .ic { color: var(--danger); } .s-warning .ic { color: var(--warn); } .s-info .ic { color: var(--info); }
.text { margin: 0 0 var(--sp-1); font-weight: 600; overflow-wrap: anywhere; }
.meta { margin: 0; display: flex; flex-wrap: wrap; gap: var(--sp-1) var(--sp-3); align-items: center; }
.cause { display: inline-flex; align-items: center; }
.calm { display: grid; justify-items: center; gap: var(--sp-1); padding: var(--sp-6) var(--sp-3); color: var(--ok); text-align: center; }
@media (max-width: 480px) { .item { grid-template-columns: auto minmax(0, 1fr); } .item > :last-child { grid-column: 2; justify-self: start; } }
</style>
