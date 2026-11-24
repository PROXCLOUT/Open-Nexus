<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { PlugZap, Save } from 'lucide-vue-next'
import { api, unwrap, useLoad, errorMessage } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import ConnectionBadge from './ConnectionBadge.vue'
import type { S } from '@/api/types'

/**
 * Billing connector settings. Keys are write-only: the form only shows that they are set (prefix and last four characters)
 * and sends them only when something was typed. Saving secrets needs a fresh confirmation (handled by the global interceptor).
 */
const { t } = useI18n()
const { push } = useToasts()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/system/billing')))

const form = reactive({
  enabled: false, provider: 'stripe', mode: 'test', publishableKey: '', secretKey: '', webhookSecret: '', currency: 'eur', taxMode: 'provider_automatic',
  pricesIncludeTax: true, invoicePrefix: '', graceDays: '14', reminderDays: '0, 3, 7, 10', graceEndingNoticeDays: '3', reconcileIntervalMinutes: '60',
})
watch(data, (d) => {
  if (!d) return
  Object.assign(form, {
    enabled: d.enabled, provider: d.provider, mode: d.mode, publishableKey: d.publishableKey ?? '', secretKey: '', webhookSecret: '', currency: d.currency,
    taxMode: d.taxMode ?? 'provider_automatic', pricesIncludeTax: d.pricesIncludeTax ?? true, invoicePrefix: d.invoicePrefix ?? '', graceDays: String(d.graceDays ?? 14), reminderDays: (d.reminderDays ?? [0, 3, 7, 10]).join(', '),
    graceEndingNoticeDays: String(d.graceEndingNoticeDays ?? 3), reconcileIntervalMinutes: String(d.reconcileIntervalMinutes ?? 60),
  })
}, { immediate: true })

const busy = ref(false)
const testing = ref(false)
const fail = ref('')
const connection = ref<S['BillingConnection']>()

const days = computed(() => form.reminderDays.split(',').map((x) => x.trim()).filter(Boolean).map(Number))
const remindersValid = computed(() => days.value.every((n) => Number.isInteger(n) && n >= 0 && n < Number(form.graceDays)))
const secretHint = (set: boolean | undefined, hint?: string | null) => (set ? t('billing.settings.secret_set', { hint: hint ?? '' }) : t('billing.settings.secret_unset'))

async function save() {
  busy.value = true
  fail.value = ''
  try {
    const body: S['BillingSettingsInput'] = {
      enabled: form.enabled, provider: form.provider as S['BillingProviderId'], mode: form.mode as S['BillingMode'], currency: form.currency.toLowerCase(),
      publishableKey: form.publishableKey || null, taxMode: form.taxMode as 'provider_automatic' | 'none', pricesIncludeTax: form.pricesIncludeTax, invoicePrefix: form.invoicePrefix.trim().toUpperCase() || null,
      graceDays: Number(form.graceDays), reminderDays: days.value, graceEndingNoticeDays: Number(form.graceEndingNoticeDays), reconcileIntervalMinutes: Number(form.reconcileIntervalMinutes),
      ...(form.secretKey ? { secretKey: form.secretKey } : {}), ...(form.webhookSecret ? { webhookSecret: form.webhookSecret } : {}),
    }
    await unwrap(api.PUT('/system/billing', { body }))
    push(t('billing.settings.saved'))
    form.secretKey = ''
    form.webhookSecret = ''
    await reload()
  } catch (e) { fail.value = errorMessage(e) } finally { busy.value = false }
}

