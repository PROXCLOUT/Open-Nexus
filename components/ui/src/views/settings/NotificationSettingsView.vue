<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import WebhookManager from '@/components/domain/WebhookManager.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'

const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()

const { data: settings, error, loading, reload } = useLoad(() => unwrap(api.GET('/me/notification-settings')))
const severities = ['info', 'warning', 'critical'] as const
const timezones = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : []
const browserZone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'

const CATEGORIES = ['security', 'monitoring', 'updates', 'backups', 'services', 'account'] as const
const CHANNELS = ['panel', 'email', 'webhook'] as const
const channels = ref<Record<string, Record<string, boolean>>>({})
const digest = ref<{ frequency: 'off' | 'daily' | 'weekly'; at: string; weekday: number }>({ frequency: 'off', at: '08:00', weekday: 1 })
const enabled = ref(true)
const minSeverity = ref<(typeof severities)[number]>('warning')
const quiet = ref(false)
const from = ref('22:00')
const to = ref('07:00')
const timezone = ref(browserZone)
const busy = ref(false)
const failure = ref('')

watch(settings, (s) => {
  if (!s) return
  enabled.value = s.email.enabled
  channels.value = JSON.parse(JSON.stringify(s.channels ?? {}))
  if (s.digest) digest.value = { frequency: s.digest.frequency, at: s.digest.at ?? '08:00', weekday: s.digest.weekday ?? 1 }
  minSeverity.value = s.email.minSeverity
  quiet.value = s.quietHours !== null
  if (s.quietHours) { from.value = s.quietHours.start; to.value = s.quietHours.end; timezone.value = s.quietHours.timezone }
}, { immediate: true })

const isOn = (c: string, ch: string) => channels.value[c]?.[ch] !== false
const toggle = (c: string, ch: string, v: boolean) => { channels.value = { ...channels.value, [c]: { ...(channels.value[c] ?? {}), [ch]: v } } }

async function save() {
  busy.value = true
  failure.value = ''
  try {
    await unwrap(api.PUT('/me/notification-settings', {
      body: { email: { enabled: enabled.value, minSeverity: minSeverity.value }, channels: channels.value, digest: digest.value, quietHours: quiet.value ? { start: from.value, end: to.value, timezone: timezone.value } : null },
    }))
    push(t('settings.notifications.saved'))
  } catch (e) { failure.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <PageHeader :title="t('settings.notifications.title')" :subtitle="t('settings.notifications.intro')" />
  <LoadState :loading="loading" :error="error" :ready="!!settings" :lines="6" @retry="reload">
    <div class="stack set">
      <form class="stack" @submit.prevent="save">
        <Card :title="t('settings.notifications.email')">
          <div class="form">
            <Switch v-model="enabled" :label="t('settings.notifications.email_enabled')" :hint="t('settings.notifications.email_hint')" />
            <SelectField v-model="minSeverity" :label="t('settings.notifications.min_severity')" :hint="t('settings.notifications.severity_hint')" :help="t('settings.notifications.severity_help')" :options="severities.map((s) => ({ value: s, label: t(`notifications.severity.${s}`) }))" :disabled="!enabled" />
          </div>
        </Card>
        <Card :title="t('notifc.matrix.title')">
          <p class="muted small lead">{{ t('notifc.matrix.intro') }}</p>
          <div class="scroll">
            <table class="mx">
              <caption class="sr-only">{{ t('notifc.matrix.title') }}</caption>
              <thead><tr><th scope="col">{{ t('notifc.matrix.event') }}</th><th v-for="ch in CHANNELS" :key="ch" scope="col">{{ t(`notifc.channel.${ch}`) }}</th></tr></thead>
              <tbody>
                <tr v-for="c in CATEGORIES" :key="c">
                  <th scope="row">{{ t(`notifc.category.${c}`) }}<span class="muted small d">{{ t(`notifc.category_hint.${c}`) }}</span></th>
                  <td v-for="ch in CHANNELS" :key="ch">
                    <input type="checkbox" class="cb" :checked="isOn(c, ch)" :disabled="ch === 'email' && !enabled" :aria-label="`${t(`notifc.category.${c}`)}: ${t(`notifc.channel.${ch}`)}`" @change="toggle(c, ch, ($event.target as HTMLInputElement).checked)">
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="muted small">{{ t('notifc.matrix.note') }}</p>
        </Card>
        <Card :title="t('notifc.digest.title')">
          <div class="form">
            <SelectField v-model="digest.frequency" :label="t('notifc.digest.frequency')" :hint="t('notifc.digest.frequency_hint')" :help="t('notifc.digest.frequency_help')" :options="(['off', 'daily', 'weekly'] as const).map((f) => ({ value: f, label: t(`notifc.digest.${f}`) }))" />
            <div v-if="digest.frequency !== 'off'" class="form-row">
              <TextField v-model="digest.at" type="time" :label="t('notifc.digest.at')" :hint="t('notifc.digest.at_hint')" :example="t('notifc.digest.at_example')" required />
              <SelectField v-if="digest.frequency === 'weekly'" :model-value="String(digest.weekday)" :label="t('notifc.digest.weekday')" :hint="t('notifc.digest.weekday_hint')" :options="[1, 2, 3, 4, 5, 6, 7].map((n) => ({ value: String(n), label: t(`notifc.weekday.${n}`) }))" @update:model-value="digest.weekday = Number($event)" />
            </div>
          </div>
        </Card>
        <Card :title="t('settings.notifications.quiet')">
          <div class="form">
            <Switch v-model="quiet" :label="t('settings.notifications.quiet_enabled')" :hint="t('settings.notifications.quiet_hint')" />
            <div class="form-row">
              <TextField v-model="from" type="time" :label="t('settings.notifications.from')" :disabled="!quiet" required />
              <TextField v-model="to" type="time" :label="t('settings.notifications.to')" :disabled="!quiet" required />
              <TextField v-model="timezone" :label="t('settings.notifications.timezone')" :hint="t('settings.notifications.timezone_hint')" :example="t('updates.maintenance.timezone_example')" :disabled="!quiet" required />
            </div>
            <datalist id="timezones"><option v-for="z in timezones" :key="z" :value="z" /></datalist>
          </div>
        </Card>
        <p class="muted small">{{ t('settings.notifications.push') }}</p>
        <p v-if="failure" role="alert" class="err">{{ failure }}</p>
        <div><Button variant="primary" type="submit" :busy="busy">{{ t('settings.notifications.save') }}</Button></div>
      </form>
      <WebhookManager v-if="can('system.read')" :editable="can('system.update')" />
    </div>
  </LoadState>
</template>

<style scoped>
.set { max-width: 48rem; }
.scroll { overflow-x: auto; }
.mx { width: 100%; border-collapse: collapse; }
.mx th, .mx td { padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); text-align: center; }
.mx thead th { font-size: var(--fs-s); color: var(--text-2); }
.mx th:first-child { text-align: left; }
.mx tbody th { font-weight: 600; }
.d { display: block; font-weight: 400; }
.cb { width: 1.25rem; height: 1.25rem; accent-color: var(--accent-fill); }
.lead { margin-top: 0; }
</style>
