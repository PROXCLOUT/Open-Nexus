<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { DatabaseBackup, History, ShieldCheck, ShieldQuestion, Plus, FlaskConical, Undo2, CircleMinus, CircleCheck } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { listBackups } from '@/api/lists'
import BackupCreateDialog from '@/components/domain/BackupCreateDialog.vue'
import PlanImpact from '@/components/domain/PlanImpact.vue'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import FriendlyEmpty from './FriendlyEmpty.vue'
import StepIntro from './StepIntro.vue'
import type { Backup, Job, Plan } from '@/api/types'

/** "Zeitreise": pick a saved moment on the timeline, read in plain words what will happen, then restore with the usual plan and confirmation. */
const props = defineProps<{ subscriptionId: string }>()
const { t, te, locale } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()
const manage = computed(() => can('backup.manage'))

const { data, loading, error, reload } = useLoad(async () => (await listBackups({ subscriptionId: props.subscriptionId, perPage: 30, sort: '-createdAt' })).items)
// Oldest left, newest right; only finished backups can be travelled to.
const points = computed(() => [...(data.value ?? [])].filter((b) => b.status === 'ready').reverse())
const picked = ref('')
watch(points, (list) => { if (list.length && !list.some((b) => b.id === picked.value)) picked.value = list[list.length - 1].id }, { immediate: true })
const current = computed(() => points.value.find((b) => b.id === picked.value))
// The plan the server would run for the picked moment (read-only until confirmed): shown in plain words before anything happens.
const plan = ref<Plan>()
const planFailed = ref(false)
watch(current, async (b) => {
  plan.value = undefined
  planFailed.value = false
  if (!b || !manage.value) return
  try { plan.value = (await unwrap(api.POST('/backups/{backupId}/restore', { params: { path: { backupId: b.id } }, body: { confirm: false, overwrite: false } }))) as Plan } catch { planFailed.value = true }
})
const stepText = (step: { key: string; params?: Record<string, unknown> }) => { const k = te(step.key) ? step.key : `plan.${step.key}`; const params: Record<string, unknown> = { ...step.params }; if (typeof params.at === 'string') params.at = formatDate(params.at); return te(k) ? t(k, params) : '' }
const planSteps = computed(() => (plan.value?.steps ?? []).map(stepText).filter(Boolean))
const verified = (b: Backup) => b.restoreTestResult === 'passed'

const day = (b: Backup) => new Intl.DateTimeFormat(locale.value, { day: 'numeric', month: 'short' }).format(new Date(b.createdAt))
const time = (b: Backup) => new Intl.DateTimeFormat(locale.value, { hour: '2-digit', minute: '2-digit' }).format(new Date(b.createdAt))

