<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { History } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import type { S } from '@/api/types'

/** Recent sign-ins and failed attempts. Unknown places or devices are a reason to end sessions and change the password. */
const { t, te } = useI18n()
const table = useTable<S['LoginEvent']>((p) => unwrap(api.GET('/me/login-history', { params: { query: query(p) } })), { sort: '-at', perPage: 15 })
const columns = computed(() => [
  { key: 'at', label: t('audit.time') },
  { key: 'result', label: t('login.result') },
  { key: 'method', label: t('login.method'), hideSmall: true },
  { key: 'ip', label: t('login.place') },
])
const tone = (r: string) => (r === 'success' ? 'ok' : r === 'blocked' ? 'danger' : 'warn') as 'ok' | 'danger' | 'warn'
const device = (e: S['LoginEvent']) => [e.device.browser, e.device.os].filter(Boolean).join(' · ')
</script>

<template>
  <p class="muted lead">{{ t('login.intro.simple') }}</p>
  <ListView :table="table" :columns="columns" :row-key="(e) => e.id" :caption="t('login.title')" :empty-title="t('login.empty')" :empty-icon="History" :searchable="false">
    <template #cell-at="{ row }">{{ formatDate(row.at) }}</template>
    <template #cell-result="{ row }"><Badge :tone="tone(row.result)">{{ t(`login.result_${row.result}`) }}</Badge><div v-if="row.reason && te(row.reason)" class="small muted">{{ t(row.reason) }}</div></template>
    <template #cell-method="{ row }">{{ t(`auth.method.${row.method}`) }}</template>
    <template #cell-ip="{ row }"><code class="small">{{ row.ip }}</code><div class="small muted">{{ device(row) }}</div></template>
  </ListView>
</template>

<style scoped>
.lead { margin: 0 0 var(--sp-3); }
</style>
