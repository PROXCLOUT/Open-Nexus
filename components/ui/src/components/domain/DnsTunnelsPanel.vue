<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Cable, Plus, RefreshCw, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { DEFAULT_SERVICE, tunnelTone } from '@/utils/dnsmanage'
import { formatDate } from '@/utils/format'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import CopyField from '@/components/ui/CopyField.vue'
import DataTable from '@/components/ui/DataTable.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/**
 * Cloudflare Tunnels: status, assignment to a customer, and the public hostnames. A hostname needs two separate settings, the DNS record and the
 * route in the tunnel configuration; each has its own state. Operators change them (plan, then confirm); customers only read.
 */
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const tunnels = ref<S['DnsTunnel'][]>([])
const customers = ref<{ value: string; label: string }[]>([])
const loading = ref(true)
const error = ref('')
const manage = computed(() => can('dns.tunnel.manage'))
const adding = ref<S['DnsTunnel'] | null>(null)
const form = reactive({ hostname: '', service: '' })
const formError = ref('')

async function load() {
  loading.value = true; error.value = ''
  try {
    tunnels.value = (await unwrap(api.GET('/dns/tunnels', { params: { query: { perPage: 100 } as never } }))).items
    if (manage.value && !customers.value.length) customers.value = (await unwrap(api.GET('/customers', { params: { query: { perPage: 100 } as never } }))).items.map((c) => ({ value: c.id, label: c.name }))
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
onMounted(load)

function sync() { void run(() => unwrap(api.POST('/dns/tunnels/sync', { body: {} })), t('dnsx.tun.synced'), () => load()) }

async function assignCustomer(tn: S['DnsTunnel'], customerId: string) {
  try { await unwrap(api.PATCH('/dns/tunnels/{tunnelId}', { params: { path: { tunnelId: tn.id } }, body: { customerId: customerId || null, subscriptionId: null } })); push(t('dnsx.tun.assigned')); await load() } catch (e) { error.value = errorMessage(e) }
}

function addHostname() {
  const tn = adding.value
  if (!tn) return
  formError.value = ''
  const hostname = form.hostname.trim().toLowerCase()
  confirmPlan({
    title: t('dnsx.tun.add_title', { name: tn.name }),
    request: (confirm) => api.POST('/dns/tunnels/{tunnelId}/hostnames', { params: { path: { tunnelId: tn.id } }, body: { hostname, service: form.service.trim() || null, confirm } }),
    onDone: () => { push(t('dnsx.tun.hostname_added')); adding.value = null; form.hostname = ''; form.service = ''; void load() },
  })
}

function removeHostname(tn: S['DnsTunnel'], h: S['DnsTunnelHostname']) {
  confirmPlan({
    title: t('dnsx.tun.remove_title', { hostname: h.hostname }),
    request: (confirm) => api.DELETE('/dns/tunnels/{tunnelId}/hostnames/{hostnameId}', { params: { path: { tunnelId: tn.id, hostnameId: h.id } }, body: { confirm } }),
    onDone: () => { push(t('dnsx.tun.hostname_removed')); void load() },
  })
}

const cols = computed(() => [
  { key: 'hostname', label: t('dnsx.tun.col.hostname') }, { key: 'dns', label: t('dnsx.tun.col.dns') }, { key: 'route', label: t('dnsx.tun.col.route') },
  { key: 'seen', label: t('dnsx.tun.col.seen'), hideSmall: true }, ...(manage.value ? [{ key: 'actions', label: '', align: 'end' as const }] : []),
])
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('dnsx.tun.what')" :next="t('dnsx.tun.next')" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <div v-if="manage" class="row"><Button :icon="RefreshCw" @click="sync">{{ t('dnsx.tun.sync') }}</Button></div>
    <p v-if="!loading && !tunnels.length" class="muted">{{ manage ? t('dnsx.tun.empty_operator') : t('dnsx.tun.empty') }}</p>

    <Card v-for="tn in tunnels" :key="tn.id" :title="tn.name">
      <template #actions><Badge :tone="tunnelTone(tn.status)" :icon="Cable">{{ t(`dns.tunnel.status.${tn.status}`) }}</Badge></template>
      <CopyField :value="tn.cnameTarget ?? ''" :label="t('dnsx.tun.target')" />
      <p v-if="tn.lastError" class="err" role="alert">{{ t('dnsx.tun.last_error') }} <code>{{ tn.lastError }}</code></p>
      <p v-if="tn.lastSyncAt" class="muted">{{ t('dnsx.tun.last_sync', { at: formatDate(tn.lastSyncAt) }) }}</p>
      <SelectField
        v-if="manage" :model-value="tn.customerId ?? ''" :label="t('dnsx.tun.customer')" :empty="t('dnsx.tun.unassigned')" :options="customers" :hint="t('dnsx.tun.customer_hint')" :help="t('dnsx.tun.customer_help')"
        @update:model-value="(v: string) => assignCustomer(tn, v)"
      />
      <DataTable v-if="tn.hostnames.length" :rows="tn.hostnames" :columns="cols" :row-key="(r) => r.id" :caption="t('dnsx.tun.hostnames', { name: tn.name })">
        <template #cell-hostname="{ row }"><code>{{ row.hostname }}</code><span class="muted"> → {{ row.service }}</span></template>
        <template #cell-dns="{ row }"><Badge :tone="tunnelTone(row.dnsState)">{{ t(`dns.tunnel.state.${row.dnsState}`) }}</Badge></template>
        <template #cell-route="{ row }"><Badge :tone="tunnelTone(row.ingressState)">{{ t(`dns.tunnel.state.${row.ingressState}`) }}</Badge><code v-if="row.lastError" class="muted"> {{ row.lastError }}</code></template>
        <template #cell-seen="{ row }">{{ row.lastSyncAt ? formatDate(row.lastSyncAt) : '–' }}</template>
        <template #cell-actions="{ row }"><Button size="s" variant="ghost" :icon="Trash2" :aria-label="t('dnsx.tun.remove_named', { hostname: row.hostname })" @click="removeHostname(tn, row)">{{ t('dnsx.tun.remove') }}</Button></template>
      </DataTable>
      <p v-else class="muted">{{ t('dnsx.tun.no_hostnames') }}</p>
      <div v-if="manage" class="row"><Button :icon="Plus" @click="adding = tn">{{ t('dnsx.tun.add') }}</Button></div>
    </Card>
  </div>

  <FormDialog v-if="adding" novalidate :title="t('dnsx.tun.add_title', { name: adding.name })" :submit-label="t('dnsx.tun.review')" :error="formError" @close="adding = null" @submit="addHostname">
    <TextField v-model="form.hostname" mono required :label="t('form.dnsTunnelHostname.hostname.label')" :hint="t('form.dnsTunnelHostname.hostname.hint')" :help="t('form.dnsTunnelHostname.hostname.help')" example="shop.example.com" />
    <TextField v-model="form.service" mono :label="t('form.dnsTunnelHostname.service.label')" :hint="t('form.dnsTunnelHostname.service.hint')" :help="t('form.dnsTunnelHostname.service.help')" :example="DEFAULT_SERVICE" :placeholder="DEFAULT_SERVICE" />
  </FormDialog>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); }
.row { display: flex; gap: var(--sp-2); }
.err { color: var(--danger); }
</style>
