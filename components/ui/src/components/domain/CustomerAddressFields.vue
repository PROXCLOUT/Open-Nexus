<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import { countryOptions, vatPrefixMismatch, type ProfileForm } from '@/utils/customerProfile'

/**
 * "Adresse & Steuer": the optional billing profile of a customer. Used in the customer dialog and in the customer's own address dialog.
 * `vatError` carries the server's message about the VAT ID; a mismatch of country and VAT prefix is shown while typing.
 */
const props = defineProps<{ form: ProfileForm; company: boolean; vatError?: string }>()
const { t, locale } = useI18n()
const countries = computed(() => countryOptions(locale.value))
const mismatch = computed(() => vatPrefixMismatch(props.form.vatId, props.form.country))
const vatMessage = computed(() => props.vatError || (mismatch.value ? t('customer.vat_country_mismatch', mismatch.value) : undefined))
</script>

<template>
  <fieldset class="addr">
    <legend>{{ t('customers.address_section') }}</legend>
    <p class="muted small">{{ t('customers.address_intro') }}</p>
    <TextField v-if="company" v-model="form.companyName" :label="t('customers.company_name')" :hint="t('customers.company_name_hint')" :example="t('customers.name_example')" autocomplete="organization" />
    <TextField v-model="form.addressLine1" :label="t('customers.address_line1')" :hint="t('customers.address_line1_hint')" :example="t('customers.address_line1_example')" autocomplete="address-line1" />
    <TextField v-model="form.addressLine2" :label="t('customers.address_line2')" :example="t('customers.address_line2_example')" autocomplete="address-line2" />
    <div class="form-row">
      <TextField v-model="form.postalCode" :label="t('customers.postal_code')" :example="t('customers.postal_code_example')" autocomplete="postal-code" />
      <TextField v-model="form.city" :label="t('customers.city')" :example="t('customers.city_example')" autocomplete="address-level2" />
    </div>
    <div class="form-row">
      <TextField v-model="form.region" :label="t('customers.region')" :hint="t('customers.region_hint')" autocomplete="address-level1" />
      <SelectField v-model="form.country" :label="t('customers.country')" :hint="t('customers.country_hint')" :empty="t('customers.country_empty')" :options="countries" />
    </div>
    <TextField
      v-model="form.vatId" :label="t('customers.vat_id')" :hint="t('customers.vat_id_hint')" :help="t('customers.vat_id_help')" :example="t('customers.vat_id_example')" :error="vatMessage" mono
    />
    <TextField v-model="form.billingEmail" type="email" :label="t('customers.billing_email')" :hint="t('customers.billing_email_hint')" autocomplete="off" />
  </fieldset>
</template>

<style scoped>
.addr { border: 0; padding: 0; margin: var(--sp-3) 0 0; display: grid; gap: var(--sp-3); }
.addr legend { font-weight: 600; padding: 0; margin-bottom: var(--sp-1); }
.addr p { margin: 0; }
</style>
