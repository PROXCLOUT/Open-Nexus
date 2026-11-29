<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Mail, Lock, RefreshCw, Receipt, LayoutGrid } from 'lucide-vue-next'
import { api, unwrap, errorMessage, useLoad, ApiError } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { activeSection } from '@/navContext'
import { buildChanges, getPath, hasChanges, setPath } from '@/utils/settingsForm'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import SettingsFieldInput from '@/components/domain/SettingsFieldInput.vue'
import SettingsBrandingPreview from '@/components/domain/SettingsBrandingPreview.vue'
import AiRuntimeCard from '@/views/settings/AiRuntimeCard.vue'
import Card from '@/components/ui/Card.vue'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

type SectionId = S['SettingsSectionId']
type Values = Record<string, unknown>

const { t, te } = useI18n()
const { can, me, singleOwner, fetchMe } = useAuth()
const { push } = useToasts()

const schema = useLoad(() => unwrap(api.GET('/system/settings/schema')))
const sections = computed(() => (schema.data.value?.sections ?? []).filter((s) => !(singleOwner.value && s.id === 'customerDefaults')))
const route = useRoute()
const router = useRouter()
const active = computed({
  get: () => activeSection(route, sections.value.map((s) => s.id)),
  set: (id: string) => { void router.push({ name: 'system-settings-section', params: { section: id } }) },
})
const current = computed(() => sections.value.find((s) => s.id === active.value))
const writable = computed(() => !!current.value && can(current.value.capability))
const tx = (key: string | undefined, fallback = '') => (key && te(key) ? t(key) : fallback)

// Loaded section: `original` is what the server has, `draft` what the form edits.
const original = ref<Values>({})
const draft = ref<Values>({})
const version = ref(0)
const loading = ref(false)
const loadError = ref('')
const saving = ref(false)
const fieldErrors = ref<Record<string, string>>({})
const formError = ref('')
const conflict = ref(false)

async function load(id: SectionId) {
  loading.value = true
  loadError.value = ''
  conflict.value = false
  formError.value = ''
  fieldErrors.value = {}
  try {
    const res = (await unwrap(api.GET('/system/settings/{section}', { params: { path: { section: id } } }))) as Values
    original.value = JSON.parse(JSON.stringify(res))
    draft.value = JSON.parse(JSON.stringify(res))
    version.value = Number(res.version ?? 0)
  } catch (e) { loadError.value = errorMessage(e) } finally { loading.value = false }
}
watch(() => current.value?.id, (id) => { if (id) void load(id).then(focusField) }, { immediate: true })

/** Deep link `?field=<path>` from the settings hub search: scroll to the field and focus its control. */
async function focusField() {
  const path = typeof route.query.field === 'string' ? route.query.field : ''
  if (!path) return
  await nextTick()
  const el = document.querySelector<HTMLElement>(`[data-path="${CSS.escape(path)}"]`)
  el?.scrollIntoView({ block: 'center', behavior: 'smooth' })
  el?.querySelector<HTMLElement>('input, select, textarea, button')?.focus({ preventScroll: true })
}

const fields = computed(() => current.value?.fields ?? [])
const changes = computed(() => buildChanges(fields.value, original.value, draft.value))
const dirty = computed(() => hasChanges(changes.value))
const needsReauth = computed(() => fields.value.some((f) => f.reauth && hasChanges(buildChanges([f], original.value, draft.value))))

/** A dependent field is shown while its controlling field is on (boolean) or not "none"/empty. */
function visible(f: S['SettingsField']): boolean {
  if (!f.dependsOn) return true
  const v = getPath(draft.value, f.dependsOn)
  return !!v && v !== 'none' && v !== 'off'
}
const setValue = (path: string, v: unknown) => { draft.value = setPath(draft.value, path, v); delete fieldErrors.value[path] }
const secretSet = (path: string) => !!getPath(original.value, path.replace(/[^.]+$/, (last) => `${last}Set`))

const reasonText = (reason: unknown) => (typeof reason === 'string' && te(`settings.invalid.reason.${reason}`) ? t(`settings.invalid.reason.${reason}`) : '')

// Einzelbetrieb: plan -> confirm. Before the mode flips, show what happens (and which customers stand in the way).
const ownerPlan = ref<S['SingleOwnerStatus'] | null>(null)
const ownerTarget = ref(false)
async function save() {
  const sec = current.value
  if (!sec || !dirty.value) return
  const flip = sec.id === 'general' ? (changes.value as Record<string, unknown>).singleOwnerMode : undefined
  if (typeof flip === 'boolean') {
    try { ownerPlan.value = await unwrap(api.GET('/system/single-owner-mode')); ownerTarget.value = flip } catch (e) { formError.value = errorMessage(e) }
    return
  }
  await persist()
}
async function confirmOwner() { ownerPlan.value = null; await persist() }

