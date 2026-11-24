<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, FlaskConical, Play, Plus, Trash2, XCircle, AlertTriangle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useWafDomains } from './useWafDomains'
import { DEFAULT_SAMPLES, RULE_TEMPLATE, dryRunBody, expiryIso, foreignIds, type Sample } from './wafUtils'
import type { S } from '@/api/types'

/**
 * Editor for one own SecLang rule (draft -> validated -> active). "Prüfen" validates in Coraza, "Probelauf" replays artificial sample requests,
 * "Entwurf speichern" stores the text, "Aktivieren" opens the plan (number of websites, advice to observe in detect mode first).
 */
const props = defineProps<{ ruleId?: string }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t, te } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()
const { options: domainOptions } = useWafDomains()

const loading = ref(!!props.ruleId)
const current = ref<S['WafCustomRule'] | null>(null)
const name = ref('')
const description = ref('')
const secLang = ref(RULE_TEMPLATE)
const mode = ref<'detect' | 'block'>('detect')
const scopeType = ref<'server' | 'domain'>('server')
const domainIds = ref<string[]>([])
const expires = ref('')
const savedText = ref('')

const validation = ref<S['WafRuleValidation'] | null>(null)
const checkedText = ref('')
const dry = ref<S['WafRuleDryRunResult'] | null>(null)
const samples = ref<Sample[]>(DEFAULT_SAMPLES.map((s) => ({ ...s })))
const paranoia = ref('1')
const includeCrs = ref(true)
const busy = ref<'' | 'validate' | 'dry' | 'save'>('')
const error = ref('')

