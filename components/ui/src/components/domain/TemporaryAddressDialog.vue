<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Dices, CheckCircle2, Server } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { EXPIRY_PRESETS, expiryFor, fullAddress, labelProblem, normalizeLabel, randomLabel, type ExpiryPreset } from '@/utils/temporary'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import CopyField from '@/components/ui/CopyField.vue'
import Button from '@/components/ui/Button.vue'
import IconButton from '@/components/ui/IconButton.vue'
import { useAuth } from '@/composables/useAuth'
import Field from '@/components/ui/Field.vue'
import type { Domain, S } from '@/api/types'

/**
 * "Temporäre Adresse ausstellen" (ADR-0019): choose the server domain, a random name (dice) or your own, how long it lasts; the live
 * preview shows the complete address. One label only: the wildcard certificate of the domain covers exactly one level.
 */
const props = defineProps<{ serviceId: string; projectId?: string; simple?: boolean }>()
const emit = defineEmits<{ close: []; issued: [domain: Domain] }>()
const { t } = useI18n()
const { push } = useToasts()
const { can } = useAuth()
const nodeId = ref('')

const domains = ref<S['ServerDomain'][]>([])
const loaded = ref(false)
const domainId = ref('')
const own = ref(false)
const label = ref(randomLabel())
const expiry = ref<ExpiryPreset>('7d')
const busy = ref(false)
const error = ref('')
const issued = ref<Domain>()
const touched = ref(false)

onMounted(async () => {
  try {
    domains.value = (await unwrap(api.GET('/server-domains', { params: { query: query({ serviceId: props.serviceId, perPage: 50, sort: 'hostname' }) } }))).items
    domainId.value = (domains.value.find((d) => d.isDefault) ?? domains.value[0])?.id ?? ''
  } catch (e) { error.value = errorMessage(e) } finally { loaded.value = true }
  // nothing to choose from: operators get a way to the server's domains
  if (!domains.value.length && props.projectId && can('node.manage')) {
    try { nodeId.value = (await unwrap(api.GET('/projects/{projectId}', { params: { path: { projectId: props.projectId } } }))).nodeId } catch { /* the plain explanation is enough */ }
  }
})

const selected = computed(() => domains.value.find((d) => d.id === domainId.value))
const clean = computed(() => normalizeLabel(label.value))
const problem = computed(() => (own.value ? labelProblem(clean.value) : null))
const labelError = computed(() => (touched.value && problem.value ? t(`temporary.err.${problem.value}`) : ''))
const preview = computed(() => (selected.value ? fullAddress(own.value ? clean.value || '…' : label.value, selected.value.hostname) : ''))
const options = computed(() => domains.value.map((d) => ({ value: d.id, label: d.hostname })))

function roll() { label.value = randomLabel() }
function pickOwn(on: boolean) { own.value = on; if (!on) roll(); else label.value = '' }

async function submit() {
  touched.value = true
  if (problem.value || !selected.value) return
  busy.value = true
  error.value = ''
  try {
    const created = await unwrap(api.POST('/services/{serviceId}/temporary-addresses', {
      params: { path: { serviceId: props.serviceId } },
      body: { serverDomainId: selected.value.id, label: own.value ? clean.value : label.value, expiresAt: expiryFor(expiry.value) },
    }))
    issued.value = created
    push(t('temporary.issued'))
    emit('issued', created)
  } catch (e) {
    error.value = errorMessage(e)
    if (!own.value) roll() // the dice name was taken in the meantime: a fresh one
  } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('temporary.issue')" :submit-label="t('temporary.issue_submit')" :busy="busy" :error="error" :hide-submit="!!issued || (loaded && !domains.length)" :disabled="!selected" size="m" @close="emit('close')" @submit="submit">
    <template v-if="issued">
      <p class="okline"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('temporary.issued_text') }}</p>
      <CopyField :label="t('temporary.address')" :value="`https://${issued?.hostname ?? ''}`" />
      <p class="small muted">{{ t('temporary.issued_hint') }}</p>
      <div><Button variant="primary" @click="emit('close')">{{ t('common.close') }}</Button></div>
    </template>
    <template v-else-if="loaded && !domains.length">
      <p>{{ can('node.manage') ? t('temporary.none_operator') : t('temporary.none_customer') }}</p>
      <div v-if="can('node.manage')"><Button variant="primary" :icon="Server" :to="nodeId ? `/system/nodes/${nodeId}?tab=domains` : '/system/nodes'" @click="emit('close')">{{ t('temporary.connect_server') }}</Button></div>
    </template>
    <template v-else>
      <StepIntro :what="simple ? t('temporary.what.simple') : t('temporary.what')" :next="simple ? t('temporary.next.simple') : t('temporary.next')" />
      <SelectField v-if="domains.length > 1" v-model="domainId" :label="t('temporary.domain')" :options="options" :hint="t('temporary.domain_hint')" :help="t('temporary.domain_help')" :example="t('temporary.domain_example')" />

      <fieldset class="fs">
        <legend>{{ t('temporary.name') }}</legend>
        <label class="chk"><input type="radio" name="tmp-mode" :checked="!own" @change="pickOwn(false)" /><span>{{ t('temporary.name_random') }}</span></label>
        <label class="chk"><input type="radio" name="tmp-mode" :checked="own" @change="pickOwn(true)" /><span>{{ t('temporary.name_own') }}</span></label>
        <div v-if="!own" class="dice">
          <code class="big">{{ label }}</code>
          <IconButton :icon="Dices" :label="t('temporary.reroll')" @click="roll" />
        </div>
        <TextField v-else v-model="label" :label="t('temporary.own_label')" :hint="t('temporary.own_hint')" :help="t('temporary.own_help')" :example="t('temporary.own_example')" :error="labelError" mono autocomplete="off" />
        <p class="small muted">{{ t('temporary.name_help') }}</p>
      </fieldset>

      <Field v-slot="{ id }" :label="t('temporary.expiry')" :hint="t('temporary.expiry_hint')" :help="t('temporary.expiry_help')" :example="t('temporary.expiry_example')">
        <div :id="id" class="presets" role="radiogroup" :aria-label="t('temporary.expiry')">
          <label v-for="p in EXPIRY_PRESETS" :key="p" class="chk"><input v-model="expiry" type="radio" name="tmp-expiry" :value="p" /><span>{{ t(`temporary.preset.${p}`) }}</span></label>
        </div>
      </Field>

      <div class="preview" aria-live="polite">
        <span class="small muted">{{ t('temporary.preview') }}</span>
        <code class="big">{{ preview }}</code>
      </div>
    </template>
  </FormDialog>
</template>

<style scoped>
.fs { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); margin: 0; }
legend { font-weight: 600; padding: 0 var(--sp-1); }
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
.dice { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.presets { display: flex; gap: var(--sp-3); flex-wrap: wrap; }
.preview { display: grid; gap: var(--sp-1); padding: var(--sp-3); border-radius: var(--radius); border: 1px dashed var(--border); overflow-wrap: anywhere; }
.big { font-size: var(--fs-l, 1.05rem); }
.okline { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
</style>
