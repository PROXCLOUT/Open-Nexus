<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ScrollText } from 'lucide-vue-next'
import { api, query, unwrap, useLoad } from '@/composables/useApi'
import { formatDate } from '@/utils/format'
import type { WpInstall } from '@/utils/wordpress'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'

/** Protocol of the site: every job that touched it (scan, update, hardening, maintenance, password, search and replace), newest first. */
const props = defineProps<{ site: WpInstall }>()
const { t, te } = useI18n()
const { data, loading, error, reload } = useLoad(async () => (await unwrap(api.GET('/jobs', { params: { query: query({ perPage: 100, sort: '-createdAt', type: 'wordpress.*' }) } }))).items)
const rows = computed(() => (data.value ?? []).filter((j) => j.resource?.id === props.site.id))
const typeText = (type: string) => (te(`wordpress.job.${type}`) ? t(`wordpress.job.${type}`) : type)
const tone = (s: string) => (s === 'succeeded' ? 'ok' : s === 'failed' ? 'danger' : 'info')
const reason = (j: { error?: { code?: string; params?: Record<string, unknown> } | null }) => (j.error?.code ? (te(j.error.code) ? t(j.error.code, j.error.params ?? {}) : j.error.code) : '')
</script>

<template>
  <Card flush role="tabpanel">
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
      <EmptyState v-if="rows.length === 0" :icon="ScrollText" :title="t('wordpress.log_empty')" :text="t('wordpress.log_empty_text')" />
      <div v-else class="wrap">
        <table>
          <caption class="sr-only">{{ t('wordpress.tab.log') }}</caption>
          <thead><tr><th scope="col">{{ t('audit.time') }}</th><th scope="col">{{ t('wordpress.log_action') }}</th><th scope="col">{{ t('wordpress.status') }}</th><th scope="col">{{ t('wordpress.log_detail') }}</th></tr></thead>
          <tbody>
            <tr v-for="j in rows" :key="j.id">
              <td>{{ formatDate(j.createdAt) }}</td>
              <th scope="row">{{ typeText(j.type) }}</th>
              <td><Badge :tone="tone(j.status)" dot>{{ t(`job.status.${j.status}`) }}</Badge></td>
              <td>{{ reason(j) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </LoadState>
  </Card>
</template>

<style scoped>
.wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 0.4rem var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: middle; }
thead th { font-size: var(--fs-s); background: var(--surface-2); }
tbody tr:last-child > * { border-bottom: 0; }
</style>
