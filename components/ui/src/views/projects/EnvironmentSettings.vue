<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Trash2, Undo2, Flame, Skull, ShieldHalf, Hourglass, RotateCcw } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { useDialogs } from '@/composables/useDialogs'
import { useRouter } from 'vue-router'
import { formatDate } from '@/utils/format'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import TextField from '@/components/ui/TextField.vue'
import { useEnvironmentActions } from './useEnvironmentActions'
import EnvironmentResetDialog from './EnvironmentResetDialog.vue'
import EnvironmentProductionDeleteDialog from './EnvironmentProductionDeleteDialog.vue'
import type { S } from '@/api/types'

/**
 * Umgebung › Einstellungen: name, read-only facts (server, status), link to the egress rules and the danger zone (reset, delete with retention
 * period, restore, purge now). Production can be deleted when another environment takes over; it is the only one: delete the project or reset it.
 */
const props = defineProps<{ env: S['Environment'] }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { push } = useToasts()
const { remove, reset, removeProduction, undelete, purge, purgeNow } = useEnvironmentActions(() => emit('changed'))

const name = ref(props.env.name)
const saving = ref(false)
const pending = computed(() => props.env.status === 'pending_deletion')
const production = computed(() => props.env.kind === 'production')
const manage = computed(() => can('project.manage'))
const project = ref<S['Project'] | null>(null)
void unwrap(api.GET('/projects/{projectId}', { params: { path: { projectId: props.env.projectId } } })).then((p) => { project.value = p }).catch(() => { /* the server stays unnamed */ })

const resetting = ref(false)
const deletingProduction = ref(false)
// Environments that can take over the production role (active staging or preview); none = production is the only environment
const candidates = ref<S['Environment'][]>([])
if (props.env.kind === 'production') {
  void unwrap(api.GET('/projects/{projectId}/environments', { params: { path: { projectId: props.env.projectId } } }))
    .then((l) => { candidates.value = l.items.filter((e) => e.kind !== 'production' && e.status === 'active') })
    .catch(() => { /* without the list production is handled like the only environment */ })
}
// The whole project can still be deleted right from the environment (operator wish: not only from the project settings).
const { confirmPlan } = useDialogs()
const router = useRouter()
function removeProject() {
  const projectName = project.value?.name ?? props.env.name
  const projectId = props.env.projectId
  confirmPlan({
    title: t('project.delete_title', { name: projectName }),
    request: (confirm) => api.DELETE('/projects/{projectId}', { params: { path: { projectId } }, body: { confirm } }),
    onDone: () => { push(t('project.marked_deleted')); emit('changed') },
    purgeNow: { kind: 'project', id: projectId, name: projectName, onDone: () => { void router.push('/projects') } },
  })
}

async function save() {
  saving.value = true
  try {
    await unwrap(api.PATCH('/environments/{environmentId}', { params: { path: { environmentId: props.env.id } }, body: { name: name.value.trim() } }))
    push(t('envset.renamed'))
    emit('changed')
  } catch (e) { push(errorMessage(e), 'danger') } finally { saving.value = false }
}
</script>

