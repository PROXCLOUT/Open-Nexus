<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import Field from '@/components/Field.vue'
import Button from '@/components/Button.vue'
import EmptyState from '@/components/EmptyState.vue'

const { t } = useI18n()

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

async function connect() {
  const site = sites.value?.find((s) => s.id === siteId.value)
  if (!site) return
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.POST('/projects/{projectId}/domains', { params: { path: { projectId: site.projectId } }, body: { hostname: hostname.value, siteId: site.id } }))
    step.value = 3
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <h1>{{ t('studio.domains.connect') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <EmptyState v-else-if="!sites?.length" :title="t('studio.domains.need_website')">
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

    <div v-else class="card stack" role="status">
      <h2>{{ t('studio.domains.done_title', { name: hostname }) }}</h2>
      <p>{{ t('studio.domains.done_text') }}</p>
      <div class="row"><Button variant="primary" to="/studio/domains">{{ t('studio.domains.to_domains') }}</Button></div>
    </div>
  </template>
</template>

<style scoped>
.error { color: var(--danger); font-weight: 600; }
.card { max-width: 40rem; }
</style>
