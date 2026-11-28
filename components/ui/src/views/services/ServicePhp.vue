<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldAlert, Lock, ArrowUpCircle, Info } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { Service, S } from '@/api/types'
import { asField, directiveBody, groupRows, parseExtraDirectives, type FormValue, type PhpDirective, type Scalar } from './phpDirectives'

/**
 * PHP of a website like in Plesk: version, extensions, and EVERY allowlisted php.ini directive in a table grouped into "Performance & Sicherheit"
 * and "Allgemein", each with the value that runs, the system default and "Standard verwenden". Changes are a plan first (`PUT /services/{id}/php`),
 * then a job. Customers in simple mode see version and three settings.
 */
const props = defineProps<{ service: Service }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const view = useLoad(() => unwrap(api.GET('/services/{serviceId}/php', { params: { path: { serviceId: props.service.id } } })))
const SIMPLE = ['memoryLimit', 'uploadMaxFilesize', 'maxExecutionTime']
const writable = computed(() => can('php.manage'))

const version = ref('')
const values = reactive<Record<string, FormValue>>({})
const inherit = ref<string[]>([])
const extensions = ref<string[]>([])
const functions = ref('')
const extra = ref('')
const fpm = reactive({ pm: 'dynamic', maxChildren: '5', maxRequests: '500' })

watch(view.data, (v) => {
  if (!v) return
  version.value = v.version
  for (const d of v.directives) values[d.id] = asField(d, d.value)
  inherit.value = [...(v.settings.inherit ?? [])]
  extensions.value = [...(v.extensions?.enabled ?? [])]
  functions.value = (v.disableFunctions?.own ?? []).join(', ')
  extra.value = ''
  fpm.pm = v.fpm?.values?.pm ?? 'dynamic'
  fpm.maxChildren = String(v.fpm?.values?.maxChildren ?? 5)
  fpm.maxRequests = String(v.fpm?.values?.maxRequests ?? 500)
}, { immediate: true })

const directives = computed<PhpDirective[]>(() => view.data.value?.directives ?? [])
const groups = computed(() => groupRows(directives.value.filter((d) => (simple.value ? SIMPLE.includes(d.id) : true))).filter((g) => g.rows.length))
const security = computed(() => view.data.value?.security.status ?? 'ok')
const extraParsed = computed(() => parseExtraDirectives(extra.value, directives.value))
const extraErrors = computed(() => extraParsed.value.problems.map((p) => t(`php.extra.err.${p.reason}`, { line: p.line, key: p.key })))
const extInherited = computed(() => inherit.value.includes('extensions'))
const locked = (d: PhpDirective) => !writable.value || !!d.locked
const follows = (d: PhpDirective) => inherit.value.includes(d.id)

function show(d: { type: string }, v: Scalar | undefined): string {
  if (d.type === 'bool') return v === true || v === '1' ? t('php.on') : t('php.off')
  if (d.type === 'enum') return t(`php.option.${String(v)}`, String(v))
  return String(v ?? '')
}
const label = (id: string, part: string) => t(`php.directive.${id}.${part}`)

/** "Standard verwenden": the field shows the system default again; switching it off keeps what was shown so nothing jumps. */
function toggleDefault(d: PhpDirective, on: boolean) {
  if (on) {
    inherit.value = [...inherit.value, d.id]
    values[d.id] = asField(d, d.default)
  } else {
    inherit.value = inherit.value.filter((i) => i !== d.id)
  }
}
function toggleExtensions(on: boolean) {
  if (on) {
    inherit.value = [...inherit.value, 'extensions']
  } else {
    inherit.value = inherit.value.filter((i) => i !== 'extensions')
    extensions.value = [...(view.data.value?.extensions?.enabled ?? [])]
  }
}

function body(): S['PhpSettingsInput'] {
  const v = view.data.value!
  // lines of "Zusätzliche Direktiven" are own values: they take their directive out of the default
  const state = { values: { ...values }, inherit: [...inherit.value] }
  for (const e of extraParsed.value.entries) {
    state.values[e.id] = e.value
    state.inherit = state.inherit.filter((i) => i !== e.id)
  }
  const b = directiveBody(directives.value, state, { inherit: v.settings.inherit ?? [], advanced: v.settings.advanced })
  if (version.value !== v.version) b.version = version.value
  const listChanged = [...extensions.value].sort().join() !== [...(v.extensions?.enabled ?? [])].sort().join()
  if (!state.inherit.includes('extensions') && (v.extensions?.inherited || listChanged)) b.extensions = extensions.value
  const fn = functions.value.split(/[\s,]+/).filter(Boolean)
  if (fn.join() !== (v.disableFunctions?.own ?? []).join()) b.disableFunctions = fn
  const f = { pm: fpm.pm, maxChildren: Number(fpm.maxChildren), maxRequests: Number(fpm.maxRequests) }
  if (JSON.stringify(f) !== JSON.stringify(v.fpm?.values)) b.fpm = f
  return b as S['PhpSettingsInput']
}

