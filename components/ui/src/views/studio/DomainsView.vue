<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import Button from '@/components/Button.vue'
import StateCard from '@/components/StateCard.vue'
import EmptyState from '@/components/EmptyState.vue'
import Advanced from '@/components/Advanced.vue'

const { t } = useI18n()

const { data: domains, error, loading } = useLoad(async () => {
  const projects = await unwrap(api.GET('/projects'))
  const lists = await Promise.all(projects.map((p) => unwrap(api.GET('/projects/{projectId}/domains', { params: { path: { projectId: p.id } } }))))
  return lists.flat()
})

const tone = { pending: 'info', active: 'ok', failed: 'danger' } as const
</script>

<template>
  <div class="row between">
    <h1>{{ t('studio.nav.domains') }}</h1>
    <Button variant="primary" to="/studio/domains/new">{{ t('studio.domains.connect') }}</Button>
  </div>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="domains">
    <EmptyState v-if="!domains.length" :title="t('studio.domains.empty')" :hint="t('studio.domains.empty_hint')" />
    <div v-else class="grid">
      <StateCard v-for="dom in domains" :key="dom.id" :tone="tone[dom.certificate]" :title="t(`studio.domains.${dom.certificate}`, { name: dom.hostname })">
        <template v-if="dom.certificate === 'failed'" #action>
          <Button variant="primary" to="/studio/help">{{ t('studio.site.get_help') }}</Button>
        </template>
      </StateCard>
    </div>
    <Advanced>
      <div class="table-wrap">
        <table>
          <thead><tr><th>{{ t('common.address') }}</th><th>{{ t('common.id') }}</th></tr></thead>
          <tbody><tr v-for="dom in domains" :key="dom.id"><td>{{ dom.hostname }}</td><td class="mono">{{ dom.id }}</td></tr></tbody>
        </table>
      </div>
    </Advanced>
  </template>
</template>

<style scoped>
.error { color: var(--danger); }
</style>
