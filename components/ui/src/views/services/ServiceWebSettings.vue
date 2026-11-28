<script setup lang="ts">
import { computed, reactive, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Trash2, Lock } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import { CACHE_SECONDS, HEADER_PRESETS, errorPageOk, formatHeaders, parseHeaders, parseIpList } from './webSettings'
import type { Service, S } from '@/api/types'

/**
 * Web server settings of a service (Einstellungen › Webserver): redirects, error pages, access protection, headers and caching, upload size.
 * Changes are a plan first, then a job that routes the domains again at the edge - no restart. Passwords are write-only.
 */
const props = defineProps<{ service: Service }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const view = useLoad(() => unwrap(api.GET('/services/{serviceId}/web-settings', { params: { path: { serviceId: props.service.id } } })))
const writable = computed(() => can('service.manage'))
const isWebsite = computed(() => props.service.kind === 'website')

interface UserRow { name: string; password: string; existing: boolean }
const form = reactive({
  www: 'none', https: false, e404: '', e500: '', realm: '', users: [] as UserRow[], allow: '', deny: '', preset: 'none', custom: '', cache: '0', upload: '',
})

watch(view.data, (v) => {
  if (!v) return
  form.www = v.redirect.www
  form.https = v.redirect.https
  form.e404 = v.errorPages['404'] ?? ''
  form.e500 = v.errorPages['500'] ?? ''
  form.realm = v.access.realm
  form.users = v.access.users.map((u) => ({ name: u.name, password: '', existing: true }))
  form.allow = v.access.ipAllow.join('\n')
  form.deny = v.access.ipDeny.join('\n')
  form.preset = v.headers.preset
  form.custom = formatHeaders(v.headers.custom)
  form.cache = String(v.cacheStaticSeconds)
  form.upload = v.maxUploadMB == null ? '' : String(v.maxUploadMB)
}, { immediate: true })

const allow = computed(() => parseIpList(form.allow))
const deny = computed(() => parseIpList(form.deny))
const headers = computed(() => parseHeaders(form.custom))
const errors = computed(() => ({
  e404: errorPageOk(form.e404) ? '' : t('web.error_page_invalid'),
  e500: errorPageOk(form.e500) ? '' : t('web.error_page_invalid'),
  allow: allow.value.ok ? '' : t('web.ip_invalid', { value: allow.value.bad }),
  deny: deny.value.ok ? '' : t('web.ip_invalid', { value: deny.value.bad }),
  headers: headers.value.ok ? '' : t(`web.headers_err.${headers.value.problem}`, { line: headers.value.line }),
  upload: form.upload === '' || (/^\d+$/.test(form.upload) && Number(form.upload) >= 1 && Number(form.upload) <= 2048) ? '' : t('web.upload_invalid'),
  users: form.users.some((u) => !/^[A-Za-z0-9._-]{1,64}$/.test(u.name) || (!u.existing && u.password.length < 10) || (u.password !== '' && u.password.length < 10 || u.password.length > 128)) ? t('web.users_invalid') : '',
}))
const valid = computed(() => Object.values(errors.value).every((e) => e === ''))

/** The preset's headers plus the custom ones, as the edge will set them (live preview). */
const effective = computed(() => ({ ...(HEADER_PRESETS[form.preset] ?? {}), ...(headers.value.ok ? headers.value.headers : {}) }))

