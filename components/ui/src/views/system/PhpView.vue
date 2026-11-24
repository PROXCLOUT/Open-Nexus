<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldAlert, ShieldCheck, RefreshCw, Lock, Eye } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Operator page "PHP": versions with patch level and security status, who runs what, policy per plan, and "update all affected". */
const { t } = useI18n()
const { run } = useJobAction()
const { push } = useToasts()

const catalog = useLoad(() => unwrap(api.GET('/system/php')))
const plans = useLoad(async () => (await unwrap(api.GET('/system/php/plans'))).items)

const defaultVersion = ref('')
const autoPatch = ref(true)
const stagger = ref('30')
const baseFunctions = ref('')
const error = ref('')
const saving = ref(false)

watch(catalog.data, (c) => {
  if (!c) return
  defaultVersion.value = c.settings.defaultVersion
  autoPatch.value = c.settings.autoPatch
  stagger.value = String(c.settings.upgradeStaggerSeconds)
  baseFunctions.value = c.settings.baseDisabledFunctions.join(', ')
}, { immediate: true })

const enabledVersions = computed(() => (catalog.data.value?.versions ?? []).filter((v) => v.enabled && v.eolStatus !== 'eol'))
const tone = (s: string) => (s === 'ok' ? 'ok' : s === 'vulnerable' ? 'danger' : 'warn')

async function saveSettings() {
  saving.value = true
  error.value = ''
  try {
    await unwrap(api.PUT('/system/php/settings', { body: {
      defaultVersion: defaultVersion.value, autoPatch: autoPatch.value, upgradeStaggerSeconds: Number(stagger.value),
      baseDisabledFunctions: baseFunctions.value.split(/[\s,]+/).filter(Boolean),
    } }))
    push(t('php.saved'))
    catalog.reload()
  } catch (e) { error.value = errorMessage(e) } finally { saving.value = false }
}

async function toggle(version: string, enabled: boolean) {
  try {
    await unwrap(api.PATCH('/system/php/versions/{version}', { params: { path: { version } }, body: { enabled } }))
    catalog.reload()
  } catch (e) { push(errorMessage(e), 'danger'); catalog.reload() }
}

