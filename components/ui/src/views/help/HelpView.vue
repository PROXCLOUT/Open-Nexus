<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { LifeBuoy, Send, Inbox } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { allServices, allSubscriptions, type HelpRow } from '@/api/lists'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import Dialog from '@/components/ui/Dialog.vue'
import CodeBlock from '@/components/ui/CodeBlock.vue'
import type { S } from '@/api/types'

const { t } = useI18n()
const { can, simple } = useAuth()
const { push } = useToasts()
const operator = computed(() => can('help.manage'))

// Customer: form + own requests
const subs = ref<Option[]>([])
const svcs = ref<{ id: string; subscriptionId: string; name: string }[]>([])
const form = reactive({ subscriptionId: '', serviceId: '', subject: '', message: '' })
const sending = ref(false)
const formError = ref('')
onMounted(async () => {
  if (operator.value) return
  subs.value = (await allSubscriptions().catch(() => [])).map((s) => ({ value: s.id, label: s.name }))
  form.subscriptionId = subs.value[0]?.value ?? ''
  svcs.value = (await allServices().catch(() => [])).map((s) => ({ id: s.id, subscriptionId: s.subscriptionId, name: s.name }))
})
const serviceOptions = computed(() => svcs.value.filter((s) => s.subscriptionId === form.subscriptionId).map((s) => ({ value: s.id, label: s.name })))

const mine = useTable<HelpRow>(async (p) => (operator.value ? { items: [], total: 0, page: 1, perPage: p.perPage } : unwrap(api.GET('/help-requests', { params: { query: query(p) } }))), { perPage: 10, sort: '-createdAt' })
const subName = (id: string) => subs.value.find((s) => s.value === id)?.label ?? ''
async function send() {
  sending.value = true
  formError.value = ''
  try {
    await unwrap(api.POST('/subscriptions/{subscriptionId}/help-requests', { params: { path: { subscriptionId: form.subscriptionId } }, body: { subject: form.subject, message: form.message, serviceId: form.serviceId || null } }))
    push(t('help.sent'))
    form.subject = ''
    form.message = ''
    form.serviceId = ''
    void mine.reload()
  } catch (e) { formError.value = errorMessage(e) } finally { sending.value = false }
}
const mineColumns = computed(() => [
  { key: 'subject', label: t('help.subject') },
  { key: 'status', label: t('common.status') },
  { key: 'createdAt', label: t('common.created'), hideSmall: true },
])

// Operator: inbox
const filters = ref<Record<string, string>>({ status: 'open' })
const inbox = useTable<S['OperatorHelpRequest']>(async (p) => (operator.value
  ? unwrap(api.GET('/system/help-requests', { params: { query: query(p) } }))
  : { items: [], total: 0, page: 1, perPage: p.perPage }), { sort: '-createdAt', filters })
const inboxColumns = computed(() => [
  { key: 'subject', label: t('help.subject') },
  { key: 'customerName', label: t('subscriptions.customer'), hideSmall: true },
  { key: 'status', label: t('common.status') },
  { key: 'createdAt', label: t('common.created'), sortable: true, hideSmall: true },
])
const open = ref<S['OperatorHelpRequest'] | null>(null)
const reply = ref('')
const nextStatus = ref<S['HelpStatus']>('in_progress')
const answering = ref(false)
const answerError = ref('')
function show(r: S['OperatorHelpRequest']) { open.value = r; reply.value = r.reply ?? ''; nextStatus.value = r.status === 'open' ? 'in_progress' : r.status; answerError.value = '' }
async function answer() {
  if (!open.value) return
  answering.value = true
  answerError.value = ''
  try {
    await unwrap(api.PATCH('/system/help-requests/{helpRequestId}', { params: { path: { helpRequestId: open.value.id } }, body: { status: nextStatus.value, ...(reply.value ? { reply: reply.value } : {}) } }))
    push(t('help.updated'))
    open.value = null
    void inbox.reload()
  } catch (e) { answerError.value = errorMessage(e) } finally { answering.value = false }
}
const ctx = (r: S['OperatorHelpRequest']) => JSON.stringify({ service: r.context.service, deployments: r.context.deployments, jobErrors: r.context.jobErrors, domains: r.context.domains, locale: r.context.locale, userAgent: r.context.userAgent }, null, 2)
</script>

