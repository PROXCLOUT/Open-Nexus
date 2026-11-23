<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/Button.vue'
import Field from '@/components/Field.vue'
import WebhookManager from '@/components/WebhookManager.vue'

const { t } = useI18n()
const { me } = useAuth()
const { push } = useToasts()

const { data: settings, error, loading } = useLoad(() => unwrap(api.GET('/me/notification-settings')))
const canSystemWebhooks = computed(() => me.value?.capabilities.includes('system.read') ?? false)
const canEditSystemWebhooks = computed(() => me.value?.capabilities.includes('system.update') ?? false)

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
      body: {
        email: { enabled: enabled.value, minSeverity: minSeverity.value },
        quietHours: quiet.value ? { start: from.value, end: to.value, timezone: timezone.value } : null,
      },
    }))
    push(t('settings.notifications.saved'))
  } catch (e) { failure.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <h1>{{ t('settings.notifications.title') }}</h1>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="settings">
    <p class="muted">{{ t('settings.notifications.intro') }}</p>
    <form class="stack" @submit.prevent="save">
      <section class="card stack" aria-labelledby="h-mail">
        <h2 id="h-mail">{{ t('settings.notifications.email') }}</h2>
        <label class="row"><input v-model="enabled" type="checkbox" /> <span>{{ t('settings.notifications.email_enabled') }}</span></label>
        <Field v-slot="{ id }" :label="t('settings.notifications.min_severity')">
          <select :id="id" v-model="minSeverity" :disabled="!enabled">
            <option v-for="s in severities" :key="s" :value="s">{{ t(`notifications.severity.${s}`) }}</option>
          </select>
        </Field>
      </section>

      <section class="card stack" aria-labelledby="h-quiet">
        <h2 id="h-quiet">{{ t('settings.notifications.quiet') }}</h2>
        <label class="row"><input v-model="quiet" type="checkbox" /> <span>{{ t('settings.notifications.quiet_enabled') }}</span></label>
        <div class="row">
          <Field v-slot="{ id }" :label="t('settings.notifications.from')"><input :id="id" v-model="from" type="time" :disabled="!quiet" required /></Field>
          <Field v-slot="{ id }" :label="t('settings.notifications.to')"><input :id="id" v-model="to" type="time" :disabled="!quiet" required /></Field>
          <Field v-slot="{ id }" class="grow" :label="t('settings.notifications.timezone')">
            <input :id="id" v-model.trim="timezone" list="timezones" :disabled="!quiet" required />
            <datalist id="timezones"><option v-for="z in timezones" :key="z" :value="z" /></datalist>
          </Field>
        </div>
        <p class="muted">{{ t('settings.notifications.quiet_hint') }}</p>
      </section>

      <p class="muted">{{ t('settings.notifications.push') }}</p>
      <p v-if="failure" role="alert" class="error">{{ failure }}</p>
      <div class="row"><Button variant="primary" type="submit" :busy="busy">{{ t('settings.notifications.save') }}</Button></div>
    </form>

    <WebhookManager v-if="canSystemWebhooks" :editable="canEditSystemWebhooks" />
  </template>
</template>

<style scoped>
.error { color: var(--danger); }
</style>
