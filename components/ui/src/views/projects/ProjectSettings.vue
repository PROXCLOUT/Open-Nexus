<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Trash2, Undo2, Flame, MoveRight, Hourglass, Skull } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import type { PurgeNowSpec } from '@/composables/usePurgeNow'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import Card from '@/components/ui/Card.vue'
import UpdatePolicyForm from '@/views/software/UpdatePolicyForm.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Rename, move to another server, soft delete (with countdown until it can be purged), undelete and purge (second signature). */
const props = defineProps<{ project: S['Project'] }>()
const emit = defineEmits<{ changed: []; deleted: [] }>()
const { t } = useI18n()
const { can, isOperator } = useAuth()
const { confirmPlan, openPurgeNow } = useDialogs()
const purgeSpec = (): PurgeNowSpec => ({ kind: 'project', id: props.project.id, name: props.project.name, onDone: () => emit('deleted') })
const { push } = useToasts()

const name = ref(props.project.name)
const slug = ref(props.project.slug)
const saving = ref(false)
const nodes = ref<Option[]>([])
const nodeId = ref('')
const pending = computed(() => props.project.status === 'pending_deletion')
const pathOf = () => ({ path: { projectId: props.project.id } })

onMounted(async () => {
  if (!can('project.move')) return
  try {
    const list = await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 100, role: 'web' }) } }))
    nodes.value = list.items.filter((n) => n.id !== props.project.nodeId).map((n) => ({ value: n.id, label: n.name }))
  } catch { /* customers may not list servers: the move section then stays empty */ }
})

const now = ref(Date.now())
const remainingMs = computed(() => (props.project.purgeAfter ? Date.parse(props.project.purgeAfter) - now.value : 0))
const countdown = computed(() => {
  const ms = Math.max(0, remainingMs.value)
  return { days: Math.floor(ms / 86_400_000), hours: Math.floor((ms % 86_400_000) / 3_600_000) }
})

async function save() {
  saving.value = true
  try {
    await unwrap(api.PATCH('/projects/{projectId}', { params: pathOf(), body: { name: name.value.trim(), slug: slug.value.trim() } }))
    push(t('project.renamed'))
    emit('changed')
  } catch (e) { push(errorMessage(e), 'danger') } finally { saving.value = false }
}
function move() {
  confirmPlan({
    title: t('project.move_title', { name: props.project.name }),
    request: (confirm) => api.POST('/projects/{projectId}/move', { params: pathOf(), body: { confirm, nodeId: nodeId.value } }),
    onDone: () => { push(t('project.moved')); emit('changed') },
  })
}
function remove() {
  confirmPlan({
    title: t('project.delete_title', { name: props.project.name }),
    request: (confirm) => api.DELETE('/projects/{projectId}', { params: pathOf(), body: { confirm } }),
    onDone: () => { push(t('project.marked_deleted')); emit('changed') },
    purgeNow: purgeSpec(),
  })
}
async function undelete() {
  try {
    await unwrap(api.POST('/projects/{projectId}/undelete', { params: pathOf() }))
    push(t('project.undeleted'))
    emit('changed')
  } catch (e) { push(errorMessage(e), 'danger') }
}
function purge() {
  if (remainingMs.value > 0 && can('system.purge')) return openPurgeNow(purgeSpec()) // admin: no waiting for the grace period
  confirmPlan({
    title: t('project.purge_title', { name: props.project.name }),
    request: (confirm, approval) => api.POST('/projects/{projectId}/purge', { params: pathOf(), body: { confirm, ...(approval ? { approval } : {}) } }),
    approval: { op: 'cell.purge', target: { type: 'project', id: props.project.id } },
    onDone: () => { push(t('project.purged')); emit('deleted') },
  })
}
</script>

<template>
  <div class="stack">
    <Card v-if="pending" :title="t('project.pending_title')" tone="danger">
      <p class="row"><Hourglass :size="18" aria-hidden="true" />
        <span>{{ t('project.pending_text', { date: project.purgeAfter ? formatDate(project.purgeAfter) : '' }) }}</span></p>
      <p v-if="remainingMs > 0" class="count" role="timer">{{ t('project.countdown', { days: countdown.days, hours: countdown.hours }) }}</p>
      <p v-else class="muted">{{ t('project.countdown_over') }}</p>
      <div class="row">
        <Button v-if="can('project.delete')" variant="primary" :icon="Undo2" @click="undelete">{{ t('project.undelete') }}</Button>
        <Button v-if="can('project.delete')" variant="danger" :icon="Flame" :disabled="remainingMs > 0 && !can('system.purge')" @click="purge">{{ t('project.purge') }}</Button>
        <Button v-if="can('system.purge')" variant="danger" :icon="Skull" @click="openPurgeNow(purgeSpec())">{{ t('purge.now') }}</Button>
      </div>
      <p class="muted small">{{ t('project.purge_hint') }}</p>
    </Card>

    <Card v-if="can('project.manage')" :title="t('project.rename')">
      <form class="form row-form" @submit.prevent="save">
        <TextField v-model="name" :label="t('project.name')" required :hint="t('project.name_hint')" :help="t('project.name_help')" :example="t('project.name_example')" class="grow" />
        <TextField v-model="slug" mono :label="t('project.slug')" required :hint="t('project.slug_hint')" :help="t('project.slug_help')" :example="t('project.slug_example')" class="grow" />
        <Button type="submit" variant="primary" :busy="saving" :disabled="(name === project.name && slug === project.slug) || name.trim().length < 2">{{ t('common.save') }}</Button>
      </form>
    </Card>

    <Card v-if="can('project.move') && nodes.length && !pending" :title="t('project.move')">
      <StepIntro :what="t('project.move_what')" :next="t('project.move_next')" />
      <div class="row-form top">
        <SelectField v-model="nodeId" :label="t('project.target_server')" :options="nodes" :empty="t('common.choose')" :hint="t('project.target_hint')" :help="t('project.target_help')" :example="t('project.target_example')" class="grow" />
        <Button :icon="MoveRight" :disabled="!nodeId" @click="move">{{ t('environment.review_plan') }}</Button>
      </div>
    </Card>

    <UpdatePolicyForm v-if="can('software.read')" scope="project" :id="project.id" />
    <Card v-if="can('project.delete') && !pending" :title="t('project.delete')" tone="danger">
      <p class="muted">{{ isOperator ? t('project.delete_hint') : t('project.delete_hint.simple') }}</p>
      <Button variant="danger" :icon="Trash2" @click="remove">{{ t('project.delete') }}</Button>
    </Card>
  </div>
</template>

<style scoped>
.row-form { display: flex; gap: var(--sp-3); align-items: flex-end; flex-wrap: wrap; }
.top { margin-top: var(--sp-3); }
.grow { flex: 1 1 14rem; }
.count { font-size: var(--fs-xl); font-weight: 700; font-variant-numeric: tabular-nums; margin: var(--sp-2) 0; }
</style>
