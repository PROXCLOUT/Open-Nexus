<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save, RotateCcw, BookOpen } from 'lucide-vue-next'
import { ApiError, api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import { draftProblems, settingsChanges, toDraft, type SettingsDraft } from './wafUtils'

/**
 * Global WAF settings (`GET/PATCH /system/waf`, Merge-Patch with `version`). Every field has a label, a hint, an example and a plain-language
 * explanation. Sensitive changes ask for re-authentication through the API client (`X-Nexus-Reauth`).
 */
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const manage = computed(() => can('waf.system.manage'))

const { data, error, loading, reload } = useLoad(() => unwrap(api.GET('/system/waf')))
const draft = ref<SettingsDraft | null>(null)
watch(data, (s) => { if (s) draft.value = toDraft(s) }, { immediate: true })

type Kind = 'select' | 'switch' | 'number' | 'text'
interface Def { key: keyof SettingsDraft; kind: Kind; options?: { value: string; label: string }[]; min?: number; max?: number }
const paranoia = computed(() => [1, 2, 3, 4].map((n) => ({ value: String(n), label: t(`secwaf.paranoia.${n}`) })))
const groups = computed<{ id: string; fields: Def[] }[]>(() => [
  { id: 'protection', fields: [
    { key: 'defaultMode', kind: 'select', options: [{ value: 'block', label: t('secwaf.mode.block') }, { value: 'detect', label: t('secwaf.mode.detect') }] },
    { key: 'defaultParanoia', kind: 'select', options: paranoia.value },
    { key: 'minParanoia', kind: 'select', options: paranoia.value },
    { key: 'allowSiteOff', kind: 'switch' },
  ] },
  { id: 'crs', fields: [{ key: 'crsVersion', kind: 'text' }, { key: 'crsAutoUpdate', kind: 'switch' }] },
  { id: 'anomaly', fields: [{ key: 'inbound', kind: 'number', min: 1 }, { key: 'outbound', kind: 'number', min: 1 }] },
  { id: 'limits', fields: [{ key: 'requestBodyLimitKb', kind: 'number', min: 1 }, { key: 'uploadBodyLimitMb', kind: 'number', min: 1 }] },
  { id: 'retention', fields: [{ key: 'exclusionMaxDays', kind: 'number', min: 1, max: 365 }, { key: 'eventRetentionDays', kind: 'number', min: 1 }] },
  { id: 'spike', fields: [{ key: 'spikeEnabled', kind: 'switch' }, { key: 'spikeFactor', kind: 'number', min: 1 }, { key: 'spikeMin', kind: 'number', min: 1 }] },
])

const f = (k: string, part: 'label' | 'hint' | 'help' | 'example') => t(`secwaf.f.${k}.${part}`)
const str = (k: keyof SettingsDraft) => String(draft.value?.[k] ?? '')
const bool = (k: keyof SettingsDraft) => draft.value?.[k] === true
function set(k: keyof SettingsDraft, v: string | boolean) { if (draft.value) (draft.value as unknown as Record<string, string | boolean>)[k] = v }

const problems = computed(() => (draft.value ? draftProblems(draft.value) : {}))
const changes = computed(() => (data.value && draft.value ? settingsChanges(data.value, draft.value) : {}))
const dirty = computed(() => Object.keys(changes.value).length > 0)
const valid = computed(() => Object.keys(problems.value).length === 0)

const saving = ref(false)
const saveError = ref('')
const serverField = ref<{ key: string; message: string } | null>(null)
/** API field path (`anomalyThreshold.inbound`) to the key of the form. */
const FIELD_KEYS: Record<string, keyof SettingsDraft> = { 'anomalyThreshold.inbound': 'inbound', 'anomalyThreshold.outbound': 'outbound', 'spikeAlert.enabled': 'spikeEnabled', 'spikeAlert.factor': 'spikeFactor', 'spikeAlert.minBlockedPerHour': 'spikeMin' }
const fieldError = (k: string) => (problems.value[k] && dirty.value ? t(`secwaf.set.err.${problems.value[k]}`) : serverField.value?.key === k ? serverField.value.message : undefined)

async function save() {
  if (!data.value || !dirty.value || !valid.value) return
  saving.value = true
  saveError.value = ''
  serverField.value = null
  try {
    data.value = await unwrap(api.PATCH('/system/waf', { body: { version: data.value.version ?? 0, changes: changes.value } }))
    push(t('secwaf.set.saved'))
  } catch (e) {
    if (e instanceof ApiError && e.problem.status === 409) {
      saveError.value = t('secwaf.set.conflict')
      await reload()
    } else {
      saveError.value = errorMessage(e)
      const field = e instanceof ApiError ? e.problem.params?.field : undefined
      if (typeof field === 'string') serverField.value = { key: FIELD_KEYS[field] ?? field, message: saveError.value }
    }
  } finally { saving.value = false }
}
function reset() { if (data.value) draft.value = toDraft(data.value); saveError.value = ''; serverField.value = null }
const explain = ['paranoia', 'false_positive', 'mode', 'anomaly'] as const
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!draft" @retry="reload">
    <form v-if="draft" class="stack" :aria-label="t('secwaf.set.title')" novalidate @submit.prevent="save">
      <Card :title="t('secwaf.explain.title')">
        <p class="muted">{{ t('secwaf.explain.intro') }}</p>
        <div class="grid wide">
          <div v-for="k in explain" :key="k" class="stack-s">
            <h3 class="h3"><BookOpen :size="15" aria-hidden="true" /> {{ t(`secwaf.explain.${k}.title`) }}</h3>
            <p class="short">{{ t(`secwaf.explain.${k}.short`) }}</p>
            <HelpDisclosure :text="t(`secwaf.explain.${k}.text`)" />
          </div>
        </div>
      </Card>

      <Card v-for="g in groups" :key="g.id" :title="t(`secwaf.g.${g.id}.title`)">
        <p class="muted">{{ t(`secwaf.g.${g.id}.text`) }}</p>
        <div class="grid wide fields">
          <template v-for="def in g.fields" :key="def.key">
            <SelectField
              v-if="def.kind === 'select'" :label="f(def.key, 'label')" :hint="f(def.key, 'hint')" :help="f(def.key, 'help')" :example="f(def.key, 'example')"
              :model-value="str(def.key)" :options="def.options ?? []" :disabled="!manage" :error="fieldError(def.key)" @update:model-value="set(def.key, $event)"
            />
            <TextField
              v-else-if="def.kind === 'number'" type="number" :min="def.min" :max="def.max" :label="f(def.key, 'label')" :hint="f(def.key, 'hint')" :help="f(def.key, 'help')" :example="f(def.key, 'example')"
              :model-value="str(def.key)" :disabled="!manage" :error="fieldError(def.key)" @update:model-value="set(def.key, $event)"
            />
            <TextField
              v-else-if="def.kind === 'text'" mono :label="f(def.key, 'label')" :hint="f(def.key, 'hint')" :help="f(def.key, 'help')" :example="f(def.key, 'example')"
              :model-value="str(def.key)" :disabled="!manage" :error="fieldError(def.key)" @update:model-value="set(def.key, $event)"
            />
            <div v-else class="stack-s">
              <Switch :label="f(def.key, 'label')" :hint="f(def.key, 'hint')" :help="f(def.key, 'help')" :example="f(def.key, 'example')" :model-value="bool(def.key)" :disabled="!manage" @update:model-value="set(def.key, $event)" />
            </div>
          </template>
        </div>
        <p v-if="g.id === 'crs' && data" class="muted ver">
          {{ t('secwaf.set.installed', { crs: data.installedCrsVersion ?? '–', coraza: data.corazaVersion ?? '–' }) }}
        </p>
      </Card>

      <p v-if="saveError" class="err" role="alert">{{ saveError }}</p>
      <p v-if="manage" class="muted">{{ t('secwaf.set.reauth') }}</p>
      <div v-if="manage" class="row">
        <Button type="submit" variant="primary" :icon="Save" :busy="saving" :disabled="!dirty || !valid">{{ t('common.save') }}</Button>
        <Button :icon="RotateCcw" :disabled="!dirty" @click="reset">{{ t('secwaf.set.reset') }}</Button>
      </div>
      <p v-else class="muted">{{ t('secwaf.set.readonly') }}</p>
    </form>
  </LoadState>
</template>

<style scoped>
.h3 { margin: 0; font-size: var(--fs); display: flex; align-items: center; gap: var(--sp-2); }
.short { margin: 0; color: var(--text-2); font-size: var(--fs-s); }
.fields { align-items: start; }
.ver { margin: var(--sp-3) 0 0; font-size: var(--fs-s); }
</style>
