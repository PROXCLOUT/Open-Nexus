<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldAlert, Lock, ArrowUpCircle } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { Service, S } from '@/api/types'

/** PHP tab of a website: version with patch level and security hint, the common directives, extensions, pool and "Erweitert". Customers in simple mode see version and three settings. */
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
const values = reactive<Record<string, string | boolean>>({})
const extensions = ref<string[]>([])
const functions = ref('')
const fpm = reactive({ pm: 'dynamic', maxChildren: '5', maxRequests: '500' })

watch(view.data, (v) => {
  if (!v) return
  version.value = v.version
  for (const d of v.directives) values[d.id] = d.type === 'bool' ? !!d.value : String(d.value ?? '')
  extensions.value = [...(v.extensions?.enabled ?? [])]
  functions.value = (v.disableFunctions?.own ?? []).join(', ')
  fpm.pm = v.fpm?.values?.pm ?? 'dynamic'
  fpm.maxChildren = String(v.fpm?.values?.maxChildren ?? 5)
  fpm.maxRequests = String(v.fpm?.values?.maxRequests ?? 500)
}, { immediate: true })

const shown = computed(() => (view.data.value?.directives ?? []).filter((d) => (simple.value ? SIMPLE.includes(d.id) : true)))
const basic = computed(() => shown.value.filter((d) => d.group === 'basic'))
const advanced = computed(() => shown.value.filter((d) => d.group === 'advanced'))
const security = computed(() => view.data.value?.security.status ?? 'ok')

function body(): S['PhpSettingsInput'] {
  const v = view.data.value!
  const b: Record<string, unknown> = {}
  if (version.value !== v.version) b.version = version.value
  const adv: Record<string, string | number | boolean> = { ...(v.settings.advanced ?? {}) }
  let advChanged = false
  for (const d of v.directives) {
    const now = values[d.id]
    const was = d.type === 'bool' ? !!d.value : String(d.value ?? '')
    if (now === was) continue
    const typed = d.type === 'bool' ? now : d.type === 'int' ? Number(now) : String(now)
    if (d.group === 'advanced') {
      adv[d.ini] = typed as string | number | boolean
      advChanged = true
    } else if (d.id === 'opcache.enabled') {
      b.opcache = { ...(b.opcache as object), enabled: typed }
    } else if (d.id === 'opcache.validateTimestamps') {
      b.opcache = { ...(b.opcache as object), validateTimestamps: typed }
    } else {
      b[d.id] = typed
    }
  }
  if (advChanged) b.advanced = adv
  if ([...extensions.value].sort().join() !== [...(v.extensions?.enabled ?? [])].sort().join()) b.extensions = extensions.value
  const fn = functions.value.split(/[\s,]+/).filter(Boolean)
  if (fn.join() !== (v.disableFunctions?.own ?? []).join()) b.disableFunctions = fn
  const f = { pm: fpm.pm, maxChildren: Number(fpm.maxChildren), maxRequests: Number(fpm.maxRequests) }
  if (JSON.stringify(f) !== JSON.stringify(v.fpm?.values)) b.fpm = f
  return b as S['PhpSettingsInput']
}

