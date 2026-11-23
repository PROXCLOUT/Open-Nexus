<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Sparkles, ShieldCheck, KeyRound, Plus, Trash2, ShieldAlert } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatCount, formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import LocationBadge from '@/components/domain/LocationBadge.vue'
import Card from '@/components/ui/Card.vue'
import Meter from '@/components/ui/Meter.vue'
import Button from '@/components/ui/Button.vue'
import Dialog from '@/components/ui/Dialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import ModelCard from '@/components/customer/ModelCard.vue'
import DataFlow from '@/components/customer/DataFlow.vue'
import FriendlyEmpty from '@/components/customer/FriendlyEmpty.vue'
import type { S } from '@/api/types'

/** Customer view of AI: assigned models with local/external badges, consent for external models, usage, API keys (shown once). */
const props = defineProps<{ subscriptionId: string }>()
const { t } = useI18n()
const { can, isOperator, simple } = useAuth()
const { showSecrets } = useDialogs()
const { push } = useToasts()

const { data: ai, loading, error, reload } = useLoad(() => unwrap(api.GET('/subscriptions/{subscriptionId}/ai', { params: { path: { subscriptionId: props.subscriptionId } } })))
const keys = useLoad(() => unwrap(api.GET('/subscriptions/{subscriptionId}/ai/keys', { params: { path: { subscriptionId: props.subscriptionId }, query: query({ perPage: 50, sort: '-createdAt' }) } })))

const external = computed(() => (ai.value?.models ?? []).filter((m) => m.location === 'external'))
const used = computed(() => (ai.value?.usage.tokensIn ?? 0) + (ai.value?.usage.tokensOut ?? 0))
const needsConsent = computed(() => !!ai.value?.consentRequired && external.value.length > 0)

// Consent
const consenting = ref(false)
const consentError = ref('')
const consentBusy = ref(false)
const providers = computed(() => [...new Set(external.value.map((m) => m.providerName ?? ''))].filter(Boolean))

async function providerIds(): Promise<string[]> {
  const known = external.value.map((m) => (m as S['AiModelRef'] & { providerId?: string }).providerId).filter((x): x is string => !!x)
  if (known.length) return [...new Set(known)]
  if (!isOperator.value) return []
  const list = await unwrap(api.GET('/system/ai/providers', { params: { query: query({ perPage: 100 }) } }))
  return list.items.filter((p) => providers.value.includes(p.name)).map((p) => p.id)
}
async function consent() {
  consentBusy.value = true
  consentError.value = ''
  try {
    const ids = await providerIds()
    if (!ids.length) { consentError.value = t('ai.consent.provider_unknown'); return }
    await unwrap(api.POST('/subscriptions/{subscriptionId}/ai/consent', { params: { path: { subscriptionId: props.subscriptionId } }, body: { providerIds: ids } }))
    consenting.value = false
    push(t('ai.consent.granted'))
    await reload()
  } catch (e) { consentError.value = errorMessage(e) } finally { consentBusy.value = false }
}
const revoking = ref(false)
const revoke = async () => {
  await unwrap(api.DELETE('/subscriptions/{subscriptionId}/ai/consent', { params: { path: { subscriptionId: props.subscriptionId } } }))
  push(t('ai.consent.revoked'))
  await reload()
}

