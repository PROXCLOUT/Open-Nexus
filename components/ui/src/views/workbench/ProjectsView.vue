<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import Badge from '@/components/Badge.vue'
import Button from '@/components/Button.vue'
import Field from '@/components/Field.vue'
import EmptyState from '@/components/EmptyState.vue'
import Advanced from '@/components/Advanced.vue'
import type { Isolation } from '@/api/types'

const { t, d } = useI18n()
const router = useRouter()

const { data: projects, error, loading } = useLoad(() => unwrap(api.GET('/projects')))

const name = ref('')
const isolation = ref<Isolation>('standard')
const formError = ref('')
const busy = ref(false)

async function create() {
  busy.value = true
  formError.value = ''
  try {
    const project = await unwrap(api.POST('/projects', { body: { name: name.value, isolation: isolation.value } }))
    await router.push(`/workbench/projects/${project.id}`)
  } catch (e) {
    formError.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

const tone = { provisioning: 'info', ready: 'ok', error: 'danger', deleting: 'warn' } as const
</script>

<template>
  <h1>{{ t('workbench.nav.projects') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="projects">
    <EmptyState v-if="!projects.length" :title="t('workbench.projects.empty')" :hint="t('workbench.projects.empty_hint')" />
    <div v-else class="table-wrap card">
      <table>
        <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('common.status') }}</th><th>{{ t('workbench.projects.sites') }}</th><th>{{ t('workbench.projects.domains') }}</th><th>{{ t('workbench.projects.last_snapshot') }}</th></tr></thead>
        <tbody>
          <tr v-for="p in projects" :key="p.id">
            <td><RouterLink :to="`/workbench/projects/${p.id}`">{{ p.name }}</RouterLink> <span class="muted mono">{{ p.slug }}</span></td>
            <td><Badge :tone="tone[p.status]">{{ t(`project.status.${p.status}`) }}</Badge></td>
            <td>{{ p.summary?.sites ?? 0 }}</td>
            <td>{{ p.summary?.domains ?? 0 }}</td>
            <td>{{ p.summary?.lastSnapshotAt ? d(new Date(p.summary.lastSnapshotAt), 'long') : t('common.never') }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </template>

  <Advanced>
    <form class="card stack" @submit.prevent="create">
      <h2>{{ t('workbench.projects.create') }}</h2>
      <Field v-slot="{ id }" :label="t('common.name')">
        <input :id="id" v-model.trim="name" minlength="2" maxlength="60" required />
      </Field>
      <Field v-slot="{ id }" :label="t('workbench.projects.isolation')">
        <select :id="id" v-model="isolation">
          <option v-for="i in ['standard', 'hardened', 'dedicated']" :key="i" :value="i">{{ t(`isolation.${i}`) }}</option>
        </select>
      </Field>
      <p v-if="formError" class="error" role="alert">{{ formError }}</p>
      <div class="row"><Button variant="primary" type="submit" :busy="busy">{{ t('workbench.projects.create') }}</Button></div>
    </form>
  </Advanced>
</template>

<style scoped>
.error { color: var(--danger); }
</style>
