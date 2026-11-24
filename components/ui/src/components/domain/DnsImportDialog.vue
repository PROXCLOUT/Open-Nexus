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

/** Import a BIND zone file (technical users): merge adds what is missing, replace swaps all unprotected records (destructive, shown in the plan). */
const props = defineProps<{ zoneId: string }>()
const emit = defineEmits<{ close: []; imported: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const text = ref('')
const mode = ref<'merge' | 'replace'>('merge')
const tooBig = computed(() => new Blob([text.value]).size > 1048576)

async function pick(e: Event) {
  const f = (e.target as HTMLInputElement).files?.[0]
  if (f) text.value = await f.text()
}
function submit() {
  if (!text.value.trim() || tooBig.value) return
  const body = { text: text.value, mode: mode.value }
  confirmPlan({
    title: t('dns.import.plan_title'),
    request: (confirm) => api.POST('/dns/zones/{zoneId}/import', { params: { path: { zoneId: props.zoneId } }, body: { ...body, confirm } }),
    onDone: () => { push(t('dns.import.done')); emit('imported') },
  })
  emit('close')
}
</script>

<template>
  <FormDialog :title="t('dns.import.title')" :submit-label="t('environment.review_plan')" :disabled="!text.trim() || tooBig" size="l" @close="emit('close')" @submit="submit">
    <StepIntro :what="t('dns.import.what')" :next="t('dns.import.next')" />
    <div class="field">
      <label for="dns-import-file">{{ t('dns.import.file') }}</label>
      <input id="dns-import-file" type="file" accept=".zone,.txt,text/plain" @change="pick" />
    </div>
    <TextField
      v-model="text" multiline mono :rows="10" required :label="t('dns.import.text')" :error="tooBig ? t('dns.import.too_big') : undefined"
      :hint="t('dns.import.text_hint')" :help="t('dns.import.text_help')" :example="t('dns.import.text_example')"
    />
    <SelectField
      v-model="mode" :label="t('dns.import.mode')" :options="[{ value: 'merge', label: t('dns.import.merge') }, { value: 'replace', label: t('dns.import.replace') }]"
      :hint="mode === 'merge' ? t('dns.import.merge_hint') : t('dns.import.replace_hint')" :help="t('dns.import.mode_help')"
    />
  </FormDialog>
</template>
