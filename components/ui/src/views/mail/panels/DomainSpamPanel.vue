<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save, Send, Trash2, ShieldCheck } from 'lucide-vue-next'
import { api, ApiError, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import { EXAMPLE, clampSpamScore, entryProblems, LIST_MAX, parseEntries, spamLevelScore, SPAM_SCORE_MAX, SPAM_SCORE_MIN, type SpamLevel } from '@/utils/mail'
import LoadState from '@/components/domain/LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StackedBars from '@/components/ui/StackedBars.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import ListView from '@/components/domain/ListView.vue'
import type { S } from '@/api/types'

type Item = S['MailQuarantineItem']
const props = defineProps<{ domain: S['MailDomain']; canManage: boolean }>()
const { t } = useI18n()
const { push } = useToasts()
const path = computed(() => ({ mailDomainId: props.domain.id }))

// Settings
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/mail/domains/{mailDomainId}/spam', { params: { path: path.value } })))
const form = reactive({ level: 'balanced' as SpamLevel, score: '15', action: 'junk_folder', allow: '', block: '', virusScan: true })
watch(data, (d) => {
  if (d) Object.assign(form, { level: d.level, score: String(d.score ?? spamLevelScore(d.level)), action: d.action, allow: (d.allowList ?? []).join('\n'), block: (d.blockList ?? []).join('\n'), virusScan: d.virusScan })
}, { immediate: true })
const allow = computed(() => parseEntries(form.allow))
const block = computed(() => parseEntries(form.block))
const allowProblems = computed(() => entryProblems(allow.value))
const blockProblems = computed(() => entryProblems(block.value))
const scoreNum = computed(() => Number(form.score))
const scoreBad = computed(() => form.level === 'custom' && !(scoreNum.value >= SPAM_SCORE_MIN && scoreNum.value <= SPAM_SCORE_MAX))
const listError = (p: { tooMany: boolean; invalid: string[] }) => (p.tooMany ? t('mail.spam.list_too_many', { max: LIST_MAX }) : p.invalid.length ? t('mail.spam.list_invalid', { entry: p.invalid[0] }) : undefined)
const invalid = computed(() => scoreBad.value || !!listError(allowProblems.value) || !!listError(blockProblems.value))
const levelOptions = computed(() => (['relaxed', 'balanced', 'strict', 'custom'] as SpamLevel[]).map((v) => ({
  value: v, label: v === 'custom' ? t('mail.spam.level.custom') : t('mail.spam.level.option', { name: t(`mail.spam.level.${v}`), score: spamLevelScore(v) }),
})))
const actionOptions = computed(() => ['mark', 'junk_folder', 'reject'].map((v) => ({ value: v, label: t(`mail.spam.action.${v}`) })))
const saving = ref(false)
const formError = ref('')
async function save() {
  saving.value = true
  formError.value = ''
  try {
    await unwrap(api.PUT('/mail/domains/{mailDomainId}/spam', {
      params: { path: path.value },
      body: {
        level: form.level, action: form.action as 'mark' | 'junk_folder' | 'reject', allowList: allow.value, blockList: block.value,
        virusScan: data.value?.virusScanLocked ? true : form.virusScan,
        ...(form.level === 'custom' ? { score: clampSpamScore(scoreNum.value) } : {}),
      },
    }))
    push(t('mail.spam.saved'))
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { saving.value = false }
}

// Statistics
const days = ref('14')
/** An external provider keeps its own statistics: the server answers 409 `mailserver.external`, which is an explanation here, not an error. */
const external = ref(false)
const stats = useLoad(async () => {
  try {
    external.value = false
    return await unwrap(api.GET('/mail/domains/{mailDomainId}/spam/stats', { params: { path: path.value, query: { days: Number(days.value) } } }))
  } catch (e) {
    if (e instanceof ApiError && e.problem.code === 'mailserver.external') { external.value = true; return { from: '', to: '', days: [] } }
    throw e
  }
})
const dayOptions = computed(() => ['7', '14', '30'].map((v) => ({ value: v, label: t('mail.spam.stats.days', { count: Number(v) }) })))
const bars = computed(() => (stats.data.value?.days ?? []).map((d) => ({ date: d.date, a: d.ham, b: d.spam, c: d.virus })))

// Quarantine
const retentionDays = ref(0)
const table = useTable<Item>(async (p) => {
  const r = await unwrap(api.GET('/mail/domains/{mailDomainId}/quarantine', { params: { path: path.value, query: query(p) } }))
  retentionDays.value = r.retentionDays
  return r
}, { perPage: 15 })
const columns = computed(() => [
  { key: 'from', label: t('mail.quarantine.from') },
  { key: 'to', label: t('mail.quarantine.to'), hideSmall: true },
  { key: 'subject', label: t('mail.quarantine.subject') },
  { key: 'reason', label: t('mail.quarantine.reason') },
  { key: 'receivedAt', label: t('mail.quarantine.received'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const releasing = ref('')
async function release(i: Item) {
  releasing.value = i.id
  try {
    await unwrap(api.POST('/mail/domains/{mailDomainId}/quarantine/{quarantineId}/release', { params: { path: { ...path.value, quarantineId: i.id } } }))
    push(t('mail.quarantine.released'))
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger') } finally { releasing.value = '' }
}
const removing = ref<Item | null>(null)
const remove = (i: Item) => async () => {
  await unwrap(api.DELETE('/mail/domains/{mailDomainId}/quarantine/{quarantineId}', { params: { path: { ...path.value, quarantineId: i.id } } }))
  push(t('mail.quarantine.deleted'))
  void table.reload()
}
</script>

<template>
  <div class="stack">
    <Card :title="t('mail.spam.title')">
      <p class="muted">{{ t('mail.spam.intro') }}</p>
      <LoadState :loading="loading" :error="error" :ready="!!data" :lines="5" @retry="reload">
        <form class="stack" @submit.prevent="save">
          <div class="cols-2">
            <SelectField v-model="form.level" :disabled="!canManage" :label="t('mail.spam.level.label')" :hint="t('mail.spam.level.hint')" :help="t('mail.spam.level.help')" :options="levelOptions" />
            <TextField v-if="form.level === 'custom'" v-model="form.score" type="number" :min="SPAM_SCORE_MIN" :max="SPAM_SCORE_MAX" :disabled="!canManage" :label="t('mail.spam.score')" :hint="t('mail.spam.score_hint', { min: SPAM_SCORE_MIN, max: SPAM_SCORE_MAX })" :help="t('mail.spam.score_help')" :example="t('mail.spam.score_example')" :error="scoreBad ? t('mail.spam.score_bad', { min: SPAM_SCORE_MIN, max: SPAM_SCORE_MAX }) : undefined" />
            <SelectField v-model="form.action" :disabled="!canManage" :label="t('mail.spam.action.label')" :hint="t('mail.spam.action.hint')" :help="t('mail.spam.action.help')" :options="actionOptions" />
          </div>
          <div class="cols-2">
            <TextField v-model="form.allow" multiline :rows="5" :disabled="!canManage" :label="t('mail.spam.allow')" :hint="t('mail.spam.allow_hint', { max: LIST_MAX })" :help="t('mail.spam.allow_help')" :example="EXAMPLE.list" :placeholder="EXAMPLE.list" :error="listError(allowProblems)" />
            <TextField v-model="form.block" multiline :rows="5" :disabled="!canManage" :label="t('mail.spam.block')" :hint="t('mail.spam.block_hint', { max: LIST_MAX })" :help="t('mail.spam.block_help')" :example="EXAMPLE.list" :placeholder="EXAMPLE.list" :error="listError(blockProblems)" />
          </div>
          <Switch v-model="form.virusScan" :disabled="!canManage || !!data?.virusScanLocked" :label="t('mail.spam.virus')" :hint="data?.virusScanLocked ? t('mail.spam.virus_locked') : t('mail.spam.virus_hint')" :help="t('mail.spam.virus_help')" />
          <p v-if="formError" class="err" role="alert">{{ formError }}</p>
          <div class="row"><Button v-if="canManage" type="submit" variant="primary" :icon="Save" :busy="saving" :disabled="invalid">{{ t('common.save') }}</Button></div>
        </form>
      </LoadState>
    </Card>

    <Card :title="t('mail.spam.stats.title')">
      <template #actions><SelectField v-model="days" :label="t('mail.spam.stats.range')" :options="dayOptions" @update:model-value="stats.reload()" /></template>
      <LoadState :loading="stats.loading.value" :error="stats.error.value" :ready="!!stats.data.value" :lines="4" @retry="stats.reload">
        <StackedBars v-if="bars.length" :days="bars" :a-label="t('mail.spam.stats.ham')" :b-label="t('mail.spam.stats.spam')" :c-label="t('mail.spam.stats.virus')" :label="t('mail.spam.stats.chart_label', { count: bars.length })" />
        <p v-else class="muted">{{ external ? t('mail.spam.stats.external') : t('mail.spam.stats.empty') }}</p>
      </LoadState>
    </Card>

    <Card :title="t('mail.quarantine.title')" flush>
      <p class="muted pad">{{ t('mail.quarantine.intro', { days: retentionDays }) }}</p>
      <ListView :table="table" :columns="columns" :row-key="(i) => i.id" :caption="t('mail.quarantine.title')" :empty-title="t('mail.quarantine.empty')" :empty-text="t('mail.quarantine.empty_text')" :empty-icon="ShieldCheck" :searchable="false">
        <template #cell-subject="{ row }">{{ row.subject || t('mail.quarantine.no_subject') }}</template>
        <template #cell-reason="{ row }"><Badge :tone="row.reason === 'virus' ? 'danger' : 'warn'">{{ row.reason === 'virus' ? t('mail.quarantine.virus') : t('mail.quarantine.spam', { score: row.score ?? 0 }) }}</Badge></template>
        <template #cell-receivedAt="{ row }">{{ formatDate(row.receivedAt, 'short') }}</template>
        <template #cell-actions="{ row }">
          <div v-if="canManage" class="row end">
            <Button v-if="row.canRelease" size="s" variant="ghost" :icon="Send" :busy="releasing === row.id" @click="release(row)">{{ t('mail.quarantine.release') }}</Button>
            <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.delete') }}</Button>
          </div>
        </template>
      </ListView>
    </Card>
  </div>
  <ConfirmDialog v-if="removing" :title="t('mail.quarantine.delete')" :text="t('mail.quarantine.delete_text')" :confirm-label="t('common.delete')" danger :action="remove(removing)" @close="removing = null" @done="removing = null" />
</template>

<style scoped>
.pad { padding: var(--sp-3) var(--sp-4) 0; margin: 0; }
p { margin-block: 0 var(--sp-2); }
</style>
