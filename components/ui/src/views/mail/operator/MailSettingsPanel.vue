<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save, Undo2 } from 'lucide-vue-next'
import { api, ApiError, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import { changedFields, settingsPatch } from '@/utils/mailadmin'
import Card from '@/components/ui/Card.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import type { S } from '@/api/types'

/** Globale Mail-Einstellungen (Betreiber); wird auch vom Einstellungs-Hub eingebettet. */
type Settings = S['MailPlatformSettings']
const { t } = useI18n()
const { push } = useToasts()

const original = ref<Settings>()
const draft = ref<Settings>()
const loadError = ref('')
const saveError = ref('')
const saving = ref(false)

const clone = <T,>(v: T): T => JSON.parse(JSON.stringify(v))
// version/status/readonly Felder gehoeren nicht zum Vergleich
const editable = (s: Settings) => { const c = clone(s) as Record<string, unknown>; delete c.version; delete c.status; if (c.webmail) { delete (c.webmail as Record<string, unknown>).version; delete (c.webmail as Record<string, unknown>).resolvedHostnames } return c }

async function load() {
  try {
    const res = await unwrap(api.GET('/mail/settings'))
    original.value = clone(res)
    draft.value = clone(res)
    loadError.value = ''
  } catch (e) { loadError.value = errorMessage(e) }
}
void load()

const diff = computed(() => (original.value && draft.value ? changedFields(editable(original.value), editable(draft.value)) : {}))
const dirty = computed(() => Object.keys(diff.value).length > 0)

async function save() {
  if (!original.value || !draft.value) return
  const body = settingsPatch(editable(original.value), editable(draft.value), original.value.version ?? 0)
  if (!body) return
  saving.value = true
  saveError.value = ''
  try {
    const res = await unwrap(api.PATCH('/mail/settings', { body: body as never }))
    original.value = clone(res as Settings)
    draft.value = clone(res as Settings)
    push(t('mailadmin.settings.saved'))
  } catch (e) {
    if (e instanceof ApiError && e.problem.code === 'settings.version_conflict') {
      await load()
      push(t('mailadmin.settings.conflict'), 'danger')
    } else saveError.value = errorMessage(e)
  } finally { saving.value = false }
}
function discard() { if (original.value) draft.value = clone(original.value); saveError.value = '' }

const num = (o: Record<string, unknown>, k: string) => (v: string) => { o[k] = v === '' ? 0 : Number(v) }
const opts = (prefix: string, values: string[]) => values.map((v) => ({ value: v, label: t(`${prefix}.${v}`) }))
const dmarcOptions = computed(() => opts('mailadmin.dmarc', ['none', 'quarantine', 'reject']))
const levelOptions = computed(() => opts('mailadmin.spamlevel', ['relaxed', 'balanced', 'strict']))
const actionOptions = computed(() => opts('mailadmin.spamaction', ['mark', 'junk_folder', 'reject']))
const avActionOptions = computed(() => opts('mailadmin.avaction', ['reject', 'quarantine', 'tag']))
const emptyToNull = (o: Record<string, unknown>, k: string) => (v: string) => { o[k] = v.trim() === '' ? null : v.trim() }
const avStatus = computed(() => original.value?.status?.antivirus)
const wmStatus = computed(() => original.value?.status?.webmail)
const tone = (s?: string) => (s === 'online' ? 'ok' : s === 'off' || !s ? 'neutral' : s === 'error' ? 'danger' : 'warn')
</script>

<template>
  <div class="stack">
    <p v-if="loadError" class="err" role="alert">{{ loadError }} <Button size="s" @click="load">{{ t('common.retry') }}</Button></p>
    <Skeleton v-else-if="!draft" :lines="8" />
    <form v-else class="stack" @submit.prevent="save">
      <Card :title="t('mailadmin.settings.send')">
        <div class="grid">
          <TextField :model-value="draft.defaultSendLimitPerHour" type="number" :min="1" :label="t('mailadmin.settings.send_limit')" :hint="t('mailadmin.settings.send_limit_hint')" :example="t('mailadmin.settings.send_limit_example')" @update:model-value="num(draft as never, 'defaultSendLimitPerHour')($event)" />
          <TextField :model-value="draft.maxMessageSizeMB" type="number" :min="1" :label="t('mailadmin.settings.max_size')" :hint="t('mailadmin.settings.max_size_hint')" :example="t('mailadmin.settings.max_size_example')" @update:model-value="num(draft as never, 'maxMessageSizeMB')($event)" />
          <TextField :model-value="draft.defaultQuotaMB" type="number" :min="1" :label="t('mailadmin.settings.quota')" :hint="t('mailadmin.settings.quota_hint')" :example="t('mailadmin.settings.quota_example')" @update:model-value="num(draft as never, 'defaultQuotaMB')($event)" />
          <SelectField v-model="draft.dmarcDefaultPolicy" :label="t('mailadmin.settings.dmarc')" :hint="t('mailadmin.settings.dmarc_hint')" :example="t('mailadmin.settings.dmarc_example')" :options="dmarcOptions" />
        </div>
        <Switch v-model="draft.greylisting" :label="t('mailadmin.settings.greylisting')" :hint="t('mailadmin.settings.greylisting_hint')" :example="t('mailadmin.settings.greylisting_example')" />
        <Switch v-model="draft.autoconfigEnabled" :label="t('mailadmin.settings.autoconfig')" :hint="t('mailadmin.settings.autoconfig_hint')" :example="t('mailadmin.settings.autoconfig_example')" />
      </Card>

      <Card v-if="draft.spam" :title="t('mailadmin.settings.spam')">
        <div class="grid">
          <SelectField v-model="draft.spam.defaultLevel" :label="t('mailadmin.settings.spam_level')" :hint="t('mailadmin.settings.spam_level_hint')" :example="t('mailadmin.settings.spam_level_example')" :options="levelOptions" />
          <SelectField v-model="draft.spam.defaultAction" :label="t('mailadmin.settings.spam_action')" :hint="t('mailadmin.settings.spam_action_hint')" :example="t('mailadmin.settings.spam_action_example')" :options="actionOptions" />
          <TextField :model-value="draft.spam.quarantineRetentionDays" type="number" :min="1" :label="t('mailadmin.settings.retention')" :hint="t('mailadmin.settings.retention_hint')" :example="t('mailadmin.settings.retention_example')" @update:model-value="num(draft.spam as never, 'quarantineRetentionDays')($event)" />
        </div>
      </Card>

      <Card v-if="draft.antivirus" :title="t('mailadmin.settings.av')">
        <p class="row small muted">
          <Badge :tone="tone(avStatus)">{{ t(`mailadmin.status.av.${avStatus ?? 'off'}`) }}</Badge>
          <span v-if="original?.status?.signaturesAt">{{ t('mailadmin.settings.signatures', { date: formatDate(original.status.signaturesAt, 'short') }) }}</span>
        </p>
        <Switch v-model="draft.antivirus.enabled" :label="t('mailadmin.settings.av_enabled')" :hint="t('mailadmin.settings.av_enabled_hint')" :example="t('mailadmin.settings.av_enabled_example')" />
        <SelectField v-model="draft.antivirus.action" :label="t('mailadmin.settings.av_action')" :hint="t('mailadmin.settings.av_action_hint')" :example="t('mailadmin.settings.av_action_example')" :options="avActionOptions" />
        <Switch v-model="draft.antivirus.lockedForCustomers" :label="t('mailadmin.settings.av_locked')" :hint="t('mailadmin.settings.av_locked_hint')" :example="t('mailadmin.settings.av_locked_example')" />
      </Card>

      <Card v-if="draft.webmail" :title="t('mailadmin.settings.webmail')">
        <p v-if="!original?.webmail?.enabled" class="small" role="note" data-test="wm-host-test-notice"><strong>{{ t('mailadmin.settings.wm_host_test_notice') }}</strong></p>
        <p class="row small muted"><Badge :tone="tone(wmStatus)">{{ t(`mailadmin.status.webmail.${wmStatus ?? 'off'}`) }}</Badge></p>
        <Switch v-model="draft.webmail.enabled" :label="t('mailadmin.settings.wm_enabled')" :hint="t('mailadmin.settings.wm_enabled_hint')" :example="t('mailadmin.settings.wm_enabled_example')" />
        <TextField :model-value="draft.webmail.url ?? ''" :label="t('mailadmin.settings.wm_url')" :hint="t('mailadmin.settings.wm_url_hint')" :example="t('mailadmin.settings.wm_url_example')" mono @update:model-value="emptyToNull(draft.webmail as never, 'url')($event)" />
        <p v-if="original?.webmail?.url" class="small muted" data-test="wm-resolved">
          <strong>{{ t('mailadmin.settings.wm_resolved') }}:</strong>
          <template v-if="original.webmail.resolvedHostnames?.length"> <code v-for="h in original.webmail.resolvedHostnames" :key="h" class="mono">{{ h }} </code></template>
          <template v-else> {{ t('mailadmin.settings.wm_resolved_none') }}</template>
          <br />{{ t('mailadmin.settings.wm_resolved_help') }}
        </p>
        <div class="grid">
          <Switch v-model="draft.webmail.calendarEnabled" :label="t('mailadmin.settings.wm_calendar')" :hint="t('mailadmin.settings.wm_calendar_hint')" :example="t('mailadmin.settings.wm_calendar_example')" />
          <Switch v-model="draft.webmail.contactsEnabled" :label="t('mailadmin.settings.wm_contacts')" :hint="t('mailadmin.settings.wm_contacts_hint')" :example="t('mailadmin.settings.wm_contacts_example')" />
        </div>
        <TextField v-model="draft.webmail.productName" :label="t('mailadmin.settings.wm_name')" :hint="t('mailadmin.settings.wm_name_hint')" :example="t('mailadmin.settings.wm_name_example')" />
        <TextField :model-value="draft.webmail.logoUrl ?? ''" type="url" :label="t('mailadmin.settings.wm_logo')" :hint="t('mailadmin.settings.wm_logo_hint')" :example="t('mailadmin.settings.wm_logo_example')" @update:model-value="emptyToNull(draft.webmail as never, 'logoUrl')($event)" />
        <TextField :model-value="original?.webmail?.version ?? '–'" :label="t('mailadmin.settings.wm_version')" :hint="t('mailadmin.settings.wm_version_hint')" :example="t('mailadmin.settings.wm_version_example')" disabled />
      </Card>

      <p v-if="saveError" class="err" role="alert">{{ saveError }}</p>
      <div class="row end">
        <Button variant="ghost" :icon="Undo2" :disabled="!dirty || saving" @click="discard">{{ t('mailadmin.settings.discard') }}</Button>
        <Button type="submit" variant="primary" :icon="Save" :busy="saving" :disabled="!dirty">{{ t('common.save') }}</Button>
      </div>
    </form>
  </div>
</template>

<style scoped>
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); gap: var(--sp-3); }
</style>
