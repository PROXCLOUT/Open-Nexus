<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Puzzle, ArrowUpCircle, Trash2, Flame, Store } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import ProjectBadge from '@/components/domain/ProjectBadge.vue'
import ExtensionUpdateDialog from '@/components/domain/ExtensionUpdateDialog.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Switch from '@/components/ui/Switch.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Installed extensions of a project: switch on/off, update (explicit consent when permissions grow), remove = deactivate, purge. */
const props = defineProps<{ projectId: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/projects/{projectId}/extensions', { params: { path: { projectId: props.projectId } } })))
const items = computed(() => data.value?.items ?? [])
const manage = computed(() => can('extension.manage'))
const updating = ref<S['ExtensionInstallation'] | null>(null)
const path = (x: S['ExtensionInstallation']) => ({ path: { projectId: props.projectId, installationId: x.id } })

async function toggle(x: S['ExtensionInstallation'], enabled: boolean) {
  try {
    await unwrap(api.PATCH('/projects/{projectId}/extensions/{installationId}', { params: path(x), body: { enabled } }))
    push(enabled ? t('extension.enabled') : t('extension.disabled'))
  } catch (e) { push(errorMessage(e), 'danger') }
  await reload()
}
function remove(x: S['ExtensionInstallation']) {
  confirmPlan({
    title: t('extension.remove_title', { name: x.name }),
    request: (confirm) => api.DELETE('/projects/{projectId}/extensions/{installationId}', { params: path(x), body: { confirm } }),
    onDone: () => { push(t('extension.removed')); void reload() },
  })
}
function purge(x: S['ExtensionInstallation']) {
  confirmPlan({
    title: t('extension.purge_title', { name: x.name }),
    request: (confirm) => api.POST('/projects/{projectId}/extensions/{installationId}/purge', { params: path(x), body: { confirm } }),
    onDone: () => { push(t('extension.purged')); void reload() },
  })
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
    <StepIntro :what="simple ? t('extension.intro.simple') : t('extension.intro')" :next="t('extension.intro_next')" />
    <div class="bar"><Button v-if="manage" variant="primary" :icon="Store" to="/store?kind=extension">{{ t('extension.browse') }}</Button></div>
    <EmptyState v-if="!items.length" :icon="Puzzle" :title="t('extension.empty')" :text="t('extension.empty_hint')" />
    <ul v-else class="plain list">
      <li v-for="x in items" :key="x.id" class="ext">
        <div class="head">
          <RouterLink :to="`/store/${x.storeItemId}`" class="entity-link">{{ x.name }}</RouterLink>
          <span class="muted small">{{ x.version }}</span>
          <ProjectBadge family="extension" :value="x.status" />
          <Badge :tone="x.trust === 'community' ? 'warn' : 'ok'">{{ t(`store.trust.${x.trust}`) }}</Badge>
          <Badge>{{ t(`store.class.${x.class}`) }}</Badge>
          <Badge v-if="x.updateAvailable" tone="info" :icon="ArrowUpCircle">{{ t('extension.update_available', { version: x.updateAvailable.version }) }}</Badge>
        </div>
        <p v-if="x.status === 'removed' && x.dataRetainedUntil" class="small muted">{{ t('extension.retained_until', { date: formatDate(x.dataRetainedUntil) }) }}</p>
        <div v-if="manage && x.status !== 'removed'" class="acts">
          <Switch :model-value="x.status === 'active'" :label="t('extension.switch')" :hint="t('extension.switch_hint')" :disabled="x.status !== 'active' && x.status !== 'disabled'" @update:model-value="(v) => toggle(x, v)" />
          <Button v-if="x.updateAvailable" size="s" :icon="ArrowUpCircle" @click="updating = x">{{ t('extension.update') }}</Button>
          <Button size="s" variant="ghost" :icon="Trash2" @click="remove(x)">{{ t('extension.remove') }}</Button>
        </div>
        <div v-else-if="manage" class="acts">
          <Button size="s" variant="danger" :icon="Flame" @click="purge(x)">{{ t('extension.purge') }}</Button>
        </div>
      </li>
    </ul>
    <ExtensionUpdateDialog v-if="updating" :project-id="projectId" :installation="updating" @close="updating = null" @done="reload" />
  </LoadState>
</template>

<style scoped>
.bar { display: flex; justify-content: flex-end; margin: var(--sp-3) 0; }
.list { display: grid; gap: var(--sp-3); }
.ext { padding: var(--sp-4); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); display: grid; gap: var(--sp-2); }
.head { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; font-weight: 650; }
.ext p { margin: 0; }
.acts { display: flex; gap: var(--sp-3); flex-wrap: wrap; align-items: center; }
</style>
