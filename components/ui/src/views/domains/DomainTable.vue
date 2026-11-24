<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Globe, Plus, ShieldCheck, Trash2, Link2, Pencil, Network, Timer, Hourglass } from 'lucide-vue-next'
import { api, unwrap, query, errorMessage } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { allServices } from '@/api/lists'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import DomainWizard from './DomainWizard.vue'
import DomainRenameDialog from '@/components/domain/DomainRenameDialog.vue'
import TemporaryAddressDialog from '@/components/domain/TemporaryAddressDialog.vue'
import TemporaryExtendDialog from '@/components/domain/TemporaryExtendDialog.vue'
import TemporaryBadge from '@/components/domain/TemporaryBadge.vue'
import BulkBar from '@/components/domain/BulkBar.vue'
import { useSelection } from '@/composables/useSelection'
import { availableActions } from '@/views/bulk/actions'
import type { Domain } from '@/api/types'

/** Domains across subscriptions or of one subscription; add wizard, verify, re-target, delete (plan). */
const props = defineProps<{ subscriptionId?: string; projectId?: string; environmentId?: string; serviceId?: string }>()
const { t } = useI18n()
const route = useRoute()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const filters = ref<Record<string, string>>({ verification: '' })
const table = useTable<Domain>((p) => unwrap(api.GET('/domains', {
  params: { query: query({ ...p, subscriptionId: props.subscriptionId, projectId: props.projectId, environmentId: props.environmentId, serviceId: props.serviceId }) },
})), { sort: 'hostname', filters })

// Bulk actions: checkbox column + action bar (preview per item, confirm with planHash).
const selection = useSelection<Domain>((r) => r.id, table.items, table.total)
const bulkOn = computed(() => availableActions('domains', can).length > 0)
const bulkFilter = computed(() => ({ ...filters.value, subscriptionId: props.subscriptionId, projectId: props.projectId, environmentId: props.environmentId, serviceId: props.serviceId, q: table.q.value }))
const adding = ref(route.query.new === '1')
const serviceNames = ref(new Map<string, string>())
onMounted(async () => {
  try { serviceNames.value = new Map((await allServices({ subscriptionId: props.subscriptionId, projectId: props.projectId, environmentId: props.environmentId })).map((s) => [s.id, s.name])) } catch { /* targets show without names */ }
})

