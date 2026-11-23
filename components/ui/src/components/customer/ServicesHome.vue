<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Boxes, Globe, Database, LayoutGrid, Plus, Rocket, TriangleAlert, PauseCircle, CheckCircle2, Newspaper } from 'lucide-vue-next'
import { useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { allServices, type ServiceRow } from '@/api/lists'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import StateCard from './StateCard.vue'
import DiagnosisCard from '@/components/domain/DiagnosisCard.vue'
import FriendlyEmpty from './FriendlyEmpty.vue'

/** Customer websites as cards: what it is, one sentence about its state, one action. */
const { t } = useI18n()
const { can } = useAuth()
const { data, loading, error, reload } = useLoad(() => allServices())

const kindIcon = { website: Globe, app: Newspaper, database: Database, catalog: LayoutGrid } as const
const external = (u?: string | null) => (u && /^https?:\/\//.test(u) ? u : undefined)
function view(s: ServiceRow) {
  const icon = { online: s.kind === 'website' ? kindIcon.website : CheckCircle2, error: TriangleAlert, stopped: PauseCircle, provisioning: Rocket, deploying: Rocket, deleting: Rocket }[s.status] ?? kindIcon[s.kind]
  const tone = { online: 'ok', error: 'danger', stopped: 'warn', provisioning: 'info', deploying: 'info', deleting: 'info' }[s.status] as 'ok' | 'danger' | 'warn' | 'info'
  return { icon, tone, title: t(`cust.service.s_${s.status}`, { name: s.name }), text: t(`cust.service.kind_${s.kind}`) }
}
</script>

<template>
  <PageHeader :title="t('services.title')" :subtitle="t('services.subtitle.simple')">
    <Button v-if="can('service.manage') && data?.length" variant="primary" :icon="Plus" to="/services/new">{{ t('cust.quick.site') }}</Button>
  </PageHeader>
  <LoadState :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <FriendlyEmpty v-if="!data?.length" :icon="Boxes" :accent="Globe" :title="t('cust.service.empty')" :text="t('cust.service.empty_hint')">
      <Button v-if="can('service.manage')" variant="primary" :icon="Plus" to="/services/new">{{ t('cust.quick.site') }}</Button>
    </FriendlyEmpty>
    <ul v-else class="plain list">
      <li v-for="s in data" :key="s.id">
        <StateCard :tone="view(s).tone" :icon="view(s).icon" :title="view(s).title" :text="view(s).text">
          <template v-if="s.diagnosis && s.status === 'error'" #extra><DiagnosisCard :diagnosis="s.diagnosis" compact class="dg" @done="reload()" /></template>
          <div class="acts">
            <Button v-if="external(s.url) && s.status === 'online'" variant="primary" :href="external(s.url)">{{ t('cust.card.open_site') }}</Button>
            <Button :variant="external(s.url) && s.status === 'online' ? 'secondary' : 'primary'" :to="`/services/${s.id}`">{{ t('cust.service.manage') }}</Button>
          </div>
        </StateCard>
      </li>
    </ul>
  </LoadState>
</template>

<style scoped>
.list { display: grid; gap: var(--sp-3); max-width: 62rem; }
.dg { margin-top: var(--sp-2); }
.acts { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
@media (max-width: 599px) { .acts > :deep(*) { flex: 1 1 100%; } }
</style>
