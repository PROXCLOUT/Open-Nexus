<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { History, RotateCcw } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import ListView from '@/components/domain/ListView.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Snapshots of the records before critical changes (template sync, import with replace, restore): the undo list of a zone. Restoring is plan then confirm. */
const props = defineProps<{ zoneId: string; simple?: boolean; canRestore?: boolean }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const table = useTable<S['DnsZoneSnapshot']>(async (p) => unwrap(api.GET('/dns/zones/{zoneId}/snapshots', { params: { path: { zoneId: props.zoneId }, query: query({ page: p.page, perPage: p.perPage }) as never } })), { perPage: 20 })
const columns = computed(() => [{ key: 'createdAt', label: t('dnsx.snap.col.at') }, { key: 'reason', label: t('dnsx.snap.col.reason') }, { key: 'recordCount', label: t('dnsx.snap.col.records'), hideSmall: true }, { key: 'actions', label: '', align: 'end' as const }])

function restore(s: S['DnsZoneSnapshot']) {
  confirmPlan({
    title: t('dnsx.snap.restore_title', { at: formatDate(s.createdAt) }),
    request: (confirm) => api.POST('/dns/zones/{zoneId}/snapshots/{snapshotId}/restore', { params: { path: { zoneId: props.zoneId, snapshotId: s.id } }, body: { confirm } }),
    onDone: () => { push(t('dnsx.snap.restored')); emit('changed'); void table.reload() },
  })
}
</script>

<template>
  <Dialog :title="t('dnsx.snap.title')" size="l" @close="emit('close')">
    <StepIntro :what="simple ? t('dnsx.snap.what.simple') : t('dnsx.snap.what')" :next="t('dnsx.snap.next')" />
    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('dnsx.snap.title')" :empty-title="t('dnsx.snap.empty')" :empty-text="t('dnsx.snap.empty_hint')" :searchable="false">
      <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt) }}</template>
      <template #cell-reason="{ row }"><Badge :icon="History">{{ t(`dns.snapshot.reason.${row.reason}`) }}</Badge></template>
      <template #cell-actions="{ row }"><Button v-if="canRestore" size="s" variant="ghost" :icon="RotateCcw" @click="restore(row)">{{ t('dnsx.snap.restore') }}</Button></template>
    </ListView>
  </Dialog>
</template>
