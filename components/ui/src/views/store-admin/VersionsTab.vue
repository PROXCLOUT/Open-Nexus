<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { GitCompare, History, Rocket } from 'lucide-vue-next'
import Button from '@/components/ui/Button.vue'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import ProjectBadge from '@/components/domain/ProjectBadge.vue'
import VersionDiff from '@/components/store/VersionDiff.vue'
import type { VersionView } from '@/components/store/storeAdmin'
import type { S } from '@/api/types'

/** Tab "Versionen": history, a diff between two versions (rights first) and which installation runs which version. */
const props = defineProps<{ itemId: string; reloadKey: number; canPublish?: boolean }>()
// the working version can be published right here (operators looked for the button in this tab)
const emit = defineEmits<{ publish: [] }>()
const { t, d } = useI18n()

const versions = useTable<S['StoreItemVersionSummary']>((p) => unwrap(api.GET('/system/store/items/{storeItemId}/versions', { params: { path: { storeItemId: props.itemId }, query: query(p) } })), { sort: '-createdAt', perPage: 100 })
const installFilters = ref<Record<string, string>>({ version: '' })
const installations = useTable<S['StoreItemInstallation']>((p) => unwrap(api.GET('/system/store/items/{storeItemId}/installations', { params: { path: { storeItemId: props.itemId }, query: query(p) } })), { sort: '-installedAt', filters: installFilters })
watch(() => props.reloadKey, () => { void versions.reload(); void installations.reload() })

const columns = computed(() => [
  { key: 'version', label: t('storeadmin.version') },
  { key: 'state', label: t('storeadmin.status') },
  { key: 'createdAt', label: t('storeadmin.created_at'), hideSmall: true },
  { key: 'installations', label: t('storeadmin.installations') },
  { key: 'changelog', label: t('storeadmin.changelog'), hideSmall: true },
])
const installColumns = computed(() => [
  { key: 'projectName', label: t('storeadmin.project') },
  { key: 'version', label: t('storeadmin.version') },
  { key: 'status', label: t('storeadmin.status') },
  { key: 'installedAt', label: t('storeadmin.installed'), hideSmall: true },
])

const from = ref('')
const to = ref('')
const pair = ref<[VersionView, VersionView] | null>(null)
const error = ref('')
const options = computed(() => versions.items.value.map((v) => ({ value: v.version, label: `${v.version}${v.sealed ? '' : ` (${t('storeadmin.working_short')})`}` })))
watch(versions.items, (list) => {
  if (list.length >= 2 && !from.value && !to.value) { to.value = list[0].version; from.value = list[1].version }
}, { immediate: true })
watch([from, to, () => props.reloadKey], async () => {
  pair.value = null
  error.value = ''
  if (!from.value || !to.value) return
  try {
    const get = (v: string) => unwrap(api.GET('/system/store/items/{storeItemId}/versions/{version}', { params: { path: { storeItemId: props.itemId, version: v } } }))
    pair.value = await Promise.all([get(from.value), get(to.value)]) as [VersionView, VersionView]
  } catch (e) { error.value = errorMessage(e) }
}, { immediate: true })
</script>

<template>
  <div class="stack">
    <section class="stack-s">
      <h3><History :size="18" aria-hidden="true" /> {{ t('storeadmin.versions.history') }}</h3>
      <p class="muted small">{{ t('storeadmin.versions.intro') }}</p>
      <ListView :table="versions" :columns="columns" :row-key="(v) => v.version" :caption="t('storeadmin.versions.history')" :empty-title="t('storeadmin.versions.empty')" :searchable="false">
        <template #cell-version="{ row }"><span class="mono">{{ row.version }}</span> <code class="small muted">{{ row.digest.slice(7, 19) }}</code></template>
        <template #cell-state="{ row }"><Badge :tone="row.sealed ? 'ok' : 'neutral'" dot>{{ row.sealed ? t('storeadmin.versions.published') : t('storeadmin.versions.working') }}</Badge>
          <Button v-if="!row.sealed && canPublish" size="s" variant="primary" :icon="Rocket" data-test="versions-publish" @click.stop="emit('publish')">{{ t('storeadmin.publish') }}</Button></template>
        <template #cell-createdAt="{ row }">{{ d(new Date(row.createdAt), 'short') }}</template>
        <template #cell-changelog="{ row }"><span class="small">{{ row.changelog }}</span></template>
      </ListView>
    </section>

    <section class="stack-s">
      <h3><GitCompare :size="18" aria-hidden="true" /> {{ t('storeadmin.versions.compare') }}</h3>
      <div class="form-row">
        <SelectField v-model="from" :label="t('storeadmin.versions.from')" :options="options" :empty="t('common.choose')" :hint="t('storeadmin.versions.from_hint')" :help="t('storeadmin.versions.compare_help')" :example="'1.0.0'" />
        <SelectField v-model="to" :label="t('storeadmin.versions.to')" :options="options" :empty="t('common.choose')" :hint="t('storeadmin.versions.to_hint')" :help="t('storeadmin.versions.compare_help')" :example="'1.0.1'" />
      </div>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <VersionDiff v-if="pair" :from="pair[0]" :to="pair[1]" />
      <p v-else-if="!error && versions.items.value.length < 2" class="muted">{{ t('storeadmin.versions.need_two') }}</p>
    </section>

    <section class="stack-s">
      <h3>{{ t('storeadmin.versions.installations') }}</h3>
      <p class="muted small">{{ t('storeadmin.versions.installations_hint') }}</p>
      <ListView
        :table="installations" :columns="installColumns" :row-key="(i) => i.installationId" :caption="t('storeadmin.versions.installations')" :empty-title="t('storeadmin.versions.no_installations')"
        :filtered="!!installFilters.version" :row-to="(i) => `/projects/${i.projectId}?tab=extensions`"
      >
        <template #filters>
          <SelectField v-model="installFilters.version" class="flt" :label="t('storeadmin.version')" :empty="t('common.all')" :options="versions.items.value.filter((v) => v.sealed).map((v) => ({ value: v.version, label: v.version }))" />
        </template>
        <template #cell-version="{ row }"><span class="mono">{{ row.version }}</span></template>
        <template #cell-status="{ row }"><ProjectBadge family="extension" :value="row.status" /></template>
        <template #cell-installedAt="{ row }">{{ d(new Date(row.installedAt), 'short') }}</template>
      </ListView>
    </section>
  </div>
</template>

<style scoped>
h3 { margin: 0; display: flex; gap: var(--sp-2); align-items: center; }
</style>