async function test() {
  testing.value = true
  fail.value = ''
  try { connection.value = await unwrap(api.POST('/system/billing/test-connection')) } catch (e) { fail.value = errorMessage(e) } finally { testing.value = false }
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <form v-if="data" class="stack" @submit.prevent="save">
      <StepIntro :what="t('billing.settings.what')" :next="t('billing.settings.next')" />
      <Card :title="t('billing.settings.connection')">
        <div class="form">
          <Switch v-model="form.enabled" :label="t('billing.settings.enabled')" :hint="t('billing.settings.enabled_hint')" :help="t('billing.settings.enabled_help')" :example="t('billing.settings.enabled_example')" />
          <div class="two">
            <SelectField
              v-model="form.provider" :label="t('billing.settings.provider')" :options="[{ value: 'stripe', label: t('billing.provider.stripe') }, { value: 'invoice_ninja', label: t('billing.provider.invoice_ninja') }]"
              :hint="t('billing.settings.provider_hint')" :help="t('billing.settings.provider_help')" :example="t('billing.settings.provider_example')"
            />
            <SelectField
              v-model="form.mode" :label="t('billing.settings.mode')" :options="[{ value: 'test', label: t('billing.mode.test') }, { value: 'live', label: t('billing.mode.live') }]"
              :hint="t('billing.settings.mode_hint')" :help="t('billing.settings.mode_help')" :example="t('billing.settings.mode_example')"
            />
          </div>
          <TextField v-model="form.publishableKey" mono :label="t('billing.settings.publishable_key')" :hint="t('billing.settings.publishable_key_hint')" :help="t('billing.settings.publishable_key_help')" :example="t('billing.settings.publishable_key_example')" />
          <TextField
            v-model="form.secretKey" mono type="password" autocomplete="off" :label="t('billing.settings.secret_key')" :placeholder="secretHint(data.secretKeySet, data.secretKeyHint)"
            :hint="secretHint(data.secretKeySet, data.secretKeyHint)" :help="t('billing.settings.secret_key_help')" :example="t('billing.settings.secret_key_example')"
          />
          <TextField
            v-model="form.webhookSecret" mono type="password" autocomplete="off" :label="t('billing.settings.webhook_secret')" :placeholder="secretHint(data.webhookSecretSet)"
            :hint="secretHint(data.webhookSecretSet)" :help="t('billing.settings.webhook_secret_help')" :example="t('billing.settings.webhook_secret_example')"
          />
          <CopyField v-if="data.webhookUrl" :label="t('billing.settings.webhook_url')" :value="data.webhookUrl" />
          <div class="row">
            <Button :icon="PlugZap" :busy="testing" @click="test">{{ t('billing.settings.test') }}</Button>
            <ConnectionBadge :connection="connection ?? data.connection" />
          </div>
        </div>
      </Card>
      <Card :title="t('billing.settings.rules')">
        <div class="form">
          <div class="two">
            <TextField v-model="form.currency" mono :label="t('billing.settings.currency')" required :hint="t('billing.settings.currency_hint')" :help="t('billing.settings.currency_help')" :example="t('billing.settings.currency_example')" />
            <SelectField
              v-model="form.taxMode" :label="t('billing.settings.tax_mode')" :options="[{ value: 'provider_automatic', label: t('billing.settings.tax_auto') }, { value: 'none', label: t('billing.settings.tax_none') }]"
              :hint="t('billing.settings.tax_mode_hint')" :help="t('billing.settings.tax_mode_help')" :example="t('billing.settings.tax_mode_example')"
            />
          </div>
          <Switch v-model="form.pricesIncludeTax" :label="t('billing.settings.prices_include_tax')" :hint="t('billing.settings.prices_include_tax_hint')" :help="t('billing.settings.prices_include_tax_help')" :example="t('billing.settings.prices_include_tax_example')" />
          <TextField
            v-model="form.invoicePrefix" mono :label="t('billing.settings.invoice_prefix')" :hint="t('billing.settings.invoice_prefix_hint')" :help="t('billing.settings.invoice_prefix_help')" :example="t('billing.settings.invoice_prefix_example')"
          />
          <div class="two">
            <TextField v-model="form.graceDays" type="number" :min="1" :max="60" :label="t('billing.settings.grace_days')" :hint="t('billing.settings.grace_days_hint')" :help="t('billing.settings.grace_days_help')" :example="t('billing.settings.grace_days_example')" />
            <TextField
              v-model="form.reminderDays" :label="t('billing.settings.reminder_days')" :error="remindersValid ? undefined : t('billing.settings.reminder_days_invalid')"
              :hint="t('billing.settings.reminder_days_hint')" :help="t('billing.settings.reminder_days_help')" :example="t('billing.settings.reminder_days_example')"
            />
            <TextField v-model="form.graceEndingNoticeDays" type="number" :min="1" :max="14" :label="t('billing.settings.grace_notice')" :hint="t('billing.settings.grace_notice_hint')" :help="t('billing.settings.grace_notice_help')" :example="t('billing.settings.grace_notice_example')" />
            <TextField v-model="form.reconcileIntervalMinutes" type="number" :min="15" :max="1440" :label="t('billing.settings.reconcile')" :hint="t('billing.settings.reconcile_hint')" :help="t('billing.settings.reconcile_help')" :example="t('billing.settings.reconcile_example')" />
          </div>
        </div>
      </Card>
      <p v-if="fail" class="err" role="alert">{{ fail }}</p>
      <div class="row"><Button variant="primary" type="submit" :icon="Save" :busy="busy" :disabled="!remindersValid">{{ t('common.save') }}</Button></div>
    </form>
  </LoadState>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); max-width: 52rem; }
.two { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr)); }
.row { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
</style>
