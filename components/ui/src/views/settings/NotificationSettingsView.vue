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
  minSeverity.value = s.email.minSeverity
  quiet.value = s.quietHours !== null
  if (s.quietHours) { from.value = s.quietHours.start; to.value = s.quietHours.end; timezone.value = s.quietHours.timezone }
}, { immediate: true })

async function save() {
  busy.value = true
  failure.value = ''
  try {
    await unwrap(api.PUT('/me/notification-settings', {
      body: { email: { enabled: enabled.value, minSeverity: minSeverity.value }, quietHours: quiet.value ? { start: from.value, end: to.value, timezone: timezone.value } : null },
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
</style>