/** Only the groups that differ from what is saved. */
const payload = computed<S['WebSettingsInput']>(() => {
  const v = view.data.value
  const b: S['WebSettingsInput'] = {}
  if (!v) return b
  if (form.www !== v.redirect.www || form.https !== v.redirect.https) b.redirect = { www: form.www as 'none', https: form.https }
  if (form.e404 !== (v.errorPages['404'] ?? '') || form.e500 !== (v.errorPages['500'] ?? '')) b.errorPages = { '404': form.e404 || null, '500': form.e500 || null }
  const names = form.users.map((u) => u.name)
  const lists = [allow.value, deny.value]
  if (form.realm !== v.access.realm || names.join() !== v.access.users.map((u) => u.name).join() || form.users.some((u) => u.password !== '')
    || (lists[0].ok && lists[0].list.join() !== v.access.ipAllow.join()) || (lists[1].ok && lists[1].list.join() !== v.access.ipDeny.join())) {
    b.access = {
      realm: form.realm,
      users: form.users.map((u) => (u.password === '' ? { name: u.name } : { name: u.name, password: u.password })),
      ipAllow: allow.value.ok ? allow.value.list : [], ipDeny: deny.value.ok ? deny.value.list : [],
    }
  }
  if (form.preset !== v.headers.preset || JSON.stringify(headers.value.ok ? headers.value.headers : {}) !== JSON.stringify(v.headers.custom)) {
    b.headers = { preset: form.preset as 'none', custom: headers.value.ok ? headers.value.headers : {} }
  }
  if (Number(form.cache) !== v.cacheStaticSeconds) b.cacheStaticSeconds = Number(form.cache) as 0
  if ((form.upload === '' ? null : Number(form.upload)) !== v.maxUploadMB) b.maxUploadMB = form.upload === '' ? null : Number(form.upload)
  return b
})
const dirty = computed(() => Object.keys(payload.value).length > 0)

function addUser() { form.users.push({ name: '', password: '', existing: false }) }
function removeUser(i: number) { form.users.splice(i, 1) }

function save() {
  const body = payload.value
  confirmPlan({
    title: t('web.apply_title'),
    request: (confirm) => api.PUT('/services/{serviceId}/web-settings', { params: { path: { serviceId: props.service.id } }, body: { ...body, confirm } }),
    onDone: () => { push(t('web.applied')); view.reload(); emit('changed') },
  })
}

const presetOptions = ['none', 'security', 'security_hsts'].map((p) => ({ value: p, label: t(`web.preset.${p}`) }))
const cacheOptions = CACHE_SECONDS.map((s) => ({ value: String(s), label: t(`web.cache.${s}`) }))
const wwwOptions = ['none', 'to_apex', 'to_www'].map((o) => ({ value: o, label: t(`web.www.${o}`) }))
</script>

