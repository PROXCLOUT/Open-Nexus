<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Ban, KeyRound } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import DataTable from '@/components/ui/DataTable.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** App passwords for mail programs and phones: the value is shown exactly once. */
const props = defineProps<{ domain: S['MailDomain']; mailbox: S['MailMailbox']; canManage: boolean }>()
const { t } = useI18n()
const { push } = useToasts()
const { showSecrets } = useDialogs()
const path = computed(() => ({ mailDomainId: props.domain.id, mailboxId: props.mailbox.id }))
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords', { params: { path: path.value } })).then((r) => r.items))

const creating = ref(false)
const name = ref('')
const busy = ref(false)
const formError = ref('')
const revoking = ref<S['MailAppPassword'] | null>(null)
const columns = computed(() => [
  { key: 'name', label: t('common.name') },
  { key: 'lastUsedAt', label: t('mail.apppw.last_used'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])

async function create() {
  busy.value = true
  formError.value = ''
  try {
    const res = await unwrap(api.POST('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords', { params: { path: path.value }, body: { name: name.value.trim(), scope: 'imap_smtp' } }))
    creating.value = false
    name.value = ''
    showSecrets({ title: t('mail.apppw.created_title'), secrets: { [t('mail.apppw.value')]: res.password }, text: t('mail.apppw.once') })
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
const revoke = (a: S['MailAppPassword']) => async () => {
  await unwrap(api.DELETE('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords/{appPasswordId}', { params: { path: { ...path.value, appPasswordId: a.id } } }))
  push(t('mail.apppw.revoked'))
  void reload()
}
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('mail.apppw.intro') }}</p>
    <div v-if="canManage" class="row"><Button :icon="Plus" @click="creating = true">{{ t('mail.apppw.create') }}</Button></div>
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="3" @retry="reload">
      <EmptyState v-if="data && !data.length" :icon="KeyRound" :title="t('mail.apppw.empty')" :text="t('mail.apppw.empty_text')" />
      <DataTable v-else-if="data" :rows="data" :columns="columns" :row-key="(a) => a.id" :caption="t('mail.mailbox.tab.apppw')">
        <template #cell-name="{ row }"><strong>{{ row.name }}</strong> <code class="small">{{ row.prefix }}</code></template>
        <template #cell-lastUsedAt="{ row }">{{ row.lastUsedAt ? formatDate(row.lastUsedAt, 'short') : t('common.never') }}</template>
        <template #cell-actions="{ row }"><Button v-if="canManage" size="s" variant="ghost" :icon="Ban" @click="revoking = row">{{ t('mail.apppw.revoke') }}</Button></template>
      </DataTable>
    </LoadState>
  </div>
  <FormDialog v-if="creating" :title="t('mail.apppw.create')" :busy="busy" :error="formError" :disabled="!name.trim()" :submit-label="t('mail.apppw.create')" @close="creating = false" @submit="create">
    <TextField v-model="name" required :label="t('mail.apppw.name')" :hint="t('mail.apppw.name_hint')" :help="t('mail.apppw.name_help')" :example="t('mail.apppw.name_example')" :placeholder="t('mail.apppw.name_example')" />
  </FormDialog>
  <ConfirmDialog v-if="revoking" :title="t('mail.apppw.revoke')" :text="t('mail.apppw.revoke_text', { name: revoking.name })" :confirm-label="t('mail.apppw.revoke')" danger :action="revoke(revoking)" @close="revoking = null" @done="revoking = null" />
</template>