const creating = ref(false)
function created(job: Job) {
  creating.value = false
  void run(async () => job, t('cust.backup.created'), () => reload())
}
function restore() {
  const b = current.value
  if (!b) return
  confirmPlan({
    title: t('cust.backup.confirm_title', { date: formatDate(b.createdAt) }),
    request: (confirm) => api.POST('/backups/{backupId}/restore', { params: { path: { backupId: b.id } }, body: { confirm, overwrite: false } }),
    initialPlan: plan.value,
    onDone: () => { push(t('backups.restored')); void reload() },
  })
}
function test() {
  const b = current.value
  if (b) void run(() => unwrap(api.POST('/backups/{backupId}/restore-test', { params: { path: { backupId: b.id } } })), t('backups.test_done'), () => reload())
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="5" @retry="reload">
    <FriendlyEmpty v-if="!points.length" :icon="DatabaseBackup" :accent="History" :title="t('cust.backup.empty')" :text="t('cust.backup.empty_hint')">
      <Button v-if="manage" variant="primary" :icon="Plus" @click="creating = true">{{ t('cust.backup.create') }}</Button>
    </FriendlyEmpty>

    <div v-else class="tt">
      <Card :title="t('cust.backup.pick')">
        <StepIntro class="intro" :what="t('cust.backup.intro')" :after="t('cust.backup.intro_after')" />
        <div class="track-wrap" tabindex="-1">
          <div class="track" role="radiogroup" :aria-label="t('cust.backup.pick')">
            <label v-for="b in points" :key="b.id" class="pt" :class="{ on: b.id === picked }">
              <input v-model="picked" type="radio" name="point" :value="b.id" class="sr-only" />
              <span class="dot" aria-hidden="true"><ShieldCheck v-if="verified(b)" :size="16" /><ShieldQuestion v-else :size="16" /></span>
              <span class="d">{{ day(b) }}</span>
              <span class="h">{{ time(b) }}</span>
              <span class="sr-only">{{ verified(b) ? t('cust.backup.checked') : t('cust.backup.unchecked') }}</span>
            </label>
          </div>
        </div>
        <ul class="legend plain small">
          <li><ShieldCheck :size="14" aria-hidden="true" /> {{ t('cust.backup.checked') }}</li>
          <li><ShieldQuestion :size="14" aria-hidden="true" /> {{ t('cust.backup.unchecked') }}</li>
        </ul>
      </Card>

      <Card v-if="current" :title="t('cust.backup.plan_title', { date: formatDate(current.createdAt) })" class="plan">
        <PlanImpact v-if="plan?.impact" :impact="plan.impact" class="real" />
        <div v-else class="cmp">
          <section class="keep">
            <h3><CircleCheck :size="18" aria-hidden="true" /> {{ t('cust.backup.keeps') }}</h3>
            <ul><li>{{ t('cust.backup.keep_1') }}</li><li>{{ t('cust.backup.keep_2') }}</li><li>{{ t('cust.backup.keep_3') }}</li></ul>
          </section>
          <section class="lose">
            <h3><CircleMinus :size="18" aria-hidden="true" /> {{ t('cust.backup.loses') }}</h3>
            <ul><li>{{ t('cust.backup.lose_1', { date: formatDate(current.createdAt) }) }}</li><li>{{ t('cust.backup.lose_2') }}</li></ul>
          </section>
        </div>
        <h3 class="how">{{ t('cust.backup.how') }}</h3>
        <ol v-if="planSteps.length" class="steps">
          <li v-for="(x, i) in planSteps" :key="i">{{ x }}</li>
        </ol>
        <ol v-else class="steps">
          <li>{{ t('cust.backup.plan_1') }}</li>
          <li>{{ t('cust.backup.plan_2', { date: formatDate(current.createdAt) }) }}</li>
          <li>{{ t('cust.backup.plan_3') }}</li>
        </ol>
        <p v-if="!verified(current)" class="muted small">{{ t('cust.backup.unchecked_note') }}</p>
        <div v-if="manage" class="acts">
          <Button variant="primary" :icon="Undo2" @click="restore">{{ t('cust.backup.restore') }}</Button>
          <Button v-if="!verified(current)" variant="ghost" :icon="FlaskConical" @click="test">{{ t('cust.backup.check') }}</Button>
        </div>
      </Card>

      <p v-if="manage" class="more"><Button variant="ghost" :icon="Plus" @click="creating = true">{{ t('cust.backup.create') }}</Button></p>
    </div>
    <BackupCreateDialog v-if="creating" :subscription-id="subscriptionId" simple @close="creating = false" @started="created" />
  </LoadState>
</template>

<style scoped>
.tt { display: grid; gap: var(--sp-4); max-width: 62rem; }
.intro { margin: 0 0 var(--sp-3); }
.track-wrap { overflow-x: auto; padding-bottom: var(--sp-2); scroll-snap-type: x proximity; }
.track { display: flex; gap: 0; width: max-content; min-width: 100%; position: relative; padding: var(--sp-2) 0; }
.track::before { content: ''; position: absolute; left: 2.5rem; right: 2.5rem; top: calc(var(--sp-2) + 1.375rem); height: 4px; border-radius: 2px; background: var(--surface-3); }
.pt { position: relative; flex: 1 0 5.5rem; display: grid; justify-items: center; gap: 0.1rem; padding: var(--sp-1); cursor: pointer; scroll-snap-align: center; min-width: var(--touch); }
.dot { display: grid; place-items: center; width: 2.75rem; height: 2.75rem; border-radius: 50%; background: var(--surface); border: 3px solid var(--border-strong); color: var(--text-2); z-index: 1; }
.pt:hover .dot { border-color: var(--accent); }
.pt.on .dot { background: var(--accent-fill); border-color: var(--accent-fill); color: var(--on-accent); }
.pt:has(input:focus-visible) .dot { outline: 3px solid var(--focus); outline-offset: 3px; }
.d { font-weight: 600; }
.h { color: var(--text-2); font-size: var(--fs-s); }
.pt.on .d { color: var(--accent); }
.legend { display: flex; gap: var(--sp-4); flex-wrap: wrap; color: var(--text-2); margin-top: var(--sp-2); }
.legend li { display: flex; align-items: center; gap: var(--sp-1); }
.plan { border-color: var(--accent); }
.cmp { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr)); margin-bottom: var(--sp-3); }
.cmp section { padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); border: 1px solid var(--border); }
.cmp h3 { display: flex; gap: var(--sp-2); align-items: center; font-size: var(--fs); margin-bottom: var(--sp-2); }
.cmp ul { margin: 0; padding-left: 1.2rem; display: grid; gap: var(--sp-1); }
.keep h3 { color: var(--ok); } .lose h3 { color: var(--warn); } .lose { background: color-mix(in srgb, var(--warn) 7%, var(--surface)); }
.real { margin-bottom: var(--sp-3); }
.how { font-size: var(--fs); margin-bottom: var(--sp-2); }
.steps { margin: 0 0 var(--sp-3); padding-left: 1.3rem; display: grid; gap: var(--sp-2); }
.warn { color: var(--warn); font-weight: 600; margin: 0 0 var(--sp-3); }
.acts { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
@media (max-width: 599px) { .acts > :deep(*) { flex: 1 1 100%; white-space: normal; } }
.more { margin: 0; }
</style>
