<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Clock, History, Pencil, Play, Plus, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, query, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { useToasts } from '@/composables/useToasts'
import { viewOnly } from '@/api/impersonation'
import { describeSchedule } from '@/utils/cron'
import { formatDate } from '@/utils/format'
import type { S } from '@/api/types'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import Dialog from '@/components/ui/Dialog.vue'
import CronJobDialog from './CronJobDialog.vue'

/** Cron jobs of one environment: list, create/edit, run now, history with exit code and output. */
const props = defineProps<{ id: string }>()
const { t, locale } = useI18n()
const { can } = useAuth()
const { push } = useToasts()

const { data: env } = useLoad(() => unwrap(api.GET('/environments/{environmentId}', { params: { path: { environmentId: props.id } } })))
useObjectContext(computed(() => env.value ? {
  name: env.value.name,
  subscriptionId: env.value.subscriptionId,
  trail: [{ type: 'subscription' as const, id: env.value.subscriptionId }, { type: 'project' as const, id: env.value.projectId }],
  crumbSection: 'environment.tab.cron',
  parent: { type: 'project' as const, id: env.value.projectId },
} : null))

const { data: jobs, loading, error, reload } = useLoad(async () => (await unwrap(api.GET('/environments/{environmentId}/cron-jobs', { params: { path: { environmentId: props.id }, query: query({ perPage: 100, sort: 'name' }) } }))).items)
const { data: services } = useLoad(async () => {
  try { return (await unwrap(api.GET('/services', { params: { query: query({ environmentId: props.id, perPage: 100 }) } }))).items } catch { return [] as S['Service'][] }
})
const manage = computed(() => can('cron.manage') && !viewOnly.value)
const editing = ref<S['CronJob'] | 'new' | null>(null)
const removing = ref<S['CronJob'] | null>(null)
const running = ref<string | null>(null)
const history = ref<{ job: S['CronJob']; runs: S['CronJobRun'][]; selected: S['CronJobRun'] | null } | null>(null)
const last = ref<S['CronJobRun'] | null>(null)

const serviceName = (id: string | null | undefined) => (id ? (services.value ?? []).find((s) => s.id === id)?.name ?? id : t('cron.service_env'))
const human = (s: string) => describeSchedule(s, t, locale.value) || s
const params = (j: S['CronJob']) => ({ path: { environmentId: props.id, cronJobId: j.id } })

async function runNow(j: S['CronJob']) {
  running.value = j.id
  try {
    last.value = await unwrap(api.POST('/environments/{environmentId}/cron-jobs/{cronJobId}/run', { params: params(j) }))
    push(t(last.value.exitCode === 0 ? 'cron.run_ok' : 'cron.run_failed', { code: last.value.exitCode }), last.value.exitCode === 0 ? 'ok' : 'danger')
    await reload()
    if (history.value?.job.id === j.id) await openHistory(j)
  } catch (e) { push(errorMessage(e), 'danger') } finally { running.value = null }
}
async function openHistory(j: S['CronJob']) {
  try {
    const runs = (await unwrap(api.GET('/environments/{environmentId}/cron-jobs/{cronJobId}/runs', { params: { ...params(j), query: query({ perPage: 50 }) } }))).items
    history.value = { job: j, runs, selected: runs[0] ?? null }
  } catch (e) { push(errorMessage(e), 'danger') }
}
function saved() { editing.value = null; push(t('cron.saved')); void reload() }
const tone = (c: number | null | undefined) => (c == null ? 'neutral' : c === 0 ? 'ok' : 'danger')
</script>