async function persist() {
  const sec = current.value
  if (!sec || !dirty.value) return
  saving.value = true
  formError.value = ''
  fieldErrors.value = {}
  conflict.value = false
  try {
    const res = (await unwrap(api.PATCH('/system/settings/{section}', { params: { path: { section: sec.id } }, body: { version: version.value, changes: changes.value } }))) as Values
    original.value = JSON.parse(JSON.stringify(res))
    draft.value = JSON.parse(JSON.stringify(res))
    version.value = Number(res.version ?? version.value + 1)
    push(t('settings.saved', { section: tx(sec.titleKey, sec.id) }))
    if (sec.id === 'general') void fetchMe() // the navigation follows the single-owner mode
  } catch (e) {
    if (e instanceof ApiError && e.problem.code === 'settings.version_conflict') conflict.value = true
    else if (e instanceof ApiError && e.problem.code === 'settings.invalid' && typeof e.problem.params?.field === 'string') {
      const field = e.problem.params.field
      fieldErrors.value = { [field]: reasonText(e.problem.params.reason) || errorMessage(e) }
      formError.value = t('settings.invalid_summary')
    } else formError.value = errorMessage(e)
  } finally { saving.value = false }
}

function discard() { draft.value = JSON.parse(JSON.stringify(original.value)); fieldErrors.value = {}; formError.value = '' }
const reload = () => { if (current.value) void load(current.value.id) }

// Branding preview (general section)
const branding = computed(() => ({
  name: getPath(draft.value, 'branding.productName') as string | null,
  logo: getPath(draft.value, 'branding.logoUrl') as string | null,
  accent: getPath(draft.value, 'branding.accentColor') as string | null,
}))

// Test mail (mail section)
const mailTo = ref('')
watch(me, (m) => { if (m && !mailTo.value) mailTo.value = m.email }, { immediate: true })
const mailBusy = ref(false)
const mailResult = ref<{ ok: boolean; text: string } | null>(null)
async function testMail() {
  mailBusy.value = true
  mailResult.value = null
  try {
    await unwrap(api.POST('/system/settings/mail/test', { body: { to: mailTo.value } }))
    mailResult.value = { ok: true, text: t('settings.mail_test.sent', { to: mailTo.value }) }
  } catch (e) {
    const reason = e instanceof ApiError ? e.problem.params?.reason : undefined
    mailResult.value = { ok: false, text: typeof reason === 'string' && te(`settings.mail_test.reason.${reason}`) ? t(`settings.mail_test.reason.${reason}`) : errorMessage(e) }
  } finally { mailBusy.value = false }
}
</script>

