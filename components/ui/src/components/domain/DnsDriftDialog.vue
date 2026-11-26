<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Download, RefreshCw, Upload } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useJobAction } from '@/composables/useJobAction'
import { formatDate } from '@/utils/format'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import DataTable from '@/components/ui/DataTable.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/**
 * Drift of a zone at a provider with a live API (Cloudflare): what exists only at the provider, only here, or differs. Reading changes nothing;
 * each record is resolved on its own: take the provider's value over ("Übernehmen") or write ours to the provider ("Überschreiben").
 */
const props = defineProps<{ zoneId: string; zoneDomain: string; simple?: boolean; canResolve?: boolean }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()
const { run } = useJobAction()

const drift = ref<S['DnsZoneDrift'] | null>(null)
const error = ref('')
const loading = ref(true)
const busy = ref<string | null>(null)

async function load() {
  loading.value = true; error.value = ''
  try { drift.value = await unwrap(api.GET('/dns/zones/{zoneId}/drift', { params: { path: { zoneId: props.zoneId } } })) } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
onMounted(load)

async function resolve(item: S['DnsDriftItem'], action: 'adopt' | 'overwrite') {
  if (!item.recordId) return
  busy.value = item.recordId
  await run(() => unwrap(api.POST('/dns/zones/{zoneId}/records/{recordId}/resolve', { params: { path: { zoneId: props.zoneId, recordId: item.recordId as string } }, body: { action } })), t('dnsx.drift.resolved'), () => { emit('changed'); void load() })
  busy.value = null
}
async function reconcile() {
  busy.value = 'zone'
  await run(() => unwrap(api.POST('/dns/zones/{zoneId}/reconcile', { params: { path: { zoneId: props.zoneId } } })), t('dnsx.drift.reconciled'), () => { emit('changed'); void load() })
  busy.value = null
}

const short = (name: string) => (name === props.zoneDomain ? '@' : name.endsWith(`.${props.zoneDomain}`) ? name.slice(0, -props.zoneDomain.length - 1) : name)
const cols = computed(() => [{ key: 'record', label: t('dnsx.drift.col.record') }, { key: 'local', label: t('dnsx.drift.col.local') }, { key: 'provider', label: t('dnsx.drift.col.provider') }, { key: 'actions', label: '', align: 'end' as const }])
const total = computed(() => (drift.value ? drift.value.different.length + drift.value.onlyLocal.length + drift.value.onlyAtProvider.length : 0))
</script>

<template>
  <Dialog :title="t('dnsx.drift.title', { domain: zoneDomain })" size="l" @close="emit('close')">
    <StepIntro :what="simple ? t('dnsx.drift.what.simple') : t('dnsx.drift.what')" :next="t('dnsx.drift.next')" />
    <Skeleton v-if="loading" :lines="4" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template v-if="drift">
      <p class="muted">{{ t('dnsx.drift.checked_at', { at: formatDate(drift.checkedAt) }) }}<template v-if="drift.unsupported"> · {{ t('dnsx.drift.unsupported', { n: drift.unsupported }) }}</template></p>
      <p v-if="total === 0" class="ok" role="status">{{ t('dnsx.drift.none') }}</p>

      <template v-for="group in (['different', 'onlyLocal', 'onlyAtProvider'] as const)" :key="group">
        <template v-if="drift[group].length">
          <h3><Badge :tone="group === 'different' ? 'warn' : 'info'">{{ drift[group].length }}</Badge> {{ t(`dnsx.drift.group.${group}`) }}</h3>
          <p class="muted">{{ t(`dnsx.drift.group.${group}_hint`) }}</p>
          <DataTable :rows="drift[group]" :columns="cols" :row-key="(r) => `${group}-${r.type}-${r.name}-${r.local ?? ''}-${r.provider ?? ''}`" :caption="t(`dnsx.drift.group.${group}`)">
            <template #cell-record="{ row }"><Badge>{{ row.type }}</Badge> <code>{{ short(row.name) }}</code></template>
            <template #cell-local="{ row }"><code class="val">{{ row.local ?? '–' }}</code></template>
            <template #cell-provider="{ row }"><code class="val">{{ row.provider ?? '–' }}</code></template>
            <template #cell-actions="{ row }">
              <div v-if="canResolve && row.recordId" class="row end">
                <Button size="s" variant="ghost" :icon="Download" :busy="busy === row.recordId" :title="t('dnsx.drift.adopt_hint')" @click="resolve(row, 'adopt')">{{ t('dnsx.drift.adopt') }}</Button>
                <Button size="s" variant="ghost" :icon="Upload" :busy="busy === row.recordId" :title="t('dnsx.drift.overwrite_hint')" @click="resolve(row, 'overwrite')">{{ t('dnsx.drift.overwrite') }}</Button>
              </div>
            </template>
          </DataTable>
        </template>
      </template>
    </template>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.close') }}</Button>
      <Button v-if="canResolve" :icon="RefreshCw" :busy="busy === 'zone'" @click="reconcile">{{ t('dnsx.drift.reconcile') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
h3 { margin: var(--sp-4) 0 var(--sp-1); font-size: var(--fs-m); display: flex; gap: var(--sp-2); align-items: center; }
.row { display: flex; gap: var(--sp-2); }
.end { justify-content: flex-end; }
.val { overflow-wrap: anywhere; }
.err { color: var(--danger); }
.ok { color: var(--ok); font-weight: 600; }
</style>