const columns = computed(() => [
  { key: 'hostname', label: t('domains.hostname'), sortable: true },
  { key: 'serviceId', label: t('domains.service'), hideSmall: true },
  { key: 'verification', label: t('domains.verification') },
  { key: 'certificate', label: t('domains.certificate'), hideSmall: true },
  ...(can('domain.manage') ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

function verify(d: Domain) { void run(() => unwrap(api.POST('/domains/{domainId}/verify', { params: { path: { domainId: d.id } } })), t('domains.verify_done'), () => table.reload()) }
function remove(d: Domain) {
  confirmPlan({
    title: t('domains.delete_title', { hostname: d.hostname }),
    request: (confirm) => api.DELETE('/domains/{domainId}', { params: { path: { domainId: d.id } }, body: { confirm } }),
    onDone: () => { push(t('domains.deleted')); void table.reload() },
  })
}

const renaming = ref<Domain | null>(null)
// Temporary addresses (ADR-0019): issue for this service, extend, turn into an own domain (= the rename flow)
const issuing = ref(false)
const extending = ref<Domain | null>(null)

// Re-target: choose another service of the subscription
const retarget = ref<Domain | null>(null)
const choices = ref<{ value: string; label: string }[]>([])
const newService = ref('')
const rtError = ref('')
async function openRetarget(d: Domain) {
  retarget.value = d
  newService.value = d.serviceId ?? ''
  rtError.value = ''
  const res = await unwrap(api.GET('/services', { params: { query: query({ environmentId: d.environmentId, perPage: 100 }) } })).catch(() => null)
  choices.value = (res?.items ?? []).filter((s) => s.kind !== 'database').map((s) => ({ value: s.id, label: s.name }))
}
async function saveRetarget() {
  if (!retarget.value) return
  try {
    await unwrap(api.PATCH('/domains/{domainId}', { params: { path: { domainId: retarget.value.id } }, body: { serviceId: newService.value || null } }))
    retarget.value = null
    push(t('domains.updated'))
    void table.reload()
  } catch (e) { rtError.value = errorMessage(e) }
}
</script>

<template>
  <BulkBar v-if="bulkOn" resource="domains" :selection="selection" :total="table.total.value" :filter="bulkFilter" @done="table.reload()" />
  <ListView :selection="bulkOn ? selection : undefined" :table="table" :columns="columns" :row-key="(d) => d.id" :caption="t('domains.title')" :empty-title="simple ? t('domains.empty.simple') : t('domains.empty')" :empty-text="simple ? t('domains.empty_hint.simple') : t('domains.empty_hint')" :empty-icon="Globe" :filtered="!!filters.verification">
    <template #filters>
      <SelectField v-model="filters.verification" class="flt" :label="t('domains.verification')" :empty="t('common.all')" :options="['pending', 'verified', 'failed'].map((v) => ({ value: v, label: t(`status.verification.${v}`) }))" />
    </template>
    <template v-if="can('domain.manage')" #actions>
      <Button v-if="serviceId" :icon="Hourglass" @click="issuing = true">{{ t('temporary.issue') }}</Button>
      <Button variant="primary" :icon="Plus" @click="adding = true">{{ t('domains.add') }}</Button>
    </template>
    <template v-if="can('domain.manage')" #empty-action><Button variant="primary" :icon="Plus" @click="adding = true">{{ t('domains.add') }}</Button></template>
    <template #cell-hostname="{ row }">
      <RouterLink :to="`/domains/${row.id}`"><strong>{{ row.hostname }}</strong></RouterLink>
      <TemporaryBadge v-if="row.kind === 'temporary'" class="prev" :expires-at="row.expiresAt" />
      <span v-if="row.previousHostnames?.length" class="muted prev">{{ t('domains.prev.formerly', { hostname: row.previousHostnames[row.previousHostnames.length - 1].hostname }) }}</span>
    </template>
    <template #cell-serviceId="{ row }">
      <RouterLink v-if="row.serviceId" :to="`/services/${row.serviceId}`">{{ serviceNames.get(row.serviceId) ?? t('domains.service') }}</RouterLink>
      <span v-else class="muted">{{ t('domains.no_service') }}</span>
    </template>
    <template #cell-verification="{ row }"><StatusBadge kind="verification" :value="row.verification.status" /></template>
    <template #cell-certificate="{ row }"><StatusBadge kind="certificate" :value="row.certificate" /></template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button v-if="row.verification.status !== 'verified'" size="s" variant="ghost" :icon="ShieldCheck" @click="verify(row)">{{ t('domains.check_now') }}</Button>
        <Button v-if="row.kind === 'temporary'" size="s" variant="ghost" :icon="Timer" @click="extending = row">{{ t('temporary.extend') }}</Button>
        <Button size="s" variant="ghost" :icon="Pencil" @click="renaming = row">{{ row.kind === 'temporary' ? t('temporary.convert') : t('domains.rename.action') }}</Button>
        <Button v-if="can('dns.read')" size="s" variant="ghost" :icon="Network" :to="`/domains/${row.id}/dns`">{{ t('domains.tab.dns') }}</Button>
        <Button size="s" variant="ghost" :icon="Link2" @click="openRetarget(row)">{{ t('domains.change_service') }}</Button>
        <Button size="s" variant="ghost" :icon="Trash2" @click="remove(row)">{{ t('common.delete') }}</Button>
      </div>
    </template>
  </ListView>
  <DomainWizard v-if="adding" :subscription-id="subscriptionId" :environment-id="environmentId" :service-id="serviceId" @close="adding = false" @changed="table.reload()" />
  <TemporaryAddressDialog v-if="issuing && serviceId" :service-id="serviceId" :simple="simple" @close="issuing = false" @issued="table.reload()" />
  <TemporaryExtendDialog v-if="extending" :domain="extending" @close="extending = null" @changed="table.reload()" />
  <DomainRenameDialog v-if="renaming" :domain="renaming" :simple="simple" @close="renaming = null" @renamed="table.reload()" />
  <FormDialog v-if="retarget" :title="t('domains.change_service')" :error="rtError" size="s" @close="retarget = null" @submit="saveRetarget">
    <SelectField v-model="newService" :label="t('domains.service')" :options="choices" :empty="t('domains.no_service')" />
  </FormDialog>
</template>

<style scoped>
.flt { min-width: 10rem; }
.prev { display: block; font-size: var(--fs-xs); }
</style>
