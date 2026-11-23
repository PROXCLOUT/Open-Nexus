<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import Badge from '@/components/Badge.vue'
import EmptyState from '@/components/EmptyState.vue'
import Advanced from '@/components/Advanced.vue'

const { t } = useI18n()
const { data: cells, error, loading, reload } = useLoad(() => unwrap(api.GET('/system/cells')))
usePolling(reload, 10_000)
const drifting = computed(() => cells.value?.filter((c) => c.drift).length ?? 0)
</script>

<template>
  <h1>{{ t('operator.nav.cells') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="cells">
    <EmptyState v-if="!cells.length" :title="t('operator.cells.empty')" />
    <template v-else>
      <p role="status"><Badge :tone="drifting ? 'danger' : 'ok'">{{ drifting ? t('operator.cells.drift_count', { count: drifting }) : t('operator.cells.no_drift') }}</Badge></p>
      <div class="table-wrap card">
        <table>
          <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('operator.cells.desired') }}</th><th>{{ t('operator.cells.actual') }}</th><th>{{ t('operator.cells.drift') }}</th></tr></thead>
          <tbody>
            <tr v-for="c in cells" :key="c.name" :class="{ drift: c.drift }">
              <td class="mono">{{ c.name }}</td>
              <td>{{ c.desired ? t(`cell.desired.${c.desired}`) : '' }}</td>
              <td>{{ c.actual ? t(`cell.actual.${c.actual}`) : t('common.none') }}</td>
              <td><Badge v-if="c.drift" tone="danger">{{ t('operator.cells.drift') }}</Badge></td>
            </tr>
          </tbody>
        </table>
      </div>
      <Advanced>
        <div class="table-wrap card">
          <table>
            <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('workbench.projects.isolation') }}</th><th>{{ t('operator.cells.project') }}</th></tr></thead>
            <tbody>
              <tr v-for="c in cells" :key="c.name"><td class="mono">{{ c.name }}</td><td>{{ c.isolation ? t(`isolation.${c.isolation}`) : '' }}</td><td class="mono">{{ c.projectId }}</td></tr>
            </tbody>
          </table>
        </div>
      </Advanced>
    </template>
  </template>
</template>

<style scoped>
.error { color: var(--danger); }
</style>
