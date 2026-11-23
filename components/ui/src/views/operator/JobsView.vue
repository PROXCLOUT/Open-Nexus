<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import Badge from '@/components/Badge.vue'
import EmptyState from '@/components/EmptyState.vue'
import Advanced from '@/components/Advanced.vue'

const { t, te, d } = useI18n()
const { data: jobs, error, loading, reload } = useLoad(() => unwrap(api.GET('/jobs', {})))
usePolling(reload, 5000)

const tone = { queued: 'neutral', running: 'info', succeeded: 'ok', failed: 'danger' } as const
</script>

<template>
  <h1>{{ t('operator.nav.jobs') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="jobs">
    <EmptyState v-if="!jobs.length" :title="t('operator.jobs.empty')" />
    <div v-else class="table-wrap card">
      <table>
        <thead><tr><th>{{ t('operator.jobs.type') }}</th><th>{{ t('common.status') }}</th><th>{{ t('common.created') }}</th><th>{{ t('operator.jobs.error') }}</th></tr></thead>
        <tbody>
          <tr v-for="j in jobs" :key="j.id">
            <td class="mono">{{ j.type }}</td>
            <td><Badge :tone="tone[j.status]">{{ t(`job.status.${j.status}`) }}</Badge></td>
            <td>{{ d(new Date(j.createdAt), 'long') }}</td>
            <td>{{ j.error ? (te(j.error.code ?? '') ? t(j.error.code ?? '', j.error.params ?? {}) : j.error.code) : '' }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <Advanced><pre class="mono">{{ JSON.stringify(jobs, null, 2) }}</pre></Advanced>
  </template>
</template>

<style scoped>
.error { color: var(--danger); }
pre { overflow: auto; }
</style>
