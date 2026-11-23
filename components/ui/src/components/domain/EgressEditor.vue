<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Ban, Globe } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import LoadState from './LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/**
 * Outgoing connections of a project or an environment (egress rule). Port 25 is always blocked; a lower level can only
 * tighten what the level above allows (the server answers `egress.loosening_forbidden` otherwise).
 */
const props = defineProps<{ scope: 'project' | 'environment'; id: string; canManage: boolean }>()
const { t } = useI18n()
const { push } = useToasts()

const { data, loading, error, reload } = useLoad(() => props.scope === 'project'
  ? unwrap(api.GET('/projects/{projectId}/egress', { params: { path: { projectId: props.id } } }))
  : unwrap(api.GET('/environments/{environmentId}/egress', { params: { path: { environmentId: props.id } } })))

const mode = ref<'default' | 'strict'>('default')
const allow = ref('')
const inherit = ref(false)
const busy = ref(false)
const saveError = ref('')

watch(data, (p) => {
  if (!p) return
  mode.value = p.mode
  allow.value = p.allow.join('\n')
  inherit.value = props.scope === 'environment' && p.inherited
}, { immediate: true })

const list = computed(() => allow.value.split('\n').map((x) => x.trim()).filter(Boolean))
const HOST = /^(\*\.)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(\/[0-9]{1,2})?:[0-9]{1,5}$/
const bad = computed(() => list.value.find((x) => !HOST.test(x)))
const port25 = computed(() => list.value.find((x) => /:25$/.test(x)))
const fieldError = computed(() => (port25.value ? t('egress.port25_forbidden') : bad.value ? t('egress.invalid_entry', { entry: bad.value }) : ''))

async function save() {
  busy.value = true
  saveError.value = ''
  const body = inherit.value && props.scope === 'environment' ? { inherit: true } : { mode: mode.value, allow: list.value }
  try {
    if (props.scope === 'project') await unwrap(api.PUT('/projects/{projectId}/egress', { params: { path: { projectId: props.id } }, body }))
    else await unwrap(api.PUT('/environments/{environmentId}/egress', { params: { path: { environmentId: props.id } }, body }))
    push(t('egress.saved'))
    await reload()
  } catch (e) { saveError.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
    <div v-if="data" class="stack">
      <StepIntro :what="t('egress.what')" :next="t('egress.next')" />
      <Card :title="t('egress.effective')">
        <p class="row"><Globe :size="16" aria-hidden="true" /> {{ t(`egress.mode.${data.effective.mode}`) }} <span class="muted small">{{ t(`egress.ceiling.${data.effective.ceiling}`) }}</span></p>
        <ul v-if="data.effective.allow.length" class="plain chips"><li v-for="a in data.effective.allow" :key="a"><code>{{ a }}</code></li></ul>
        <p v-else class="muted">{{ t('egress.none_allowed') }}</p>
        <p class="note"><Ban :size="16" aria-hidden="true" /> {{ t('egress.port25') }}</p>
      </Card>
      <Card :title="scope === 'project' ? t('egress.own_project') : t('egress.own_environment')">
        <form class="form" @submit.prevent="save">
          <Switch
            v-if="scope === 'environment'" v-model="inherit" :disabled="!canManage" :label="t('egress.inherit')" :hint="t('egress.inherit_hint')"
            :help="t('egress.inherit_help')" :example="t('egress.inherit_example')"
          />
          <template v-if="!inherit">
            <SelectField
              v-model="mode" :label="t('egress.mode_label')" :disabled="!canManage" :hint="t('egress.mode_hint')" :help="t('egress.mode_help')" :example="t('egress.mode_example')"
              :options="[{ value: 'default', label: t('egress.mode.default') }, { value: 'strict', label: t('egress.mode.strict') }]"
            />
            <TextField
              v-model="allow" multiline :rows="5" mono :disabled="!canManage" :label="t('egress.allow')" :error="fieldError" :hint="t('egress.allow_hint')"
              :help="t('egress.allow_help')" :example="t('egress.allow_example')"
            />
          </template>
          <p v-if="saveError" class="err" role="alert">{{ saveError }}</p>
          <div v-if="canManage"><Button type="submit" variant="primary" :busy="busy" :disabled="!!fieldError">{{ t('common.save') }}</Button></div>
        </form>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.chips { display: flex; flex-wrap: wrap; gap: var(--sp-2); margin: var(--sp-2) 0; }
.chips li { padding: 0.1rem 0.5rem; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); }
.note { display: flex; gap: var(--sp-2); align-items: center; margin: var(--sp-2) 0 0; color: var(--text-2); }
</style>
