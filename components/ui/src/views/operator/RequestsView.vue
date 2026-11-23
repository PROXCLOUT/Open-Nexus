<script setup lang="ts">
import { reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Badge from '@/components/Badge.vue'
import Button from '@/components/Button.vue'
import Field from '@/components/Field.vue'
import EmptyState from '@/components/EmptyState.vue'

const { t, d } = useI18n()
const toasts = useToasts()
const { data: requests, error, loading, reload } = useLoad(() => unwrap(api.GET('/system/help-requests', {})))

const tone = { open: 'info', in_progress: 'warn', resolved: 'ok' } as const
const statuses = ['open', 'in_progress', 'resolved'] as const
const forms = reactive<Record<string, { status: (typeof statuses)[number]; reply: string; busy: boolean }>>({})
const form = (id: string, status: (typeof statuses)[number], reply: string | null) => (forms[id] ??= { status, reply: reply ?? '', busy: false })

async function save(id: string) {
  const f = forms[id]
  f.busy = true
  try {
    await unwrap(api.PATCH('/system/help-requests/{id}', { params: { path: { id } }, body: { status: f.status, ...(f.reply ? { reply: f.reply } : {}) } }))
    toasts.push(t('operator.requests.saved'))
    await reload()
  } catch (e) {
    toasts.push(errorMessage(e), 'danger')
  } finally {
    f.busy = false
  }
}
</script>

<template>
  <h1>{{ t('operator.nav.requests') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="requests">
    <EmptyState v-if="!requests.length" :title="t('operator.requests.empty')" />
    <ul v-else class="list">
      <li v-for="r in requests" :key="r.id" class="card stack">
        <div class="row between">
          <h2>{{ r.subject }}</h2>
          <Badge :tone="tone[r.status]">{{ t(`operator.requests.status.${r.status}`) }}</Badge>
        </div>
        <p class="muted">{{ t('operator.requests.from', { user: r.createdBy, project: r.projectName }) }} · {{ d(new Date(r.createdAt), 'long') }}</p>
        <p class="message">{{ r.message }}</p>

        <details>
          <summary>{{ t('operator.requests.context') }}</summary>
          <p class="muted">{{ t('operator.requests.context_note') }}</p>
          <pre class="mono">{{ JSON.stringify(r.context, null, 2) }}</pre>
        </details>

        <form class="stack" @submit.prevent="save(r.id)">
          <Field v-slot="{ id }" :label="t('common.status')">
            <select :id="id" v-model="form(r.id, r.status, r.reply).status">
              <option v-for="s in statuses" :key="s" :value="s">{{ t(`operator.requests.status.${s}`) }}</option>
            </select>
          </Field>
          <Field v-slot="{ id }" :label="t('operator.requests.reply')">
            <textarea :id="id" v-model="form(r.id, r.status, r.reply).reply" rows="3" maxlength="5000" />
          </Field>
          <div class="row"><Button variant="primary" type="submit" :busy="form(r.id, r.status, r.reply).busy">{{ t('operator.requests.save') }}</Button></div>
        </form>
      </li>
    </ul>
  </template>
</template>

<style scoped>
.error { color: var(--danger); }
.list { list-style: none; padding: 0; display: grid; gap: 1rem; }
.message { white-space: pre-wrap; margin: 0; }
pre { overflow: auto; max-height: 24rem; white-space: pre-wrap; word-break: break-word; }
</style>