function save() {
  if (extraErrors.value.length) return
  const b = body()
  confirmPlan({
    title: t('php.save_title'),
    request: (confirm) => api.PUT('/services/{serviceId}/php', { params: { path: { serviceId: props.service.id } }, body: { ...b, confirm } }),
    onDone: () => { push(t('php.applied')); view.reload(); emit('changed') },
  })
}

function upgrade(target: string) {
  confirmPlan({
    title: target === 'patch' ? t('php.patch_title') : t('php.minor_title', { version: target }),
    request: (confirm) => api.POST('/services/{serviceId}/php/upgrade', { params: { path: { serviceId: props.service.id } }, body: { target, confirm } }),
    onDone: () => { push(t('php.applied')); view.reload(); emit('changed') },
  })
}

const lockText = (d: { locked?: string | null }) => (d.locked ? t('php.locked_reason', { reason: d.locked }) : '')
</script>

<template>
  <LoadState :loading="view.loading.value" :error="view.error.value" :ready="!!view.data.value" :lines="8" @retry="view.reload()">
    <div v-if="view.data.value" class="stack">
      <StepIntro :what="simple ? t('php.svc_what.simple') : t('php.svc_what')" :next="simple ? t('php.svc_next.simple') : t('php.svc_next')" />

      <Card :tone="security === 'vulnerable' ? 'danger' : undefined" :title="simple ? t('php.svc_status.simple') : t('php.svc_status', { version: view.data.value.version, patch: view.data.value.patchVersion })">
        <p class="status">
          <ShieldAlert v-if="security !== 'ok'" :size="18" aria-hidden="true" />
          <Badge :tone="security === 'ok' ? 'ok' : security === 'vulnerable' ? 'danger' : 'warn'">{{ t(`php.security.${security}`) }}</Badge>
          <span v-if="security === 'vulnerable'">{{ simple ? t('php.svc_vulnerable.simple') : t('php.svc_vulnerable', { cve: view.data.value.security.advisories.map((a) => a.id).join(', ') }) }}</span>
          <span v-else-if="view.data.value.eolStatus !== 'supported'">{{ t('php.svc_eol', { date: view.data.value.eolDate ?? '' }) }}</span>
          <span v-else>{{ t('php.svc_ok') }}</span>
        </p>
        <p v-if="!simple && view.data.value.patchKnown === false" class="small muted">{{ t('php.patch_unknown') }}</p>
        <div v-if="writable" class="row">
          <Button v-if="view.data.value.upgrade?.patch" variant="primary" :icon="ArrowUpCircle" @click="upgrade('patch')">{{ simple ? t('php.update_now.simple') : t('php.update_to', { patch: view.data.value.upgrade.patch }) }}</Button>
          <p v-if="view.data.value.upgrade?.autoPatch" class="small muted">{{ t('php.auto_on') }}</p>
        </div>
      </Card>

      <p v-if="view.data.value.pendingDefaults && !simple" class="note" data-test="pending-defaults"><Info :size="16" aria-hidden="true" /> {{ t('php.pending_defaults') }}</p>

      <Card :title="t('php.svc_settings')">
        <form class="form" @submit.prevent="save">
          <SelectField
            v-model="version" :disabled="!writable || !!view.data.value.locked?.find((l) => l.key === 'version')" :label="t('php.version')" :hint="t('php.version_hint')" :help="t('php.version_help')" :example="t('php.version_example')"
            :options="view.data.value.versions.filter((v) => v.selectable).map((v) => ({ value: v.version, label: `PHP ${v.version}${v.warning ? ' (' + t(`php.eol.${v.warning === 'eol' ? 'eol' : 'eol_soon'}`) + ')' : ''}` }))"
          />
          <p v-if="version !== view.data.value.version" class="small warn-text">{{ t(`php.compat.${version > view.data.value.version ? 'upgrade' : 'downgrade'}`) }}</p>

          <section v-for="g in groups" :key="g.id" class="grp" :aria-labelledby="`php-g-${g.id}`">
            <h3 :id="`php-g-${g.id}`">{{ t(`php.tbl.group.${g.id}`) }}</h3>
            <div class="scroll">
              <table class="tbl" :data-group="g.id">
                <thead>
                  <tr>
                    <th scope="col">{{ t('php.tbl.col.directive') }}</th>
                    <th scope="col">{{ t('php.tbl.col.value') }}</th>
                    <template v-if="!simple">
                      <th scope="col">{{ t('php.tbl.col.system') }}</th>
                      <th scope="col">{{ t('php.tbl.col.use_default') }}</th>
                    </template>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="d in g.rows" :key="d.id" :data-directive="d.id">
                    <th scope="row" class="name">
                      <span class="lbl">{{ label(d.id, 'label') }}</span> <code class="ini">{{ d.ini }}</code>
                      <span class="hint">{{ label(d.id, 'hint') }} {{ lockText(d) }}</span>
                      <span v-if="!simple" class="hint">{{ t('field.example') }} <code>{{ label(d.id, 'example') }}</code></span>
                      <HelpDisclosure :text="label(d.id, 'help')" />
                    </th>
                    <td>
                      <label class="sr-only" :for="`php-v-${d.id}`">{{ label(d.id, 'label') }}</label>
                      <input v-if="d.type === 'bool'" :id="`php-v-${d.id}`" v-model="(values[d.id] as boolean)" type="checkbox" class="chk" :disabled="locked(d) || follows(d)" :data-field="d.id">
                      <select v-else-if="d.type === 'enum'" :id="`php-v-${d.id}`" v-model="(values[d.id] as string)" class="control" :disabled="locked(d) || follows(d)" :data-field="d.id">
                        <option v-for="o in d.options ?? []" :key="o" :value="o">{{ t(`php.option.${o}`, o) }}</option>
                      </select>
                      <input v-else :id="`php-v-${d.id}`" v-model="(values[d.id] as string)" class="control" :class="{ mono: true }" :type="d.type === 'int' ? 'number' : 'text'" :min="d.type === 'int' ? d.min : undefined" :max="d.type === 'int' ? d.max : undefined" :disabled="locked(d) || follows(d)" :data-field="d.id">
                    </td>
                    <template v-if="!simple">
                      <td class="def" :data-default="d.id">{{ show(d, d.default) }}<span v-if="d.default !== d.builtin" class="hint"> {{ t('php.tbl.builtin', { value: show(d, d.builtin) }) }}</span></td>
                      <td>
                        <label class="chk-l">
                          <input type="checkbox" class="chk" :checked="follows(d)" :disabled="locked(d)" :data-use-default="d.id" :aria-label="t('php.tbl.use_default_aria', { name: label(d.id, 'label') })" @change="toggleDefault(d, ($event.target as HTMLInputElement).checked)">
                          <span class="small">{{ t('php.tbl.use_default') }}</span>
                        </label>
                      </td>
                    </template>
                  </tr>
                  <template v-if="g.id === 'performance' && !simple">
                    <tr class="fixed" data-directive="disable_functions">
                      <th scope="row" class="name"><span class="lbl">{{ 'disable_functions' }}</span> <Badge tone="neutral">{{ t('php.tbl.show_only') }}</Badge><span class="hint">{{ t('php.tbl.disable_functions_hint') }}</span></th>
                      <td colspan="3"><code class="wrap">{{ (view.data.value.disableFunctions?.effective ?? []).join(', ') }}</code></td>
                    </tr>
                    <tr class="fixed" data-directive="open_basedir">
                      <th scope="row" class="name"><span class="lbl">{{ 'open_basedir' }}</span> <Badge tone="neutral">{{ t('php.tbl.show_only') }}</Badge><span class="hint">{{ t('php.open_basedir_fixed') }}</span></th>
                      <td colspan="3"><Lock :size="12" aria-hidden="true" /> {{ t('php.tbl.open_basedir_value') }}</td>
                    </tr>
                  </template>
                </tbody>
              </table>
            </div>
          </section>

          <template v-if="!simple">
            <fieldset class="box">
              <legend>{{ t('php.extensions') }}</legend>
              <p class="small muted">{{ t('php.extensions_hint') }} {{ t('field.example') }} <code>{{ t('php.extensions_example') }}</code></p>
              <label class="chk-l">
                <input type="checkbox" class="chk" :checked="extInherited" :disabled="!writable || !!view.data.value.extensions?.locked" data-use-default="extensions" @change="toggleExtensions(($event.target as HTMLInputElement).checked)">
                <span>{{ t('php.ext_use_default') }}</span>
                <span class="small muted">{{ t('php.ext_default', { list: (view.data.value.extensions?.systemDefault ?? []).join(', ') || t('php.ext_none') }) }}</span>
              </label>
              <p v-if="extInherited" class="small" data-test="ext-inherited">{{ (view.data.value.extensions?.enabled ?? []).join(', ') || t('php.ext_none') }}</p>
              <div v-else>
                <label v-for="e in view.data.value.extensions?.allowed ?? []" :key="e" class="chk-l inline"><input v-model="extensions" type="checkbox" class="chk" :value="e" :disabled="!writable || !!view.data.value.extensions?.locked"> {{ e }}</label>
              </div>
              <p v-if="(extInherited ? view.data.value.extensions?.enabled : extensions)?.includes('imagick')" class="small muted">{{ t('php.ext_imagick_note') }}</p>
            </fieldset>

            <TextField v-model="functions" multiline mono :rows="2" :disabled="!writable || !!view.data.value.disableFunctions?.locked" :label="t('php.functions')" :hint="t('php.functions_hint', { base: (view.data.value.disableFunctions?.base ?? []).join(', ') })" :help="t('php.functions_help')" :example="t('php.functions_example')" />

            <fieldset class="box">
              <legend>{{ t('php.fpm') }}</legend>
              <div class="form-row">
                <SelectField v-model="fpm.pm" :disabled="!writable || !!view.data.value.fpm?.locked" :label="t('php.fpm_pm')" :hint="t('php.fpm_pm_hint')" :help="t('php.fpm_pm_help')" :example="t('php.fpm_pm_example')" :options="['dynamic', 'ondemand', 'static'].map((o) => ({ value: o, label: t(`php.option.${o}`) }))" />
                <TextField v-model="fpm.maxChildren" type="number" :min="1" :max="view.data.value.fpm?.maxChildrenAllowed" :disabled="!writable || !!view.data.value.fpm?.locked" :label="t('php.fpm_children')" :hint="t('php.fpm_children_hint', { max: view.data.value.fpm?.maxChildrenAllowed ?? 1, mb: view.data.value.fpm?.mbPerWorker ?? 64 })" :help="t('php.fpm_children_help')" :example="t('php.fpm_children_example')" />
                <TextField v-model="fpm.maxRequests" type="number" :min="0" :max="10000" :disabled="!writable || !!view.data.value.fpm?.locked" :label="t('php.fpm_requests')" :hint="t('php.fpm_requests_hint')" :help="t('php.fpm_requests_help')" :example="t('php.fpm_requests_example')" />
              </div>
            </fieldset>

            <TextField
              v-model="extra" multiline mono :rows="4" :disabled="!writable" :label="t('php.extra.title')" :hint="t('php.extra.hint')" :help="t('php.extra.help')" :example="t('php.extra.example')"
              :error="extraErrors.join(' ')" :placeholder="'memory_limit = 512M\nshort_open_tag = 0'"
            />
          </template>

          <div v-if="writable"><Button type="submit" variant="primary" :disabled="extraErrors.length > 0">{{ t('php.review_changes') }}</Button></div>
        </form>
      </Card>

      <Card v-if="!simple" :title="t('php.ini.title')">
        <p class="small muted">{{ t('php.ini.hint') }}</p>
        <pre class="ini-snippet" data-test="ini-snippet" tabindex="0" :aria-label="t('php.ini.title')">{{ view.data.value.iniSnippet }}</pre>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.status { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin: 0 0 var(--sp-3); }