onMounted(async () => {
  if (!props.ruleId) return
  try {
    const r = await unwrap(api.GET('/system/waf/rules/{wafRuleId}', { params: { path: { wafRuleId: props.ruleId } } }))
    adopt(r)
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
})

function adopt(r: S['WafCustomRule']) {
  current.value = r
  name.value = r.name
  description.value = r.description ?? ''
  secLang.value = r.secLang ?? secLang.value
  mode.value = r.mode
  const scope = (r.scope ?? {}) as { type?: string; domainIds?: string[] }
  scopeType.value = scope.type === 'domain' ? 'domain' : 'server'
  domainIds.value = scope.domainIds ?? []
  expires.value = r.expiresAt ? r.expiresAt.slice(0, 10) : ''
  savedText.value = secLang.value
  if (r.validation) { validation.value = r.validation; checkedText.value = secLang.value }
}

const textChanged = computed(() => secLang.value !== savedText.value)
const stale = computed(() => !!validation.value && checkedText.value !== secLang.value)
const canActivate = computed(() => current.value?.status === 'validated' && !textChanged.value && !!current.value.validatedHash)
const foreign = computed(() => foreignIds(secLang.value))
const modeOptions = computed(() => [{ value: 'detect', label: t('secwaf.rules.mode.detect') }, { value: 'block', label: t('secwaf.rules.mode.block') }])
const scopeOptions = computed(() => [{ value: 'server', label: t('secwaf.rules.scope.server') }, { value: 'domain', label: t('secwaf.rules.scope.domain') }])
const methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'].map((m) => ({ value: m, label: m }))
const paranoiaOptions = [1, 2, 3, 4].map((n) => ({ value: String(n), label: String(n) }))

const msg = (code: string, params?: Record<string, unknown>) => (te(code) ? t(code, params ?? {}) : code)

async function validate() {
  busy.value = 'validate'
  error.value = ''
  try {
    validation.value = await unwrap(api.POST('/system/waf/rules/validate', { body: { secLang: secLang.value } }))
    checkedText.value = secLang.value
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = '' }
}

async function runDry() {
  busy.value = 'dry'
  error.value = ''
  try {
    dry.value = await unwrap(api.POST('/system/waf/rules/dry-run', { body: dryRunBody(secLang.value, samples.value, Number(paranoia.value), includeCrs.value) }))
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = '' }
}

const resultOf = (i: number) => dry.value?.results.find((r) => r.index === i)
function addSample() { if (samples.value.length < 50) samples.value.push({ label: '', method: 'GET', path: '/', headers: '', body: '' }) }

async function save() {
  if (!name.value.trim() || !secLang.value.trim()) { error.value = t('secwaf.rules.required'); return }
  busy.value = 'save'
  error.value = ''
  const scope = scopeType.value === 'domain' ? { type: 'domain' as const, domainIds: domainIds.value } : { type: 'server' as const }
  const body = { name: name.value.trim(), description: description.value.trim() || null, secLang: secLang.value, scope, mode: mode.value, expiresAt: expires.value ? expiryIso(expires.value) : null }
  try {
    const r = current.value
      ? await unwrap(api.PATCH('/system/waf/rules/{wafRuleId}', { params: { path: { wafRuleId: current.value.id } }, body }))
      : await unwrap(api.POST('/system/waf/rules', { body }))
    const keepValidation = r.validation ?? validation.value
    adopt(r)
    validation.value = keepValidation
    checkedText.value = r.validation ? secLang.value : checkedText.value
    push(t('secwaf.rules.saved'))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = '' }
}

function activate() {
  const r = current.value
  if (!r) return
  confirmPlan({
    title: t('secwaf.rules.activate_title', { name: r.name }),
    request: (confirm) => api.POST('/system/waf/rules/{wafRuleId}/activate', { params: { path: { wafRuleId: r.id } }, body: { confirm } }),
    onDone: () => { push(t('secwaf.rules.activated')); emit('changed'); emit('close') },
  })
}
</script>

<template>
  <FormDialog :title="ruleId ? t('secwaf.rules.edit_title') : t('secwaf.rules.new_title')" size="l" :submit-label="t('secwaf.rules.save_draft')" :busy="busy === 'save'" :error="error" :disabled="loading" @close="emit('close')" @submit="save">
    <Skeleton v-if="loading" :lines="6" />
    <div v-else class="stack">
      <p v-if="current" class="row">
        <Badge :tone="current.status === 'active' ? 'ok' : current.status === 'validated' ? 'info' : 'neutral'">{{ t(`secwaf.status.${current.status}`) }}</Badge>
        <span class="muted">{{ t('secwaf.rules.version', { n: current.version }) }}</span>
      </p>
      <p v-if="current?.status === 'active' && textChanged" class="muted">{{ t('secwaf.rules.active_stays') }}</p>

      <div class="grid wide">
        <TextField v-model="name" :label="t('secwaf.rules.f.name')" :hint="t('secwaf.rules.f.name_hint')" :example="t('secwaf.rules.f.name_example')" required />
        <TextField v-model="description" :label="t('secwaf.rules.f.description')" :hint="t('secwaf.rules.f.description_hint')" :example="t('secwaf.rules.f.description_example')" />
        <SelectField v-model="mode" :label="t('secwaf.rules.f.mode')" :hint="t('secwaf.rules.f.mode_hint')" :help="t('secwaf.rules.f.mode_help')" :example="t('secwaf.rules.f.mode_example')" :options="modeOptions" />
        <SelectField v-model="scopeType" :label="t('secwaf.rules.f.scope')" :hint="t('secwaf.rules.f.scope_hint')" :example="t('secwaf.rules.f.scope_example')" :options="scopeOptions" />
        <TextField v-model="expires" type="date" :label="t('secwaf.rules.f.expires')" :hint="t('secwaf.rules.f.expires_hint')" :example="t('secwaf.rules.f.expires_example')" />
      </div>
      <fieldset v-if="scopeType === 'domain'" class="sites">
        <legend>{{ t('secwaf.rules.f.sites') }}</legend>
        <label v-for="o in domainOptions" :key="o.value" class="chk"><input v-model="domainIds" type="checkbox" :value="o.value" /> {{ o.label }}</label>
        <p v-if="!domainOptions.length" class="muted">{{ t('secwaf.sites.empty') }}</p>
      </fieldset>

      <TextField v-model="secLang" multiline mono :rows="12" :label="t('secwaf.rules.f.seclang')" :hint="t('secwaf.rules.f.seclang_hint')" :help="t('secwaf.rules.f.seclang_help')" :example="t('secwaf.rules.f.seclang_example')" required />
      <p v-if="foreign.length" class="warn" role="status"><AlertTriangle :size="15" aria-hidden="true" /> {{ t('secwaf.rules.foreign_ids', { ids: foreign.join(', ') }) }}</p>

      <div class="row">
        <Button :icon="CheckCircle2" :busy="busy === 'validate'" @click="validate">{{ t('secwaf.rules.validate') }}</Button>
        <Button :icon="FlaskConical" :busy="busy === 'dry'" @click="runDry">{{ t('secwaf.rules.dry_run') }}</Button>
      </div>

      <section v-if="validation" class="stack-s" aria-live="polite">
        <h3 class="h3">
          {{ t('secwaf.rules.result') }}
          <Badge :tone="validation.valid ? 'ok' : 'danger'" :icon="validation.valid ? CheckCircle2 : XCircle">{{ validation.valid ? t('secwaf.rules.valid') : t('secwaf.rules.invalid') }}</Badge>
        </h3>
        <p v-if="stale" class="warn"><AlertTriangle :size="15" aria-hidden="true" /> {{ t('secwaf.rules.stale') }}</p>
        <ul v-if="validation.errors.length" class="msgs err">
          <li v-for="(x, i) in validation.errors" :key="`e${i}`"><strong>{{ t('secwaf.rules.line', { line: x.line }) }}</strong> {{ msg(x.code, x.params) }}</li>
        </ul>
        <ul v-if="validation.warnings.length" class="msgs">
          <li v-for="(x, i) in validation.warnings" :key="`w${i}`"><strong>{{ t('secwaf.rules.line', { line: x.line }) }}</strong> {{ msg(x.code, x.params) }}</li>
        </ul>
        <p v-if="validation.valid && validation.ruleIds?.length" class="muted">{{ t('secwaf.rules.ids_found', { ids: validation.ruleIds.join(', ') }) }}</p>
        <p v-if="validation.coreVersion" class="muted">{{ t('secwaf.rules.checked_against', { version: validation.coreVersion }) }}</p>
      </section>

      <section class="stack-s">
        <h3 class="h3">{{ t('secwaf.rules.dry_title') }}</h3>
        <p class="muted">{{ t('secwaf.rules.dry_text') }}</p>
        <div class="grid wide">
          <SelectField v-model="paranoia" :label="t('secwaf.rules.dry_paranoia')" :hint="t('secwaf.rules.dry_paranoia_hint')" :options="paranoiaOptions" />
          <Switch v-model="includeCrs" :label="t('secwaf.rules.dry_crs')" :hint="t('secwaf.rules.dry_crs_hint')" />
        </div>
        <div v-for="(s, i) in samples" :key="i" class="sample">
          <div class="grid">
            <TextField v-model="s.label" :label="t('secwaf.rules.s.label')" :example="t('secwaf.rules.s.label_example')" />
            <SelectField v-model="s.method" :label="t('secwaf.rules.s.method')" :options="methods" />
            <TextField v-model="s.path" mono :label="t('secwaf.rules.s.path')" :hint="t('secwaf.rules.s.path_hint')" :example="t('secwaf.rules.s.path_example')" />
          </div>
          <div class="grid">
            <TextField v-model="s.headers" multiline mono :rows="2" :label="t('secwaf.rules.s.headers')" :hint="t('secwaf.rules.s.headers_hint')" :example="t('secwaf.rules.s.headers_example')" />
            <TextField v-model="s.body" multiline mono :rows="2" :label="t('secwaf.rules.s.body')" :hint="t('secwaf.rules.s.body_hint')" />
          </div>
          <div class="row">
            <Button variant="ghost" size="s" :icon="Trash2" @click="samples.splice(i, 1)">{{ t('secwaf.rules.s.remove') }}</Button>
            <template v-if="resultOf(i)">
              <Badge :tone="resultOf(i)?.action === 'block' ? 'danger' : resultOf(i)?.action === 'detect' ? 'warn' : 'ok'">{{ t(`secwaf.action.${resultOf(i)?.action}`) }}</Badge>
              <span v-if="resultOf(i)?.status" class="muted">{{ t('secwaf.rules.s.status', { status: resultOf(i)?.status ?? 0 }) }}</span>
              <span v-if="!resultOf(i)?.matchedRules.length" class="muted">{{ t('secwaf.rules.s.no_match') }}</span>
              <Badge v-for="m in resultOf(i)?.matchedRules ?? []" :key="m.ruleId" :tone="m.own ? 'info' : 'neutral'" :title="m.messageKey ? msg(m.messageKey) : ''">{{ m.own ? t('secwaf.rules.s.own', { id: m.ruleId }) : m.ruleId }}</Badge>
            </template>
          </div>
        </div>
        <div class="row">
          <Button :icon="Plus" :disabled="samples.length >= 50" @click="addSample">{{ t('secwaf.rules.s.add') }}</Button>
          <Button variant="primary" :icon="Play" :busy="busy === 'dry'" @click="runDry">{{ t('secwaf.rules.dry_run') }}</Button>
        </div>
      </section>

      <section class="stack-s activate">
        <p class="muted">{{ canActivate ? t('secwaf.rules.activate_ready') : t('secwaf.rules.activate_needs') }}</p>
        <p class="muted">{{ t('secwaf.rules.observe_first') }}</p>
      </section>
    </div>
    <template #footer-extra>
      <Button variant="secondary" :disabled="!canActivate" @click="activate">{{ t('secwaf.rules.activate') }}</Button>
    </template>
  </FormDialog>
</template>

<style scoped>
.h3 { margin: 0; font-size: var(--fs); display: flex; align-items: center; gap: var(--sp-2); }
.msgs { margin: 0; padding-left: var(--sp-5); font-size: var(--fs-s); }
.sites { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-1); max-height: 11rem; overflow: auto; }
.chk { display: flex; gap: var(--sp-2); align-items: center; }
.sample { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-3); }
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--warn, var(--text)); margin: 0; font-size: var(--fs-s); }
.activate { border-top: 1px solid var(--border); padding-top: var(--sp-3); }
.activate p { margin: 0; }
</style>
