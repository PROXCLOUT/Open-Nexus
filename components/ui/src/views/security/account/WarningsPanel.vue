<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { ShieldCheck } from 'lucide-vue-next'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import SecuritySeverity from '@/components/domain/SecuritySeverity.vue'
import Card from '@/components/ui/Card.vue'
import { tx } from '../util'

/** Open warnings for the customer's own areas, in plain language (`.simple` texts, no internal evidence). */
const { t } = useI18n()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/security/findings', { params: { query: query({ status: 'open', perPage: 20, sort: '-severity' }) } })).then((r) => r.items))
</script>

<template>
  <Card :title="t('accountsec.warnings.title')">
    <p class="muted">{{ t('accountsec.warnings.intro.simple') }}</p>
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="2" @retry="reload">
      <p v-if="data && !data.length" class="ok"><ShieldCheck :size="18" aria-hidden="true" /> {{ t('accountsec.warnings.none.simple') }}</p>
      <ul v-else-if="data" class="plain list">
        <li v-for="f in data" :key="f.id">
          <SecuritySeverity :severity="f.severity" />
          <div class="grow">
            <RouterLink :to="`/security/findings/${f.id}`"><strong>{{ tx(f.titleKey, f.params ?? {}, true, f.titleKey) }}</strong></RouterLink>
            <div class="small muted">{{ tx(f.whatHappened.key, f.whatHappened.params ?? {}, true, '') }} · {{ formatDate(f.lastSeenAt, 'short') }}</div>
          </div>
        </li>
      </ul>
    </LoadState>
  </Card>
</template>

<style scoped>
.list { display: grid; gap: var(--sp-2); }
.list li { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.grow { flex: 1; min-width: 0; }
.ok { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
p { margin-block: 0 var(--sp-2); }
</style>
