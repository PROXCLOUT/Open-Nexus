<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import type { Domain } from '@/api/types'
import Field from '@/components/Field.vue'
import Button from '@/components/Button.vue'
import EmptyState from '@/components/EmptyState.vue'

const { t, d } = useI18n()
const route = useRoute()

const { data: sites, loading } = useLoad(async () => {
  const projects = await unwrap(api.GET('/projects'))
  const lists = await Promise.all(projects.map((p) => unwrap(api.GET('/projects/{projectId}/sites', { params: { path: { projectId: p.id } } }))))
  return lists.flat()
})

const step = ref(1)
const hostname = ref('')
const siteId = ref('')
const error = ref('')
const busy = ref(false)
const checking = ref(false)
const copied = ref('')
const domain = ref<Domain>()
const projectId = ref('')

// Resume the instructions of an existing domain: /studio/domains/new?domain=<id>
const resume = String(route.query.domain ?? '')
useLoad(async () => {
  if (!resume) return
  const projects = await unwrap(api.GET('/projects'))
  for (const p of projects) {
    const found = (await unwrap(api.GET('/projects/{projectId}/domains', { params: { path: { projectId: p.id } } }))).find((x) => x.id === resume)
    if (found) {
      domain.value = found
      projectId.value = p.id
      hostname.value = found.hostname
      step.value = 3
    }
  }
})