<template>
  <PageHeader :title="t('cron.title')" :subtitle="t('cron.subtitle')">
    <Button v-if="manage" variant="primary" :icon="Plus" @click="editing = 'new'">{{ t('cron.new') }}</Button>
  </PageHeader>
  <LoadState :loading="loading" :error="error" :ready="!!jobs" :lines="5" @retry="reload">
    <Card v-if="jobs" flush>
      <EmptyState v-if="jobs.length === 0" :icon="Clock" :title="t('cron.empty_title')" :text="t('cron.empty_text')">
        <Button v-if="manage" variant="primary" :icon="Plus" @click="editing = 'new'">{{ t('cron.new') }}</Button>
      </EmptyState>
      <div v-else class="wrap">
        <table>
          <caption class="sr-only">{{ t('cron.title') }}</caption>
          <thead>
            <tr>
              <th scope="col">{{ t('cron.name') }}</th>
              <th scope="col">{{ t('cron.schedule') }}</th>
              <th scope="col" class="hide">{{ t('cron.command') }}</th>
              <th scope="col" class="hide">{{ t('cron.service') }}</th>
              <th scope="col">{{ t('cron.last_run') }}</th>
              <th scope="col"><span class="sr-only">{{ t('common.actions') }}</span></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="j in jobs" :key="j.id">
              <th scope="row">
                <div class="stack-s"><strong>{{ j.name }}</strong><Badge :tone="j.enabled ? 'ok' : 'neutral'" dot>{{ j.enabled ? t('cron.state_on') : t('cron.state_off') }}</Badge></div>
              </th>
              <td><div class="stack-s"><span>{{ human(j.schedule) }}</span><code class="small">{{ j.schedule }}</code></div></td>
              <td class="hide"><code class="cmd">{{ j.command }}</code></td>
              <td class="hide">{{ serviceName(j.serviceId) }}</td>
              <td>
                <div v-if="j.lastRunAt" class="stack-s"><Badge :tone="tone(j.lastExitCode)" dot>{{ j.lastExitCode === 0 ? t('cron.ok') : t('cron.exit', { code: j.lastExitCode }) }}</Badge><span class="small muted">{{ formatDate(j.lastRunAt) }}</span></div>
                <span v-else class="muted">{{ t('cron.never') }}</span>
              </td>
              <td class="end">
                <span class="rowact">
                  <Button v-if="manage" size="s" :icon="Play" :busy="running === j.id" @click="runNow(j)">{{ t('cron.run_now') }}</Button>
                  <Button size="s" variant="ghost" :icon="History" @click="openHistory(j)">{{ t('cron.history') }}</Button>
                  <Button v-if="manage" size="s" variant="ghost" :icon="Pencil" :aria-label="t('common.edit')" @click="editing = j">{{ t('common.edit') }}</Button>
                  <Button v-if="manage" size="s" variant="ghost" :icon="Trash2" @click="removing = j">{{ t('common.delete') }}</Button>
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </Card>
    <p class="muted small note">{{ t('cron.where_runs') }}</p>
  </LoadState>

  <CronJobDialog v-if="editing" :environment-id="id" :job="editing === 'new' ? null : editing" :services="services ?? []" @close="editing = null" @saved="saved" />
  <ConfirmDialog v-if="removing" :title="t('cron.delete_title', { name: removing.name })" :text="t('cron.delete_text')" :confirm-label="t('common.delete')" danger
    :action="() => api.DELETE('/environments/{environmentId}/cron-jobs/{cronJobId}', { params: params(removing!) })" @close="removing = null" @done="removing = null; push(t('cron.deleted')); reload()" />

  <Dialog v-if="history" :title="t('cron.history_title', { name: history.job.name })" size="l" @close="history = null">
    <p v-if="history.runs.length === 0" class="muted">{{ t('cron.history_empty') }}</p>
    <div v-else class="hist">
      <ul class="plain runs" :aria-label="t('cron.history')">
        <li v-for="r in history.runs" :key="r.id">
          <button type="button" class="run" :aria-current="history.selected?.id === r.id" @click="history!.selected = r">
            <Badge :tone="tone(r.exitCode)" dot>{{ r.exitCode === 0 ? t('cron.ok') : t('cron.exit', { code: r.exitCode }) }}</Badge>
            <span>{{ formatDate(r.startedAt) }}</span><span class="muted small">{{ t(`cron.trigger_${r.trigger}`) }} · {{ t('cron.duration_ms', { ms: r.durationMs }) }}</span>
          </button>
        </li>
      </ul>
      <div v-if="history.selected" class="out">
        <h3>{{ t('cron.output') }}</h3>
        <pre tabindex="0">{{ history.selected.outputTail || t('cron.output_empty') }}</pre>
      </div>
    </div>
  </Dialog>
</template>

<style scoped>
.wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 0.4rem var(--sp-3); border-bottom: 1px solid var(--border); vertical-align: middle; }
thead th { font-size: var(--fs-s); background: var(--surface-2); }
tbody tr:last-child > * { border-bottom: 0; }
.end { text-align: right; }
.rowact { display: inline-flex; gap: var(--sp-1); flex-wrap: wrap; justify-content: flex-end; }
.cmd { display: inline-block; max-width: 18rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; }
.note { margin-top: var(--sp-3); }
.hist { display: grid; grid-template-columns: minmax(12rem, 18rem) 1fr; gap: var(--sp-4); }
.runs { display: grid; gap: var(--sp-1); max-height: 20rem; overflow: auto; }
.run { all: unset; box-sizing: border-box; width: 100%; display: grid; gap: 2px; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); cursor: pointer; }
.run[aria-current="true"] { border-color: var(--accent); background: var(--accent-soft); }
.run:focus-visible { outline: 2px solid var(--focus); }
.out pre { margin: 0; padding: var(--sp-3); background: var(--surface-2); border-radius: var(--radius); overflow: auto; max-height: 20rem; white-space: pre-wrap; font-family: var(--mono, monospace); }
@media (max-width: 720px) { .hide { display: none; } .hist { grid-template-columns: 1fr; } }
</style>
