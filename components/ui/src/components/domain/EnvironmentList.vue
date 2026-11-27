<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Rocket, ShieldCheck, Trash2, Undo2, Flame, Layers, Skull } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useEnvironmentActions } from '@/views/projects/useEnvironmentActions'
import { formatDate } from '@/utils/format'
import LoadState from './LoadState.vue'
import ProjectBadge from './ProjectBadge.vue'
import EnvironmentCreateDialog from './EnvironmentCreateDialog.vue'
import EnvironmentPromoteDialog from './EnvironmentPromoteDialog.vue'
import ComposeCheckDialog from './ComposeCheckDialog.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/** Environments of a project: production always exists; staging is a clone; previews belong to a branch. */
const props = defineProps<{ projectId: string; projectDeleted?: boolean }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/projects/{projectId}/environments', { params: { path: { projectId: props.projectId } } })))
const { promoting, checking, creating, remove, undelete, purge, purgeNow } = useEnvironmentActions(() => { void reload() })
const manage = computed(() => can('project.manage') && !props.projectDeleted)
const items = computed(() => data.value?.items ?? [])
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
    <StepIntro :what="simple ? t('environment.intro.simple') : t('environment.intro')" :next="t('environment.intro_next')" />
    <div class="bar"><Button v-if="manage" variant="primary" :icon="Plus" @click="creating = true">{{ t('environment.create') }}</Button></div>
    <EmptyState v-if="!items.length" :icon="Layers" :title="t('environment.empty')" :text="t('environment.empty_hint')" />
    <ul v-else class="plain envs">
      <li v-for="e in items" :key="e.id" class="env">
        <div class="head">
          <RouterLink :to="`/environments/${e.id}`" class="entity-link">{{ e.name }}</RouterLink>
          <ProjectBadge family="kind" :value="e.kind" />
          <ProjectBadge family="environment" :value="e.status" />
        </div>
        <p class="small muted">
          <span v-if="e.branch">{{ t('environment.on_branch', { branch: e.branch }) }} · </span>
          <span v-if="e.expiresAt">{{ t('environment.expires', { date: formatDate(e.expiresAt) }) }} · </span>
          <span v-if="e.status === 'pending_deletion' && e.purgeAfter">{{ t('environment.purge_after', { date: formatDate(e.purgeAfter) }) }}</span>
          <span v-else>{{ t('common.created') }}: {{ formatDate(e.createdAt, 'short') }}</span>
        </p>
        <div v-if="manage" class="acts">
          <Button v-if="e.kind === 'staging' && e.status === 'active'" size="s" :icon="Rocket" @click="promoting = e">{{ t('environment.promote') }}</Button>
          <Button size="s" variant="ghost" :icon="ShieldCheck" @click="checking = e">{{ t('environment.compose_check') }}</Button>
          <template v-if="e.status === 'pending_deletion'">
            <Button size="s" variant="ghost" :icon="Undo2" @click="undelete(e)">{{ t('environment.undelete') }}</Button>
            <Button v-if="can('project.delete')" size="s" variant="danger" :icon="Flame" @click="purge(e)">{{ t('environment.purge') }}</Button>
            <Button v-if="can('system.purge') && e.kind !== 'production'" size="s" variant="danger" :icon="Skull" @click="purgeNow(e)">{{ t('purge.now') }}</Button>
          </template>
          <Button v-else-if="e.kind !== 'production'" size="s" variant="ghost" :icon="Trash2" @click="remove(e)">{{ t('common.delete') }}</Button>
        </div>
      </li>
    </ul>
    <EnvironmentCreateDialog v-if="creating" :project-id="projectId" @close="creating = false" @created="reload" />
    <EnvironmentPromoteDialog v-if="promoting" :environment-id="promoting.id" :name="promoting.name" @close="promoting = null" @done="reload" />
    <ComposeCheckDialog v-if="checking" :environment-id="checking.id" @close="checking = null" />
  </LoadState>
</template>

<style scoped>
.bar { display: flex; justify-content: flex-end; margin: var(--sp-3) 0; }
.envs { display: grid; gap: var(--sp-3); }
.env { padding: var(--sp-4); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); display: grid; gap: var(--sp-2); }
.head { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; font-weight: 650; }
.env p { margin: 0; }
.acts { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
</style>