<template>
  <div class="stack">
    <Card v-if="pending" :title="t('envset.pending_title')" tone="danger">
      <p class="row"><Hourglass :size="18" aria-hidden="true" /> <span>{{ t('envset.pending_text', { date: env.purgeAfter ? formatDate(env.purgeAfter) : '' }) }}</span></p>
      <div class="row">
        <Button v-if="manage" variant="primary" :icon="Undo2" @click="undelete(env)">{{ t('environment.undelete') }}</Button>
        <Button v-if="can('project.delete')" variant="danger" :icon="Flame" @click="purge(env)">{{ t('environment.purge') }}</Button>
        <Button v-if="can('system.purge') && !production" variant="danger" :icon="Skull" @click="purgeNow(env)">{{ t('purge.now') }}</Button>
      </div>
    </Card>

    <Card :title="t('envset.general')">
      <form class="form" @submit.prevent="save">
        <div class="form-row">
          <TextField v-model="name" :disabled="!manage" required :label="t('envset.name_label')" :hint="t('envset.name_hint')" :help="t('envset.name_help')" :example="t('envset.name_example')" />
          <div class="soon">
            <TextField :model-value="''" disabled :label="t('envset.description_label')" :hint="t('envset.description_hint')" :help="t('envset.description_help')" :example="t('envset.description_example')" />
            <Badge tone="info">{{ t('web.soon') }}</Badge>
          </div>
        </div>
        <div v-if="manage"><Button type="submit" variant="primary" :busy="saving" :disabled="name.trim() === env.name || name.trim().length < 2">{{ t('common.save') }}</Button></div>
      </form>
      <dl class="kv facts">
        <dt>{{ t('envset.kind') }}</dt><dd>{{ t(`environment.kind_text.${env.kind}.simple`) }}</dd>
        <dt>{{ t('envset.status') }}</dt><dd>{{ env.status }}</dd>
        <dt>{{ t('envset.server') }}</dt><dd><code>{{ project?.nodeId ?? '…' }}</code> <span class="small muted">{{ t('envset.server_hint') }}</span></dd>
        <template v-if="!simple"><dt>{{ t('environment.cell') }}</dt><dd><code>{{ env.cellId }}</code></dd></template>
      </dl>
      <p v-if="!simple" class="row"><ShieldHalf :size="16" aria-hidden="true" /> <RouterLink :to="`/environments/${env.id}/egress`">{{ t('envset.egress_link') }}</RouterLink>
        <span class="small muted">{{ t('envset.egress_hint') }}</span></p>
    </Card>

    <Card v-if="can('project.delete') && !pending" :title="t('envset.reset')" tone="danger">
      <p class="muted">{{ t('envset.reset_hint') }}</p>
      <p class="small muted">{{ t('envset.reset_help') }} {{ t('field.example') }} <code>{{ t('envset.reset_example') }}</code></p>
      <div class="row"><Button variant="danger" :icon="RotateCcw" :disabled="env.status !== 'active'" data-test="env-reset" @click="resetting = true">{{ t('envset.reset') }}</Button></div>
    </Card>

    <Card v-if="manage && !pending" :title="t('envset.danger')" tone="danger">
      <template v-if="production">
        <template v-if="candidates.length > 0">
          <p class="muted">{{ t('envset.production_delete_explain') }}</p>
          <div class="row"><Button v-if="can('project.delete')" variant="danger" :icon="Trash2" data-test="env-delete-production" @click="deletingProduction = true">{{ t('envset.delete_production') }}</Button></div>
        </template>
        <p v-else class="muted" data-test="production-only">{{ t('envset.production_only_explain') }}</p>
        <div class="row">
          <Button v-if="can('project.delete')" variant="danger" :icon="Trash2" data-test="env-delete-project" @click="removeProject">{{ t('envset.delete_with_project', { name: project?.name ?? '' }) }}</Button>
          <RouterLink :to="`/projects/${env.projectId}/settings`">{{ t('envset.to_project_settings') }}</RouterLink>
        </div>
        <p class="small muted">{{ t('envset.delete_with_project_hint') }}</p>
        <p v-if="can('system.purge')" class="small muted">{{ t('envset.production_purge_hint') }}</p>
      </template>
      <template v-else>
        <p class="muted">{{ t('envset.delete_hint') }}</p>
        <p class="small muted">{{ t('envset.delete_help') }} {{ t('field.example') }} <code>{{ t('envset.delete_example') }}</code></p>
        <div class="row">
          <Button variant="danger" :icon="Trash2" @click="remove(env)">{{ t('envset.delete') }}</Button>
          <Button v-if="can('system.purge')" variant="danger" :icon="Skull" @click="purgeNow(env)">{{ t('purge.now') }}</Button>
        </div>
        <p v-if="can('system.purge')" class="small muted">{{ t('envset.purge_now_hint') }}</p>
      </template>
    </Card>

    <EnvironmentResetDialog v-if="resetting" :env="env" @close="resetting = false" @submit="(o) => { resetting = false; reset(env, o) }" />
    <EnvironmentProductionDeleteDialog v-if="deletingProduction" :env="env" :candidates="candidates" @close="deletingProduction = false" @submit="(id) => { deletingProduction = false; removeProduction(env, id) }" />
  </div>
</template>

<style scoped>
.row { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.soon { display: grid; gap: var(--sp-2); align-content: start; }
.facts { margin-top: var(--sp-4); }
</style>
