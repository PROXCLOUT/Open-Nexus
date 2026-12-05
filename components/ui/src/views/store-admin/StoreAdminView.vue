<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { ArrowUpCircle, Download, PackagePlus, Plus, Store, Upload } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import { CATEGORIES, ICONS } from '@/components/store/storeAdmin'
import RegistriesCard from './RegistriesCard.vue'
import StoreImportDialog from '@/components/store/StoreImportDialog.vue'
import StoreExportDialog from '@/components/store/StoreExportDialog.vue'
import type { S } from '@/api/types'

/** "Store verwalten": the operator's own Store entries with their status; editing happens on the entry page. */
const { t, d } = useI18n()
const router = useRouter()
const { push } = useToasts()

const filters = ref<Record<string, string>>({ status: '', category: '' })
const table = useTable<S['StoreItemAdmin']>((p) => unwrap(api.GET('/system/store/items', { params: { query: query(p) } })), { sort: 'name', filters })
const columns = computed(() => [
  { key: 'name', label: t('common.name'), sortable: true },
  { key: 'status', label: t('storeadmin.status'), sortable: true },
  { key: 'versions', label: t('storeadmin.version'), hideSmall: true },
  { key: 'installations', label: t('storeadmin.installations'), hideSmall: true },
  { key: 'updatedAt', label: t('storeadmin.updated'), sortable: true, hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const tone = { draft: 'neutral', published: 'ok', disabled: 'warn' } as const

const importing = ref(false)
const exporting = ref<S['StoreItemAdmin'] | null>(null)
const creating = ref(false)
const busy = ref(false)
const error = ref('')
const form = reactive({ slug: '', name: '', category: 'development' as S['StoreCategory'] })
const slugify = (s: string) => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60)
let slugTouched = false
function onName(v: string) { form.name = v; if (!slugTouched) form.slug = slugify(v) }
function open() { creating.value = true; error.value = ''; slugTouched = false; Object.assign(form, { slug: '', name: '', category: 'development' }) }
async function create() {
  busy.value = true
  error.value = ''
  try {
    const item = await unwrap(api.POST('/system/store/items', { body: { slug: form.slug, name: form.name, category: form.category } }))
    push(t('storeadmin.created', { name: item.name }))
    void router.push(`/system/store-items/${item.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <PageHeader :title="t('storeadmin.title')" :subtitle="t('storeadmin.subtitle')">
    <Button variant="secondary" :icon="ArrowUpCircle" to="/system/store-updates" data-test="store-updates-link">{{ t('storeupdate.overview.open') }}</Button>
    <Button variant="secondary" :icon="Upload" data-test="import-open" @click="importing = true">{{ t('storeadmin.import.open') }}</Button>
    <Button variant="primary" :icon="Plus" @click="open">{{ t('storeadmin.new') }}</Button>
    <template #more><RouterLink to="/store">{{ t('storeadmin.to_store') }}</RouterLink></template>
  </PageHeader>
  <StepIntro :what="t('storeadmin.intro')" :next="t('storeadmin.intro_next')" class="intro" />
  <RegistriesCard class="registries" />
  <ListView
    :table="table" :columns="columns" :row-key="(i) => i.id" :caption="t('storeadmin.title')" :empty-title="t('storeadmin.empty')" :empty-text="t('storeadmin.empty_hint')" :empty-icon="Store"
    :filtered="!!(filters.status || filters.category)" :row-to="(i) => `/system/store-items/${i.id}`"
  >
    <template #filters>
      <SelectField v-model="filters.status" class="flt" :label="t('storeadmin.status')" :empty="t('common.all')" :options="(['draft', 'published', 'disabled'] as const).map((s) => ({ value: s, label: t(`storeadmin.status.${s}`) }))" />
      <SelectField v-model="filters.category" class="flt" :label="t('store.category_label')" :empty="t('common.all')" :options="CATEGORIES.map((c) => ({ value: c, label: t(`store.category.${c}`) }))" />
    </template>
    <template #cell-name="{ row }">
      <span class="name">
        <component :is="ICONS[row.icon ?? ''] ?? PackagePlus" :size="18" aria-hidden="true" />
        <span><RouterLink :to="`/system/store-items/${row.id}`"><strong>{{ row.name }}</strong></RouterLink><br /><code class="small muted">{{ row.id }}</code></span>
      </span>
    </template>
    <template #cell-status="{ row }"><Badge :tone="tone[row.status]" dot>{{ t(`storeadmin.status.${row.status}`) }}</Badge></template>
    <template #cell-versions="{ row }"><span class="mono">{{ row.publishedVersion ?? '–' }}</span><span v-if="row.headVersion !== row.publishedVersion" class="small muted"> · {{ t('storeadmin.working', { version: row.headVersion }) }}</span></template>
    <template #cell-updatedAt="{ row }">{{ d(new Date(row.updatedAt), 'short') }}</template>
    <template #cell-actions="{ row }">
      <Button size="s" variant="ghost" :icon="Download" :data-test="`export-${row.id}`" @click.stop="exporting = row">{{ t('storeadmin.export.open') }}</Button>
    </template>
    <template #empty-action><Button variant="primary" :icon="Plus" @click="open">{{ t('storeadmin.new') }}</Button></template>
  </ListView>

  <StoreImportDialog v-if="importing" @close="importing = false" />
  <StoreExportDialog v-if="exporting" :id="exporting.id" :name="exporting.name" :head-version="exporting.headVersion" :published-version="exporting.publishedVersion ?? null" @close="exporting = null" />
  <FormDialog v-if="creating" :title="t('storeadmin.new')" :submit-label="t('storeadmin.create')" :busy="busy" :error="error" :disabled="!form.slug || !form.name" @close="creating = false" @submit="create">
    <TextField
      :model-value="form.name" required :label="t('storeadmin.general.name')" :hint="t('storeadmin.general.name_hint')" :help="t('storeadmin.general.name_help')"
      :example="t('storeadmin.general.name_example')" @update:model-value="onName"
    />
    <TextField
      v-model="form.slug" required mono :label="t('storeadmin.new.slug')" :hint="t('storeadmin.new.slug_hint')" :help="t('storeadmin.new.slug_help')" example="mein-werkzeug"
      @update:model-value="slugTouched = true"
    />
    <SelectField
      v-model="form.category" required :label="t('store.category_label')" :options="CATEGORIES.map((c) => ({ value: c, label: t(`store.category.${c}`) }))"
      :hint="t('storeadmin.general.category_hint')" :help="t('storeadmin.general.category_help')" :example="t('store.category.development')"
    />
  </FormDialog>
</template>

<style scoped>
.intro { margin-bottom: var(--sp-4); }
.registries { margin-bottom: var(--sp-4); }
.name { display: inline-flex; gap: var(--sp-3); align-items: center; }
</style>
