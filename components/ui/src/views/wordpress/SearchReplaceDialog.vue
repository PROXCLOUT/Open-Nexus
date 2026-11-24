<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/** Search and replace in the database (typically a new address after a move): only address text, a count first, a backup before. */
const props = defineProps<{ environmentId: string; installId: string; siteUrl: string }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const search = ref(props.siteUrl)
const replace = ref('')
const tables = ref('prefix')
const touched = ref(false)

const SEARCH = /^[A-Za-z0-9._~:/?#@!$&()*+,;=%-]{1,255}$/
const REPLACE = /^[A-Za-z0-9._~:/?#@!$&()*+,;=%-]{0,255}$/
const searchOk = computed(() => SEARCH.test(search.value) && !search.value.startsWith('-'))
const replaceOk = computed(() => REPLACE.test(replace.value) && !replace.value.startsWith('-') && replace.value !== search.value)
const tableOptions = computed(() => ['prefix', 'all'].map((v) => ({ value: v, label: t(`wordpress.replace_tables_${v}`) })))

function submit() {
  touched.value = true
  if (!searchOk.value || !replaceOk.value) return
  confirmPlan({
    title: t('wordpress.replace_plan_title'),
    request: (confirm) => api.POST('/environments/{environmentId}/wordpress/{installId}/search-replace', {
      params: { path: { environmentId: props.environmentId, installId: props.installId } }, body: { search: search.value, replace: replace.value, tables: tables.value, confirm } as never,
    }),
    onDone: () => { push(t('wordpress.replace_done')); emit('done') },
  })
  emit('close')
}
</script>

<template>
  <FormDialog novalidate :title="t('wordpress.replace')" :submit-label="t('wordpress.replace_review')" :disabled="!search" @close="emit('close')" @submit="submit">
    <StepIntro :what="t('wordpress.replace_what')" :next="t('wordpress.replace_next')" />
    <TextField
      v-model="search" required mono autocomplete="off" :label="t('wordpress.replace_search')" :error="touched && !searchOk ? t('wordpress.replace_invalid') : ''"
      :hint="t('wordpress.replace_search_hint')" :help="t('wordpress.replace_search_help')" :example="t('wordpress.replace_search_example')"
    />
    <TextField
      v-model="replace" mono autocomplete="off" :label="t('wordpress.replace_with')" :error="touched && !replaceOk ? t('wordpress.replace_invalid') : ''"
      :hint="t('wordpress.replace_with_hint')" :help="t('wordpress.replace_with_help')" :example="t('wordpress.replace_with_example')"
    />
    <SelectField v-model="tables" :label="t('wordpress.replace_tables')" :options="tableOptions" :hint="t('wordpress.replace_tables_hint')" :help="t('wordpress.replace_tables_help')" :example="t('wordpress.replace_tables_example')" />
  </FormDialog>
</template>