<template>
  <LoadState :loading="view.loading.value" :error="view.error.value" :ready="!!view.data.value" :lines="6" @retry="view.reload()">
    <form v-if="view.data.value" class="form" @submit.prevent="save">
      <p class="small muted">{{ t('web.intro') }}</p>

      <fieldset class="box">
        <legend>{{ t('web.redirects') }}</legend>
        <SelectField v-model="form.www" :disabled="!writable" :label="t('web.www_label')" :hint="t('web.www_hint')" :help="t('web.www_help')" :example="t('web.www_example')" :options="wwwOptions" />
        <Switch v-model="form.https" :disabled="!writable" :label="t('web.https_label')" :hint="t('web.https_hint')" :help="t('web.https_help')" :example="t('web.https_example')" />
      </fieldset>

      <fieldset class="box">
        <legend>{{ t('web.error_pages') }}</legend>
        <p v-if="!isWebsite" class="small muted"><Badge tone="info">{{ t('web.soon') }}</Badge> {{ t('web.error_pages_website_only') }}</p>
        <div class="form-row">
          <TextField v-model="form.e404" :disabled="!writable || !isWebsite" :label="t('web.e404_label')" :hint="t('web.error_page_hint')" :help="t('web.error_page_help')" :example="t('web.e404_example')" :error="errors.e404" mono />
          <TextField v-model="form.e500" :disabled="!writable || !isWebsite" :label="t('web.e500_label')" :hint="t('web.error_page_hint')" :help="t('web.error_page_help')" :example="t('web.e500_example')" :error="errors.e500" mono />
        </div>
      </fieldset>

      <fieldset class="box">
        <legend>{{ t('web.access') }}</legend>
        <p class="small muted"><Lock :size="12" aria-hidden="true" /> {{ t('web.password_note') }}</p>
        <TextField v-model="form.realm" :disabled="!writable" :label="t('web.realm_label')" :hint="t('web.realm_hint')" :help="t('web.realm_help')" :example="t('web.realm_example')" />
        <div v-for="(u, i) in form.users" :key="i" class="form-row user">
          <TextField v-model="u.name" :disabled="!writable || u.existing" :label="t('web.user_name')" :hint="t('web.user_name_hint')" :example="t('web.user_name_example')" mono />
          <TextField v-model="u.password" type="password" autocomplete="new-password" :disabled="!writable" :label="t('web.user_password')" :hint="u.existing ? t('web.user_password_keep') : t('web.user_password_hint')" :help="t('web.user_password_help')" :example="t('web.user_password_example')" />
          <Button v-if="writable" variant="ghost" :icon="Trash2" class="rm" @click="removeUser(i)">{{ t('common.remove') }}</Button>
        </div>
        <p v-if="errors.users" class="err" role="alert">{{ errors.users }}</p>
        <div><Button v-if="writable" :icon="Plus" @click="addUser">{{ t('web.user_add') }}</Button></div>

        <template v-if="view.data.value.ipRulesAvailable">
          <div class="form-row">
            <TextField v-model="form.allow" multiline mono :rows="3" :disabled="!writable" :label="t('web.ip_allow')" :hint="t('web.ip_allow_hint')" :help="t('web.ip_help')" :example="t('web.ip_example')" :error="errors.allow" />
            <TextField v-model="form.deny" multiline mono :rows="3" :disabled="!writable" :label="t('web.ip_deny')" :hint="t('web.ip_deny_hint')" :help="t('web.ip_help')" :example="t('web.ip_example')" :error="errors.deny" />
          </div>
        </template>
        <p v-else class="small muted"><Badge tone="info">{{ t('web.soon') }}</Badge> {{ t('web.ip_tunnel') }}</p>
      </fieldset>

      <fieldset class="box">
        <legend>{{ t('web.headers') }}</legend>
        <SelectField v-model="form.preset" :disabled="!writable" :label="t('web.preset_label')" :hint="t('web.preset_hint')" :help="t('web.preset_help')" :example="t('web.preset_example')" :options="presetOptions" />
        <TextField v-model="form.custom" multiline mono :rows="3" :disabled="!writable" :label="t('web.custom_label')" :hint="t('web.custom_hint')" :help="t('web.custom_help')" :example="t('web.custom_example')" :error="errors.headers" />
        <div v-if="Object.keys(effective).length" class="preview">
          <p class="small muted">{{ t('web.effective') }}</p>
          <pre class="mono small">{{ formatHeaders(effective) }}</pre>
        </div>
        <SelectField v-model="form.cache" :disabled="!writable" :label="t('web.cache_label')" :hint="t('web.cache_hint')" :help="t('web.cache_help')" :example="t('web.cache_example')" :options="cacheOptions" />
      </fieldset>

      <fieldset class="box">
        <legend>{{ t('web.uploads') }}</legend>
        <TextField v-model="form.upload" type="number" :min="1" :max="2048" :disabled="!writable" :label="t('web.upload_label')" :hint="t('web.upload_hint')" :help="t('web.upload_help')" :example="t('web.upload_example')" :error="errors.upload" />
        <p class="small muted">{{ t('web.upload_php_note') }}</p>
      </fieldset>

      <div v-if="writable"><Button type="submit" variant="primary" :disabled="!dirty || !valid">{{ t('php.review_changes') }}</Button></div>
    </form>
  </LoadState>
</template>

<style scoped>
.box { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-3); min-width: 0; }
.box legend { font-weight: 650; padding: 0 var(--sp-2); }
.user { align-items: flex-end; }
.rm { margin-bottom: 0.1rem; }
.err { color: var(--danger); margin: 0; }
.preview pre { margin: 0; padding: var(--sp-2) var(--sp-3); background: var(--surface-2, var(--border)); border-radius: var(--radius-m); overflow-x: auto; }
</style>
