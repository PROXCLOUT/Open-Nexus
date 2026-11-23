<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/Button.vue'
import EmptyState from '@/components/EmptyState.vue'
import PlanConfirm from '@/components/PlanConfirm.vue'

const { t, d } = useI18n()
const { push } = useToasts()

const { data: projects } = useLoad(() => unwrap(api.GET('/projects')))
const projectId = ref('')
watch(projects, (list) => { if (list?.length && !projectId.value) projectId.value = list[0].id })

const { data: snapshots, loading, reload } = useLoad(async () => {
  if (!projectId.value) return []
  return unwrap(api.GET('/projects/{projectId}/snapshots', { params: { path: { projectId: projectId.value } } }))
})

const snapshotId = ref('')
const planning = ref(false)
</script>

<template>
  <h1>{{ t('studio.restore.title') }}</h1>
  <p>{{ t('studio.restore.intro') }}</p>

  <label v-if="projects && projects.length > 1" class="field">
    <span>{{ t('studio.restore.which_project') }}</span>
    <select v-model="projectId"><option v-for="p in projects" :key="p.id" :value="p.id">{{ p.name }}</option></select>
  </label>

  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <EmptyState v-else-if="!snapshots?.length" :title="t('studio.restore.empty')" :hint="t('studio.restore.empty_hint')" />
  <form v-else class="card stack" @submit.prevent="planning = true">
    <fieldset class="field stack">
      <legend>{{ t('studio.restore.pick') }}</legend>
      <label v-for="s in snapshots" :key="s.id" class="choice">
        <input v-model="snapshotId" type="radio" name="snapshot" :value="s.id" required />
        <span><strong>{{ d(new Date(s.createdAt), 'long') }}</strong><br /><span class="muted">{{ t(`studio.restore.kind.${s.kind ?? 'manual'}`) }}</span></span>
      </label>
    </fieldset>
    <div class="row"><Button variant="primary" type="submit">{{ t('studio.restore.show_plan') }}</Button></div>
  </form>

  <PlanConfirm
    v-if="planning" :title="t('studio.restore.confirm_title')"
    :request="(confirm) => api.POST('/snapshots/{snapshotId}/restore', { params: { path: { snapshotId } }, body: { confirm } })"
    @close="planning = false"
    @done="push(t('studio.restore.done')); reload()"
  />
</template>

<style scoped>
.card { max-width: 40rem; }
</style>
