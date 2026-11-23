<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import Badge from './Badge.vue'
import Button from './Button.vue'
import Field from './Field.vue'
import Dialog from './Dialog.vue'
import type { Webhook } from '@/api/types'

/** Webhooks of one project, or the platform-wide ones when no projectId is given. */
const props = defineProps<{ projectId?: string; editable?: boolean }>()
const { t, d } = useI18n()

const list = useLoad(async (): Promise<Webhook[]> => props.projectId
  ? unwrap(api.GET('/projects/{projectId}/webhooks', { params: { path: { projectId: props.projectId } } }))
  : unwrap(api.GET('/system/webhooks')))

const form = ref({ url: '', events: props.projectId ? 'maintenance.*' : 'update.*' })
const error = ref('')
const secret = ref('')

async function create() {
  error.value = ''
  const events = form.value.events.split(/[\s,]+/).filter(Boolean)
  try {
    const body = { url: form.value.url, events }
    const created = props.projectId
      ? await unwrap(api.POST('/projects/{projectId}/webhooks', { params: { path: { projectId: props.projectId } }, body }))
      : await unwrap(api.POST('/system/webhooks', { body }))
    secret.value = created.secret
    form.value.url = ''
    await list.reload()
  } catch (e) { error.value = errorMessage(e) }
}

async function remove(id: string) {
  error.value = ''
  try {
    if (props.projectId) await unwrap(api.DELETE('/projects/{projectId}/webhooks/{webhookId}', { params: { path: { projectId: props.projectId, webhookId: id } } }))
    else await unwrap(api.DELETE('/system/webhooks/{webhookId}', { params: { path: { webhookId: id } } }))
    await list.reload()
  } catch (e) { error.value = errorMessage(e) }
}
</script>

<template>
  <section class="stack" aria-labelledby="h-webhooks">
    <h2 id="h-webhooks">{{ projectId ? t('webhook.title') : t('webhook.system_title') }}</h2>
    <p class="muted">{{ t('webhook.intro') }}</p>
    <p v-if="list.error.value" role="alert" class="error">{{ list.error.value }}</p>
    <p v-else-if="list.data.value && !list.data.value.length" class="muted">{{ t('webhook.empty') }}</p>
    <ul class="list">
      <li v-for="w in list.data.value" :key="w.id" class="row between">
        <span class="stack">
          <span class="mono">{{ w.url }}</span>
          <span class="muted mono">{{ w.events.join(', ') }}</span>
          <span v-if="!w.lastDelivery" class="muted">{{ t('webhook.never') }}</span>
          <span v-else-if="w.lastDelivery.ok"><Badge tone="ok">{{ t('common.ok') }}</Badge> {{ t('webhook.last_ok', { date: d(new Date(w.lastDelivery.at!), 'long') }) }}</span>
          <span v-else><Badge tone="danger">{{ t('common.failed') }}</Badge> {{ t('webhook.last_failed', { error: w.lastDelivery.error ?? '', date: d(new Date(w.lastDelivery.at!), 'long') }) }}</span>
        </span>
        <Button v-if="editable" variant="ghost" @click="remove(w.id)">{{ t('webhook.delete') }}</Button>
      </li>
    </ul>
    <form v-if="editable" class="row" @submit.prevent="create">
      <Field v-slot="{ id }" class="grow" :label="t('webhook.url')"><input :id="id" v-model.trim="form.url" type="url" inputmode="url" required /></Field>
      <Field v-slot="{ id }" class="grow" :label="t('webhook.events')" :hint="t('webhook.events_hint')"><input :id="id" v-model.trim="form.events" required /></Field>
      <Button type="submit">{{ t('webhook.add') }}</Button>
    </form>
    <p v-if="error" role="alert" class="error">{{ error }}</p>

    <Dialog v-if="secret" :title="t('webhook.secret_title')" @close="secret = ''">
      <p>{{ t('webhook.secret_once') }}</p>
      <p class="mono secret">{{ secret }}</p>
      <template #footer><Button variant="primary" @click="secret = ''">{{ t('webhook.secret_close') }}</Button></template>
    </Dialog>
  </section>
</template>

<style scoped>
.error { color: var(--danger); }
.secret { overflow-wrap: anywhere; user-select: all; padding: .5rem; background: var(--surface-2); border-radius: var(--radius); }
</style>
