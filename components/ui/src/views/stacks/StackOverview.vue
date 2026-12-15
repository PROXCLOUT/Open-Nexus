<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, CircleDashed, Play, RotateCw, Rocket, ScanSearch, Square, Trash2, XCircle } from 'lucide-vue-next'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import TextField from '@/components/ui/TextField.vue'
import { formatDate } from '@/utils/format'
import StackDeleteDialog from './StackDeleteDialog.vue'
import StackErrorBox from './StackErrorBox.vue'
import StackInspection from './StackInspection.vue'
import { canDeploy, isBusy, readinessChecks, shortCommit, stackError } from './stacks'
import type { StackActions } from './useStackActions'
import type { ComposeStack, StackKey } from '@/api/types'

/** Overview: status, the checklist before a deploy, the buttons, the last inspection and the last failure. */
const props = defineProps<{ stack: ComposeStack; approval?: StackKey['approval']['state']; canManage: boolean; actions: StackActions }>()
const { t } = useI18n()

const checks = computed(() => readinessChecks(props.stack, props.approval))
const error = computed(() => stackError(props.stack.diagnosis))
const busy = computed(() => isBusy(props.stack) || !!props.actions.jobId.value)
const hasRevision = computed(() => !!props.stack.currentRevision)
const pattern = computed(() => props.stack.ref.includes('*'))

const tagDialog = ref(false)
const tag = ref('')
const stopping = ref(false)
const deleting = ref(false)

function inspect() { if (pattern.value) tagDialog.value = true; else void props.actions.inspect() }
function inspectTag() { tagDialog.value = false; void props.actions.inspect(tag.value.trim()) }
const detail = (c: { items?: string[]; count?: number }) => (c.items?.length ? c.items.join(', ') : c.count ? String(c.count) : '')
</script>

<template>
  <div class="stack" data-test="stack-overview">
    <Card :title="t('stacks.overview.state')">
      <div class="stack">
        <dl class="kv">
          <dt>{{ t('common.status') }}</dt><dd><StatusBadge kind="stack" :value="stack.status" /></dd>
          <dt>{{ t('stacks.col.repo') }}</dt><dd><code>{{ stack.repo }}</code></dd>
          <dt>{{ t('stacks.col.ref') }}</dt><dd><code>{{ stack.ref }}</code></dd>
          <dt>{{ t('stacks.overview.current') }}</dt>
          <dd v-if="stack.currentRevision"><code data-test="stack-current-commit">{{ shortCommit(stack.currentRevision.commit) }}</code> <span class="muted">{{ t('stacks.overview.revision', { number: stack.currentRevision.number ?? 0 }) }}<template v-if="stack.currentRevision.finishedAt"> · {{ formatDate(stack.currentRevision.finishedAt) }}</template></span></dd>
          <dd v-else class="muted">{{ t('stacks.overview.not_deployed') }}</dd>
        </dl>
        <p v-if="stack.envDirty" class="note" role="status" data-test="stack-env-dirty">{{ t('stacks.variables.dirty') }}</p>
        <StackErrorBox v-if="error" :error="error" />
        <div v-if="canManage" class="row" data-test="stack-actions">
          <Button :icon="ScanSearch" :disabled="busy" data-test="stack-inspect" @click="inspect">{{ t('stacks.action.inspect') }}</Button>
          <Button variant="primary" :icon="Rocket" :disabled="!canDeploy(stack) || busy" data-test="stack-deploy" @click="actions.deploy()">{{ hasRevision ? t('stacks.action.redeploy') : t('stacks.action.deploy') }}</Button>
          <template v-if="hasRevision">
            <Button :icon="RotateCw" :disabled="busy" data-test="stack-restart" @click="actions.control('restart')">{{ t('stacks.action.restart') }}</Button>
            <Button v-if="stack.status === 'stopped'" :icon="Play" :disabled="busy" data-test="stack-start" @click="actions.control('start')">{{ t('stacks.action.start') }}</Button>
            <Button v-else :icon="Square" :disabled="busy" data-test="stack-stop" @click="stopping = true">{{ t('stacks.action.stop') }}</Button>
          </template>
          <Button variant="danger" :icon="Trash2" :disabled="stack.status === 'deleting'" data-test="stack-delete" @click="deleting = true">{{ t('stacks.action.delete') }}</Button>
        </div>
      </div>
    </Card>

    <Card :title="t('stacks.ready.title')">
      <ul class="plain checks" data-test="stack-checklist">
        <li v-for="c in checks" :key="c.id" :class="{ bad: !c.ok && !c.unknown }" :data-check="c.id" :data-ok="c.ok">
          <CheckCircle2 v-if="c.ok" :size="16" class="ic ok" aria-hidden="true" />
          <CircleDashed v-else-if="c.unknown" :size="16" class="ic" aria-hidden="true" />
          <XCircle v-else :size="16" class="ic bad" aria-hidden="true" />
          <span>{{ t(`stacks.ready.${c.id}`) }}<template v-if="!c.ok && detail(c)"> <code class="small">{{ detail(c) }}</code></template></span>
          <span class="sr-only">{{ c.ok ? t('stacks.ready.ok') : c.unknown ? t('stacks.ready.unknown') : t('stacks.ready.open') }}</span>
        </li>
      </ul>
      <p v-if="stack.readiness?.ready" class="ok small" role="status">{{ t('stacks.ready.all') }}</p>
    </Card>

    <StackInspection v-if="stack.inspection" :inspection="stack.inspection" :images-command="stack.readiness?.imagesCommand" />
    <p v-else class="muted small">{{ t('stacks.inspect.none') }}</p>

    <FormDialog v-if="tagDialog" :title="t('stacks.inspect.tag_title')" :submit-label="t('stacks.action.inspect')" :disabled="tag.trim() === ''" size="s" @close="tagDialog = false" @submit="inspectTag">
      <p class="small muted">{{ t('stacks.inspect.tag_text', { ref: stack.ref }) }}</p>
      <TextField v-model="tag" :label="t('stacks.inspect.tag_label')" :example="t('stacks.inspect.tag_example')" mono required autocomplete="off" />
    </FormDialog>
    <ConfirmDialog v-if="stopping" :title="t('stacks.stop.title')" :text="t('stacks.stop.text')" :confirm-label="t('stacks.action.stop')" danger :action="async () => { await actions.control('stop') }" @close="stopping = false" />
    <StackDeleteDialog v-if="deleting" :stack="stack" @close="deleting = false" @next="actions.remove" />
  </div>
</template>

<style scoped>
.kv { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; }
.kv dt { color: var(--text-2); }
.kv dd { margin: 0; overflow-wrap: anywhere; }
.note { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); }
.checks { display: grid; gap: var(--sp-2); }
.checks li { display: flex; gap: var(--sp-2); align-items: flex-start; }
.ic { flex: none; margin-top: 0.15rem; color: var(--text-3); }
.ic.ok { color: var(--ok); }
.ic.bad { color: var(--danger); }
.ok { color: var(--ok); }
</style>
