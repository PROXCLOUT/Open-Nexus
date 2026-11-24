<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, query } from '@/composables/useApi'
import LucideIconPicker from '@/components/store/LucideIconPicker.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import { CATEGORIES, VISIBILITY, type Draft } from '@/components/store/storeAdmin'
import type { S } from '@/api/types'

/** Tab "Allgemein": name, description (Markdown text), icon, category and who may see the entry. These fields never create a version. */
const draft = defineModel<Draft>({ required: true })
const { t } = useI18n()

const plans = ref<S['ServicePlan'][]>([])
void unwrap(api.GET('/plans', { params: { query: query({ perPage: 100, sort: 'name' }) } })).then((r) => { plans.value = r.items }).catch(() => { /* the plan choice stays empty */ })
const togglePlan = (id: string) => {
  const ids = draft.value.visibility.planIds
  const i = ids.indexOf(id)
  i >= 0 ? ids.splice(i, 1) : ids.push(id)
}
</script>

<template>
  <div class="stack">
    <TextField
      v-model="draft.name" required :label="t('storeadmin.general.name')" :hint="t('storeadmin.general.name_hint')" :help="t('storeadmin.general.name_help')"
      :example="t('storeadmin.general.name_example')"
    />
    <TextField
      v-model="draft.description" multiline :rows="8" :label="t('storeadmin.general.description')" :hint="t('storeadmin.general.description_hint')"
      :help="t('storeadmin.general.description_help')" :example="t('storeadmin.general.description_example')"
    />
    <div class="form-row">
      <SelectField
        v-model="draft.category" required :label="t('store.category_label')" :options="CATEGORIES.map((c) => ({ value: c, label: t(`store.category.${c}`) }))"
        :hint="t('storeadmin.general.category_hint')" :help="t('storeadmin.general.category_help')" :example="t('store.category.development')"
      />
      <SelectField
        v-model="draft.visibility.mode" required :label="t('storeadmin.general.visibility')" :options="VISIBILITY.map((v) => ({ value: v, label: t(`storeadmin.visibility.${v}`) }))"
        :hint="t('storeadmin.general.visibility_hint')" :help="t('storeadmin.general.visibility_help')" :example="t('storeadmin.visibility.plans')"
      />
    </div>
    <fieldset v-if="draft.visibility.mode === 'plans'" class="plans">
      <legend>{{ t('storeadmin.general.plans') }}</legend>
      <p class="muted small">{{ t('storeadmin.general.plans_hint') }}</p>
      <label v-for="p in plans" :key="p.id" class="plan"><input type="checkbox" :checked="draft.visibility.planIds.includes(p.id)" @change="togglePlan(p.id)" /> {{ p.name }}</label>
      <p v-if="!plans.length" class="muted">{{ t('storeadmin.general.plans_none') }}</p>
    </fieldset>
    <TextField
      v-model="draft.changelog" multiline :rows="2" :label="t('storeadmin.general.changelog')" :hint="t('storeadmin.general.changelog_hint')"
      :help="t('storeadmin.general.changelog_help')" :example="t('storeadmin.general.changelog_example')"
    />
    <LucideIconPicker v-model="draft.icon" :label="t('storeadmin.general.icon')" :hint="t('storeadmin.general.icon_hint')" :help="t('storeadmin.general.icon_help')" />
  </div>
</template>

<style scoped>
.plans { border: 1px solid var(--border); border-radius: var(--radius-l); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-2); margin: 0; }
legend { font-weight: 600; padding: 0 var(--sp-2); }
.plan { display: flex; gap: var(--sp-2); align-items: center; min-height: var(--touch); cursor: pointer; }
.plan input { width: 1.25rem; height: 1.25rem; }
</style>
