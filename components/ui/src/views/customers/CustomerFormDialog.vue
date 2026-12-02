<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { Copy } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { LOCALES } from '@/i18n'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Button from '@/components/ui/Button.vue'
import CustomerAddressFields from '@/components/domain/CustomerAddressFields.vue'
import PasswordLinkResultDialog from '@/components/domain/PasswordLinkResultDialog.vue'
import { DEFAULT_LIFETIME, linkOptions, type PasswordLinkMode, type PasswordLinkResult } from '@/utils/passwordLink'
import { isVatProblem, profileBody, profileForm } from '@/utils/customerProfile'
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
const profile = reactive(profileForm(props.customer))
const busy = ref(false)
const error = ref('')
const vatError = ref('')
watch(() => [profile.vatId, profile.country], () => { vatError.value = '' }) // the server's verdict is about the old input

const linkResult = ref<{ result: PasswordLinkResult; name: string; mailRequested: boolean; saved: Customer } | null>(null)
const mode = ref<PasswordLinkMode>('email')
const submitLink = () => { mode.value = 'link'; void submit() }

async function submit() {
  busy.value = true
  error.value = ''
  vatError.value = ''
  const address = profileBody(profile, { creating: !props.customer, kind: form.kind })
  try {
    const saved = props.customer
      ? await unwrap(api.PATCH('/customers/{customerId}', { params: { path: { customerId: props.customer.id } }, body: { name: form.name, kind: form.kind, contactEmail: form.contactEmail, locale: form.locale, ...address } }))
      : await unwrap(api.POST('/customers', {
        body: { name: form.name, kind: form.kind, contactEmail: form.contactEmail, locale: form.locale, ...address, ...(form.ownerEmail ? { owner: { email: form.ownerEmail, name: form.ownerName || undefined, ...linkOptions(mode.value, DEFAULT_LIFETIME) } } : {}) },
      }))
    emit('saved', saved)
    const link = (saved as { ownerPasswordLink?: PasswordLinkResult }).ownerPasswordLink
    if (link && (link.url || !link.emailSent)) { linkResult.value = { result: link, name: form.ownerName || form.ownerEmail, mailRequested: mode.value === 'email', saved }; return }
    emit('close')
  } catch (e) {
    // a VAT problem sits at the field, everything else in the dialog's footer
    if (isVatProblem(e)) vatError.value = errorMessage(e)
    else error.value = errorMessage(e)
  } finally {
    busy.value = false
    mode.value = 'email'
  }
}
</script>

<template>
  <FormDialog v-if="!linkResult" :title="customer ? t('customers.edit') : t('customers.new')" :busy="busy" :error="error" :submit-label="customer ? t('common.save') : t('customers.create')" @close="emit('close')" @submit="submit">
    <TextField v-model="form.name" :label="t('customers.name')" :hint="t('customers.name_hint')" :example="t('customers.name_example')" required />
    <div class="form-row">
      <SelectField v-model="form.kind" :label="t('customers.kind')" :hint="t('customers.kind_hint')" :options="[{ value: 'company', label: t('customers.kind_company') }, { value: 'person', label: t('customers.kind_person') }]" />
      <SelectField v-model="form.locale" :label="t('customers.locale')" :hint="t('customers.locale_hint')" :options="LOCALES.map((l) => ({ value: l, label: t(`lang.${l}`) }))" />
    </div>
    <TextField v-model="form.contactEmail" type="email" :label="t('customers.contact_email')" :hint="t('customers.contact_hint')" required />
    <CustomerAddressFields :form="profile" :company="form.kind === 'company'" :vat-error="vatError" />
    <template v-if="!customer">
      <TextField v-model="form.ownerEmail" type="email" :label="t('customers.owner_email')" :hint="t('customers.owner_hint')" />
      <TextField v-if="form.ownerEmail" v-model="form.ownerName" :label="t('customers.owner_name')" />
    </template>
    <template v-if="!customer && form.ownerEmail" #footer-extra>
      <Button :icon="Copy" :disabled="busy || !form.name || !form.contactEmail" @click="submitLink">{{ t('pwlink.copy') }}</Button>
    </template>
  </FormDialog>
  <PasswordLinkResultDialog v-if="linkResult" :result="linkResult.result" :name="linkResult.name" :mail-requested="linkResult.mailRequested" customer-scope @close="emit('close')" />
</template>