// Keys
const creating = ref(false)
const keyName = ref('')
const keyBusy = ref(false)
const keyError = ref('')
const removing = ref<S['AiKey'] | null>(null)
async function createKey() {
  keyBusy.value = true
  keyError.value = ''
  try {
    const created = await unwrap(api.POST('/subscriptions/{subscriptionId}/ai/keys', { params: { path: { subscriptionId: props.subscriptionId } }, body: { name: keyName.value } }))
    creating.value = false
    keyName.value = ''
    showSecrets({ title: t('ai.keys.created_title'), secrets: { [t('ai.keys.key')]: created.key }, text: t('cust.ai.key_once') })
    await keys.reload()
  } catch (e) { keyError.value = errorMessage(e) } finally { keyBusy.value = false }
}
const removeKey = (k: S['AiKey']) => async () => {
  await unwrap(api.DELETE('/subscriptions/{subscriptionId}/ai/keys/{keyId}', { params: { path: { subscriptionId: props.subscriptionId, keyId: k.id } } }))
  push(t('ai.keys.revoked'))
  await keys.reload()
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!ai" :lines="6" @retry="reload">
    <div v-if="ai" class="stack">
      <FriendlyEmpty v-if="!ai.enabled || !ai.models.length" :icon="Sparkles" :title="t('ai.none')" :text="simple ? t('ai.none_hint.simple') : t('ai.none_hint')">
        <Button variant="primary" to="/help">{{ t('overview.ask_help') }}</Button>
      </FriendlyEmpty>
      <template v-else>
        <div v-if="needsConsent" class="banner" role="alert">
          <ShieldAlert :size="20" aria-hidden="true" />
          <div class="grow">
            <strong>{{ simple ? t('cust.ai.needed') : t('ai.consent.needed') }}</strong>
            <p class="small">{{ simple ? t('cust.ai.needed_hint', { providers: providers.join(', ') }) : t('ai.consent.needed_hint', { providers: providers.join(', ') }) }}</p>
          </div>
          <Button v-if="can('ai.consent')" variant="primary" @click="consenting = true">{{ simple ? t('cust.ai.review') : t('ai.consent.review') }}</Button>
        </div>
        <p v-else-if="ai.externalDataConsent && external.length" class="okline">
          <ShieldCheck :size="16" aria-hidden="true" /> {{ t('ai.consent.given', { date: formatDate(ai.externalDataConsent.acceptedAt, 'short') }) }}
          <Button v-if="can('ai.consent')" size="s" variant="ghost" @click="revoking = true">{{ t('ai.consent.revoke') }}</Button>
        </p>

        <div class="cols-2">
          <Card :title="t('ai.assigned_models')">
            <ul class="plain stack-s">
              <li v-for="m in ai.models" :key="m.id">
                <ModelCard :name="m.displayName" :location="m.location" :provider="m.providerName" :is-default="m.id === ai.defaultModelId" />
              </li>
            </ul>
            <p class="small muted top">{{ t('ai.purposes_label') }}: {{ ai.purposes.map((p) => t(`ai.purpose.${p}`)).join(', ') }}</p>
          </Card>
          <Card :title="t('ai.usage.title')">
            <Meter :label="simple ? t('cust.meter.ai') : t('ai.usage.tokens')" :value="used" :max="ai.monthlyTokenQuota" :text="simple && ai.monthlyTokenQuota ? t('cust.meter.percent', { percent: Math.round((used / ai.monthlyTokenQuota) * 100) }) : ai.monthlyTokenQuota ? `${formatCount(used)} / ${formatCount(ai.monthlyTokenQuota)}` : t('ai.usage.unlimited', { count: formatCount(used) })" />
            <p class="small muted top">{{ t('ai.usage.month_requests', { month: ai.usage.month, requests: ai.usage.requests }) }}</p>
          </Card>
        </div>

        <Card v-if="can('ai.keys.manage') && !simple" :title="t('ai.keys.title')">
          <template #actions><Button size="s" :icon="Plus" @click="creating = true">{{ t('ai.keys.new') }}</Button></template>
          <p class="small muted">{{ t('ai.keys.intro') }}</p>
          <CopyField v-if="ai.gatewayUrl" :label="t('ai.keys.gateway')" :value="ai.gatewayUrl" />
          <LoadState :loading="keys.loading.value" :error="keys.error.value" :ready="!!keys.data.value">
            <ul v-if="keys.data.value?.items.length" class="plain keylist">
              <li v-for="k in keys.data.value.items" :key="k.id">
                <KeyRound :size="16" aria-hidden="true" />
                <div class="grow"><strong>{{ k.name }}</strong> <code>{{ k.prefix }}…</code>
                  <span class="small muted"> · {{ k.lastUsedAt ? t('ai.keys.last_used', { date: formatDate(k.lastUsedAt, 'short') }) : t('ai.keys.never_used') }}</span></div>
                <StatusBadge kind="aikey" :value="k.status" />
                <Button v-if="k.status === 'active'" size="s" variant="ghost" :icon="Trash2" @click="removing = k">{{ t('ai.keys.revoke') }}</Button>
              </li>
            </ul>
            <p v-else class="muted small">{{ t('ai.keys.empty') }}</p>
          </LoadState>
        </Card>
      </template>
    </div>
  </LoadState>

  <Dialog v-if="consenting" :title="simple ? t('cust.ai.consent_title', { providers: providers.join(', ') }) : t('ai.consent.title')" @close="consenting = false">
    <template v-if="simple">
      <p>{{ t('cust.ai.consent_text', { providers: providers.join(', ') }) }}</p>
      <div class="flows">
        <DataFlow location="local" />
        <DataFlow v-for="p in providers" :key="p" location="external" :provider="p" />
      </div>
      <ul class="plain stack-s"><li v-for="m in external" :key="m.id"><ModelCard :name="m.displayName" :location="m.location" :provider="m.providerName" /></li></ul>
      <p class="small muted">{{ t('cust.ai.consent_safe') }}</p>
    </template>
    <template v-else>
      <p>{{ t('ai.consent.text', { providers: providers.join(', ') }) }}</p>
      <ul>
        <li v-for="m in external" :key="m.id">{{ m.displayName }} <LocationBadge :location="m.location" :provider="m.providerName" compact /></li>
      </ul>
      <p class="small muted">{{ t('ai.consent.redaction') }}</p>
    </template>
    <p v-if="consentError" class="err" role="alert">{{ consentError }}</p>
    <template #footer>
      <Button variant="ghost" @click="consenting = false">{{ simple ? t('cust.ai.decline') : t('common.cancel') }}</Button>
      <Button variant="primary" :busy="consentBusy" @click="consent">{{ simple ? t('cust.ai.agree') : t('ai.consent.accept') }}</Button>
    </template>
  </Dialog>
  <ConfirmDialog v-if="revoking" :title="t('ai.consent.revoke')" :text="t('ai.consent.revoke_text')" :confirm-label="t('ai.consent.revoke')" danger :action="revoke" @close="revoking = false" />
  <FormDialog v-if="creating" :title="t('ai.keys.new')" :busy="keyBusy" :error="keyError" size="s" :submit-label="t('ai.keys.create')" @close="creating = false" @submit="createKey">
    <TextField v-model="keyName" :label="t('ai.keys.name')" :hint="t('cust.ai.key_name_hint')" :help="t('cust.ai.key_help')" :example="t('cust.ai.key_name_example')" required />
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('ai.keys.revoke')" :text="t('ai.keys.revoke_text', { name: removing.name })" :confirm-label="t('ai.keys.revoke')" danger :action="removeKey(removing)" @close="removing = null" />
</template>

<style scoped>
.banner { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); flex-wrap: wrap; }
.banner p { margin: 0; }
.okline { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); margin: 0; flex-wrap: wrap; }
.top { margin: var(--sp-3) 0 0; }
.flows { display: grid; gap: var(--sp-3); padding: var(--sp-3); border-radius: var(--radius); background: var(--surface-2); }
.keylist { display: grid; gap: var(--sp-2); margin-top: var(--sp-3); }
.keylist li { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-2) 0; border-top: 1px solid var(--border); flex-wrap: wrap; }
</style>