.row { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.note { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; }
.box { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-3); }
.box legend { font-weight: 650; padding: 0 var(--sp-2); }
.chk-l { display: inline-flex; gap: var(--sp-2); align-items: center; }
.chk-l.inline { margin-right: var(--sp-4); }
.warn-text { color: var(--warn); }
.grp { display: grid; gap: var(--sp-2); }
.grp h3 { margin: 0; font-size: var(--fs-m); }
.scroll { overflow-x: auto; }
.tbl { width: 100%; min-width: 640px; border-collapse: collapse; }
.tbl th, .tbl td { text-align: left; padding: var(--sp-2) var(--sp-3); border-top: 1px solid var(--border); vertical-align: top; }
.tbl thead th { font-size: var(--fs-xs); color: var(--text-2); border-top: 0; white-space: nowrap; }
.name { font-weight: 400; display: grid; gap: 2px; min-width: 16rem; }
.lbl { font-weight: 650; }
.ini { font-size: var(--fs-xs); color: var(--text-2); }
.hint { color: var(--text-2); font-size: var(--fs-s); }
.def { white-space: nowrap; }
.fixed td { color: var(--text-2); }
.wrap { white-space: normal; overflow-wrap: anywhere; }
.ini-snippet { margin: 0; padding: var(--sp-3); background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--radius); overflow-x: auto; font-size: var(--fs-s); }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
</style>
