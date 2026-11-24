<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Inbox, Plus, Settings2 } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useJobAction } from '@/composables/useJobAction'
import { mailboxStatusTone, quotaPercent } from '@/utils/mail'
import { showJobSecrets } from '../useMail'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Meter from '@/components/ui/Meter.vue'
import MailboxCreateDialog from './MailboxCreateDialog.vue'
import MailboxDrawer from './MailboxDrawer.vue'
import type { Job, S } from '@/api/types'

type Mailbox = S['MailMailbox']
const props = defineProps<{ domain: S['MailDomain']; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { run } = useJobAction()

const table = useTable<Mailbox>((p) => unwrap(api.GET('/mail/domains/{mailDomainId}/mailboxes', { params: { path: { mailDomainId: props.domain.id }, query: query(p) } })), { sort: 'address', perPage: 25 })
const creating = ref(false)
const selected = ref<Mailbox | null>(null)
const columns = computed(() => [
  { key: 'address', label: t('mail.mailbox.address'), sortable: true },
  { key: 'usedMB', label: t('mail.mailbox.quota'), sortable: true },
  { key: 'status', label: t('common.status') },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])

function created(job: Job) {
  creating.value = false
  void run(() => Promise.resolve(job), t('mail.mailbox.created'), (j) => {
    if (j.status === 'succeeded') showJobSecrets(j, t('mail.onetime_password.title'))
    void table.reload()
    emit('changed')
  })
}
function changed() { void table.reload(); emit('changed') }
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(m) => m.id" :caption="t('mail.tab.mailboxes')" :empty-title="t('mail.mailboxes.empty')" :empty-text="t('mail.mailboxes.empty_text')" :empty-icon="Inbox" :row-click="(m) => (selected = m)">
    <template v-if="canManage" #actions><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('mail.mailbox.create') }}</Button></template>
    <template v-if="canManage" #empty-action><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('mail.mailbox.create') }}</Button></template>
    <template #cell-address="{ row }">
      <button type="button" class="link" @click="selected = row"><strong>{{ row.address }}</strong></button>
      <span v-if="row.displayName" class="muted small">{{ row.displayName }}</span>
    </template>
    <template #cell-usedMB="{ row }">
      <div class="q"><Meter :label="row.address" :value="row.usedMB" :max="row.quotaMB" :text="t('mail.quota.text', { used: row.usedMB, quota: row.quotaMB, percent: quotaPercent(row.usedMB, row.quotaMB) })" /></div>
    </template>
    <template #cell-status="{ row }"><Badge :tone="mailboxStatusTone(row.status)">{{ t(`mail.mailbox.status.${row.status}`) }}</Badge></template>
    <template #cell-actions="{ row }"><Button size="s" variant="ghost" :icon="Settings2" @click="selected = row">{{ t('mail.mailbox.manage') }}</Button></template>
  </ListView>
  <MailboxCreateDialog v-if="creating" :domain="domain" @close="creating = false" @created="created" />
  <MailboxDrawer v-if="selected" :domain="domain" :mailbox="selected" :can-manage="canManage" @close="selected = null" @changed="changed" />
</template>

<style scoped>
.link { border: 0; background: transparent; padding: 0; font: inherit; color: var(--accent); cursor: pointer; text-align: left; }
.q { min-width: 12rem; width: 100%; }
td > span { display: block; }
</style>
