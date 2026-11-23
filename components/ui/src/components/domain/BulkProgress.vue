<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, XCircle, Loader2, Clock, MinusCircle, Ban, Lightbulb } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import EvidenceList from './EvidenceList.vue'
import type { BulkOperation } from '@/composables/useBulk'

/** Parent job of a bulk action: totals, per-item result, cause and next step of failed items (N13). Announced via aria-live. */
const props = defineProps<{ operation: BulkOperation }>()
const { t, te } = useI18n()
const { simple } = useAuth()

const totals = computed(() => props.operation.totals)
const done = computed(() => totals.value.succeeded + totals.value.failed + totals.value.skipped + totals.value.canceled)
const pct = computed(() => (totals.value.total ? Math.round((done.value / totals.value.total) * 100) : 0))

const TONES: Record<string, Tone> = { queued: 'neutral', running: 'info', succeeded: 'ok', failed: 'danger', skipped: 'neutral', canceled: 'warn' }
const ICONS = { queued: Clock, running: Loader2, succeeded: CheckCircle2, failed: XCircle, skipped: MinusCircle, canceled: Ban } as const

const errText = (e: { code?: string; params?: Record<string, unknown> }) => (e.code && te(e.code) ? t(e.code, e.params ?? {}) : t("bulk.reason_unknown", { code: e.code ?? "" }))
const cause = (key: string, params?: Record<string, unknown>) => {
  const k = simple.value && te(`${key}.simple`) ? `${key}.simple` : key
  return te(k) ? t(k, params ?? {}) : key
}
</script>

<template>
  <div class="prog">
    <div role="status" aria-live="polite" class="sum">
      <strong>{{ t('bulk.progress.summary', { done, total: totals.total }) }}</strong>
      <span class="muted">{{ t(`bulk.status.${operation.status}`) }}</span>
    </div>
    <div class="bar" role="progressbar" :aria-valuenow="pct" aria-valuemin="0" aria-valuemax="100" :aria-label="t('bulk.progress.title')"><span :style="{ width: `${pct}%` }" /></div>
    <ul class="tot plain">
      <li v-for="k in ['succeeded', 'failed', 'skipped', 'canceled', 'running', 'queued'] as const" :key="k" :class="{ zero: !totals[k] }">
        <Badge :tone="TONES[k]" :icon="ICONS[k]">{{ t(`bulk.item.${k}`) }}: {{ totals[k] }}</Badge>
      </li>
    </ul>
    <ul v-if="operation.items?.length" class="items plain" :aria-label="t('bulk.progress.items')">
      <li v-for="it in operation.items" :key="it.id" :class="`st-${it.status}`">
        <div class="head">
          <Badge :tone="TONES[it.status]" :icon="ICONS[it.status]">{{ t(`bulk.item.${it.status}`) }}</Badge>
          <strong class="nm">{{ it.name }}</strong>
        </div>
        <p v-if="it.error" class="err small" role="alert">{{ errText(it.error) }}</p>
        <section v-if="it.diagnosis" class="diag" :aria-label="t('bulk.diagnosis.title')">
          <p><strong>{{ t('bulk.diagnosis.cause') }}</strong> {{ cause(it.diagnosis.causeKey, it.diagnosis.params) }}</p>
          <EvidenceList v-if="!simple && it.diagnosis.evidence.length" :items="it.diagnosis.evidence" :label="t('bulk.diagnosis.evidence')" />
          <p class="next"><Lightbulb :size="14" aria-hidden="true" /> <strong>{{ t('bulk.diagnosis.next') }}</strong> {{ cause(it.diagnosis.nextStep.key) }}</p>
        </section>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.prog { display: grid; gap: var(--sp-3); }
.sum { display: flex; justify-content: space-between; gap: var(--sp-3); flex-wrap: wrap; }
.bar { height: 0.6rem; border-radius: 999px; background: var(--viz-track, var(--surface-3)); overflow: hidden; }
.bar span { display: block; height: 100%; background: var(--accent-fill); transition: width 0.3s; }
.tot { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.tot .zero { opacity: 0.55; }
.items { display: grid; gap: var(--sp-2); max-height: 22rem; overflow: auto; }
.items li { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-2) var(--sp-3); display: grid; gap: var(--sp-1); }
.items li.st-failed { border-color: color-mix(in srgb, var(--danger) 45%, var(--border)); }
.head { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; min-width: 0; }
.nm { overflow-wrap: anywhere; }
.err { margin: 0; }
.diag { background: var(--surface-2); border-radius: var(--radius); padding: var(--sp-2) var(--sp-3); display: grid; gap: var(--sp-1); font-size: var(--fs-s); }
.diag p { margin: 0; }
.next { display: flex; gap: var(--sp-1); align-items: flex-start; }
@media (prefers-reduced-motion: reduce) { .bar span { transition: none; } }
</style>