async function check() {
  try {
    const r = await unwrap(api.POST('/system/php/check'))
    push(t('php.checked', { n: r.vulnerable }))
    catalog.reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}

// "Update all affected": preview first (nothing happens), then confirm with the plan hash
const preview = ref<S['PhpBulkPlan'] | null>(null)
const previewBusy = ref(false)
async function loadPreview() {
  previewBusy.value = true
  try { preview.value = (await unwrap(api.POST('/system/php/upgrades', { body: { scope: 'vulnerable' } }))) as S['PhpBulkPlan'] } catch (e) { push(errorMessage(e), 'danger') } finally { previewBusy.value = false }
}
function startUpgrade() {
  const p = preview.value
  if (!p) return
  void run(() => unwrap(api.POST('/system/php/upgrades', { body: { scope: 'vulnerable', confirm: true, planHash: p.planHash } })), t('php.bulk_done'), () => { preview.value = null; catalog.reload() })
}

// Policy per plan: default version, automatic patch updates, locked directives ("key: reason" per line)
interface Row { planId: string; name: string; defaultVersion: string; autoPatch: string; locked: string }
const rows = ref<Row[]>([])
watch(plans.data, (list) => {
  rows.value = (list ?? []).map((p) => ({ planId: p.planId, name: p.name, defaultVersion: p.defaultVersion ?? '', autoPatch: p.autoPatch === null ? '' : String(p.autoPatch), locked: p.locked.map((l) => `${l.key}: ${l.reason}`).join('\n') }))
}, { immediate: true })
async function savePlan(r: Row) {
  try {
    const locked = r.locked.split('\n').map((l) => l.trim()).filter(Boolean).map((l) => { const i = l.indexOf(':'); return { key: l.slice(0, i).trim(), reason: l.slice(i + 1).trim() } })
    await unwrap(api.PUT('/system/php/plans/{planId}', { params: { path: { planId: r.planId } }, body: { defaultVersion: r.defaultVersion || null, autoPatch: r.autoPatch === '' ? null : r.autoPatch === 'true', locked } }))
    push(t('php.saved'))
  } catch (e) { push(errorMessage(e), 'danger') }
}
</script>

<template>
  <PageHeader :title="t('php.title')" :subtitle="t('php.subtitle')">
    <Button :icon="RefreshCw" @click="check">{{ t('php.check') }}</Button>
  </PageHeader>
  <LoadState :loading="catalog.loading.value" :error="catalog.error.value" :ready="!!catalog.data.value" :lines="8" @retry="catalog.reload()">
    <div v-if="catalog.data.value" class="stack">
      <StepIntro :what="t('php.what')" :next="t('php.next')" />

      <Card v-if="catalog.data.value.summary.vulnerable > 0" tone="danger" :title="t('php.banner_title')">
        <p class="banner"><ShieldAlert :size="18" aria-hidden="true" /> {{ t('php.banner', { n: catalog.data.value.summary.vulnerable }) }}</p>
        <div class="row">
          <Button variant="primary" :icon="Eye" :busy="previewBusy" @click="loadPreview">{{ t('php.upgrade_all') }}</Button>
        </div>
        <div v-if="preview" class="stack-s preview">
          <h3>{{ t('php.preview_title', { n: preview.counts?.would_change ?? 0 }) }}</h3>
          <p class="small muted">{{ t('php.preview_hint', { seconds: preview.staggerSeconds ?? 0 }) }}</p>
          <ul class="plain">
            <li v-for="i in preview.items" :key="i.serviceId">
              <strong>{{ i.name ?? i.serviceId }}</strong>
              <span v-if="i.status === 'would_change'" class="tabular"> {{ i.from }} → {{ i.to }}</span>
              <Badge v-else tone="neutral">{{ t(`php.reason.${i.reason}`) }}</Badge>
            </li>
          </ul>
          <div><Button variant="primary" :disabled="!preview.counts?.would_change" @click="startUpgrade">{{ t('php.upgrade_confirm') }}</Button></div>
        </div>
      </Card>
      <p v-else class="ok-line"><ShieldCheck :size="16" aria-hidden="true" /> {{ t('php.all_ok') }}</p>

      <Card :title="t('php.versions')" flush>
        <div class="scroll">
          <table class="tbl">
            <thead><tr>
              <th>{{ t('php.col.version') }}</th><th>{{ t('php.col.patch') }}</th><th>{{ t('php.col.released') }}</th><th>{{ t('php.col.eol') }}</th>
              <th>{{ t('php.col.security') }}</th><th>{{ t('php.col.services') }}</th><th>{{ t('php.col.enabled') }}</th>
            </tr></thead>
            <tbody>
              <tr v-for="v in catalog.data.value.versions" :key="v.version">
                <td><strong>{{ t('php.name', { version: v.version }) }}</strong> <Badge v-if="v.default" tone="info">{{ t('php.default') }}</Badge><div class="small muted"><code>{{ v.imageTag }}</code> · {{ v.handler }}</div></td>
                <td class="tabular">{{ v.patchVersion }}</td>
                <td class="tabular">{{ v.releasedAt }}</td>
                <td class="tabular">{{ v.eolDate }} <Badge :tone="v.eolStatus === 'supported' ? 'ok' : v.eolStatus === 'eol' ? 'danger' : 'warn'">{{ t(`php.eol.${v.eolStatus}`) }}</Badge></td>
                <td>
                  <Badge :tone="tone(v.security.status)">{{ t(`php.security.${v.security.status}`) }}</Badge>
                  <div v-for="a in v.security.advisories" :key="a.id" class="small"><code>{{ a.id }}</code> {{ t(`php.severity.${a.severity}`) }}<span v-if="a.kev"> · {{ t('php.kev') }}</span></div>
                </td>
                <td>
                  {{ v.services.count }}<span v-if="v.services.vulnerable" class="danger-text"> ({{ t('php.vulnerable_n', { n: v.services.vulnerable }) }})</span>
                  <details v-if="v.services.items.length"><summary class="small">{{ t('php.show_services') }}</summary>
                    <ul class="plain small">
                      <li v-for="s in v.services.items" :key="s.serviceId"><RouterLink :to="`/services/${s.serviceId}?tab=php`">{{ s.name }}</RouterLink> <span class="tabular">{{ s.patchVersion }}</span> <Badge :tone="tone(s.security.status)">{{ t(`php.security.${s.security.status}`) }}</Badge></li>
                    </ul>
                  </details>
                </td>
                <td><Switch :model-value="v.enabled" :disabled="v.default || v.eolStatus === 'eol'" :label="t('php.enable_for_customers')" @update:model-value="(e: boolean) => toggle(v.version, e)" /></td>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="small muted pad"><Lock :size="12" aria-hidden="true" /> {{ t('php.cgi_note') }} {{ t('php.feed_as_of', { date: catalog.data.value.feedAsOf }) }}</p>
      </Card>

      <Card :title="t('php.settings')">
        <form class="form" @submit.prevent="saveSettings">
          <div class="form-row">
            <SelectField v-model="defaultVersion" :label="t('php.default_version')" :hint="t('php.default_version_hint')" :help="t('php.default_version_help')" :example="t('php.default_version_example')" :options="enabledVersions.map((v) => ({ value: v.version, label: `PHP ${v.version}` }))" />
            <TextField v-model="stagger" type="number" :min="0" :max="600" :label="t('php.stagger')" :hint="t('php.stagger_hint')" :help="t('php.stagger_help')" :example="t('php.stagger_example')" />
          </div>
          <Switch v-model="autoPatch" :label="t('php.auto_patch')" :hint="t('php.auto_patch_hint')" :help="t('php.auto_patch_help')" :example="t('php.auto_patch_example')" />
          <TextField v-model="baseFunctions" multiline mono :rows="2" :label="t('php.base_functions')" :hint="t('php.base_functions_hint')" :help="t('php.base_functions_help')" :example="t('php.base_functions_example')" />
          <p v-if="error" class="err" role="alert">{{ error }}</p>
          <div><Button type="submit" variant="primary" :busy="saving">{{ t('common.save') }}</Button></div>
        </form>
      </Card>

      <Card :title="t('php.plans')">
        <p class="small muted">{{ t('php.plans_hint') }}</p>
        <div v-for="r in rows" :key="r.planId" class="plan form">
          <h3>{{ r.name }}</h3>
          <div class="form-row">
            <SelectField v-model="r.defaultVersion" :empty="t('php.inherit')" :label="t('php.plan_default')" :hint="t('php.plan_default_hint')" :help="t('php.plan_default_help')" :example="t('php.plan_default_example')" :options="enabledVersions.map((v) => ({ value: v.version, label: `PHP ${v.version}` }))" />
            <SelectField v-model="r.autoPatch" :empty="t('php.inherit')" :label="t('php.plan_auto')" :hint="t('php.plan_auto_hint')" :help="t('php.plan_auto_help')" :example="t('php.plan_auto_example')" :options="[{ value: 'true', label: t('php.yes') }, { value: 'false', label: t('php.no') }]" />
          </div>
          <TextField v-model="r.locked" multiline mono :rows="3" :label="t('php.plan_locked')" :hint="t('php.plan_locked_hint')" :help="t('php.plan_locked_help')" :example="t('php.plan_locked_example')" />
          <div><Button @click="savePlan(r)">{{ t('common.save') }}</Button></div>
        </div>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.banner { display: flex; gap: var(--sp-2); align-items: center; font-weight: 600; }
.row { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.preview { margin-top: var(--sp-4); }
.plain { list-style: none; padding: 0; margin: 0; display: grid; gap: var(--sp-1); }
.scroll { overflow-x: auto; }
.tbl { width: 100%; min-width: 860px; border-collapse: collapse; }
.tbl td:last-child { min-width: 12rem; }
.tbl th, .tbl td { text-align: left; padding: var(--sp-3) var(--sp-4); border-top: 1px solid var(--border); vertical-align: top; }
.tbl th { font-size: var(--fs-xs); color: var(--text-2); border-top: 0; white-space: nowrap; }
.pad { padding: var(--sp-3) var(--sp-5); }
.ok-line { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
.danger-text { color: var(--danger); }
.plan { border-top: 1px solid var(--border); padding-top: var(--sp-4); margin-top: var(--sp-4); }
</style>
