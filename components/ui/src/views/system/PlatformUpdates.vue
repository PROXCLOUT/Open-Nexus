<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RefreshCw, Download, CheckCircle2, ShieldAlert, CalendarClock, Loader2, XCircle } from 'lucide-vue-next'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import type { Channel, S } from '@/api/types'

const { t, locale } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const { data: status, error, loading, reload } = useLoad(() => unwrap(api.GET('/system/updates')))
const channels: Channel[] = ['stable', 'candidate', 'edge']
const busy = ref(false)

// An installer run outlives the panel's own restart: show it and look again until it has ended (errors while the panel restarts are expected).
const running = computed(() => status.value?.run?.state === 'running')
let poll: ReturnType<typeof setInterval> | undefined
watch(running, (on) => {
  clearInterval(poll)
  if (on) poll = setInterval(() => { void unwrap(api.GET('/system/updates')).then((s) => { status.value = s }).catch(() => undefined) }, 15000)
}, { immediate: true })
onBeforeUnmount(() => clearInterval(poll))

// Release notes: user's language, then English, then German.
const notes = computed(() => {
  const n = status.value?.available?.notes
  return n ? (n[locale.value] ?? n.en ?? n.de ?? '') : ''
})

async function run(action: () => Promise<S['UpdateStatus']>) {
  busy.value = true
  try { status.value = await action() } catch (e) { push(errorMessage(e), 'danger') } finally { busy.value = false }
}
const check = () => run(() => unwrap(api.POST('/system/updates/check')))
const setChannel = (c: string) => run(() => unwrap(api.PUT('/system/updates/channel', { body: { channel: c as Channel } })))
function apply() {
  const version = status.value?.available?.version
  confirmPlan({
    title: t('updates.apply_title', { version: version ?? '' }),
    request: (confirm) => api.POST('/system/updates/apply', { body: { confirm, version } }),
    onDone: () => { push(t('updates.applied')); void reload() },
  })
}

// Postpone automatic application (max. 30 days); notices stay, nothing is applied meanwhile.
const until = ref('')
const reason = ref('')
const postponing = ref(false)
const postponeError = ref('')
async function postpone() {
  postponing.value = true
  postponeError.value = ''
  try {
    status.value = await unwrap(api.POST('/system/updates/postpone', { body: { until: new Date(`${until.value}T23:59:00`).toISOString(), ...(reason.value ? { reason: reason.value } : {}) } }))
    push(t('updates.postpone.saved'))
  } catch (e) { postponeError.value = errorMessage(e) } finally { postponing.value = false }
}
async function cancelPostpone() {
  postponing.value = true
  try { status.value = await unwrap(api.DELETE('/system/updates/postpone')); push(t('updates.postpone.cancelled')) } catch (e) { postponeError.value = errorMessage(e) } finally { postponing.value = false }
}

