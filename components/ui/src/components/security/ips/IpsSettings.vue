<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save, KeyRound, Info } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import Field from '@/components/ui/Field.vue'
import LoadState from '@/components/domain/LoadState.vue'
import DurationField from './DurationField.vue'
import type { S } from '@/api/types'

/** Settings of the intrusion prevention (`settings.intrusionPrevention`): PATCH with the read `version`; the engine itself switches in the overview. */
type Settings = S['SettingsIntrusionPrevention']
const SERVICES = ['web', 'login', 'ssh_gateway', 'mail', 'sftp'] as const
const { t } = useI18n()
const { push } = useToasts()
const load = useLoad(() => unwrap(api.GET('/system/intrusion-prevention')))

const form = reactive({
  banDurationSeconds: null as number | null,
  maxManualBanDays: '30',
  protectedServices: [] as string[],
  communityBlocklist: true,
  shareSignals: false,
  consoleEnabled: false,
  enrollmentKey: '',
  eventRetentionDays: '30',
  spikeEnabled: true,
  bansPerHour: '100',
})
const saving = ref(false)
const error = ref('')
const s = computed(() => load.data.value as Settings | undefined)

watch(s, (v) => {
  if (!v) return
  form.banDurationSeconds = v.banDurationSeconds ?? 14400
  form.maxManualBanDays = String(v.maxManualBanDays ?? 30)
  form.protectedServices = [...(v.protectedServices ?? SERVICES)]
  form.communityBlocklist = v.communityBlocklist ?? true
  form.shareSignals = v.shareSignals ?? false
  form.consoleEnabled = v.console?.enabled ?? false
  form.enrollmentKey = ''
  form.eventRetentionDays = String(v.eventRetentionDays ?? 30)
  form.spikeEnabled = v.banSpikeAlert?.enabled ?? true
  form.bansPerHour = String(v.banSpikeAlert?.bansPerHour ?? 100)
}, { immediate: true })

const inRange = (v: string, min: number, max: number) => /^\d+$/.test(v) && +v >= min && +v <= max
const errors = computed(() => ({
  maxManual: inRange(form.maxManualBanDays, 1, 365) ? '' : t('secips.set.range', { min: 1, max: 365 }),
  retention: inRange(form.eventRetentionDays, 1, 365) ? '' : t('secips.set.range', { min: 1, max: 365 }),
  spike: inRange(form.bansPerHour, 1, 1000000) ? '' : t('secips.set.range', { min: 1, max: 1000000 }),
  ban: form.banDurationSeconds === null ? t('secips.duration.invalid') : '',
}))
const valid = computed(() => Object.values(errors.value).every((x) => !x))

function toggleService(id: string, on: boolean) {
  form.protectedServices = on ? [...new Set([...form.protectedServices, id])] : form.protectedServices.filter((x) => x !== id)
}

/** Only fields that differ from the loaded state go into the merge patch. */
const changes = computed(() => {
  const v = s.value
  const c: Record<string, unknown> = {}
  if (!v) return c
  if (form.banDurationSeconds !== null && form.banDurationSeconds !== v.banDurationSeconds) c.banDurationSeconds = form.banDurationSeconds
  if (+form.maxManualBanDays !== v.maxManualBanDays) c.maxManualBanDays = +form.maxManualBanDays
  if ([...form.protectedServices].sort().join() !== [...(v.protectedServices ?? [])].sort().join()) c.protectedServices = form.protectedServices
  if (form.communityBlocklist !== v.communityBlocklist) c.communityBlocklist = form.communityBlocklist
  if (form.shareSignals !== v.shareSignals) c.shareSignals = form.shareSignals
  const con: Record<string, unknown> = {}
  if (form.consoleEnabled !== (v.console?.enabled ?? false)) con.enabled = form.consoleEnabled
  if (form.enrollmentKey.trim()) con.enrollmentKey = form.enrollmentKey.trim()
  if (Object.keys(con).length) c.console = con
  if (+form.eventRetentionDays !== v.eventRetentionDays) c.eventRetentionDays = +form.eventRetentionDays
  const spike: Record<string, unknown> = {}
  if (form.spikeEnabled !== (v.banSpikeAlert?.enabled ?? true)) spike.enabled = form.spikeEnabled
  if (+form.bansPerHour !== v.banSpikeAlert?.bansPerHour) spike.bansPerHour = +form.bansPerHour
  if (Object.keys(spike).length) c.banSpikeAlert = spike
  return c
})
const dirty = computed(() => Object.keys(changes.value).length > 0)

