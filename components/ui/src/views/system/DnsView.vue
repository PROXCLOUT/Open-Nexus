<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Cable, Cloud, Copy, FileText, Globe, Pencil, Plus, ScrollText, Trash2, Zap } from 'lucide-vue-next'
import { api, errorMessage, query, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { zoneStatusTone } from '@/utils/dnsmanage'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import DnsTemplateDialog from '@/components/domain/DnsTemplateDialog.vue'
import DnsImportZonesDialog from '@/components/domain/DnsImportZonesDialog.vue'
import DnsTunnelsPanel from '@/components/domain/DnsTunnelsPanel.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/**
 * DNS management for operators (ADR-0025): Cloudflare accounts (token write-only) with zone import, all zones with state and drift, templates with versions,
 * Cloudflare Tunnels, and the audit log of DNS actions. The customer's view of a zone is the records panel of the domain.
 */
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const tab = ref('accounts')
const tabs = computed(() => [
  { id: 'accounts', label: t('dnsx.hub.accounts'), icon: Cloud }, { id: 'zones', label: t('dnsx.hub.zones'), icon: Globe }, { id: 'templates', label: t('dnsx.hub.templates'), icon: FileText },
  { id: 'tunnels', label: t('dnsx.hub.tunnels'), icon: Cable }, { id: 'audit', label: t('dnsx.hub.audit'), icon: ScrollText },
])

// ── accounts ──
const providers = useTable<S['DnsProvider']>(async (p) => unwrap(api.GET('/dns/providers', { params: { query: query({ page: p.page, perPage: p.perPage, q: p.q }) } })), { perPage: 25 })
const pCols = computed(() => [{ key: 'name', label: t('dnsx.acc.col.name') }, { key: 'type', label: t('dnsx.acc.col.type') }, { key: 'status', label: t('dnsx.acc.col.status') }, { key: 'zoneCount', label: t('dnsx.acc.col.zones'), hideSmall: true }, { key: 'actions', label: '', align: 'end' as const }])
const connecting = ref(false)
const importing = ref<S['DnsProvider'] | null>(null)
const account = reactive({ name: '', apiToken: '', accountId: '' })
const accountError = ref('')
const busy = ref(false)

async function connect() {
  busy.value = true; accountError.value = ''
  try {
    await unwrap(api.POST('/dns/providers', { body: { name: account.name.trim(), type: 'cloudflare', apiToken: account.apiToken, accountId: account.accountId.trim() || null, isDefault: false } }))
    push(t('dnsx.acc.connected'))
    Object.assign(account, { name: '', apiToken: '', accountId: '' })
    connecting.value = false
    void providers.reload()
  } catch (e) { accountError.value = errorMessage(e) } finally { busy.value = false }
}
async function test(p: S['DnsProvider']) {
  try {
    const res = await unwrap(api.POST('/dns/providers/{dnsProviderId}/test', { params: { path: { dnsProviderId: p.id } } }))
    push(res.ok ? t('dnsx.acc.test_ok') : t('dnsx.acc.test_failed'), res.ok ? 'ok' : 'danger')
    void providers.reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}

// ── zones ──
const zones = useTable<S['DnsZone']>(async (p) => unwrap(api.GET('/dns/zones', { params: { query: query({ page: p.page, perPage: p.perPage, q: p.q }) } })), { perPage: 25 })
const zCols = computed(() => [{ key: 'domain', label: t('dnsx.zone.col.domain'), sortable: false }, { key: 'status', label: t('dnsx.zone.col.status') }, { key: 'sync', label: t('dnsx.zone.col.sync'), hideSmall: true }, { key: 'drift', label: t('dnsx.zone.col.drift'), hideSmall: true }])

// ── templates ──
const templates = useTable<S['DnsTemplate']>(async (p) => unwrap(api.GET('/dns/templates', { params: { query: query({ page: p.page, perPage: p.perPage, q: p.q }) } })), { perPage: 25 })
const tCols = computed(() => [{ key: 'name', label: t('dnsx.tpl.col.name') }, { key: 'kind', label: t('dnsx.tpl.col.kind'), hideSmall: true }, { key: 'scope', label: t('dnsx.tpl.col.scope'), hideSmall: true }, { key: 'version', label: t('dnsx.tpl.col.version') }, { key: 'zoneCount', label: t('dnsx.tpl.col.zones'), hideSmall: true }, { key: 'actions', label: '', align: 'end' as const }])
const editing = ref<S['DnsTemplate'] | null>(null)
const creating = ref(false)
const manageTemplates = computed(() => can('dns.template.manage'))

async function copy(tpl: S['DnsTemplate']) {
  try { await unwrap(api.POST('/dns/templates/{templateId}/copy', { params: { path: { templateId: tpl.id } }, body: {} })); push(t('dnsx.tpl.copied')); void templates.reload() } catch (e) { push(errorMessage(e), 'danger') }
}
function archive(tpl: S['DnsTemplate']) {
  confirmPlan({
    title: t('dnsx.tpl.archive_title', { name: tpl.name }),
    request: (confirm) => api.DELETE('/dns/templates/{templateId}', { params: { path: { templateId: tpl.id } }, body: { confirm } }),
    onDone: () => { push(t('dnsx.tpl.archived')); void templates.reload() },
  })
}
onMounted(() => { /* tables load themselves */ })
</script>

<template>
  <PageHeader :title="t('dnsx.hub.title')" :subtitle="t('dnsx.hub.subtitle')" />
  <Tabs v-model="tab" :items="tabs" :label="t('dnsx.hub.title')" />

  <section v-if="tab === 'accounts'">
    <StepIntro :what="t('dnsx.acc.what')" :next="t('dnsx.acc.next')" />
    <ListView :table="providers" :columns="pCols" :row-key="(r) => r.id" :caption="t('dnsx.hub.accounts')" :empty-title="t('dnsx.acc.empty')" :empty-text="t('dnsx.acc.empty_hint')">
      <template #actions><Button variant="primary" :icon="Plus" @click="connecting = true">{{ t('dnsx.acc.connect') }}</Button></template>
      <template #cell-type="{ row }">{{ t(`dns.provider.type.${row.type}`) }}</template>
      <template #cell-status="{ row }"><Badge :tone="row.status === 'ok' ? 'ok' : row.status === 'error' ? 'danger' : 'neutral'">{{ t(`dnsx.acc.status.${row.status}`) }}</Badge><span v-if="row.accountId" class="muted"> {{ row.accountId }}</span></template>
      <template #cell-actions="{ row }">
        <div class="row end">
          <Button size="s" variant="ghost" :icon="Zap" @click="test(row)">{{ t('dnsx.acc.test') }}</Button>
          <Button v-if="row.type === 'cloudflare'" size="s" variant="ghost" :icon="Globe" @click="importing = row">{{ t('dnsx.acc.zones') }}</Button>
        </div>
      </template>
    </ListView>
  </section>

  <section v-else-if="tab === 'zones'">
    <ListView :table="zones" :columns="zCols" :row-key="(r) => r.id" :caption="t('dnsx.hub.zones')" :empty-title="t('dnsx.zone.empty')" :empty-text="t('dnsx.zone.empty_hint')">
      <template #cell-domain="{ row }"><code>{{ row.domain }}</code><span class="muted"> {{ t(`dns.provider.type.${row.providerType ?? 'manual'}`) }}</span></template>
      <template #cell-status="{ row }"><Badge :tone="zoneStatusTone(row.providerStatus ?? 'active')">{{ t(`dns.provider.zone_status.${row.providerStatus ?? 'active'}`) }}</Badge><Badge v-if="row.lastSyncError" tone="danger" :title="row.lastSyncError">{{ t('dnsx.zone.error') }}</Badge></template>
      <template #cell-sync="{ row }">{{ t(`dns.sync.${row.sync.status}`) }}</template>
      <template #cell-drift="{ row }"><Badge :tone="row.driftCount ? 'warn' : 'neutral'">{{ row.driftCount ?? 0 }}</Badge></template>
    </ListView>
  </section>

  <section v-else-if="tab === 'templates'">
    <ListView :table="templates" :columns="tCols" :row-key="(r) => r.id" :caption="t('dnsx.hub.templates')" :empty-title="t('dnsx.tpl.empty')" :empty-text="t('dnsx.tpl.empty_hint')">
      <template v-if="manageTemplates" #actions><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('dnsx.tpl.add') }}</Button></template>
      <template #cell-name="{ row }">{{ row.name }}<Badge v-if="row.isBuiltin" tone="info">{{ t('dnsx.tpl.builtin') }}</Badge><Badge v-if="row.isDefault" tone="ok">{{ t('dnsx.tpl.default') }}</Badge></template>
      <template #cell-kind="{ row }">{{ t(`dns.template.kind.${row.kind}`) }}</template>
      <template #cell-scope="{ row }">{{ t(`dns.template.scope.${row.scope}`) }}</template>
      <template #cell-version="{ row }">v{{ row.version }}</template>
      <template #cell-actions="{ row }">
        <div v-if="manageTemplates" class="row end">
          <Button v-if="!row.isBuiltin" size="s" variant="ghost" :icon="Pencil" @click="editing = row">{{ t('common.edit') }}</Button>
          <Button size="s" variant="ghost" :icon="Copy" @click="copy(row)">{{ t('dnsx.tpl.copy') }}</Button>
          <Button v-if="!row.isBuiltin" size="s" variant="ghost" :icon="Trash2" @click="archive(row)">{{ t('dnsx.tpl.archive') }}</Button>
        </div>
      </template>
    </ListView>
  </section>

  <DnsTunnelsPanel v-else-if="tab === 'tunnels'" />

  <section v-else>
    <StepIntro :what="t('dnsx.audit.what')" :next="t('dnsx.audit.next')" />
    <Button to="/system/audit?q=dns" :icon="ScrollText">{{ t('dnsx.audit.open') }}</Button>
  </section>

  <DnsTemplateDialog v-if="creating" @close="creating = false" @saved="templates.reload()" />
  <DnsTemplateDialog v-if="editing" :template="editing" @close="editing = null" @saved="templates.reload()" />
  <DnsImportZonesDialog v-if="importing" :provider="importing" @close="importing = null" @imported="zones.reload()" />
  <FormDialog v-if="connecting" novalidate :title="t('dnsx.acc.connect_title')" :submit-label="t('dnsx.acc.connect')" :busy="busy" :error="accountError" @close="connecting = false" @submit="connect">
    <StepIntro :what="t('dnsx.acc.connect_what')" :next="t('dnsx.acc.connect_next')" />
    <TextField v-model="account.name" required :label="t('form.dnsProvider.name.label')" :hint="t('form.dnsProvider.name.hint')" :help="t('form.dnsProvider.name.help')" :example="t('form.dnsProvider.name.example')" />
    <TextField v-model="account.apiToken" required type="password" autocomplete="off" :label="t('form.dnsProvider.apiToken.label')" :hint="t('form.dnsProvider.apiToken.hint')" :help="t('form.dnsProvider.apiToken.help')" :example="t('form.dnsProvider.apiToken.example')" />
    <TextField v-model="account.accountId" mono :label="t('form.dnsProvider.accountId.label')" :hint="t('form.dnsProvider.accountId.hint')" :help="t('form.dnsProvider.accountId.help')" :example="t('form.dnsProvider.accountId.example')" />
  </FormDialog>
</template>

<style scoped>
.row { display: flex; gap: var(--sp-2); }
.end { justify-content: flex-end; }
</style>
