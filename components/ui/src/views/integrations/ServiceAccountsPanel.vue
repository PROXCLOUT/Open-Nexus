<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, KeyRound, Bot, Ban } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import Dialog from '@/components/ui/Dialog.vue'
import SecretDialog from '@/components/ui/SecretDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import PlanConfirm from '@/components/ui/PlanConfirm.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import type { S } from '@/api/types'

/** Service accounts: non-human identities for external systems that call the OpenNexus API. Capabilities are a subset of the creator's; tokens are shown once. */
type Account = S['ServiceAccount']
type Token = S['ServiceAccountToken']
const { t } = useI18n()
const { push } = useToasts()
const { capabilities, can } = useAuth()
const manage = computed(() => can('serviceaccount.manage'))

const table = useTable<Account>((p) => unwrap(api.GET('/system/service-accounts', { params: { query: query(p) } })), { sort: 'name' })
const columns = computed(() => [
  { key: 'name', label: t('common.name'), sortable: true },
  { key: 'scope', label: t('integrations.sa.scope'), hideSmall: true },
  { key: 'tokens', label: t('integrations.sa.tokens') },
  { key: 'lastUsedAt', label: t('integrations.sa.last_used'), sortable: true, hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])

/** What a service account may never hold (the server refuses it as well) */
const FORBIDDEN = ['serviceaccount.', 'integration.manage', 'approval.decide', 'audit.manage', 'support.']
const grantable = computed(() => [...capabilities.value].filter((c) => !FORBIDDEN.some((f) => c.startsWith(f) || c === f)).sort())
const search = ref('')
const shown = computed(() => grantable.value.filter((c) => c.includes(search.value.trim().toLowerCase())))

const editing = ref<Account | 'new' | null>(null)
const form = reactive({ name: '', description: '', capabilities: [] as string[], level: 'platform', ids: '', ipAllowlist: '', tokenTtlMax: '30', rateLimitPerMinute: '120', enabled: true })
const busy = ref(false)
const error = ref('')
const lines = (v: string) => v.split(/[\s,]+/).map((x) => x.trim()).filter(Boolean)

function open(a: Account | 'new') {
  editing.value = a
  error.value = ''
  search.value = ''
  if (a === 'new') Object.assign(form, { name: '', description: '', capabilities: [], level: 'platform', ids: '', ipAllowlist: '', tokenTtlMax: '30', rateLimitPerMinute: '120', enabled: true })
  else Object.assign(form, { name: a.name, description: a.description ?? '', capabilities: [...a.capabilities], level: a.scope.level, ids: (a.scope.ids ?? []).join('\n'), ipAllowlist: (a.ipAllowlist ?? []).join('\n'), tokenTtlMax: String(a.tokenTtlMax ?? 30), rateLimitPerMinute: String(a.rateLimitPerMinute ?? 120), enabled: a.enabled ?? true })
}
const toggleCap = (c: string) => { form.capabilities = form.capabilities.includes(c) ? form.capabilities.filter((x) => x !== c) : [...form.capabilities, c] }
async function save() {
  busy.value = true
  error.value = ''
  try {
    const body = {
      name: form.name, description: form.description || null, capabilities: form.capabilities, scope: { level: form.level as 'platform', ids: form.level === 'platform' ? [] : lines(form.ids) },
      ipAllowlist: lines(form.ipAllowlist), tokenTtlMax: Number(form.tokenTtlMax), rateLimitPerMinute: Number(form.rateLimitPerMinute), enabled: form.enabled,
    } as S['ServiceAccountInput']
    const e = editing.value
    if (e && e !== 'new') await unwrap(api.PUT('/system/service-accounts/{serviceAccountId}', { params: { path: { serviceAccountId: e.id } }, body }))
    else await unwrap(api.POST('/system/service-accounts', { body }))
    editing.value = null
    push(t('integrations.sa.saved'))
    void table.reload()
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
}

const removing = ref<Account | null>(null)

// Tokens of one account
const tokensOf = ref<Account | null>(null)
const tokens = ref<Token[]>([])
const tokenError = ref('')
async function loadTokens() {
  if (!tokensOf.value) return
  tokens.value = (await unwrap(api.GET('/system/service-accounts/{serviceAccountId}/tokens', { params: { path: { serviceAccountId: tokensOf.value.id }, query: query({ perPage: 100 }) } }))).items
}
async function openTokens(a: Account) { tokensOf.value = a; tokenError.value = ''; try { await loadTokens() } catch (e) { tokenError.value = errorMessage(e) } }
const issuing = ref(false)
const tokenForm = reactive({ name: '', days: '30', reminder: '7' })
const shownToken = ref('')
async function issue() {
  if (!tokensOf.value) return
  busy.value = true
  tokenError.value = ''
  try {
    const r = await unwrap(api.POST('/system/service-accounts/{serviceAccountId}/tokens', { params: { path: { serviceAccountId: tokensOf.value.id } }, body: { name: tokenForm.name, expiresInDays: Number(tokenForm.days), rotationReminderDays: tokenForm.reminder ? Number(tokenForm.reminder) : null } }))
    shownToken.value = r.token
    issuing.value = false
    await loadTokens()
    void table.reload()
  } catch (e) { tokenError.value = errorMessage(e) } finally { busy.value = false }
}
const revoking = ref<Token | null>(null)
const revoke = (tok: Token) => async () => {
  await unwrap(api.DELETE('/system/service-accounts/{serviceAccountId}/tokens/{serviceAccountTokenId}', { params: { path: { serviceAccountId: tokensOf.value!.id, serviceAccountTokenId: tok.id } } }))
  push(t('integrations.sa.revoked'))
  await loadTokens()
  void table.reload()
}
</script>

<template>
  <p class="muted small intro">{{ t('integrations.sa.intro') }}</p>
  <ListView :table="table" :columns="columns" :row-key="(a) => a.id" :caption="t('integrations.tab.accounts')" :empty-title="t('integrations.sa.empty')" :empty-text="t('integrations.sa.empty_hint')" :empty-icon="Bot" :searchable="false">
    <template #actions><Button v-if="manage" variant="primary" :icon="Plus" @click="open('new')">{{ t('integrations.sa.new') }}</Button></template>
    <template #empty-action><Button v-if="manage" variant="primary" :icon="Plus" @click="open('new')">{{ t('integrations.sa.new') }}</Button></template>
    <template #cell-name="{ row }">
      <div class="stack-s"><strong>{{ row.name }}</strong><span v-if="row.description" class="small muted">{{ row.description }}</span>
        <span class="small faint">{{ t('integrations.sa.capability_count', { n: row.capabilities.length }) }}</span></div>
    </template>
    <template #cell-scope="{ row }">
      {{ t(`integrations.sa.level.${row.scope.level}`) }}<span v-if="row.scope.ids?.length" class="small muted"> ({{ row.scope.ids.length }})</span>
      <Badge v-if="!row.ipAllowlist?.length" tone="warn">{{ t('integrations.sa.no_ip_limit') }}</Badge>
    </template>
    <template #cell-tokens="{ row }">
      <span class="row"><StatusBadge kind="serviceaccount" :value="row.enabled ? (row.activeTokens ? 'active' : 'unknown') : 'disabled'" /> <span class="small muted">{{ t('integrations.sa.active_tokens', { n: row.activeTokens }) }}</span></span>
    </template>
    <template #cell-lastUsedAt="{ row }">{{ row.lastUsedAt ? formatDate(row.lastUsedAt) : t('integrations.sa.never') }}</template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button size="s" variant="ghost" :icon="KeyRound" @click="openTokens(row)">{{ t('integrations.sa.tokens') }}</Button>
        <Button v-if="manage" size="s" variant="ghost" :icon="Pencil" @click="open(row)">{{ t('common.edit') }}</Button>
        <Button v-if="manage" size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
      </div>
    </template>
  </ListView>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('integrations.sa.new') : t('integrations.sa.edit')" size="l" :busy="busy" :error="error" @close="editing = null" @submit="save">
    <div class="form-row">
      <TextField v-model="form.name" :label="t('common.name')" :hint="t('integrations.sa.name_hint')" :example="t('integrations.sa.name_example')" required />
      <TextField v-model="form.description" :label="t('integrations.sa.description')" :hint="t('integrations.sa.description_hint')" />
    </div>
    <fieldset class="caps">
      <legend>{{ t('integrations.sa.capabilities') }}</legend>
      <p class="small muted">{{ t('integrations.sa.capabilities_hint') }} {{ t('integrations.sa.capabilities_help') }}</p>
      <input v-model="search" type="search" class="control" :placeholder="t('integrations.sa.capabilities_filter')" :aria-label="t('integrations.sa.capabilities_filter')" />
      <div class="caplist">
        <label v-for="c in shown" :key="c" class="cap"><input type="checkbox" :checked="form.capabilities.includes(c)" @change="toggleCap(c)" /> <code>{{ c }}</code></label>
      </div>
      <p class="small faint">{{ t('integrations.sa.capabilities_selected', { n: form.capabilities.length }) }}</p>
    </fieldset>
    <div class="form-row">
      <SelectField v-model="form.level" :label="t('integrations.sa.scope')" :hint="t('integrations.sa.scope_hint')" :help="t('integrations.sa.scope_help')" :options="['platform', 'customers', 'subscriptions'].map((x) => ({ value: x, label: t(`integrations.sa.level.${x}`) }))" />
      <TextField v-if="form.level !== 'platform'" v-model="form.ids" :label="t('integrations.sa.scope_ids')" :hint="t('integrations.sa.scope_ids_hint')" :example="t('integrations.sa.scope_ids_example')" mono multiline :rows="2" />
    </div>
    <TextField v-model="form.ipAllowlist" :label="t('integrations.sa.ip_allowlist')" :hint="t('integrations.sa.ip_allowlist_hint')" :help="t('integrations.sa.ip_allowlist_help')" :example="t('integrations.sa.ip_allowlist_example')" mono multiline :rows="2" />
    <div class="form-row">
      <TextField v-model="form.tokenTtlMax" type="number" :min="1" :max="90" :label="t('integrations.sa.ttl_max')" :hint="t('integrations.sa.ttl_max_hint')" :example="'30'" />
      <TextField v-model="form.rateLimitPerMinute" type="number" :min="1" :max="1200" :label="t('integrations.sa.rate')" :hint="t('integrations.sa.rate_hint')" :example="'120'" />
    </div>
    <Switch v-model="form.enabled" :label="t('integrations.sa.enabled')" :hint="t('integrations.sa.enabled_hint')" />
  </FormDialog>

  <Dialog v-if="tokensOf && !issuing" :title="t('integrations.sa.tokens_of', { name: tokensOf.name })" size="l" @close="tokensOf = null">
    <p class="small muted">{{ t('integrations.sa.tokens_intro', { days: tokensOf.tokenTtlMax ?? 30 }) }}</p>
    <p v-if="tokenError" class="err" role="alert">{{ tokenError }}</p>
    <table v-if="tokens.length" class="tbl">
      <caption class="sr-only">{{ t('integrations.sa.tokens') }}</caption>
      <thead><tr><th scope="col">{{ t('common.name') }}</th><th scope="col">{{ t('integrations.sa.prefix') }}</th><th scope="col">{{ t('common.status') }}</th><th scope="col">{{ t('integrations.sa.expires') }}</th><th scope="col">{{ t('integrations.sa.last_used') }}</th><th scope="col" /></tr></thead>
      <tbody>
        <tr v-for="tok in tokens" :key="tok.id">
          <td>{{ tok.name }}</td><td><code>{{ tok.prefix }}…</code></td><td><StatusBadge kind="serviceaccount" :value="tok.status" /></td>
          <td>{{ formatDate(tok.expiresAt) }}</td><td>{{ tok.lastUsedAt ? `${formatDate(tok.lastUsedAt)}${tok.lastUsedIp ? ` · ${tok.lastUsedIp}` : ''}` : t('integrations.sa.never') }}</td>
          <td class="end"><Button v-if="manage && tok.status === 'active'" size="s" variant="ghost" :icon="Ban" @click="revoking = tok">{{ t('integrations.sa.revoke') }}</Button></td>
        </tr>
      </tbody>
    </table>
    <p v-else class="muted">{{ t('integrations.sa.no_tokens') }}</p>
    <template #footer>
      <Button variant="ghost" @click="tokensOf = null">{{ t('common.close') }}</Button>
      <Button v-if="manage" variant="primary" :icon="Plus" @click="issuing = true; Object.assign(tokenForm, { name: '', days: String(Math.min(30, tokensOf.tokenTtlMax ?? 30)), reminder: '7' })">{{ t('integrations.sa.new_token') }}</Button>
    </template>
  </Dialog>
  <FormDialog v-if="tokensOf && issuing" :title="t('integrations.sa.new_token')" size="s" :busy="busy" :error="tokenError" :submit-label="t('integrations.sa.create_token')" @close="issuing = false" @submit="issue">
    <TextField v-model="tokenForm.name" :label="t('common.name')" :hint="t('integrations.sa.token_name_hint')" :example="t('integrations.sa.token_name_example')" required />
    <TextField v-model="tokenForm.days" type="number" :min="1" :max="tokensOf.tokenTtlMax ?? 90" :label="t('integrations.sa.token_days')" :hint="t('integrations.sa.token_days_hint', { max: tokensOf.tokenTtlMax ?? 90 })" required />
    <TextField v-model="tokenForm.reminder" type="number" :min="1" :max="60" :label="t('integrations.sa.token_reminder')" :hint="t('integrations.sa.token_reminder_hint')" :example="'7'" />
  </FormDialog>
  <SecretDialog v-if="shownToken" :title="t('integrations.sa.token_created')" :secrets="{ [t('integrations.sa.token')]: shownToken }" :text="t('integrations.sa.token_once')" @close="shownToken = ''" />
  <ConfirmDialog v-if="revoking" :title="t('integrations.sa.revoke_title')" :text="t('integrations.sa.revoke_text', { name: revoking.name })" :confirm-label="t('integrations.sa.revoke')" danger :action="revoke(revoking)" @close="revoking = null" @done="revoking = null" />
  <PlanConfirm v-if="removing" :title="t('integrations.sa.remove_title', { name: removing.name })" :request="(confirm) => api.DELETE('/system/service-accounts/{serviceAccountId}', { params: { path: { serviceAccountId: removing!.id } }, body: { confirm } })" @close="removing = null" @done="removing = null; table.reload()" />
</template>

<style scoped>
.intro { margin-bottom: var(--sp-3); }
.caps { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-2); }
.caps legend { font-weight: 600; padding-inline: var(--sp-1); }
.caplist { max-height: 14rem; overflow: auto; display: grid; gap: var(--sp-1); grid-template-columns: repeat(auto-fill, minmax(14rem, 1fr)); }
.cap { display: flex; gap: var(--sp-2); align-items: center; min-height: 1.75rem; }
.tbl { width: 100%; border-collapse: collapse; font-size: var(--fs-s); }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2); border-bottom: 1px solid var(--border); }
.tbl .end { text-align: end; }
</style>
