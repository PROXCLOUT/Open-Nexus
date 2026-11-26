<script setup lang="ts">
import { computed, type Component } from 'vue'
import { useI18n } from 'vue-i18n'
import { Globe, LifeBuoy, PlusCircle, CheckCircle2, AlertTriangle, Clock, ShieldCheck, DatabaseBackup, Package, Sparkles, Link2, Rocket } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { usePolling } from '@/composables/usePolling'
import { allServices } from '@/api/lists'
import { eventText, formatDate, safeLink } from '@/utils/format'
import { diagnosisCause } from '@/utils/diagnosis'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Meter from '@/components/ui/Meter.vue'
import PendingDeletionNote from '@/components/domain/PendingDeletionNote.vue'
import DashboardUtilization from '@/components/domain/DashboardUtilization.vue'
import Button from '@/components/ui/Button.vue'
import StateCard from './StateCard.vue'
import HostingMap, { type MapNode } from './HostingMap.vue'
import FriendlyEmpty from './FriendlyEmpty.vue'
import type { Domain, S } from '@/api/types'

/** Customer home: a greeting, one honest sentence, state cards in plain words (one action each), quick actions and simple meters. */
const { t } = useI18n()
const { me } = useAuth()

const overview = useLoad(() => unwrap(api.GET('/overview')))
const services = useLoad(() => allServices().catch(() => []))
const domains = useLoad(() => unwrap(api.GET('/domains', { params: { query: { perPage: 50 } } })).then((r) => r.items).catch((): Domain[] => []))
const first = computed(() => overview.data.value?.subscriptions?.[0])
const sub = useLoad(async () => (first.value ? unwrap(api.GET('/subscriptions/{subscriptionId}', { params: { path: { subscriptionId: first.value.id } } })) : null))
usePolling(async () => { await Promise.all([overview.reload(), services.reload(), domains.reload()]) }, 30_000)

interface Card { id: string; tone: 'ok' | 'warn' | 'danger' | 'info'; icon: Component; title: string; text?: string; action?: { label: string; to?: string; href?: string } }