function save() {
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
const label = (id: string, part: string) => t(`php.directive.${id}.${part}`)
const isEnum = (d: { type: string }) => d.type === 'enum'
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

      <Card :title="t('php.svc_settings')">
        <form class="form" @submit.prevent="save">
          <SelectField
            v-model="version" :disabled="!writable || !!view.data.value.locked?.find((l) => l.key === 'version')" :label="t('php.version')" :hint="t('php.version_hint')" :help="t('php.version_help')" :example="t('php.version_example')"
            :options="view.data.value.versions.filter((v) => v.selectable).map((v) => ({ value: v.version, label: `PHP ${v.version}${v.warning ? ' (' + t(`php.eol.${v.warning === 'eol' ? 'eol' : 'eol_soon'}`) + ')' : ''}` }))"
          />
          <p v-if="version !== view.data.value.version" class="small warn-text">{{ t(`php.compat.${version > view.data.value.version ? 'upgrade' : 'downgrade'}`) }}</p>

          <template v-for="d in basic" :key="d.id">
            <Switch v-if="d.type === 'bool'" v-model="(values[d.id] as boolean)" :disabled="!writable || !!d.locked" :label="label(d.id, 'label')" :hint="label(d.id, 'hint') + ' ' + lockText(d)" :help="label(d.id, 'help')" :example="label(d.id, 'example')" />
            <SelectField v-else-if="isEnum(d)" v-model="(values[d.id] as string)" :disabled="!writable || !!d.locked" :label="label(d.id, 'label')" :hint="label(d.id, 'hint') + ' ' + lockText(d)" :help="label(d.id, 'help')" :example="label(d.id, 'example')" :options="(d.options ?? []).map((o) => ({ value: o, label: t(`php.option.${o}`) }))" />
            <TextField v-else v-model="(values[d.id] as string)" :type="d.type === 'int' ? 'number' : 'text'" :min="d.type === 'int' ? d.min : undefined" :max="d.type === 'int' ? d.max : undefined" :disabled="!writable || !!d.locked" :label="label(d.id, 'label')" :hint="label(d.id, 'hint') + ' ' + lockText(d)" :help="label(d.id, 'help')" :example="label(d.id, 'example')" mono />
          </template>

          <template v-if="!simple">
            <fieldset class="box">
              <legend>{{ t('php.extensions') }}</legend>
              <p class="small muted">{{ t('php.extensions_hint') }} {{ t('field.example') }} <code>{{ t('php.extensions_example') }}</code></p>
              <label v-for="e in view.data.value.extensions?.allowed ?? []" :key="e" class="chk"><input v-model="extensions" type="checkbox" :value="e" :disabled="!writable || !!view.data.value.extensions?.locked"> {{ e }}</label>
            </fieldset>

            <TextField v-model="functions" multiline mono :rows="2" :disabled="!writable || !!view.data.value.disableFunctions?.locked" :label="t('php.functions')" :hint="t('php.functions_hint', { base: (view.data.value.disableFunctions?.base ?? []).join(', ') })" :help="t('php.functions_help')" :example="t('php.functions_example')" />
            <p class="small muted"><Lock :size="12" aria-hidden="true" /> {{ t('php.open_basedir_fixed') }}</p>

            <fieldset class="box">
              <legend>{{ t('php.fpm') }}</legend>
              <div class="form-row">
                <SelectField v-model="fpm.pm" :disabled="!writable || !!view.data.value.fpm?.locked" :label="t('php.fpm_pm')" :hint="t('php.fpm_pm_hint')" :help="t('php.fpm_pm_help')" :example="t('php.fpm_pm_example')" :options="['dynamic', 'ondemand', 'static'].map((o) => ({ value: o, label: t(`php.option.${o}`) }))" />
                <TextField v-model="fpm.maxChildren" type="number" :min="1" :max="view.data.value.fpm?.maxChildrenAllowed" :disabled="!writable || !!view.data.value.fpm?.locked" :label="t('php.fpm_children')" :hint="t('php.fpm_children_hint', { max: view.data.value.fpm?.maxChildrenAllowed ?? 1, mb: view.data.value.fpm?.mbPerWorker ?? 64 })" :help="t('php.fpm_children_help')" :example="t('php.fpm_children_example')" />
                <TextField v-model="fpm.maxRequests" type="number" :min="0" :max="10000" :disabled="!writable || !!view.data.value.fpm?.locked" :label="t('php.fpm_requests')" :hint="t('php.fpm_requests_hint')" :help="t('php.fpm_requests_help')" :example="t('php.fpm_requests_example')" />
              </div>
            </fieldset>

            <fieldset class="box">
              <legend>{{ t('php.advanced') }}</legend>
              <p class="small muted">{{ t('php.advanced_hint') }}</p>
              <template v-for="d in advanced" :key="d.id">
                <Switch v-if="d.type === 'bool'" v-model="(values[d.id] as boolean)" :disabled="!writable || !!d.locked" :label="label(d.id, 'label')" :hint="label(d.id, 'hint') + ' ' + lockText(d)" :help="label(d.id, 'help')" :example="label(d.id, 'example')" />
                <SelectField v-else-if="isEnum(d)" v-model="(values[d.id] as string)" :disabled="!writable || !!d.locked" :label="label(d.id, 'label')" :hint="label(d.id, 'hint') + ' ' + lockText(d)" :help="label(d.id, 'help')" :example="label(d.id, 'example')" :options="(d.options ?? []).map((o) => ({ value: o, label: o }))" />
                <TextField v-else v-model="(values[d.id] as string)" :type="d.type === 'int' ? 'number' : 'text'" :disabled="!writable || !!d.locked" :label="label(d.id, 'label')" :hint="label(d.id, 'hint') + ' ' + lockText(d)" :help="label(d.id, 'help')" :example="label(d.id, 'example')" mono />
              </template>
            </fieldset>
          </template>

          <div v-if="writable"><Button type="submit" variant="primary">{{ t('php.review_changes') }}</Button></div>
        </form>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.status { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin: 0 0 var(--sp-3); }
.row { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.box { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-3); }
.box legend { font-weight: 650; padding: 0 var(--sp-2); }
.chk { display: inline-flex; gap: var(--sp-2); align-items: center; margin-right: var(--sp-4); }
.warn-text { color: var(--warn); }
</style>
