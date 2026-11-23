<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { LOCALES } from '@/i18n'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { Customer, Locale } from '@/api/types'

/** Create (no `customer`) or edit a customer. */
const props = defineProps<{ customer?: Customer }>()
const emit = defineEmits<{ close: []; saved: [customer: Customer] }>()
const { t } = useI18n()

const form = reactive({
  name: props.customer?.name ?? '',
  kind: (props.customer?.kind ?? 'company') as 'company' | 'person',
  contactEmail: props.customer?.contactEmail ?? '',
  locale: (props.customer?.locale ?? 'de') as Locale,
  ownerEmail: '',
  ownerName: '',
})
const busy = ref(false)
const error = ref('')

async function submit() {
  busy.value = true
  error.value = ''
  try {
    const saved = props.customer
      ? await unwrap(api.PATCH('/customers/{customerId}', { params: { path: { customerId: props.customer.id } }, body: { name: form.name, kind: form.kind, contactEmail: form.contactEmail, locale: form.locale } }))
      : await unwrap(api.POST('/customers', {
        body: { name: form.name, kind: form.kind, contactEmail: form.contactEmail, locale: form.locale, ...(form.ownerEmail ? { owner: { email: form.ownerEmail, name: form.ownerName || undefined } } : {}) },
      }))
    emit('saved', saved)
    emit('close')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <FormDialog :title="customer ? t('customers.edit') : t('customers.new')" :busy="busy" :error="error" :submit-label="customer ? t('common.save') : t('customers.create')" @close="emit('close')" @submit="submit">
    <TextField v-model="form.name" :label="t('customers.name')" required />
    <div class="form-row">
      <SelectField v-model="form.kind" :label="t('customers.kind')" :options="[{ value: 'company', label: t('customers.kind_company') }, { value: 'person', label: t('customers.kind_person') }]" />
      <SelectField v-model="form.locale" :label="t('customers.locale')" :options="LOCALES.map((l) => ({ value: l, label: t(`lang.${l}`) }))" />
    </div>
    <TextField v-model="form.contactEmail" type="email" :label="t('customers.contact_email')" required />
    <template v-if="!customer">
      <TextField v-model="form.ownerEmail" type="email" :label="t('customers.owner_email')" :hint="t('customers.owner_hint')" />
      <TextField v-if="form.ownerEmail" v-model="form.ownerName" :label="t('customers.owner_name')" />
    </template>
  </FormDialog>
</template>
