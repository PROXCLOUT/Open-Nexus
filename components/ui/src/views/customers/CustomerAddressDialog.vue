<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import FormDialog from '@/components/ui/FormDialog.vue'
import CustomerAddressFields from '@/components/domain/CustomerAddressFields.vue'
import { isVatProblem, profileBody, profileForm } from '@/utils/customerProfile'
import type { Customer } from '@/api/types'

/** Only the billing address and VAT ID of an existing customer: the self-service dialog of the customer's owner ("Rechnungsadresse ändern"). */
const props = defineProps<{ customer: Customer }>()
const emit = defineEmits<{ close: []; saved: [customer: Customer] }>()
const { t } = useI18n()

const profile = reactive(profileForm(props.customer))
const busy = ref(false)
const error = ref('')
const vatError = ref('')
watch(() => [profile.vatId, profile.country], () => { vatError.value = '' })

async function submit() {
  busy.value = true
  error.value = ''
  vatError.value = ''
  try {
    const saved = await unwrap(api.PATCH('/customers/{customerId}', { params: { path: { customerId: props.customer.id } }, body: profileBody(profile, { creating: false, kind: props.customer.kind }) }))
    emit('saved', saved)
    emit('close')
  } catch (e) {
    if (isVatProblem(e)) vatError.value = errorMessage(e)
    else error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <FormDialog :title="t('customers.address_edit')" :busy="busy" :error="error" @close="emit('close')" @submit="submit">
    <CustomerAddressFields :form="profile" :company="customer.kind === 'company'" :vat-error="vatError" />
  </FormDialog>
</template>
