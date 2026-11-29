<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { LifeBuoy, Plus, Check, Ban } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'
import { useSubscriptionPick } from './useSubscriptionPick'

/**
 * Support access (ADR-0011): operators read customer content only with a time-limited, justified grant the customer can see and revoke.
 * Approving and creating ask for confirmation again (automatic); revoking is immediate.
 */
const { t } = useI18n()
const { push } = useToasts()
const { selected, options } = useSubscriptionPick()
const CONTENT = ['logs', 'env', 'database', 'backups', 'evidence', 'mail'] as const
const { data, loading, error, reload } = useLoad(async () => (selected.value ? (await unwrap(api.GET('/subscriptions/{subscriptionId}/support-access', { params: { path: { subscriptionId: selected.value }, query: query({ perPage: 50, sort: '-createdAt' }) } }))).items : []))
watch(selected, () => { void reload() })

const creating = ref(false)
const form = reactive({ scope: 'subscription', scopeId: '', reason: '', minutes: '60', content: [...CONTENT] as string[] })
const busy = ref(false)
const formError = ref('')
const revoking = ref<S['SupportAccessGrant'] | null>(null)
const valid = computed(() => form.reason.trim().length >= 5 && form.content.length > 0 && (form.scope === 'subscription' || !!form.scopeId))
const durations = ['15', '60', '240', '1440']