<template>
  <PageHeader :title="t('settings.page_title')" :subtitle="t('settings.page_subtitle')">
    <Button to="/system/settings" :icon="LayoutGrid">{{ t('hub.all_settings') }}</Button>
    <Button v-if="can('billing.read') && !singleOwner" to="/billing" :icon="Receipt">{{ t('settings.billing_link') }}</Button>
  </PageHeader>
  <LoadState :loading="schema.loading.value" :error="schema.error.value" :ready="!!schema.data.value" :lines="6" @retry="schema.reload()">
    <div class="wrap">
      <nav class="side" :aria-label="t('settings.sections')">
        <button v-for="s in sections" :key="s.id" type="button" class="item" :aria-current="s.id === active ? 'page' : undefined" @click="active = s.id">
          <span class="nm">{{ tx(s.titleKey, s.id) }}</span>
          <Lock v-if="s.sensitive" :size="13" class="lock" :aria-label="t('settings.flag.reauth')" />
        </button>
      </nav>

      <div v-if="current" class="main stack">
        <Card :title="tx(current.titleKey, current.id)">
          <p class="muted lead">{{ tx(current.hintKey) }}</p>
          <HelpDisclosure v-if="tx(current.helpKey)" :text="tx(current.helpKey)" />
          <StepIntro class="gap" :what="t('settings.intro_what')" :next="needsReauth ? t('settings.intro_next_reauth') : t('settings.intro_next')" />
          <p v-if="!writable" class="muted small"><Lock :size="14" aria-hidden="true" /> {{ t('settings.read_only') }}</p>

          <LoadState :loading="loading" :error="loadError" :ready="!loading" :lines="6" @retry="reload">
            <form class="form" @submit.prevent="save">
              <SettingsBrandingPreview v-if="current.id === 'general'" :name="branding.name" :logo-url="branding.logo" :accent="branding.accent" />
              <template v-for="f in fields" :key="f.path">
                <SettingsFieldInput
                  v-if="visible(f)" :field="f" :model-value="getPath(draft, f.path)" :secret-set="secretSet(f.path)" :disabled="!writable" :error="fieldErrors[f.path]"
                  @update:model-value="setValue(f.path, $event)"
                />
              </template>

              <div v-if="conflict" class="conflict" role="alert">
                <span>{{ t('settings.conflict') }}</span>
                <Button size="s" :icon="RefreshCw" @click="reload">{{ t('settings.reload') }}</Button>
              </div>
              <p v-if="formError" class="err" role="alert">{{ formError }}</p>
              <div v-if="writable" class="row">
                <Button type="submit" variant="primary" :busy="saving" :disabled="!dirty">{{ t('settings.save') }}</Button>
                <Button variant="ghost" :disabled="!dirty || saving" @click="discard">{{ t('settings.discard') }}</Button>
                <span v-if="dirty" class="small muted">{{ t('settings.unsaved') }}</span>
              </div>
            </form>
          </LoadState>
        </Card>

        <Card v-if="current.id === 'mail' && can('settings.manage')" :title="t('settings.mail_test.title')">
          <form class="form" @submit.prevent="testMail">
            <p class="muted small">{{ t('settings.mail_test.intro') }}</p>
            <TextField v-model="mailTo" type="email" required :label="t('settings.mail_test.to')" :hint="t('settings.mail_test.to_hint')" :help="t('settings.mail_test.to_help')" :example="t('settings.mail_test.to_example')" />
            <p v-if="mailResult" :class="mailResult.ok ? 'ok' : 'err'" role="status">{{ mailResult.text }}</p>
            <div><Button type="submit" :icon="Mail" :busy="mailBusy" :disabled="dirty">{{ t('settings.mail_test.send') }}</Button> <span v-if="dirty" class="small muted">{{ t('settings.mail_test.save_first') }}</span></div>
          </form>
        </Card>

        <AiRuntimeCard
          v-if="current.id === 'ai' && can('ai.manage')"
          :enabled="!!getPath(draft, 'enabled')"
          :dirty="dirty"
        />
      </div>
    </div>
  </LoadState>
  <Dialog v-if="ownerPlan" :title="t(ownerTarget ? 'singleowner.confirm_on_title' : 'singleowner.confirm_off_title')" size="s" @close="ownerPlan = null">
    <p>{{ t(ownerTarget ? 'singleowner.confirm_on_text' : 'singleowner.confirm_off_text') }}</p>
    <ul v-if="ownerTarget" class="plain steps">
      <li v-for="k in ['hide', 'internal', 'projects', 'api']" :key="k">{{ t(`singleowner.step.${k}`) }}</li>
    </ul>
    <div v-if="ownerTarget && ownerPlan.blockers.length" class="conflict" role="alert" data-test="single-owner-blockers">
      <div>
        <strong>{{ t('singleowner.blocked', { count: ownerPlan.blockers.length }) }}</strong>
        <ul class="plain"><li v-for="b in ownerPlan.blockers" :key="b.customerId">{{ b.name }} ({{ t('singleowner.subscriptions', { count: b.subscriptions }) }})</li></ul>
      </div>
    </div>
    <template #footer>
      <Button variant="ghost" @click="ownerPlan = null">{{ t('common.cancel') }}</Button>
      <Button variant="primary" :busy="saving" :disabled="ownerTarget && ownerPlan.blockers.length > 0" data-test="single-owner-confirm" @click="confirmOwner">{{ t(ownerTarget ? 'singleowner.confirm_on' : 'singleowner.confirm_off') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.wrap { display: grid; gap: var(--sp-4); grid-template-columns: minmax(0, 1fr); align-items: start; }
.side { display: flex; gap: var(--sp-1); overflow-x: auto; padding-bottom: var(--sp-1); }
.item { display: inline-flex; align-items: center; gap: var(--sp-2); min-height: var(--touch); padding: 0 var(--sp-3); border: 1px solid transparent; border-radius: var(--radius); background: transparent; color: var(--text-2); font: inherit; font-weight: 600; cursor: pointer; white-space: nowrap; text-align: left; }
.item:hover { background: var(--surface-2); color: var(--text); }
.item[aria-current="page"] { background: var(--accent-soft); color: var(--accent); }
.lock { color: var(--text-3); }
.lead { margin-top: 0; }
.gap { margin: var(--sp-3) 0; }
.main { min-width: 0; max-width: 52rem; }
.conflict { display: flex; gap: var(--sp-3); align-items: center; justify-content: space-between; flex-wrap: wrap; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 9%, var(--surface)); }
.ok { color: var(--ok); font-weight: 600; margin: 0; }
@media (min-width: 900px) {
  .wrap { grid-template-columns: 15rem minmax(0, 1fr); }
  .side { flex-direction: column; overflow: visible; position: sticky; top: calc(var(--topbar-h) + var(--sp-4)); }
  .item { justify-content: space-between; }
}
</style>
