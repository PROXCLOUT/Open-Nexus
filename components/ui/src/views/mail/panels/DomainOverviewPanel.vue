<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RefreshCw, KeyRound, Trash2, Save, Skull } from 'lucide-vue-next'
import { useRouter } from 'vue-router'
import { api, errorMessage, query, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import type { PurgeNowSpec } from '@/composables/usePurgeNow'
import { useToasts } from '@/composables/useToasts'
import { EXAMPLE, ampelTone, fillDnsValue } from '@/utils/mail'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import DiagnosisCard from '@/components/domain/DiagnosisCard.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import CopyField from '@/components/ui/CopyField.vue'
import DataTable from '@/components/ui/DataTable.vue'
import Meter from '@/components/ui/Meter.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

const props = defineProps<{ domain: S['MailDomain']; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t, te } = useI18n()
const router = useRouter()
const { simple, can } = useAuth()
const { confirmPlan, openPurgeNow } = useDialogs()
const purgeSpec = (): PurgeNowSpec => ({ kind: 'mailDomain', id: props.domain.id, name: props.domain.domain, onDone: () => { void router.push('/mail') } })
const { push } = useToasts()
const base = computed(() => ({ params: { path: { mailDomainId: props.domain.id } } }))

// Deliverability: the list is searched by domain name; "check now" returns a fresh report
const report = ref<S['MailDeliverability'] | null>(null)
const checking = ref(false)
const list = useLoad(async () => {
  const r = await unwrap(api.GET('/mail/deliverability', { params: { query: query({ q: props.domain.domain, perPage: 50 }) } }))
  report.value = r.items.find((i) => i.mailDomainId === props.domain.id) ?? null
  return r.items
})
async function checkNow() {
  checking.value = true
  try {
    report.value = await unwrap(api.POST('/mail/domains/{mailDomainId}/deliverability/check', base.value))
    push(t('mail.deliverability.checked'))
    emit('changed')
  } catch (e) { push(errorMessage(e), 'danger') } finally { checking.value = false }
}
const checks = computed(() => report.value?.checks ?? [])
const checkText = (id: string, suffix = '') => {
  const k = `mail.check.${id}`
  return simple.value && !suffix && te(`${k}.simple`) ? t(`${k}.simple`) : te(`${k}${suffix}`) ? t(`${k}${suffix}`) : ""
}
const ampel = (a: string) => (simple.value ? t(`mail.ampel.${a}.simple`) : t(`mail.ampel.${a}`))
const columns = computed(() => [
  { key: 'id', label: t('mail.deliverability.check') },
  { key: 'status', label: t('common.status') },
  { key: 'found', label: t('mail.deliverability.found'), hideSmall: true },
])
const dnsColumns = computed(() => [
  { key: 'type', label: t('mail.dns.type') },
  { key: 'name', label: t('mail.dns.name') },
  { key: 'value', label: t('mail.dns.value') },
])
const dnsRows = computed(() => (props.domain.requiredDnsRecords ?? []).map((r, i) => ({ ...r, key: `${i}`, value: fillDnsValue(r.value, props.domain.domain) })))

// Settings
const form = reactive({ dmarcPolicy: 'none', catchAll: '', allowExternalForwarding: false, defaultQuotaMB: '', maxMailboxes: '' })
watch(() => props.domain, (d) => Object.assign(form, {
  dmarcPolicy: d.dmarcPolicy, catchAll: d.catchAll ?? '', allowExternalForwarding: d.allowExternalForwarding ?? false,
  defaultQuotaMB: String(d.defaultQuotaMB ?? ''), maxMailboxes: d.maxMailboxes == null ? '' : String(d.maxMailboxes),
}), { immediate: true })
const saving = ref(false)
const formError = ref('')
async function save() {
  saving.value = true
  formError.value = ''
  try {
    await unwrap(api.PATCH('/mail/domains/{mailDomainId}', {
      ...base.value,
      body: {
        dmarcPolicy: form.dmarcPolicy as 'none' | 'quarantine' | 'reject',
        catchAll: form.catchAll.trim() || null,
        allowExternalForwarding: form.allowExternalForwarding,
        ...(form.defaultQuotaMB ? { defaultQuotaMB: Number(form.defaultQuotaMB) } : {}),
        maxMailboxes: form.maxMailboxes ? Number(form.maxMailboxes) : null,
      },
    }))
    push(t('mail.settings.saved'))
    emit('changed')
  } catch (e) { formError.value = errorMessage(e) } finally { saving.value = false }
}

function rotate() {
  confirmPlan({
    title: t('mail.dkim.rotate_title', { domain: props.domain.domain }),
    request: (confirm) => api.POST('/mail/domains/{mailDomainId}/dkim/rotate', { ...base.value, body: { confirm } }),
    onDone: () => { push(t('mail.dkim.rotated')); emit('changed') },
  })
}
function remove() {
  confirmPlan({
    title: t('mail.domain.delete_title', { domain: props.domain.domain }),
    request: (confirm) => api.DELETE('/mail/domains/{mailDomainId}', { ...base.value, body: { confirm } }),
    onDone: () => { push(t('mail.domain.deleted')); void router.push('/mail') },
    purgeNow: purgeSpec(),
  })
}
const dmarcOptions = computed(() => ['none', 'quarantine', 'reject'].map((v) => ({ value: v, label: t(`mail.dmarc.${v}`) })))
const dkimStatus = computed(() => t(`mail.dkim.status.${props.domain.dkim.status}`))
</script>

<template>
  <div class="stack">
    <p v-if="domain.status === 'pending_deletion'" class="warn" role="status">{{ t('mail.domain.pending_deletion', { date: domain.purgeAfter ? formatDate(domain.purgeAfter) : '' }) }}</p>
    <DiagnosisCard v-if="domain.diagnosis" :diagnosis="domain.diagnosis" @done="emit('changed')" />

    <Card :title="t('mail.deliverability.title')">
      <template #actions><Button :icon="RefreshCw" :busy="checking" :disabled="!canManage" @click="checkNow">{{ t('mail.deliverability.check_now') }}</Button></template>
      <p class="muted">{{ simple ? t('mail.deliverability.intro.simple') : t('mail.deliverability.intro') }}</p>
      <p class="light"><Badge :tone="ampelTone(domain.deliverability)">{{ ampel(domain.deliverability) }}</Badge> <span v-if="report" class="small muted">{{ t('mail.deliverability.checked_at', { when: formatDate(report.checkedAt, 'short') }) }}</span></p>
      <LoadState :loading="list.loading.value" :error="list.error.value" :ready="!!list.data.value" :lines="3" @retry="list.reload">
        <DataTable v-if="checks.length" :rows="checks" :columns="columns" :row-key="(c) => c.id" :caption="t('mail.deliverability.title')">
          <template #cell-id="{ row }"><strong>{{ t(`mail.check.${row.id}`) }}</strong><div class="small muted">{{ checkText(row.id) }}</div></template>
          <template #cell-status="{ row }"><Badge :tone="ampelTone(row.status)">{{ ampel(row.status) }}</Badge></template>
          <template #cell-found="{ row }"><code v-if="!simple && row.found" class="small">{{ row.found }}</code><span v-else class="muted">{{ simple ? checkText(row.id, '.fix') : '' }}</span></template>
        </DataTable>
        <p v-else class="muted">{{ t('mail.deliverability.none') }}</p>
      </LoadState>
      <template v-for="c in checks" :key="c.id">
        <DiagnosisCard v-if="c.diagnosis" :diagnosis="c.diagnosis" @done="checkNow" />
      </template>
    </Card>

    <Card v-if="!domain.dnsManaged" :title="t('mail.dns.title')">
      <p class="muted">{{ t('mail.dns.external') }}</p>
      <DataTable v-if="dnsRows.length" :rows="dnsRows" :columns="dnsColumns" :row-key="(r) => r.key" :caption="t('mail.dns.title')">
        <template #cell-name="{ row }"><CopyField :value="row.name" /></template>
        <template #cell-value="{ row }"><CopyField :value="row.value" multiline /></template>
      </DataTable>
    </Card>

    <Card :title="t('mail.dkim.title')">
      <template #actions><Button v-if="canManage" :icon="KeyRound" @click="rotate">{{ t('mail.dkim.rotate') }}</Button></template>
      <p class="muted">{{ simple ? t('mail.dkim.intro.simple') : t('mail.dkim.intro') }}</p>
      <dl class="kv">
        <dt>{{ t('mail.dkim.selector') }}</dt><dd><code>{{ domain.dkim.selector }}</code> <Badge :tone="domain.dkim.status === 'active' ? 'ok' : 'info'">{{ dkimStatus }}</Badge></dd>
        <dt v-if="domain.dkim.rotatedAt">{{ t('mail.dkim.rotated_at') }}</dt><dd v-if="domain.dkim.rotatedAt">{{ formatDate(domain.dkim.rotatedAt, 'short') }}</dd>
        <dt v-if="domain.dkim.previousSelector">{{ t('mail.dkim.previous') }}</dt><dd v-if="domain.dkim.previousSelector"><code>{{ domain.dkim.previousSelector }}</code> {{ domain.dkim.previousValidUntil ? t('mail.dkim.until', { when: formatDate(domain.dkim.previousValidUntil, 'short') }) : '' }}</dd>
      </dl>
      <template v-if="!domain.dnsManaged">
        <CopyField :label="t('mail.dns.name')" :value="domain.dkim.dnsName" />
        <CopyField :label="t('mail.dns.value')" :value="domain.dkim.dnsValue" multiline />
      </template>
    </Card>

    <Card :title="t('mail.settings.title')">
      <div class="usage">
        <Meter :label="t('mail.mailboxes.count')" :value="domain.mailboxCount" :max="domain.maxMailboxes" />
      </div>
      <form class="stack" @submit.prevent="save">
        <div class="cols-2">
          <SelectField v-model="form.dmarcPolicy" :disabled="!canManage" :label="t('mail.settings.dmarc')" :hint="t('mail.settings.dmarc_hint')" :help="t('mail.settings.dmarc_help')" :options="dmarcOptions" />
          <TextField v-model="form.catchAll" type="email" :disabled="!canManage" :label="t('mail.settings.catch_all')" :hint="t('mail.settings.catch_all_hint')" :help="t('mail.settings.catch_all_help')" :example="EXAMPLE.address" :placeholder="EXAMPLE.address" />
          <TextField v-model="form.defaultQuotaMB" type="number" :min="1" :disabled="!canManage" :label="t('mail.settings.quota')" :hint="t('mail.settings.quota_hint')" :help="t('mail.settings.quota_help')" :example="t('mail.create.quota_example')" />
          <TextField v-model="form.maxMailboxes" type="number" :min="1" :disabled="!canManage" :label="t('mail.settings.max_mailboxes')" :hint="t('mail.settings.max_mailboxes_hint')" :help="t('mail.settings.max_mailboxes_help')" :example="t('mail.settings.max_mailboxes_example')" />
        </div>
        <Switch v-model="form.allowExternalForwarding" :disabled="!canManage" :label="t('mail.settings.external_forwarding')" :hint="t('mail.settings.external_forwarding_hint')" :help="t('mail.settings.external_forwarding_help')" />
        <p v-if="formError" class="err" role="alert">{{ formError }}</p>
        <div class="row"><Button v-if="canManage" type="submit" variant="primary" :icon="Save" :busy="saving">{{ t('common.save') }}</Button></div>
      </form>
    </Card>

    <Card v-if="canManage" tone="danger" :title="t('mail.domain.danger')">
      <p class="muted">{{ t('mail.domain.delete_text') }}</p>
      <div class="row">
        <Button variant="danger" :icon="Trash2" @click="remove">{{ t('mail.domain.delete') }}</Button>
        <Button v-if="can('system.purge')" variant="danger" :icon="Skull" @click="openPurgeNow(purgeSpec())">{{ domain.status === 'pending_deletion' ? t('purge.now') : t('purge.now_direct') }}</Button>
      </div>
      <p v-if="can('system.purge')" class="muted small">{{ t('purge.now_hint') }}</p>
    </Card>
  </div>
</template>

<style scoped>
.light { display: flex; gap: var(--sp-3); align-items: center; margin: 0 0 var(--sp-3); }
.kv { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0 0 var(--sp-3); }
.kv dd { margin: 0; }
.usage { margin-bottom: var(--sp-4); }
.warn { color: var(--warning, var(--text)); margin: 0; }
p { margin-block: 0 var(--sp-2); }
</style>