// Maintenance window
const maint = useLoad(() => unwrap(api.GET('/system/maintenance')))
const auto = ref(true)
const weekday = ref('')
const start = ref('03:00')
const duration = ref('60')
const timezone = ref('UTC')
const savingMaint = ref(false)
const maintError = ref('')
watch(maint.data, (m) => {
  if (!m) return
  auto.value = m.autoApplySecurity
  weekday.value = m.window.weekday === null ? '' : String(m.window.weekday)
  start.value = m.window.start
  duration.value = String(m.window.durationMinutes)
  timezone.value = m.window.timezone
}, { immediate: true })
async function saveMaint() {
  savingMaint.value = true
  maintError.value = ''
  try {
    await unwrap(api.PUT('/system/maintenance', { body: { autoApplySecurity: auto.value, window: { weekday: weekday.value === '' ? null : Number(weekday.value), start: start.value, durationMinutes: Number(duration.value), timezone: timezone.value } } }))
    push(t('updates.maintenance.saved'))
  } catch (e) { maintError.value = errorMessage(e) } finally { savingMaint.value = false }
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!status" :lines="5" @retry="reload">
    <div v-if="status" class="stack">
      <p v-if="status.run?.state === 'running'" class="note" role="status"><Loader2 :size="16" class="spin" aria-hidden="true" /> {{ t('updates.running', { version: status.run.version, date: formatDate(status.run.startedAt) }) }}</p>
      <p v-else-if="status.run?.state === 'failed'" class="err" role="alert"><XCircle :size="16" aria-hidden="true" /> {{ t('updates.run_failed', { version: status.run.version, code: status.run.code ? t(status.run.code) : '' }) }}</p>
      <p v-else-if="status.run?.state === 'succeeded'" class="ok"><CheckCircle2 :size="16" aria-hidden="true" /> {{ t('updates.run_succeeded', { version: status.run.version, date: formatDate(status.run.finishedAt ?? status.run.startedAt) }) }}</p>
      <div class="cols-2">
      <Card :title="t('updates.current')">
        <template #actions><Button :icon="RefreshCw" :busy="busy" @click="check">{{ t('updates.check') }}</Button></template>
        <p class="version">{{ status.current }}</p>
        <div class="form-row">
          <SelectField :model-value="status.channel" :label="t('updates.channel')" :options="channels.map((c) => ({ value: c, label: t(`channel.${c}`) }))" :hint="t('updates.channel_hint')" :help="t('updates.channel_help')" @update:model-value="setChannel" />
        </div>
        <p class="small muted">{{ status.lastCheckedAt ? t('updates.last_checked', { date: formatDate(status.lastCheckedAt) }) : t('updates.never_checked') }}</p>
        <p v-if="status.feedValid === false" class="err" role="alert">{{ t('update.feed_invalid', { channel: status.channel }) }}</p>
      </Card>

      <Card :title="t('updates.available')">
        <template v-if="status.available">
          <div class="row">
            <strong class="version">{{ status.available.version }}</strong>
            <Badge v-if="status.available.security" tone="danger" :icon="ShieldAlert">{{ t('updates.security') }}</Badge>
            <span v-if="status.available.publishedAt" class="small muted">{{ formatDate(status.available.publishedAt, 'short') }}</span>
          </div>
          <p v-if="notes" class="notes">{{ notes }}</p>
          <Button variant="primary" :icon="Download" @click="apply">{{ t('updates.apply') }}</Button>
        </template>
        <p v-else class="ok"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('update.none_available') }}</p>
      </Card>
      </div>

      <Card :title="t('updates.postpone.title')" class="maint">
        <form class="form" @submit.prevent="postpone">
          <p class="muted small">{{ t('updates.postpone.intro') }}</p>
          <p v-if="status.postponedUntil" class="note"><CalendarClock :size="16" aria-hidden="true" /> {{ t('updates.postpone.active', { date: formatDate(status.postponedUntil) }) }}</p>
          <div class="form-row">
            <TextField v-model="until" type="date" required :label="t('updates.postpone.until')" :hint="t('updates.postpone.until_hint')" :help="t('updates.postpone.until_help')" :example="t('updates.postpone.until_example')" />
            <TextField v-model="reason" :label="t('updates.postpone.reason')" :hint="t('updates.postpone.reason_hint')" :help="t('updates.postpone.reason_help')" :example="t('updates.postpone.reason_example')" />
          </div>
          <p v-if="postponeError" class="err" role="alert">{{ postponeError }}</p>
          <div class="row">
            <Button type="submit" variant="primary" :busy="postponing">{{ t('updates.postpone.submit') }}</Button>
            <Button v-if="status.postponedUntil" :busy="postponing" @click="cancelPostpone">{{ t('updates.postpone.cancel') }}</Button>
          </div>
        </form>
      </Card>

      <Card :title="t('updates.maintenance.title')" class="maint">
        <LoadState :loading="maint.loading.value" :error="maint.error.value" :ready="!!maint.data.value">
          <form class="form" @submit.prevent="saveMaint">
            <p class="muted small">{{ t('updates.maintenance.intro') }}</p>
            <Switch v-model="auto" :label="t('updates.maintenance.auto')" :hint="t('updates.maintenance.auto_hint')" :help="t('updates.maintenance.auto_help')" />
            <div class="form-row">
              <SelectField v-model="weekday" :label="t('updates.maintenance.weekday')" :hint="t('updates.maintenance.weekday_hint')" :options="[1, 2, 3, 4, 5, 6, 7].map((n) => ({ value: String(n), label: t(`updates.maintenance.days.${n}`) }))" :empty="t('updates.maintenance.daily')" />
              <TextField v-model="start" type="time" :label="t('updates.maintenance.start')" :hint="t('updates.maintenance.start_hint')" required />
              <TextField v-model="duration" type="number" :min="15" :max="1440" :label="t('updates.maintenance.duration')" :hint="t('updates.maintenance.duration_hint')" required />
              <TextField v-model="timezone" :label="t('updates.maintenance.timezone')" :hint="t('updates.maintenance.timezone_hint')" :example="t('updates.maintenance.timezone_example')" required />
            </div>
            <p v-if="maintError" class="err" role="alert">{{ maintError }}</p>
            <div><Button type="submit" variant="primary" :busy="savingMaint">{{ t('common.save') }}</Button></div>
          </form>
        </LoadState>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.maint { max-width: 52rem; }
.spin { animation: spin 1.2s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation: none; } }
.version { font-size: 1.5rem; font-weight: 650; margin: 0 0 var(--sp-3); font-variant-numeric: tabular-nums; }
.note { display: flex; gap: var(--sp-2); align-items: center; color: var(--warn); font-weight: 600; margin: 0; }
.notes { white-space: pre-wrap; background: var(--surface-2); padding: var(--sp-3); border-radius: var(--radius); }
.ok { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); margin: 0; font-weight: 600; }
</style>
