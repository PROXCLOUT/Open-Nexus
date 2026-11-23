<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Button from './Button.vue'
import Field from './Field.vue'

defineProps<{ editable: boolean }>()
const { t } = useI18n()
const { push } = useToasts()

const { data, error, loading } = useLoad(() => unwrap(api.GET('/system/maintenance')))
const timezones = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : []

const auto = ref(true)
const weekday = ref('') // '' = daily
const start = ref('03:00')
const duration = ref(60)
const timezone = ref('UTC')
const busy = ref(false)
const failure = ref('')

watch(data, (m) => {
  if (!m) return
  auto.value = m.autoApplySecurity
  weekday.value = m.window.weekday === null ? '' : String(m.window.weekday)
  start.value = m.window.start
  duration.value = m.window.durationMinutes
  timezone.value = m.window.timezone
}, { immediate: true })

async function save() {
  busy.value = true
  failure.value = ''
  try {
    await unwrap(api.PUT('/system/maintenance', {
      body: {
        autoApplySecurity: auto.value,
        window: { weekday: weekday.value === '' ? null : Number(weekday.value), start: start.value, durationMinutes: Number(duration.value), timezone: timezone.value },
      },
    }))
    push(t('operator.maintenance.saved'))
  } catch (e) { failure.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <section class="card stack" aria-labelledby="h-maint">
    <h2 id="h-maint">{{ t('operator.maintenance.title') }}</h2>
    <p v-if="loading" role="status">{{ t('common.loading') }}</p>
    <p v-else-if="error" role="alert" class="error">{{ error }}</p>
    <form v-else class="stack" @submit.prevent="save">
      <p class="muted">{{ t('operator.maintenance.intro') }}</p>
      <label class="row"><input v-model="auto" type="checkbox" :disabled="!editable" /> <span>{{ t('operator.maintenance.auto') }}</span></label>
      <div class="row">
        <Field v-slot="{ id }" :label="t('operator.maintenance.weekday')">
          <select :id="id" v-model="weekday" :disabled="!editable">
            <option value="">{{ t('operator.maintenance.daily') }}</option>
            <option v-for="n in 7" :key="n" :value="String(n)">{{ t(`operator.maintenance.days.${n}`) }}</option>
          </select>
        </Field>
        <Field v-slot="{ id }" :label="t('operator.maintenance.start')"><input :id="id" v-model="start" type="time" required :disabled="!editable" /></Field>
        <Field v-slot="{ id }" :label="t('operator.maintenance.duration')"><input :id="id" v-model.number="duration" type="number" min="15" max="1440" step="15" required :disabled="!editable" /></Field>
        <Field v-slot="{ id }" class="grow" :label="t('operator.maintenance.timezone')">
          <input :id="id" v-model.trim="timezone" list="maint-zones" required :disabled="!editable" />
          <datalist id="maint-zones"><option v-for="z in timezones" :key="z" :value="z" /></datalist>
        </Field>
      </div>
      <p v-if="failure" role="alert" class="error">{{ failure }}</p>
      <div v-if="editable" class="row"><Button variant="primary" type="submit" :busy="busy">{{ t('operator.maintenance.save') }}</Button></div>
    </form>
  </section>
</template>

<style scoped>
.error { color: var(--danger); }
</style>
