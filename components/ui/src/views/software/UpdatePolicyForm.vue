<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Trash2, ShieldCheck } from 'lucide-vue-next'
import { api, unwrap, errorMessage, useLoad, ApiError } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import LoadState from '@/components/domain/LoadState.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import Switch from '@/components/ui/Switch.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/**
 * Automatic update policy of a subscription or project (embeddable, e.g. as a tab). Only the stricter level wins
 * (server ceiling, subscription, project); major versions and database/runtime jumps are never automatic.
 */
const props = defineProps<{ scope: 'subscription' | 'project'; id: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { push } = useToasts()

type Level = S['SoftwareAutoLevel']
const ORDER: Level[] = ['off', 'security_only', 'minor']

const view = useLoad(async () => {
  const id = props.id
  return props.scope === 'subscription'
    ? unwrap(api.GET('/subscriptions/{subscriptionId}/update-policy', { params: { path: { subscriptionId: id } } }))
    : unwrap(api.GET('/projects/{projectId}/update-policy', { params: { path: { projectId: id } } }))
})
const auto = ref('')
const trial = ref(false)
const days = ref('3')
const pins = ref<{ componentId: string; version: string }[]>([])
const error = ref('')
const saving = ref(false)

watch(view.data, (v) => {
  if (!v) return
  auto.value = v.policy.auto ?? ''
  trial.value = !!v.policy.trialInStagingFirst
  days.value = String(v.policy.notifyDaysBefore ?? 3)
  pins.value = (v.policy.pins ?? []).map((p) => ({ ...p }))
}, { immediate: true })

const ceiling = computed(() => view.data.value?.ceiling ?? 'security_only')
const levels = computed(() => ORDER.filter((l) => ORDER.indexOf(l) <= ORDER.indexOf(ceiling.value)))
const writable = computed(() => can('software.policy.manage'))
const inherited = computed(() => view.data.value ? t(`software.policy.inherited_from.${view.data.value.effective.inheritedFrom}`) : '')

async function save() {
  saving.value = true
  error.value = ''
  const body: S['SoftwareUpdatePolicy'] = {
    auto: (auto.value || null) as Level | null, trialInStagingFirst: trial.value, notifyDaysBefore: Number(days.value) || 3,
    pins: pins.value.filter((p) => p.componentId.trim() && p.version.trim()),
  }
  try {
    view.data.value = props.scope === 'subscription'
      ? await unwrap(api.PUT('/subscriptions/{subscriptionId}/update-policy', { params: { path: { subscriptionId: props.id } }, body }))
      : await unwrap(api.PUT('/projects/{projectId}/update-policy', { params: { path: { projectId: props.id } }, body }))
    push(t('software.policy.saved'))
  } catch (e) {
    error.value = e instanceof ApiError && e.problem.code === 'software.policy_exceeds_ceiling'
      ? t('software.policy_exceeds_ceiling', { ceiling: t(`software.policy.auto.${String(e.problem.params?.ceiling ?? ceiling.value)}`) })
      : errorMessage(e)
  } finally { saving.value = false }
}
</script>

<template>
  <LoadState :loading="view.loading.value" :error="view.error.value" :ready="!!view.data.value" :lines="5" @retry="view.reload()">
    <form v-if="view.data.value" class="form" @submit.prevent="save">
      <StepIntro :what="simple ? t('software.policy.what.simple') : t('software.policy.what')" :next="simple ? t('software.policy.next.simple') : t('software.policy.next')" />
      <p class="eff"><ShieldCheck :size="16" aria-hidden="true" /> {{ t('software.policy.effective', { level: t(`software.policy.auto.${view.data.value.effective.auto}`), source: inherited }) }}</p>
      <SelectField
        v-model="auto" :disabled="!writable" :label="t('software.policy.auto_label')" :hint="t('software.policy.auto_hint')" :help="t('software.policy.auto_help')" :example="t('software.policy.auto_example')"
        :empty="t('software.policy.inherit')" :options="levels.map((l) => ({ value: l, label: t(`software.policy.auto.${l}`) }))"
      />
      <Switch v-model="trial" :disabled="!writable" :label="t('software.policy.trial')" :hint="t('software.policy.trial_hint')" :help="t('software.policy.trial_help')" :example="t('software.policy.trial_example')" />
      <TextField v-model="days" type="number" :min="1" :max="30" :disabled="!writable" :label="t('software.policy.days')" :hint="t('software.policy.days_hint')" :help="t('software.policy.days_help')" :example="t('software.policy.days_example')" />

      <fieldset class="pins">
        <legend>{{ t('software.policy.pins') }}</legend>
        <p class="small muted">{{ t('software.policy.pins_hint') }} {{ t('field.example') }} <code>{{ t('software.policy.pins_example') }}</code></p>
        <div v-for="(p, i) in pins" :key="i" class="pin">
          <TextField v-model="p.componentId" :disabled="!writable" :label="t('software.policy.pin_component')" :hint="t('software.policy.pin_component_hint')" :example="t('software.policy.pin_component_example')" />
          <TextField v-model="p.version" :disabled="!writable" :label="t('software.policy.pin_version')" :hint="t('software.policy.pin_version_hint')" :example="t('software.policy.pin_version_example')" mono />
          <Button v-if="writable" size="s" variant="ghost" :icon="Trash2" :aria-label="t('software.policy.pin_remove')" @click="pins.splice(i, 1)" />
        </div>
        <div v-if="writable"><Button size="s" :icon="Plus" @click="pins.push({ componentId: '', version: '' })">{{ t('software.policy.pin_add') }}</Button></div>
      </fieldset>

      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <div v-if="writable"><Button type="submit" variant="primary" :busy="saving">{{ t('common.save') }}</Button></div>
    </form>
  </LoadState>
</template>

<style scoped>
.eff { display: flex; gap: var(--sp-2); align-items: center; margin: 0; font-weight: 600; }
.pins { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-3); }
.pins legend { font-weight: 650; padding: 0 var(--sp-2); }
.pin { display: grid; gap: var(--sp-2); grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)) auto; align-items: end; }
</style>
