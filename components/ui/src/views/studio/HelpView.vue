<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import Field from '@/components/Field.vue'
import Button from '@/components/Button.vue'
import Badge from '@/components/Badge.vue'

const { t, d } = useI18n()

const { data: state, loading, reload } = useLoad(async () => {
  const projects = await unwrap(api.GET('/projects'))
  const per = await Promise.all(projects.map(async (p) => ({
    sites: await unwrap(api.GET('/projects/{projectId}/sites', { params: { path: { projectId: p.id } } })),
    requests: await unwrap(api.GET('/projects/{projectId}/help-requests', { params: { path: { projectId: p.id } } })),
  })))
  const sites = per.flatMap((x) => x.sites)
  const requests = per.flatMap((x) => x.requests).sort((a, b) => b.createdAt.localeCompare(a.createdAt))
  return { projectId: projects[0]?.id ?? '', sites, requests }
})

const subject = ref('')
const message = ref('')
const siteId = ref('')
const busy = ref(false)
const error = ref('')
const sent = ref(false)

const tone = { open: 'info', in_progress: 'warn', resolved: 'ok' } as const

async function send() {
  const site = state.value?.sites.find((s) => s.id === siteId.value)
  const projectId = site?.projectId ?? state.value?.projectId
  if (!projectId) return
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.POST('/projects/{projectId}/help-requests', {
      params: { path: { projectId } },
      body: { subject: subject.value, message: message.value, ...(site ? { siteId: site.id } : {}) },
    }))
    subject.value = ''
    message.value = ''
    siteId.value = ''
    sent.value = true
    await reload()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <h1>{{ t('studio.help.title') }}</h1>
  <p>{{ t('studio.help.intro') }}</p>

  <div v-if="sent" class="card stack" role="status">
    <h2>{{ t('studio.help.success_title') }}</h2>
    <p>{{ t('studio.help.success_text') }}</p>
    <div class="row"><Button @click="sent = false">{{ t('studio.help.another') }}</Button></div>
  </div>

  <form v-else class="card stack" @submit.prevent="send">
    <Field v-slot="{ id }" :label="t('studio.help.subject_label')">
      <input :id="id" v-model.trim="subject" maxlength="120" required />
    </Field>
    <Field v-slot="{ id }" :label="t('studio.help.message_label')">
      <textarea :id="id" v-model.trim="message" rows="6" maxlength="5000" required />
    </Field>
    <Field v-if="state?.sites.length" v-slot="{ id }" :label="t('studio.help.site_label')">
      <select :id="id" v-model="siteId">
        <option value="">{{ t('studio.help.site_none') }}</option>
        <option v-for="s in state.sites" :key="s.id" :value="s.id">{{ s.name }}</option>
      </select>
    </Field>
    <p class="muted">{{ t('studio.help.context_note') }}</p>
    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <div class="row"><Button variant="primary" type="submit" :busy="busy" :disabled="loading || !state?.projectId">{{ t('studio.help.send') }}</Button></div>
  </form>

  <section class="stack" aria-labelledby="h-mine">
    <h2 id="h-mine">{{ t('studio.help.mine_title') }}</h2>
    <p v-if="state && !state.requests.length" class="muted">{{ t('studio.help.mine_empty') }}</p>
    <ul v-else-if="state" class="list">
      <li v-for="r in state.requests" :key="r.id" class="card stack">
        <div class="row between">
          <strong>{{ r.subject }}</strong>
          <Badge :tone="tone[r.status]">{{ t(`help.status.${r.status}`) }}</Badge>
        </div>
        <p class="muted">{{ d(new Date(r.createdAt), 'long') }}</p>
        <p class="message">{{ r.message }}</p>
        <div v-if="r.reply" class="reply">
          <strong>{{ t('studio.help.reply_label') }}</strong>
          <p class="message">{{ r.reply }}</p>
        </div>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.card { max-width: 40rem; }
.error { color: var(--danger); font-weight: 600; }
.list { list-style: none; padding: 0; display: grid; gap: .75rem; }
.message { white-space: pre-wrap; margin: 0; }
.reply { border-left: 4px solid var(--border); padding-left: .75rem; }
</style>
