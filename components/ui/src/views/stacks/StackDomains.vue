<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Globe, Hourglass, Network, Plus, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { api, ApiError, errorMessage, query, unwrap, useLoad } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { EXPIRY_PRESETS, expiryFor, labelProblem, normalizeLabel, type ExpiryPreset } from '@/utils/temporary'
import DomainDnsPanel from '@/components/domain/DomainDnsPanel.vue'
import LoadState from '@/components/domain/LoadState.vue'
import TemporaryBadge from '@/components/domain/TemporaryBadge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import Dialog from '@/components/ui/Dialog.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import TextField from '@/components/ui/TextField.vue'
import { isNoServerDomain } from './stacks'
import type { ComposeStack, Domain, S } from '@/api/types'

/**
 * Domains of the stack: they all point at the ONE routed service. An own domain needs the ownership proof (TXT record) first;
 * a temporary address needs a ready server domain and works at once.
 */
const props = defineProps<{ stack: ComposeStack; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { push } = useToasts()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()

const list = useLoad(() => unwrap(api.GET('/stacks/{stackId}/domains', { params: { path: { stackId: props.stack.id } } })))
const noRoute = computed(() => !props.stack.config?.route)

// own domain
const adding = ref(false)
const hostname = ref('')
const busy = ref(false)
const error = ref('')
const proof = ref<Domain>()
async function add() {
  busy.value = true
  error.value = ''
  try {
    const created = await unwrap(api.POST('/stacks/{stackId}/domains', { params: { path: { stackId: props.stack.id } }, body: { hostname: hostname.value.trim().toLowerCase() } }))
    adding.value = false
    hostname.value = ''
    proof.value = created // the TXT record to set is shown right away
    push(t('stacks.domains.added'))
    void list.reload()
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function verify(d: Domain) { void run(() => unwrap(api.POST('/domains/{domainId}/verify', { params: { path: { domainId: d.id } } })), t('domains.verify_done'), () => list.reload()) }
function remove(d: Domain) {
  confirmPlan({
    title: t('domains.delete_title', { hostname: d.hostname }),
    request: (confirm) => api.DELETE('/domains/{domainId}', { params: { path: { domainId: d.id } }, body: { confirm } }),
    onDone: () => { push(t('domains.deleted')); void list.reload(); emit('changed') },
  })
}

// temporary address
const issuing = ref(false)
const serverDomains = ref<S['ServerDomain'][]>([])
const tmp = reactive({ serverDomainId: '', label: '', expiry: '7d' as ExpiryPreset })
const tmpError = ref('')
const tmpCalm = ref(false)
onMounted(async () => { try { serverDomains.value = (await unwrap(api.GET('/server-domains', { params: { query: query({ perPage: 50, sort: 'hostname' }) } }))).items.filter((d) => d.status === 'ready') } catch { /* the server decides; the default domain is used */ } })
function openIssue() { issuing.value = true; tmpError.value = ''; tmpCalm.value = false; tmp.label = ''; tmp.serverDomainId = serverDomains.value.find((d) => d.isDefault)?.id ?? '' }
const labelError = computed(() => { const l = normalizeLabel(tmp.label); const p = l ? labelProblem(l) : null; return p ? t(`temporary.err.${p}`) : '' })
async function issue() {
  if (labelError.value) return
  busy.value = true
  tmpError.value = ''
  tmpCalm.value = false
  try {
    await unwrap(api.POST('/stacks/{stackId}/temporary-addresses', { params: { path: { stackId: props.stack.id } }, body: { ...(tmp.serverDomainId ? { serverDomainId: tmp.serverDomainId } : {}), ...(tmp.label ? { label: normalizeLabel(tmp.label) } : {}), expiresAt: expiryFor(tmp.expiry) } }))
    issuing.value = false
    push(t('temporary.issued'))
    void list.reload()
    emit('changed')
  } catch (e) {
    // no ready server domain is not a failure of the stack: say what to do
    if (e instanceof ApiError && isNoServerDomain(e.problem.code)) tmpCalm.value = true
    else tmpError.value = errorMessage(e)
  } finally { busy.value = false }
}
</script>

<template>
  <Card :title="t('stacks.domains.title')" data-test="stack-domains">
    <template v-if="canManage" #actions>
      <Button :icon="Hourglass" data-test="stack-domain-temp" @click="openIssue">{{ t('temporary.issue') }}</Button>
      <Button variant="primary" :icon="Plus" data-test="stack-domain-add" @click="adding = true">{{ t('domains.add') }}</Button>
    </template>
    <div class="stack">
      <p class="small muted">{{ t('stacks.domains.intro') }}</p>
      <p v-if="noRoute" class="note" role="status">{{ t('stacks.domains.no_route') }}</p>
      <LoadState :loading="list.loading.value" :error="list.error.value" :ready="!!list.data.value" :lines="3" @retry="list.reload">
        <EmptyState v-if="!list.data.value?.items.length" :icon="Globe" :title="t('stacks.domains.empty')" :text="t('stacks.domains.empty_hint')" />
        <div v-else class="scroll">
          <table class="tbl">
            <caption class="sr-only">{{ t('stacks.domains.title') }}</caption>
            <thead><tr><th scope="col">{{ t('domains.hostname') }}</th><th scope="col">{{ t('domains.verification') }}</th><th scope="col">{{ t('domains.certificate') }}</th><th v-if="canManage" scope="col" class="end">{{ t('common.actions') }}</th></tr></thead>
            <tbody>
              <tr v-for="d in list.data.value.items" :key="d.id">
                <th scope="row"><RouterLink :to="`/domains/${d.id}`">{{ d.hostname }}</RouterLink> <TemporaryBadge v-if="d.kind === 'temporary'" :expires-at="d.expiresAt" /></th>
                <td><StatusBadge kind="verification" :value="d.verification.status" /></td>
                <td><StatusBadge kind="certificate" :value="d.certificate" /></td>
                <td v-if="canManage" class="end">
                  <div class="row end">
                    <Button v-if="d.verification.status !== 'verified'" size="s" variant="ghost" :icon="Network" @click="proof = d">{{ t('stacks.domains.dns') }}</Button>
                    <Button v-if="d.verification.status !== 'verified'" size="s" variant="ghost" :icon="ShieldCheck" @click="verify(d)">{{ t('domains.check_now') }}</Button>
                    <Button size="s" variant="ghost" :icon="Trash2" @click="remove(d)">{{ t('common.delete') }}</Button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </LoadState>
    </div>
  </Card>

  <FormDialog v-if="adding" :title="t('domains.add')" :busy="busy" :error="error" :disabled="hostname.trim() === ''" size="s" @close="adding = false" @submit="add">
    <p class="small muted">{{ t('stacks.domains.add_text') }}</p>
    <TextField v-model="hostname" :label="t('domains.hostname')" :example="t('stacks.domains.example')" mono required autocomplete="off" />
  </FormDialog>

  <Dialog v-if="proof" :title="t('stacks.domains.proof_title', { hostname: proof.hostname })" size="l" @close="proof = undefined">
    <p class="small muted">{{ t('stacks.domains.proof_text') }}</p>
    <DomainDnsPanel :domain="proof" @changed="list.reload()" />
  </Dialog>

  <FormDialog v-if="issuing" :title="t('temporary.issue')" :submit-label="t('temporary.issue_submit')" :busy="busy" :error="tmpError" :hide-submit="tmpCalm" size="m" @close="issuing = false" @submit="issue">
    <p v-if="tmpCalm" role="status" data-test="stack-domain-no-server-domain">{{ t('stacks.domains.no_server_domain') }}</p>
    <template v-else>
      <SelectField v-if="serverDomains.length" v-model="tmp.serverDomainId" :label="t('temporary.domain')" :options="serverDomains.map((d) => ({ value: d.id, label: d.hostname }))" :empty="t('stacks.domains.default_domain')" />
      <TextField v-model="tmp.label" :label="t('stacks.domains.label')" :hint="t('stacks.domains.label_hint')" :error="labelError" mono autocomplete="off" />
      <SelectField v-model="tmp.expiry" :label="t('temporary.expiry')" :options="EXPIRY_PRESETS.map((p) => ({ value: p, label: t(`temporary.preset.${p}`) }))" />
    </template>
  </FormDialog>
</template>

<style scoped>
.scroll { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: middle; }
.tbl thead th { color: var(--text-2); font-size: var(--fs-s); }
.end { text-align: end; }
.note { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); }
</style>