<template>
  <PageHeader :title="t('help.title')" :subtitle="operator ? t('help.subtitle.operator') : simple ? t('help.subtitle.simple') : t('help.subtitle')" />

  <ListView v-if="operator" :table="inbox" :columns="inboxColumns" :row-key="(r) => r.id" :caption="t('help.title')" :empty-title="t('help.inbox_empty')" :empty-text="t('help.inbox_empty_hint')" :empty-icon="Inbox" :filtered="filters.status !== 'open'">
    <template #filters><SelectField v-model="filters.status" class="flt" :label="t('common.status')" :empty="t('common.all')" :options="['open', 'in_progress', 'resolved'].map((s) => ({ value: s, label: t(`status.help.${s}`) }))" /></template>
    <template #cell-subject="{ row }"><button type="button" class="linkbtn" @click="show(row)">{{ row.subject }}</button><div class="small muted">{{ subName(row.subscriptionId) }}</div></template>
    <template #cell-status="{ row }"><StatusBadge kind="help" :value="row.status" /></template>
    <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt) }}</template>
  </ListView>

  <div v-else class="cols-2 top">
    <Card :title="simple ? t('help.form_title.simple') : t('help.form_title')">
      <form class="form" @submit.prevent="send">
        <SelectField v-if="subs.length > 1" v-model="form.subscriptionId" :label="t('backups.subscription')" :options="subs" required />
        <SelectField v-if="serviceOptions.length && !simple" v-model="form.serviceId" :label="t('help.service')" :options="serviceOptions" :empty="t('help.service_none')" />
        <TextField v-model="form.subject" :label="t('help.subject')" required />
        <TextField v-model="form.message" :label="simple ? t('help.message.simple') : t('help.message')" multiline :rows="6" required />
        <p v-if="formError" class="err" role="alert">{{ formError }}</p>
        <div><Button type="submit" variant="primary" :icon="Send" :busy="sending" :disabled="!form.subscriptionId || !form.subject || !form.message">{{ t('help.send') }}</Button></div>
      </form>
    </Card>
    <div class="stack">
      <h2>{{ t('help.mine') }}</h2>
      <ListView :table="mine" :columns="mineColumns" :row-key="(r) => r.id" :caption="t('help.mine')" :empty-title="t('help.mine_empty')" :empty-icon="LifeBuoy" :searchable="false">
        <template #cell-subject="{ row }">
          <strong>{{ row.subject }}</strong><div class="small muted">{{ subName(row.subscriptionId) }}</div>
          <p v-if="row.reply" class="reply small"><strong>{{ t('help.reply') }}</strong> {{ row.reply }}</p>
        </template>
        <template #cell-status="{ row }"><div class="stack-s"><StatusBadge kind="help" :value="row.status" /><span class="small muted">{{ t(`help.status.${row.status}`) }}</span></div></template>
        <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt, 'short') }}</template>
      </ListView>
    </div>
  </div>

  <Dialog v-if="open" :title="open.subject" size="l" @close="open = null">
    <p class="small muted">{{ open.customerName }} · {{ open.subscriptionName }} · {{ open.createdBy }} · {{ formatDate(open.createdAt) }}</p>
    <p class="msg">{{ open.message }}</p>
    <details>
      <summary>{{ t('help.context') }}</summary>
      <CodeBlock :text="ctx(open)" :label="t('help.context')" max-height="14rem" />
      <template v-if="open.context.logs?.length"><h3 class="small">{{ t('logs.title') }}</h3><CodeBlock :text="open.context.logs.join('\n')" :label="t('logs.title')" max-height="14rem" /></template>
    </details>
    <form id="ans" class="form" @submit.prevent="answer">
      <SelectField v-model="nextStatus" :label="t('common.status')" :options="['open', 'in_progress', 'resolved'].map((s) => ({ value: s, label: t(`status.help.${s}`) }))" />
      <TextField v-model="reply" :label="t('help.reply')" multiline :rows="4" />
      <p v-if="answerError" class="err" role="alert">{{ answerError }}</p>
    </form>
    <template #footer>
      <Button variant="ghost" @click="open = null">{{ t('common.cancel') }}</Button>
      <Button variant="primary" type="submit" form="ans" :busy="answering">{{ t('help.answer') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.flt { min-width: 10rem; }
.top { align-items: start; }
.msg { white-space: pre-wrap; overflow-wrap: anywhere; }
.reply { margin: var(--sp-2) 0 0; padding: var(--sp-2) var(--sp-3); background: var(--surface-2); border-radius: var(--radius); white-space: pre-wrap; }
.linkbtn { all: unset; cursor: pointer; font-weight: 600; color: var(--accent); }
.linkbtn:hover { text-decoration: underline; }
.linkbtn:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
details { margin: var(--sp-2) 0; }
summary { cursor: pointer; font-weight: 600; min-height: var(--touch); display: flex; align-items: center; }
</style>