async function save() {
  const v = s.value
  if (!v || !valid.value || !dirty.value) return
  saving.value = true
  error.value = ''
  try {
    load.data.value = await unwrap(api.PATCH('/system/intrusion-prevention', { body: { version: v.version as number, changes: changes.value } }))
    push(t('secips.set.saved'))
  } catch (e) { error.value = errorMessage(e) } finally { saving.value = false }
}
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('secips.set.what')" :next="t('secips.set.next')" />
    <LoadState :loading="load.loading.value" :error="load.error.value" @retry="load.reload">
      <form v-if="s" class="stack" @submit.prevent="save">
        <Card :title="t('secips.set.bans_title')">
          <div class="fields">
            <p class="muted">{{ t('secips.set.bans_intro') }}</p>
            <DurationField v-model="form.banDurationSeconds" :label="t('secips.set.ban_duration')" required :min="60" :max="2592000" :hint="t('secips.set.ban_duration_hint')" :help="t('secips.set.ban_duration_help')" :example="t('secips.set.ban_duration_example')" />
            <TextField v-model="form.maxManualBanDays" :label="t('secips.set.max_manual')" type="number" :min="1" :max="365" :error="errors.maxManual" :hint="t('secips.set.max_manual_hint')" :help="t('secips.set.max_manual_help')" :example="t('secips.set.max_manual_example')" />
            <Field :label="t('secips.set.services')" :hint="t('secips.set.services_hint')" :help="t('secips.set.services_help')" :example="t('secips.set.services_example')">
              <template #default>
                <div class="services">
                  <Switch v-for="id in SERVICES" :key="id" :model-value="form.protectedServices.includes(id)" :label="t(`secips.service.${id}`)" :hint="t(`secips.service.${id}_hint`)" @update:model-value="(on: boolean) => toggleService(id, on)" />
                </div>
              </template>
            </Field>
          </div>
        </Card>

        <Card :title="t('secips.set.community_title')">
          <div class="fields">
            <Switch v-model="form.communityBlocklist" :label="t('secips.set.community')" :hint="t('secips.set.community_hint')" :help="t('secips.set.community_help')" :example="t('secips.set.community_example')" />
            <Switch v-model="form.shareSignals" :label="t('secips.set.share')" :hint="t('secips.set.share_hint')" :help="t('secips.set.share_help')" :example="t('secips.set.share_example')" />
            <p class="privacy"><Info :size="16" aria-hidden="true" /> {{ t('secips.set.share_privacy') }}</p>
          </div>
        </Card>

        <Card :title="t('secips.set.console_title')">
          <div class="fields">
            <p class="muted">{{ t('secips.set.console_intro') }}</p>
            <Switch v-model="form.consoleEnabled" :label="t('secips.set.console')" :hint="t('secips.set.console_hint')" :help="t('secips.set.console_help')" :example="t('secips.set.console_example')" />
            <TextField v-model="form.enrollmentKey" :label="t('secips.set.key')" type="password" autocomplete="off" mono :hint="s.console?.enrollmentKeySet ? t('secips.set.key_is_set') : t('secips.set.key_hint')" :help="t('secips.set.key_help')" :example="t('secips.set.key_example')" />
            <p v-if="s.console?.enrollmentKeySet" class="muted small"><KeyRound :size="14" aria-hidden="true" /> {{ t('secips.set.key_set_note', { when: formatDate(s.console?.enrolledAt) }) }}</p>
          </div>
        </Card>

        <Card :title="t('secips.set.keep_title')">
          <div class="fields">
            <TextField v-model="form.eventRetentionDays" :label="t('secips.set.retention')" type="number" :min="1" :max="365" :error="errors.retention" :hint="t('secips.set.retention_hint')" :help="t('secips.set.retention_help')" :example="t('secips.set.retention_example')" />
            <Switch v-model="form.spikeEnabled" :label="t('secips.set.spike')" :hint="t('secips.set.spike_hint')" :help="t('secips.set.spike_help')" :example="t('secips.set.spike_example')" />
            <TextField v-model="form.bansPerHour" :label="t('secips.set.spike_limit')" type="number" :min="1" :disabled="!form.spikeEnabled" :error="errors.spike" :hint="t('secips.set.spike_limit_hint')" :help="t('secips.set.spike_limit_help')" :example="t('secips.set.spike_limit_example')" />
          </div>
        </Card>

        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <div class="bar">
          <Button variant="primary" type="submit" :icon="Save" :busy="saving" :disabled="!valid || !dirty">{{ t('common.save') }}</Button>
          <span class="muted small">{{ t('secips.set.reauth_note') }}</span>
        </div>
      </form>
    </LoadState>
  </div>
</template>

<style scoped>
.fields { display: grid; gap: var(--sp-4); max-width: 40rem; }
.services { display: grid; gap: var(--sp-3); }
.privacy { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; color: var(--text-2); font-size: var(--fs-sm); }
.bar { display: flex; gap: var(--sp-4); align-items: center; flex-wrap: wrap; }
.small { font-size: var(--fs-sm); }
</style>