function open() { Object.assign(form, { scope: 'subscription', scopeId: '', reason: '', minutes: '60', content: [...CONTENT] }); formError.value = ''; creating.value = true }
async function create() {
  busy.value = true
  formError.value = ''
  try {
    const type = form.scope as 'subscription' | 'project' | 'environment'
    await unwrap(api.POST('/subscriptions/{subscriptionId}/support-access', {
      params: { path: { subscriptionId: selected.value } },
      body: { scope: { type, id: type === 'subscription' ? selected.value : form.scopeId }, reason: form.reason.trim(), durationMinutes: Number(form.minutes), contentTypes: form.content as S['SupportContentType'][] },
    }))
    creating.value = false
    push(t('support.grant.created'))
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
async function approve(g: S['SupportAccessGrant']) {
  try {
    await unwrap(api.POST('/subscriptions/{subscriptionId}/support-access/{grantId}/approve', { params: { path: { subscriptionId: selected.value, grantId: g.id } } }))
    push(t('support.grant.approved'))
    void reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}
const revoke = (g: S['SupportAccessGrant']) => async () => {
  await unwrap(api.DELETE('/subscriptions/{subscriptionId}/support-access/{grantId}', { params: { path: { subscriptionId: selected.value, grantId: g.id } } }))
  push(t('support.grant.revoked'))
  void reload()
}
</script>

<template>
  <Card :title="t('support.grant.title')">
    <template #actions><Button variant="primary" :icon="Plus" :disabled="!selected" @click="open">{{ t('support.grant.create') }}</Button></template>
    <p class="muted">{{ t('support.grant.intro.simple') }}</p>
    <SelectField v-if="options.length > 1" v-model="selected" :label="t('accountsec.pick')" :options="options" :hint="t('accountsec.pick_hint')" :help="t('accountsec.pick_help')" :example="t('accountsec.pick_example')" />
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="2" @retry="reload">
      <p v-if="data && !data.length" class="muted"><LifeBuoy :size="16" aria-hidden="true" /> {{ t('support.grant.none') }}</p>
      <ul v-else-if="data" class="plain list">
        <li v-for="g in data" :key="g.id">
          <div class="grow">
            <div class="top"><strong>{{ t(`support.grant.scope_${g.scope.type}`) }}<template v-if="g.scope.name"> · {{ g.scope.name }}</template></strong> <StatusBadge kind="supportgrant" :value="g.status" /></div>
            <div class="small">{{ g.reason }}</div>
            <div class="small muted">
              {{ g.contentTypes.map((c) => t(`support.content.${c}`)).join(', ') }} · {{ t('support.grant.until', { when: formatDate(g.expiresAt) }) }} ·
              {{ t(`support.grant.by_${g.grantedBy.type}`) }} · {{ t('support.grant.used', { count: g.useCount }) }}<template v-if="g.lastUsedAt"> ({{ formatDate(g.lastUsedAt) }})</template>
            </div>
          </div>
          <Button v-if="g.status === 'pending'" size="s" variant="primary" :icon="Check" @click="approve(g)">{{ t('support.grant.approve') }}</Button>
          <Button v-if="g.status === 'active' || g.status === 'pending'" size="s" variant="ghost" :icon="Ban" @click="revoking = g">{{ t('support.grant.revoke') }}</Button>
        </li>
      </ul>
    </LoadState>
      <section class="transparency" data-test="operator-transparency">
      <h4>{{ t('support.transparency.title') }}</h4>
      <p class="small muted">{{ t('support.transparency.access') }}</p>
      <p class="small muted">{{ t('support.transparency.deploy') }}</p>
      <p class="small muted">{{ t('support.transparency.log') }}</p>
    </section>
  </Card>

  <FormDialog v-if="creating" :title="t('support.grant.create')" :busy="busy" :error="formError" :disabled="!valid" :submit-label="t('support.grant.create')" size="l" @close="creating = false" @submit="create">
    <StepIntro :what="t('support.grant.what')" :next="t('support.grant.next')" />
    <SelectField
      v-model="form.scope" :label="t('support.grant.scope')" :hint="t('support.grant.scope_hint')" :help="t('support.grant.scope_help')" :example="t('support.grant.scope_example')"
      :options="['subscription', 'project', 'environment'].map((v) => ({ value: v, label: t(`support.grant.scope_${v}`) }))"
    />
    <TextField v-if="form.scope !== 'subscription'" v-model="form.scopeId" required mono :label="t('security.rules.scope_id')" :hint="t('security.rules.scope_id_hint')" :help="t('security.rules.scope_id_help')" :example="t('security.rules.scope_id_example')" />
    <TextField v-model="form.reason" multiline :rows="3" required :label="t('support.grant.reason')" :hint="t('support.grant.reason_hint')" :help="t('support.grant.reason_help')" :example="t('support.grant.reason_example')" />
    <SelectField
      v-model="form.minutes" :label="t('support.grant.duration')" :hint="t('support.grant.duration_hint')" :help="t('support.grant.duration_help')" :example="t('support.grant.duration_example')"
      :options="durations.map((v) => ({ value: v, label: t(`support.grant.duration_${v}`) }))"
    />
    <fieldset class="caps">
      <legend>{{ t('support.grant.content') }}</legend>
      <p class="small muted">{{ t('support.grant.content_hint') }}</p>
      <label v-for="c in CONTENT" :key="c" class="cap"><input v-model="form.content" type="checkbox" :value="c" /> {{ t(`support.content.${c}`) }}</label>
    </fieldset>
  </FormDialog>
  <ConfirmDialog v-if="revoking" :title="t('support.grant.revoke')" :text="t('support.grant.revoke_text')" :confirm-label="t('support.grant.revoke')" danger :action="revoke(revoking)" @close="revoking = null" @done="revoking = null" />
</template>

<style scoped>
.transparency { margin-top: var(--sp-4); padding-top: var(--sp-3); border-top: 1px solid var(--border); display: grid; gap: var(--sp-2); }
.transparency h4 { margin: 0; }
.list { display: grid; gap: var(--sp-2); margin-top: var(--sp-3); }
.list li { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); flex-wrap: wrap; }
.grow { flex: 1; min-width: 14rem; display: grid; gap: 2px; }
.top { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.caps { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-1); }
.caps legend { font-weight: 600; padding-inline: var(--sp-1); }
.cap { display: flex; gap: var(--sp-2); align-items: center; min-height: 2rem; }
p { margin-block: 0 var(--sp-2); }
</style>