const cards = computed<Card[]>(() => {
  const o = overview.data.value
  if (!o) return []
  const list: Card[] = []
  for (const a of o.alerts) {
    const to = safeLink(a.link)
    list.push({ id: `a-${a.key}`, tone: a.severity === 'critical' ? 'danger' : 'warn', icon: AlertTriangle, title: eventText(a.key, a.params), action: to ? { label: t('cust.card.look'), to } : { label: t('cust.card.help'), to: '/help' } })
  }
  for (const s of services.data.value ?? []) {
    const href = s.url && /^https?:\/\//.test(s.url) ? s.url : undefined
    if (s.status === 'online') list.push({ id: s.id, tone: 'ok', icon: s.kind === 'website' ? Globe : CheckCircle2, title: t('cust.state.service_online', { name: s.name }), action: href ? { label: t('cust.card.open_site'), href } : { label: t('cust.card.look'), to: `/services/${s.id}` } })
    else if (s.status === 'error') list.push({ id: s.id, tone: 'danger', icon: AlertTriangle, title: t('cust.state.service_error', { name: s.name }), text: s.diagnosis ? diagnosisCause(s.diagnosis, true) : t('cust.state.service_error_hint'), action: s.diagnosis ? { label: t('diag.what_now'), to: `/services/${s.id}` } : { label: t('cust.card.help'), to: '/help' } })
    else if (s.status === 'stopped') list.push({ id: s.id, tone: 'warn', icon: Clock, title: t('cust.state.service_stopped', { name: s.name }), action: { label: t('cust.card.look'), to: `/services/${s.id}` } })
    else list.push({ id: s.id, tone: 'info', icon: Rocket, title: t('cust.state.service_preparing', { name: s.name }), text: t('cust.state.service_preparing_hint') })
  }
  for (const d of domains.data.value ?? []) {
    if (d.verification.status === 'verified') continue
    list.push({
      id: d.id, tone: d.verification.status === 'failed' ? 'danger' : 'warn', icon: Link2,
      title: t(d.verification.status === 'failed' ? 'cust.state.domain_failed' : 'cust.state.domain_waiting', { name: d.hostname }),
      text: t('cust.state.domain_waiting_hint'), action: { label: t('cust.card.show_steps'), to: `/domains?connect=${d.id}` },
    })
  }
  const s = first.value
  if (s) {
    if (s.lastRestoreTestAt) list.push({ id: 'backup', tone: 'ok', icon: ShieldCheck, title: t('cust.state.backup_ok', { date: formatDate(s.lastRestoreTestAt, 'short') }), action: { label: t('cust.card.look'), to: '/backups' } })
    else if (s.lastBackupAt) list.push({ id: 'backup', tone: 'info', icon: DatabaseBackup, title: t('cust.state.backup_unchecked', { date: formatDate(s.lastBackupAt, 'short') }), text: t('cust.state.backup_unchecked_hint'), action: { label: t('cust.card.look'), to: '/backups' } })
    else list.push({ id: 'backup', tone: 'warn', icon: DatabaseBackup, title: t('cust.state.backup_none'), action: { label: t('cust.card.look'), to: '/backups' } })
  }
  const rank = { danger: 0, warn: 1, info: 2, ok: 3 }
  return list.sort((a, b) => rank[a.tone] - rank[b.tone])
})
const mapNodes = computed<MapNode[]>(() => {
  const sv = services.data.value ?? []
  const dm = domains.data.value ?? []
  const b = first.value
  const site = !sv.length ? ['info', 'cust.map.site_none'] : sv.some((x) => x.status === 'error') ? ['danger', 'cust.map.site_error'] : sv.some((x) => x.status === 'stopped') ? ['warn', 'cust.map.site_stopped'] : sv.some((x) => x.status !== 'online') ? ['info', 'cust.map.site_preparing'] : ['ok', 'cust.map.site_ok']
  const dom = !dm.length ? ['info', 'cust.map.domain_none'] : dm.some((x) => x.verification.status === 'failed') ? ['danger', 'cust.map.domain_failed'] : dm.some((x) => x.verification.status === 'pending') ? ['warn', 'cust.map.domain_waiting'] : ['ok', 'cust.map.domain_ok']
  const bak = b?.lastRestoreTestAt ? ['ok', 'cust.map.backup_ok'] : b?.lastBackupAt ? ['info', 'cust.map.backup_unchecked'] : ['warn', 'cust.map.backup_none']
  return [
    { id: 'site', icon: Globe, title: t('cust.map.site'), tone: site[0] as MapNode['tone'], text: t(site[1]), to: '/services' },
    { id: 'domain', icon: Link2, title: t('cust.map.domain'), tone: dom[0] as MapNode['tone'], text: t(dom[1]), to: '/domains' },
    { id: 'backup', icon: DatabaseBackup, title: t('cust.map.backup'), tone: bak[0] as MapNode['tone'], text: t(bak[1]), to: '/backups' },
    { id: 'shield', icon: ShieldCheck, title: t('cust.map.shield'), tone: 'ok', text: t('cust.map.shield_ok'), to: '/subscriptions' },
  ]
})
const attention = computed(() => cards.value.filter((c) => c.tone === 'warn' || c.tone === 'danger').length)

const hour = new Date().getHours()
const greeting = computed(() => t(hour < 11 ? 'cust.hello.morning' : hour < 18 ? 'cust.hello.day' : 'cust.hello.evening', { name: me.value?.name ?? '' }))

const quick = computed(() => [
  { id: 'site', icon: PlusCircle, label: t('cust.quick.site'), hint: t('cust.quick.site_hint'), to: '/services/new' },
  { id: 'domain', icon: Link2, label: t('cust.quick.domain'), hint: t('cust.quick.domain_hint'), to: '/domains?new=1' },
  { id: 'help', icon: LifeBuoy, label: t('cust.quick.help'), hint: t('cust.quick.help_hint'), to: '/help' },
])

const percent = (v: number, max: number) => Math.round((v / max) * 100)
const meters = computed(() => {
  const u = sub.data.value
  if (!u) return []
  const rows = [
    { id: 'disk', label: t('cust.meter.disk'), value: u.usage.diskGB ?? 0, max: u.limits.diskGB, text: t('cust.meter.of_gb', { used: u.usage.diskGB ?? 0, max: u.limits.diskGB }) },
    { id: 'sites', label: t('cust.meter.sites'), value: u.usage.services ?? 0, max: u.limits.maxServices, text: t('cust.meter.of', { used: u.usage.services ?? 0, max: u.limits.maxServices }) },
    { id: 'domains', label: t('cust.meter.domains'), value: u.usage.domains ?? 0, max: u.limits.maxDomains, text: t('cust.meter.of', { used: u.usage.domains ?? 0, max: u.limits.maxDomains }) },
  ]
  const ai: S['Overview']['ai'] = overview.data.value?.ai
  if (ai?.monthlyTokenQuota) {
    const used = (ai.tokensIn ?? 0) + (ai.tokensOut ?? 0)
    rows.push({ id: 'ai', label: t('cust.meter.ai'), value: used, max: ai.monthlyTokenQuota, text: t('cust.meter.percent', { percent: percent(used, ai.monthlyTokenQuota) }) })
  }
  return rows.filter((r) => r.max)
})
</script>

