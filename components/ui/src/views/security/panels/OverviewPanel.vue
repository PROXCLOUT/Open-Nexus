<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Siren, ShieldOff } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import SecurityStatus from '@/components/domain/SecurityStatus.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import { effectiveState, layerState, tx } from '../util'

/** Status per layer. Green only with a fresh, evidenced check; everything else reads "nicht geprüft" or its real state. */
const { t } = useI18n()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/security/overview')))
usePolling(reload, 60_000)
const layers = computed(() => (data.value?.layers ?? []).map((l) => ({ ...l, state: layerState(l, data.value?.freshnessMinutes ?? 120), checks: l.checks.map((c) => ({ ...c, state: effectiveState(c, data.value?.freshnessMinutes ?? 120) })) })))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="6" @retry="reload">
    <div v-if="data" class="stack">
      <div v-if="data.activeQuarantines > 0" class="alert" role="alert">
        <Siren :size="18" aria-hidden="true" />
        <span>{{ t('security.overview.quarantines', { count: data.activeQuarantines }) }}</span>
        <Button size="s" to="/security?tab=quarantines">{{ t('security.overview.open_quarantines') }}</Button>
      </div>
      <p class="muted small">
        {{ t('security.overview.fresh', { when: formatDate(data.generatedAt), minutes: data.freshnessMinutes }) }}
        <Badge v-if="data.exceptions" tone="info" :icon="ShieldOff">{{ t('security.overview.exceptions', { count: data.exceptions }) }}</Badge>
      </p>
      <div class="grid">
        <Card v-for="l in layers" :key="l.layer" :title="t(`security.layer.${l.layer}`)">
          <template #actions><SecurityStatus :state="l.state" /></template>
          <p class="muted small">{{ t(`security.layer.${l.layer}_hint`) }}</p>
          <p class="small">
            <template v-if="l.checkedAt">{{ t('security.overview.checked', { when: formatDate(l.checkedAt) }) }}</template>
            <template v-else>{{ t('security.overview.never_checked') }}</template>
            · {{ t('security.overview.findings', { critical: l.openFindings.critical, warning: l.openFindings.warning, info: l.openFindings.info }) }}
          </p>
          <ul class="plain checks">
            <li v-for="c in l.checks" :key="c.ruleId">
              <div class="top">
                <strong>{{ tx(c.titleKey, {}, false, c.ruleId) }}</strong>
                <SecurityStatus :state="c.state" />
              </div>
              <p v-if="c.evidence" class="ev small"><code>{{ c.evidence.text }}</code> <span class="faint">{{ c.evidence.source }}</span></p>
              <p v-else class="small muted">{{ t('security.overview.no_evidence') }}</p>
              <p class="small faint">
                {{ t('security.overview.mode', { mode: t(`security.mode.${c.mode}`) }) }} ·
                <template v-if="c.checkedAt">{{ formatDate(c.checkedAt) }}</template><template v-else>{{ t('security.overview.never_checked') }}</template>
                <template v-if="c.findingId"> · <RouterLink :to="`/security/findings/${c.findingId}`">{{ t('security.overview.to_finding') }}</RouterLink></template>
              </p>
            </li>
          </ul>
        </Card>
      </div>
    </div>
  </LoadState>
</template>

<style scoped>
.grid { display: grid; gap: var(--sp-4); grid-template-columns: repeat(auto-fit, minmax(min(100%, 22rem), 1fr)); align-items: start; }
.alert { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--danger); border-radius: var(--radius); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); color: var(--danger); font-weight: 600; }
.checks { display: grid; gap: var(--sp-3); margin-top: var(--sp-3); }
.checks li { padding-top: var(--sp-3); border-top: 1px solid var(--border); display: grid; gap: var(--sp-1); }
.top { display: flex; justify-content: space-between; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.ev { margin: 0; overflow-wrap: anywhere; }
p { margin: 0; }
</style>
