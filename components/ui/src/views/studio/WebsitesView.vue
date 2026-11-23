<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import Badge from '@/components/Badge.vue'
import Button from '@/components/Button.vue'
import EmptyState from '@/components/EmptyState.vue'
import Advanced from '@/components/Advanced.vue'

const { t } = useI18n()

const { data: sites, error, loading } = useLoad(async () => {
  const projects = await unwrap(api.GET('/projects'))
  const lists = await Promise.all(projects.map((p) => unwrap(api.GET('/projects/{projectId}/sites', { params: { path: { projectId: p.id } } }))))
  return lists.flat()
})

const tone = { online: 'ok', deploying: 'info', stopped: 'warn', error: 'danger' } as const
</script>

<template>
  <div class="row between">
    <h1>{{ t('studio.nav.websites') }}</h1>
    <Button variant="primary" to="/studio/websites/new">{{ t('studio.websites.create') }}</Button>
  </div>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="sites">
    <EmptyState v-if="!sites.length" :title="t('studio.websites.empty')" :hint="t('studio.websites.empty_hint')" />
    <ul v-else class="list">
      <li v-for="s in sites" :key="s.id" class="row between">
        <div>
          <h2>{{ s.name }}</h2>
          <p class="muted">{{ t(`studio.runtime.${s.runtime}`) }}</p>
        </div>
        <div class="row">
          <Badge :tone="tone[s.status]">{{ t(`studio.status.${s.status}`) }}</Badge>
          <Button v-if="s.url" :href="s.url">{{ t('studio.site.open') }}</Button>
        </div>
      </li>
    </ul>
    <Advanced>
      <div class="table-wrap">
        <table>
          <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('common.address') }}</th><th>{{ t('common.id') }}</th></tr></thead>
          <tbody>
            <tr v-for="s in sites" :key="s.id"><td>{{ s.name }}</td><td>{{ s.url }}</td><td class="mono">{{ s.id }}</td></tr>
          </tbody>
        </table>
      </div>
    </Advanced>
  </template>
</template>

<style scoped>
.error { color: var(--danger); }
h2 { margin: 0; }
</style>