<template>
  <div class="home">
    <header class="hero">
      <h1>{{ greeting }}</h1>
      <p v-if="overview.data.value" class="lead" :class="{ warn: attention }" role="status">
        <component :is="attention ? AlertTriangle : CheckCircle2" :size="22" aria-hidden="true" />
        {{ attention ? t(attention === 1 ? 'cust.status.attention_one' : 'cust.status.attention_many', { count: attention }) : t('cust.status.all_good') }}
      </p>
    </header>

    <LoadState :loading="overview.loading.value" :error="overview.error.value" :ready="!!overview.data.value && !!services.data.value && !!domains.data.value" :lines="6" @retry="overview.reload()">
      <FriendlyEmpty v-if="!overview.data.value?.subscriptions?.length" :icon="Package" :title="t('cust.empty.title')" :text="t('cust.empty.text')">
        <Button variant="primary" :icon="LifeBuoy" to="/help">{{ t('cust.empty.action') }}</Button>
      </FriendlyEmpty>
      <template v-else>
        <section :aria-label="t('cust.section.map')">
          <h2 class="sec">{{ t('cust.section.map') }}</h2>
          <HostingMap :nodes="mapNodes" />
        </section>

        <section class="cards" :aria-label="t('cust.section.states')">
          <StateCard v-for="c in cards" :key="c.id" :tone="c.tone" :icon="c.icon" :title="c.title" :text="c.text">
            <Button v-if="c.action" :variant="c.tone === 'ok' || c.tone === 'info' ? 'secondary' : 'primary'" :to="c.action.to" :href="c.action.href">{{ c.action.label }}</Button>
          </StateCard>
        </section>

        <section :aria-label="t('cust.section.quick')">
          <h2 class="sec">{{ t('cust.section.quick') }}</h2>
          <ul class="plain quick">
            <li v-for="q in quick" :key="q.id">
              <RouterLink :to="q.to" class="tile">
                <component :is="q.icon" :size="26" aria-hidden="true" />
                <span><strong>{{ q.label }}</strong><small>{{ q.hint }}</small></span>
              </RouterLink>
            </li>
          </ul>
        </section>

        <DashboardUtilization />
        <Card v-if="meters.length" :title="t('cust.section.space')">
          <ul class="plain meters">
            <li v-for="m in meters" :key="m.id"><Meter :label="m.label" :value="m.value" :max="m.max" :text="m.text" /></li>
          </ul>
          <PendingDeletionNote :usage="sub.data.value?.usage" />
          <p v-if="overview.data.value?.ai" class="note"><Sparkles :size="14" aria-hidden="true" /> {{ t('cust.meter.ai_hint') }}</p>
        </Card>
      </template>
    </LoadState>
  </div>
</template>

<style scoped>
.home { display: grid; gap: var(--sp-5); max-width: 62rem; }
.hero { padding: var(--sp-5) var(--sp-6); border-radius: var(--radius-l); background: linear-gradient(135deg, var(--accent-soft), color-mix(in srgb, var(--accent-soft) 40%, var(--surface))); border: 1px solid var(--border); }
.hero h1 { font-size: clamp(1.5rem, 4.5vw, 2rem); line-height: 1.2; }
.lead { display: flex; align-items: center; gap: var(--sp-2); margin: var(--sp-2) 0 0; font-size: var(--fs-l); font-weight: 600; color: var(--ok); }
.lead.warn { color: var(--warn); }
@media (max-width: 480px) { .hero { padding: var(--sp-4); } }
.cards { display: grid; gap: var(--sp-3); }
@media (min-width: 900px) { .cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.sec { font-size: var(--fs-l); margin-bottom: var(--sp-3); }
.quick { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr)); }
.tile { display: flex; align-items: center; gap: var(--sp-3); min-height: 4.5rem; padding: var(--sp-3) var(--sp-4); border-radius: var(--radius-l); border: 1px solid var(--border-strong); background: var(--surface); color: var(--text); text-decoration: none; }
.tile svg { color: var(--accent); flex: none; }
.tile span { display: grid; }
.tile small { color: var(--text-2); font-size: var(--fs-s); }
.tile:hover { background: var(--accent-soft); border-color: var(--accent); }
.meters { display: grid; gap: var(--sp-4); }
.note { display: flex; gap: var(--sp-1); align-items: center; margin: var(--sp-4) 0 0; color: var(--text-2); font-size: var(--fs-s); }
</style>
