<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import EmptyState from '@/components/EmptyState.vue'
import Advanced from '@/components/Advanced.vue'

const { t, d } = useI18n()
const { data: entries, error, loading } = useLoad(() => unwrap(api.GET('/system/audit', { params: { query: { limit: 100 } } })))
</script>

<template>
  <h1>{{ t('operator.nav.audit') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="entries">
    <EmptyState v-if="!entries.length" :title="t('operator.audit.empty')" />
    <div v-else class="table-wrap card">
      <table>
        <thead><tr><th>{{ t('operator.audit.at') }}</th><th>{{ t('operator.audit.actor') }}</th><th>{{ t('operator.audit.action') }}</th><th>{{ t('operator.audit.target') }}</th></tr></thead>
        <tbody>
          <tr v-for="e in entries" :key="e.id">
            <td>{{ e.at ? d(new Date(e.at), 'long') : '' }}</td><td>{{ e.actor }}</td><td class="mono">{{ e.action }}</td><td class="mono">{{ e.target }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <Advanced><pre class="mono">{{ JSON.stringify(entries, null, 2) }}</pre></Advanced>
  </template>
</template>

<style scoped>
.error { color: var(--danger); }
pre { overflow: auto; }
</style>
