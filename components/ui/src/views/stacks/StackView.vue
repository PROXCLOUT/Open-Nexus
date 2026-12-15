<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Check, Container, FileText, Globe, HardDrive, History, KeyRound, LayoutDashboard, Network, ScrollText, Variable } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { usePolling } from '@/composables/usePolling'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import LoadState from '@/components/domain/LoadState.vue'
import PageHeader from '@/components/domain/PageHeader.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Tabs from '@/components/ui/Tabs.vue'
import StackDomains from './StackDomains.vue'
import StackKeyCard from './StackKeyCard.vue'
import StackLogs from './StackLogs.vue'
import StackNetwork from './StackNetwork.vue'
import StackOverview from './StackOverview.vue'
import StackRevisions from './StackRevisions.vue'
import StackServices from './StackServices.vue'
import StackVariables from './StackVariables.vue'
import StackVolumes from './StackVolumes.vue'
import { STACK_TABS, guideSteps, shortCommit } from './stacks'
import { useStackActions } from './useStackActions'
import type { ComposeStack, StackKey } from '@/api/types'

/** One stack: the three steps of a new stack on top, then the configuration in tabs. Polls while it changes (deploy, inspect). */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()

const stack = shallowRef<ComposeStack>()
const key = shallowRef<StackKey>()
const loading = ref(true)
const error = ref('')
const keyBusy = ref(false)
const version = ref('0')

async function loadStack() {
  try { stack.value = await unwrap(api.GET('/stacks/{stackId}', { params: { path: { stackId: props.id } } })); error.value = '' } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
async function loadKey() {
  try { key.value = await unwrap(api.GET('/stacks/{stackId}/key', { params: { path: { stackId: props.id } } })) } catch { /* the key card says nothing until it is known */ }
}
async function refresh() { await Promise.all([loadStack(), loadKey()]); version.value = `${Date.now()}` }
// the stack every 5 s (a job changes it), the key while the approval is still open (the operator does it on the server in the meantime)
const poll = usePolling(async () => { await loadStack(); if (key.value?.approval.state !== 'approved') await loadKey() }, 5000)
watch(() => props.id, () => { loading.value = true; stack.value = undefined; key.value = undefined; void poll.refresh() })

const canManage = computed(() => can('stack.manage'))
const actions = useStackActions(stack, refresh)
const allowed = ref<string[]>([...STACK_TABS])
const tab = useTabQuery(allowed)
const ICONS = { overview: LayoutDashboard, services: Container, variables: Variable, domains: Globe, network: Network, volumes: HardDrive, logs: ScrollText, history: History, key: KeyRound } as const
const tabs = computed(() => STACK_TABS.map((id) => ({ id, label: t(`stacks.tab.${id}`), icon: ICONS[id] })))
const steps = computed(() => (stack.value && !stack.value.currentRevision ? guideSteps(stack.value, key.value?.approval.state) : []))

// key actions
const removingKey = ref(false)
async function rotate() {
  keyBusy.value = true
  try {
    key.value = await unwrap(api.POST('/stacks/{stackId}/key/rotate', { params: { path: { stackId: props.id } } }))
    push(key.value.pending ? t('stacks.key.rotate_prepared') : t('stacks.key.rotate_promoted'))
    await refresh()
  } catch (e) { push(errorMessage(e), 'danger') } finally { keyBusy.value = false }
}
async function removeKey() {
  await unwrap(api.DELETE('/stacks/{stackId}/key', { params: { path: { stackId: props.id } } }))
  push(t('stacks.key.deleted'))
  await refresh()
}
async function recheck() { keyBusy.value = true; await loadKey(); keyBusy.value = false }
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!stack" :lines="6" @retry="poll.refresh">
    <template v-if="stack">
      <PageHeader :title="stack.name" :subtitle="`${stack.repo} (${stack.ref})`">
        <template #status><StatusBadge kind="stack" :value="stack.status" /></template>
      </PageHeader>

      <section v-if="steps.length" class="guide" :aria-label="t('stacks.guide.title')" data-test="stack-guide">
        <h2 class="gt">{{ t('stacks.guide.title') }}</h2>
        <ol class="gsteps">
          <li v-for="(s, i) in steps" :key="s.id" :class="{ done: s.done }" :data-step="s.id" :data-done="s.done">
            <span class="num" aria-hidden="true"><Check v-if="s.done" :size="14" /><template v-else>{{ i + 1 }}</template></span>
            <span>{{ t(`stacks.guide.${s.id}`) }}</span><span class="sr-only"> {{ s.done ? t('stacks.ready.ok') : t('stacks.ready.open') }}</span>
          </li>
        </ol>
      </section>

      <JobProgress v-if="actions.jobId.value" :job-id="actions.jobId.value" @done="actions.jobDone" />
      <p v-if="stack.inspectedCommit && !stack.currentRevision" class="small muted row"><FileText :size="14" aria-hidden="true" /> {{ t('stacks.guide.inspected', { commit: shortCommit(stack.inspectedCommit) }) }}</p>

      <Tabs v-model="tab" :items="tabs" :label="t('stacks.title')" />
      <StackKeyCard v-if="tab === 'key' && key" :stack-key="key" :can-manage="canManage" :can-delete="!stack.currentRevision" :busy="keyBusy" @rotate="rotate" @remove="removingKey = true" @recheck="recheck" />
      <template v-else-if="tab === 'overview'">
        <StackKeyCard v-if="key && !stack.currentRevision" :stack-key="key" :can-manage="canManage" :can-delete="true" :busy="keyBusy" @rotate="rotate" @remove="removingKey = true" @recheck="recheck" />
        <StackOverview :stack="stack" :approval="key?.approval.state" :can-manage="canManage" :actions="actions" />
      </template>
      <StackServices v-else-if="tab === 'services'" :stack="stack" :can-manage="canManage" :actions="actions" @changed="refresh" />
      <StackVariables v-else-if="tab === 'variables'" :stack="stack" :can-manage="canManage" @changed="refresh" />
      <StackDomains v-else-if="tab === 'domains'" :stack="stack" :can-manage="canManage" @changed="refresh" />
      <StackNetwork v-else-if="tab === 'network'" :stack="stack" :can-manage="canManage" @changed="refresh" />
      <StackVolumes v-else-if="tab === 'volumes'" :stack="stack" :can-manage="canManage" @changed="refresh" />
      <StackLogs v-else-if="tab === 'logs'" :stack="stack" />
      <StackRevisions v-else-if="tab === 'history'" :stack="stack" :can-manage="canManage" :actions="actions" :version="version" />
    </template>
  </LoadState>
  <ConfirmDialog v-if="removingKey" :title="t('stacks.key.delete_title')" :text="t('stacks.key.delete_text')" :confirm-label="t('stacks.key.delete')" danger :action="removeKey" @close="removingKey = false" />
</template>

<style scoped>
.guide { display: grid; gap: var(--sp-2); margin-bottom: var(--sp-4); padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); }
.gt { margin: 0; font-size: var(--fs); }
.gsteps { margin: 0; padding: 0; list-style: none; display: grid; gap: var(--sp-2); }
.gsteps li { display: flex; gap: var(--sp-2); align-items: center; }
.num { display: inline-grid; place-items: center; flex: none; width: 1.5rem; height: 1.5rem; border-radius: 50%; border: 1px solid var(--border-strong); font-size: var(--fs-s); font-weight: 650; }
.done .num { background: var(--ok); border-color: var(--ok); color: var(--surface); }
.done { color: var(--text-2); }
</style>
