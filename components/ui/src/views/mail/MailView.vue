<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { Mail, Plus, Server, CircleCheck, CircleAlert, CircleX, CircleHelp } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useJobAction } from '@/composables/useJobAction'
import { ampelTone, domainStatusTone } from '@/utils/mail'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import DomainCreateDialog from './panels/DomainCreateDialog.vue'
import NoServerNotice from './panels/NoServerNotice.vue'
import type { S } from '@/api/types'

/** Mail domains of the signed-in customer (operators see all); traffic light for deliverability. */
type MailDomain = S['MailDomain']
const { t } = useI18n()
const router = useRouter()
const { can, simple } = useAuth()
const { run } = useJobAction()

const filters = ref<Record<string, string>>({ subscriptionId: '' })
const table = useTable<MailDomain>((p) => unwrap(api.GET('/mail/domains', { params: { query: query(p) } })), { sort: 'domain', filters })
const creating = ref(false)
// operators see at once whether there is no mail server at all (customers learn it from the 409 when they enable a domain)
const noServer = ref(false)
async function checkServer() {
  if (!can('mailserver.read')) return
  try { noServer.value = (await unwrap(api.GET('/mail/servers', { params: { query: query({ perPage: 1 }) } }))).total === 0 } catch { noServer.value = false }
}
void checkServer()
const manage = computed(() => can('mail.manage'))
const operatorTo = computed(() => router.resolve({ name: 'system-mail' }).path)
const columns = computed(() => [
  { key: 'domain', label: t('mail.domain.name'), sortable: true },
  { key: 'status', label: t('common.status') },
  { key: 'deliverability', label: t('mail.deliverability.title') },
  { key: 'mailboxCount', label: t('mail.mailboxes.count'), hideSmall: true },
])
const ICON = { green: CircleCheck, yellow: CircleAlert, red: CircleX, unknown: CircleHelp } as const
const ampelText = (a: string) => (simple.value ? t(`mail.ampel.${a}.simple`) : t(`mail.ampel.${a}`))

function onCreated(job: S['Job']) {
  creating.value = false
  void run(() => Promise.resolve(job), t('mail.domain.enabled'), () => table.reload())
}
</script>

<template>
  <PageHeader :title="t('mail.title')" :subtitle="simple ? t('mail.subtitle.simple') : t('mail.subtitle')">
    <Button v-if="can('mailserver.read')" :icon="Server" :to="operatorTo">{{ t('mail.operator.open') }}</Button>
    <Button v-if="manage" variant="primary" :icon="Plus" @click="creating = true">{{ t('mail.domain.enable') }}</Button>
  </PageHeader>

  <NoServerNotice v-if="noServer" class="notice-gap" @done="checkServer" />

  <ListView :table="table" :columns="columns" :row-key="(d) => d.id" :caption="t('mail.title')" :empty-title="t('mail.empty.title')" :empty-text="t('mail.empty.text')" :empty-icon="Mail" :filtered="!!filters.subscriptionId">
    <template #filters>
      <EntityPicker v-model="filters.subscriptionId" kind="subscription" class="flt" :label="t('mail.filter.subscription')" :hint="t('mail.filter.subscription_hint')" :empty="t('common.all')" no-create />
    </template>
    <template v-if="manage" #empty-action><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('mail.domain.enable') }}</Button></template>
    <template #cell-domain="{ row }"><RouterLink :to="`/mail/domains/${row.id}`"><strong>{{ row.domain }}</strong></RouterLink></template>
    <template #cell-status="{ row }"><Badge :tone="domainStatusTone(row.status)">{{ t(`mail.domain.status.${row.status}`) }}</Badge></template>
    <template #cell-deliverability="{ row }">
      <Badge :tone="ampelTone(row.deliverability)" :icon="ICON[row.deliverability]">{{ ampelText(row.deliverability) }}</Badge>
    </template>
  </ListView>

  <DomainCreateDialog v-if="creating" @close="creating = false" @created="onCreated" @server-ready="creating = false; checkServer()" />
</template>

<style scoped>
.notice-gap { margin-bottom: var(--sp-4); }
</style>
