<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Trash2, Webhook as WebhookIcon } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { formatDate } from '@/utils/format'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LoadState from './LoadState.vue'
import type { S } from '@/api/types'

/** Outgoing webhooks of one subscription, or the platform-wide ones when no subscriptionId is given. */
const props = defineProps<{ subscriptionId?: string; editable?: boolean }>()
const { t } = useI18n()
const { showSecrets } = useDialogs()

const list = useLoad(async () => (props.subscriptionId
  ? unwrap(api.GET('/subscriptions/{subscriptionId}/webhooks', { params: { path: { subscriptionId: props.subscriptionId }, query: query({ perPage: 50 }) } }))
  : unwrap(api.GET('/system/webhooks', { params: { query: query({ perPage: 50 }) } }))).then((r) => r.items))

const adding = ref(false)
const removing = ref<S['Webhook'] | null>(null)
const form = reactive({ url: '', events: props.subscriptionId ? 'service.*' : 'update.*' })
const error = ref('')
const busy = ref(false)

async function create() {
  busy.value = true
  error.value = ''
  try {
    const body = { url: form.url, events: form.events.split(/[\s,]+/).filter(Boolean) }
    const created = props.subscriptionId
      ? await unwrap(api.POST('/subscriptions/{subscriptionId}/webhooks', { params: { path: { subscriptionId: props.subscriptionId } }, body }))
      : await unwrap(api.POST('/system/webhooks', { body }))
    adding.value = false
    form.url = ''
    showSecrets({ title: t('webhook.secret_title'), secrets: { [t('webhook.secret_title')]: created.secret }, text: t('webhook.secret_once') })
    await list.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
const remove = (w: S['Webhook']) => async () => {
  if (props.subscriptionId) await unwrap(api.DELETE('/subscriptions/{subscriptionId}/webhooks/{webhookId}', { params: { path: { subscriptionId: props.subscriptionId, webhookId: w.id } } }))
  else await unwrap(api.DELETE('/system/webhooks/{webhookId}', { params: { path: { webhookId: w.id } } }))
  await list.reload()
}
</script>

<template>
  <Card :title="subscriptionId ? t('webhook.title') : t('webhook.system_title')">
    <template v-if="editable" #actions><Button size="s" :icon="Plus" @click="adding = true">{{ t('webhook.add') }}</Button></template>
    <p class="muted small">{{ t('webhook.intro') }}</p>
    <LoadState :loading="list.loading.value" :error="list.error.value" :ready="!!list.data.value" @retry="list.reload()">
      <EmptyState v-if="!list.data.value?.length" :icon="WebhookIcon" :title="t('webhook.empty')" />
      <ul v-else class="plain stack-s">
        <li v-for="w in list.data.value" :key="w.id" class="wh">
          <div class="grow">
            <code class="url">{{ w.url }}</code>
            <div class="row"><Badge v-for="e in w.events" :key="e">{{ e }}</Badge></div>
            <span class="small muted">
              <template v-if="!w.lastDelivery">{{ t('webhook.never') }}</template>
              <template v-else-if="w.lastDelivery.ok">{{ t('webhook.last_ok', { date: formatDate(w.lastDelivery.at) }) }}</template>
              <template v-else>{{ t('webhook.last_failed', { error: w.lastDelivery.error ?? w.lastDelivery.httpStatus ?? '', date: formatDate(w.lastDelivery.at) }) }}</template>
            </span>
          </div>
          <Button v-if="editable" size="s" variant="ghost" :icon="Trash2" @click="removing = w">{{ t('webhook.delete') }}</Button>
        </li>
      </ul>
    </LoadState>
  </Card>
  <FormDialog v-if="adding" :title="t('webhook.add')" :busy="busy" :error="error" @close="adding = false" @submit="create">
    <TextField v-model="form.url" :label="t('webhook.url')" :hint="t('webhook.url_hint')" :example="t('webhook.url_example')" :help="t('webhook.url_help')" type="url" mono required :placeholder="'https://'" />
    <TextField v-model="form.events" :label="t('webhook.events')" :hint="t('webhook.events_hint')" :example="t('webhook.events_example')" mono required />
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('webhook.delete')" :text="removing.url" :confirm-label="t('webhook.delete')" danger :action="remove(removing)" @close="removing = null" />
</template>

<style scoped>
.wh { display: flex; gap: var(--sp-3); justify-content: space-between; align-items: flex-start; padding: var(--sp-2) 0; border-top: 1px solid var(--border); flex-wrap: wrap; }
.url { overflow-wrap: anywhere; }
</style>
