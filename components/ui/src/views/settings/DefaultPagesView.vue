<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RotateCcw, Upload, Trash2 } from 'lucide-vue-next'
import { api, unwrap, errorMessage, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import { PAGES, LANGS, renderPage, sanitizeLogo, type PageName, type PageLang } from '@/utils/defaultPages'
import { formatDate } from '@/utils/format'

const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const canEdit = computed(() => can('settings.manage'))

const { data: settings, error, loading, reload } = useLoad(() => unwrap(api.GET('/system/default-pages')))

const custom = ref(false)
const draft = reactive({ productName: 'OpenNexus', accent: '' as string, logoSvg: null as string | null })
const texts = reactive<Record<string, Record<string, string>>>({})
const page = ref<PageName>('empty-site')
const lang = ref<PageLang>('de')
const theme = ref<'auto' | 'light' | 'dark'>('auto')
const busy = ref(false)
const failure = ref('')
const logoError = ref('')
const confirmReset = ref(false)
const accentOk = computed(() => draft.accent === '' || /^#[0-9a-fA-F]{6}$/.test(draft.accent))

watch(settings, (s) => {
  if (!s) return
  custom.value = s.mode === 'custom'
  draft.productName = s.productName
  draft.accent = s.accentColor ?? ''
  draft.logoSvg = s.logoSvg
  for (const k of Object.keys(texts)) delete texts[k]
  for (const [p, byLang] of Object.entries(s.texts ?? {})) texts[p] = { ...byLang }
}, { immediate: true })

const text = computed({
  get: () => texts[page.value]?.[lang.value] ?? '',
  set: (v: string) => { (texts[page.value] ??= {})[lang.value] = v },
})

// Live preview: the unfilled template is fetched once per page and language and filled in the browser with the draft values.
const templates = reactive<Record<string, string>>({})
const previewError = ref('')
async function loadTemplate() {
  const key = `${page.value}.${lang.value}`
  if (templates[key]) return
  try {
    templates[key] = await unwrap(api.GET('/system/default-pages/{name}/preview', {
      params: { path: { name: page.value }, query: query({ lang: lang.value, raw: true }) }, parseAs: 'text',
    })) as unknown as string
    previewError.value = ''
  } catch (e) { previewError.value = errorMessage(e) }
}
watch([page, lang, settings], loadTemplate, { immediate: true })

const srcdoc = computed(() => {
  const tpl = templates[`${page.value}.${lang.value}`]
  if (!tpl) return ''
  const on = custom.value
  return renderPage(tpl, {
    productName: on ? draft.productName : 'OpenNexus', accent: on && accentOk.value && draft.accent ? draft.accent : null,
    logoSvg: on ? draft.logoSvg : null, customText: on ? text.value : '',
  }, theme.value)
})

async function onLogo(e: Event) {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  logoError.value = ''
  if (!file) return
  if (file.size > 32768) { logoError.value = t('defaultpages.logo_error'); return }
  const clean = sanitizeLogo(await file.text())
  if (!clean) { logoError.value = t('defaultpages.logo_error'); return }
  draft.logoSvg = clean
}

async function save(reset = false) {
  if (!settings.value) return
  busy.value = true
  failure.value = ''
  try {
    const body = reset
      ? { version: settings.value.version, reset: true }
      : { version: settings.value.version, reset: false, mode: custom.value ? 'custom' as const : 'opennexus' as const, productName: draft.productName, accentColor: draft.accent || null, logoSvg: draft.logoSvg, texts: { ...texts } }
    settings.value = await unwrap(api.PUT('/system/default-pages', { body }))
    push(t(reset ? 'defaultpages.reset_done' : 'defaultpages.saved'))
  } catch (e) { failure.value = errorMessage(e) } finally { busy.value = false; confirmReset.value = false }
}

// Shown as an image (never as markup in the panel); the logo has no xmlns, so it gets one for the data address only.
const logoSrc = computed(() => `data:image/svg+xml;charset=utf-8,${encodeURIComponent((draft.logoSvg ?? '').replace('<svg', '<svg xmlns="http://www.w3.org/2000/svg"'))}`)
const pageOptions =computed(() => PAGES.map((p) => ({ value: p, label: t(`defaultpages.page.${p}`) })))
const langOptions = LANGS.map((l) => ({ value: l, label: l.toUpperCase() }))
const themeOptions = computed(() => (['auto', 'light', 'dark'] as const).map((x) => ({ value: x, label: t(`defaultpages.theme.${x}`) })))
</script>

<template>
  <PageHeader :title="t('defaultpages.title')" :subtitle="t('defaultpages.intro')" />
  <LoadState :loading="loading" :error="error" :ready="!!settings" :lines="8" @retry="reload">
    <div v-if="settings" class="grid">
      <form class="stack" @submit.prevent="save(false)">
        <Card :title="t('defaultpages.brand')">
          <div class="form">
            <Switch v-model="custom" :label="t('defaultpages.custom')" :hint="t('defaultpages.custom_hint')" :disabled="!canEdit" />
            <TextField v-model="draft.productName" :label="t('defaultpages.product_name')" :hint="t('defaultpages.product_name_hint')" :help="t('defaultpages.product_name_help')" :example="t('defaultpages.product_name_example')" :disabled="!custom || !canEdit" :max="60" required />
            <div class="accent">
              <TextField v-model="draft.accent" :label="t('defaultpages.accent')" :hint="t('defaultpages.accent_hint')" :help="t('defaultpages.accent_help')" :example="t('defaultpages.accent_example')" :error="accentOk ? undefined : t('defaultpages.accent_error')" :disabled="!custom || !canEdit" mono />
              <input type="color" class="swatch" :value="accentOk && draft.accent ? draft.accent : '#2459d1'" :disabled="!custom || !canEdit" :aria-label="t('defaultpages.accent_pick')" @input="draft.accent = ($event.target as HTMLInputElement).value" />
            </div>
            <div class="logo">
              <span class="label">{{ t('defaultpages.logo') }}</span>
              <p class="muted small">{{ t('defaultpages.logo_hint') }}</p>
              <div class="row">
                <img v-if="draft.logoSvg" class="logo-prev" alt="" :src="logoSrc" />
                <label class="btn-file" :class="{ off: !custom || !canEdit }">
                  <Upload :size="16" aria-hidden="true" /> {{ t('defaultpages.logo_upload') }}
                  <input type="file" accept=".svg,image/svg+xml" :disabled="!custom || !canEdit" @change="onLogo" />
                </label>
                <Button v-if="draft.logoSvg" variant="ghost" type="button" :disabled="!custom || !canEdit" @click="draft.logoSvg = null"><Trash2 :size="16" aria-hidden="true" /> {{ t('defaultpages.logo_remove') }}</Button>
              </div>
              <p class="muted small">{{ t('defaultpages.logo_help') }}</p>
              <p v-if="logoError" role="alert" class="err">{{ logoError }}</p>
            </div>
          </div>
        </Card>
        <Card :title="t('defaultpages.texts')">
          <div class="form">
            <p class="muted small">{{ t('defaultpages.texts_intro') }}</p>
            <TextField v-model="text" multiline :rows="3" :label="t('defaultpages.text_label', { page: t(`defaultpages.page.${page}`), lang: lang.toUpperCase() })" :hint="t('defaultpages.text_hint')" :help="t('defaultpages.text_help')" :example="t('defaultpages.text_example')" :disabled="!custom || !canEdit" :max="500" />
          </div>
        </Card>
        <p v-if="failure" role="alert" class="err">{{ failure }}</p>
        <p class="muted small">
          {{ settings.appliedAt ? t('defaultpages.applied', { at: formatDate(settings.appliedAt) }) : t('defaultpages.pending') }}
        </p>
        <div v-if="canEdit" class="row">
          <Button variant="primary" type="submit" :busy="busy" :disabled="!accentOk">{{ t('defaultpages.save') }}</Button>
          <Button variant="ghost" type="button" :disabled="busy" @click="confirmReset = true"><RotateCcw :size="16" aria-hidden="true" /> {{ t('defaultpages.reset') }}</Button>
        </div>
      </form>

      <Card :title="t('defaultpages.preview')" class="prev">
        <div class="form-row">
          <SelectField v-model="page" :label="t('defaultpages.preview_page')" :hint="t('defaultpages.preview_page_hint')" :options="pageOptions" />
          <SelectField v-model="lang" :label="t('defaultpages.preview_lang')" :hint="t('defaultpages.preview_lang_hint')" :options="langOptions" />
          <SelectField v-model="theme" :label="t('defaultpages.preview_theme')" :hint="t('defaultpages.preview_theme_hint')" :options="themeOptions" />
        </div>
        <p v-if="previewError" role="alert" class="err">{{ previewError }}</p>
        <iframe class="frame" sandbox="" :srcdoc="srcdoc" :title="t('defaultpages.preview_title')" referrerpolicy="no-referrer" />
        <p class="muted small">{{ t('defaultpages.preview_note') }}</p>
      </Card>
    </div>
  </LoadState>
  <ConfirmDialog v-if="confirmReset" :title="t('defaultpages.reset')" :text="t('defaultpages.reset_confirm')" :confirm-label="t('defaultpages.reset')" :action="() => save(true)" @close="confirmReset = false" />
</template>

<style scoped>
.grid { display: grid; grid-template-columns: minmax(0, 28rem) minmax(0, 1fr); gap: var(--sp-5); align-items: start; }
@media (max-width: 64rem) { .grid { grid-template-columns: minmax(0, 1fr); } }
.accent { display: flex; gap: var(--sp-3); align-items: flex-start; }
.accent > :first-child { flex: 1; }
.swatch { margin-top: 1.75rem; flex: none; width: var(--control-h); height: var(--control-h); padding: 2px; border: 1px solid var(--border-strong); border-radius: var(--radius-s); background: var(--surface); }
.label { font-weight: 600; font-size: var(--fs); }
.row { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.logo-prev { width: 2.5rem; height: 2.5rem; object-fit: contain; }
.btn-file { display: inline-flex; align-items: center; gap: var(--sp-2); min-height: var(--touch); padding: 0 var(--sp-4); border: 1px solid var(--border-strong); border-radius: var(--radius); cursor: pointer; position: relative; }
.btn-file.off { opacity: 0.5; cursor: not-allowed; }
.btn-file input { position: absolute; inset: 0; opacity: 0; cursor: inherit; }
.btn-file:focus-within { outline: 2px solid var(--focus); outline-offset: 2px; }
.frame { width: 100%; height: 34rem; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); }
.prev { position: sticky; top: var(--sp-4); }
</style>
