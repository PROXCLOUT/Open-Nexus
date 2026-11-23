<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage } from '@/composables/useApi'
import Field from '@/components/Field.vue'
import Button from '@/components/Button.vue'
import type { Runtime } from '@/api/types'

const { t } = useI18n()

const types: Runtime[] = ['static', 'php', 'php-legacy']
const step = ref(1)
const name = ref('')
const runtime = ref<Runtime>('static')
const error = ref('')
const busy = ref(false)

async function create() {
  busy.value = true
  error.value = ''
  try {
    // Customers have one workspace; the first website creates it.
    const projects = await unwrap(api.GET('/projects'))
    const project = projects[0] ?? (await unwrap(api.POST('/projects', { body: { name: name.value } })))
    await unwrap(api.POST('/projects/{projectId}/sites', { params: { path: { projectId: project.id } }, body: { name: name.value, runtime: runtime.value } }))
    step.value = 3
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <h1>{{ t('studio.websites.create') }}</h1>
  <p class="muted">{{ t('common.step', { current: step, total: 3 }) }}</p>

  <form v-if="step === 1" class="card stack" @submit.prevent="step = 2">
    <Field v-slot="{ id, describedby }" :label="t('studio.wizard.name_label')" :hint="t('studio.wizard.name_hint')">
      <input :id="id" v-model.trim="name" :aria-describedby="describedby" minlength="2" maxlength="60" required />
    </Field>
    <div class="row"><Button variant="primary" type="submit">{{ t('common.next') }}</Button></div>
  </form>

  <form v-else-if="step === 2" class="card stack" @submit.prevent="create">
    <fieldset class="field stack">
      <legend>{{ t('studio.wizard.type_label') }}</legend>
      <label v-for="type in types" :key="type" class="choice">
        <input v-model="runtime" type="radio" name="runtime" :value="type" />
        <span><strong>{{ t(`studio.runtime.${type}`) }}</strong><br /><span class="muted">{{ t(`studio.runtime_hint.${type}`) }}</span></span>
      </label>
    </fieldset>
    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <div class="row">
      <Button @click="step = 1">{{ t('common.back') }}</Button>
      <Button variant="primary" type="submit" :busy="busy">{{ t('studio.wizard.finish') }}</Button>
    </div>
  </form>

  <div v-else class="card stack" role="status">
    <h2>{{ t('studio.wizard.done_title', { name }) }}</h2>
    <p>{{ t('studio.wizard.done_text') }}</p>
    <div class="row"><Button variant="primary" to="/studio/websites">{{ t('studio.wizard.to_websites') }}</Button></div>
  </div>
</template>

<style scoped>
.error { color: var(--danger); font-weight: 600; }
.card { max-width: 40rem; }
</style>