async function connect() {
  const site = sites.value?.find((s) => s.id === siteId.value)
  if (!site) return
  busy.value = true
  error.value = ''
  try {
    domain.value = await unwrap(api.POST('/projects/{projectId}/domains', { params: { path: { projectId: site.projectId } }, body: { hostname: hostname.value, siteId: site.id } }))
    projectId.value = site.projectId
    step.value = 3
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

const refresh = async () => {
  const list = await unwrap(api.GET('/projects/{projectId}/domains', { params: { path: { projectId: projectId.value } } }))
  domain.value = list.find((x) => x.id === domain.value?.id) ?? domain.value
}

/** Starts the check (a job) and waits until the server has looked at the records. */
async function checkNow() {
  if (!domain.value) return
  checking.value = true
  error.value = ''
  const before = domain.value.verification.checkedAt
  try {
    await unwrap(api.POST('/domains/{domainId}/verify', { params: { path: { domainId: domain.value.id } } }))
    for (let i = 0; i < 15; i++) {
      await refresh()
      if (domain.value?.verification.checkedAt !== before || domain.value?.verification.status !== 'pending') break
      await new Promise((r) => setTimeout(r, 1000))
    }
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    checking.value = false
  }
}

async function copy(text: string, what: string) {
  try {
    await navigator.clipboard.writeText(text)
    copied.value = what
  } catch {
    copied.value = ''
  }
}

const status = computed(() => domain.value?.verification.status ?? 'pending')
const records = computed(() => {
  const dom = domain.value
  if (!dom) return []
  return [
    { id: 'txt', title: t('studio.domains.wizard.record_one'), type: 'TXT', name: dom.verification.txtName ?? '', value: dom.verification.txtValue ?? '' },
    { id: 'target', title: t('studio.domains.wizard.record_two'), type: dom.dnsTarget.type, name: dom.hostname, value: dom.dnsTarget.value },
  ]
})
</script>

<template>
  <h1>{{ t('studio.domains.connect') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <EmptyState v-else-if="!sites?.length && step < 3" :title="t('studio.domains.need_website')">
    <Button variant="primary" to="/studio/websites/new">{{ t('studio.websites.create') }}</Button>
  </EmptyState>
  <template v-else>
    <p class="muted">{{ t('common.step', { current: step, total: 3 }) }}</p>

    <form v-if="step === 1" class="card stack" @submit.prevent="step = 2">
      <Field v-slot="{ id, describedby }" :label="t('studio.domains.name_label')" :hint="t('studio.domains.name_hint')">
        <input :id="id" v-model.trim="hostname" :aria-describedby="describedby" inputmode="url" autocapitalize="none" required />
      </Field>
      <div class="row"><Button variant="primary" type="submit">{{ t('common.next') }}</Button></div>
    </form>

    <form v-else-if="step === 2" class="card stack" @submit.prevent="connect">
      <fieldset class="field stack">
        <legend>{{ t('studio.domains.site_label') }}</legend>
        <label v-for="s in sites" :key="s.id" class="choice">
          <input v-model="siteId" type="radio" name="site" :value="s.id" required />
          <strong>{{ s.name }}</strong>
        </label>
      </fieldset>
      <p v-if="error" class="error" role="alert">{{ error }}</p>
      <div class="row">
        <Button @click="step = 1">{{ t('common.back') }}</Button>
        <Button variant="primary" type="submit" :busy="busy">{{ t('studio.domains.finish') }}</Button>
      </div>
    </form>

    <div v-else-if="domain" class="card stack">
      <h2>{{ t('studio.domains.wizard.title', { name: hostname }) }}</h2>
      <p>{{ t('studio.domains.wizard.intro') }}</p>

      <section v-for="r in records" :key="r.id" class="record stack" :aria-labelledby="`rec-${r.id}`">
        <h3 :id="`rec-${r.id}`">{{ r.title }}</h3>
        <dl class="fields">
          <dt>{{ t('studio.domains.wizard.type') }}</dt>
          <dd class="mono">{{ r.type }}</dd>
          <dt>{{ t('studio.domains.wizard.name') }}</dt>
          <dd class="row"><code class="mono">{{ r.name }}</code><Button variant="ghost" @click="copy(r.name, `${r.id}-name`)">{{ t('studio.domains.wizard.copy') }}</Button><span v-if="copied === `${r.id}-name`" role="status">{{ t('studio.domains.wizard.copied') }}</span></dd>
          <dt>{{ t('studio.domains.wizard.value') }}</dt>
          <dd class="row"><code class="mono">{{ r.value }}</code><Button variant="ghost" @click="copy(r.value, `${r.id}-value`)">{{ t('studio.domains.wizard.copy') }}</Button><span v-if="copied === `${r.id}-value`" role="status">{{ t('studio.domains.wizard.copied') }}</span></dd>
        </dl>
      </section>

      <p class="muted">{{ t('studio.domains.wizard.takes_time') }}</p>

      <p role="status" class="state" :class="`state-${status}`">
        <strong v-if="status === 'verified'">{{ t('studio.domains.wizard.state_verified') }}</strong>
        <strong v-else-if="status === 'failed'">{{ t('studio.domains.wizard.state_failed') }}</strong>
        <strong v-else>{{ t('studio.domains.wizard.state_pending') }}</strong>
        <span class="muted"> {{ domain.verification.checkedAt ? t('studio.domains.wizard.checked_at', { time: d(new Date(domain.verification.checkedAt), 'long') }) : t('studio.domains.wizard.not_checked') }}</span>
      </p>
      <p v-if="error" class="error" role="alert">{{ error }}</p>

      <div class="row">
        <Button v-if="status !== 'verified'" variant="primary" :busy="checking" @click="checkNow">{{ t('studio.domains.wizard.check_now') }}</Button>
        <Button :variant="status === 'verified' ? 'primary' : 'secondary'" to="/studio/domains">{{ t('studio.domains.to_domains') }}</Button>
      </div>
    </div>
  </template>
</template>

<style scoped>
.error { color: var(--danger); font-weight: 600; }
.card { max-width: 40rem; }
.record { border: 1px solid var(--border); border-radius: var(--radius); padding: .75rem 1rem; }
.fields { display: grid; grid-template-columns: max-content 1fr; gap: .25rem 1rem; margin: 0; align-items: center; }
.fields dd { margin: 0; min-width: 0; }
code { overflow-wrap: anywhere; }
.state-verified { color: var(--ok, inherit); }
.state-failed { color: var(--danger); }
</style>
