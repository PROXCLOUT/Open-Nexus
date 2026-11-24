<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'

/** The fields of the authentication toward the external system. Secrets are only named here (`secretRef`); their values are set write-only on the connection tab. */
const auth = defineModel<Record<string, unknown>>({ required: true })
defineProps<{ disabled?: boolean }>()
const { t } = useI18n()
const TYPES = ['none', 'api_key', 'bearer', 'basic', 'oauth2_client_credentials', 'hmac']
const PARTS = ['method', 'path', 'query', 'timestamp', 'body']

const str = (k: string) => (typeof auth.value[k] === 'string' ? (auth.value[k] as string) : '')
const set = (k: string, v: unknown) => { auth.value = { ...auth.value, [k]: v } }
function setType(type: string) {
  const base: Record<string, unknown> = { type }
  if (type === 'api_key') Object.assign(base, { in: 'header', name: 'X-API-Key', secretRef: 'api_key' })
  if (type === 'bearer') Object.assign(base, { secretRef: 'api_token' })
  if (type === 'basic') Object.assign(base, { username: '', secretRef: 'password' })
  if (type === 'oauth2_client_credentials') Object.assign(base, { tokenUrl: '', clientId: '', secretRef: 'client_secret', scopes: [] })
  if (type === 'hmac') Object.assign(base, { algorithm: 'hmac-sha256', header: 'X-Signature', signedParts: ['method', 'path', 'timestamp', 'body'], signatureFormat: 'hex', secretRef: 'signing_key' })
  auth.value = base
}
const parts = () => (Array.isArray(auth.value.signedParts) ? (auth.value.signedParts as string[]) : [])
const togglePart = (p: string) => set('signedParts', parts().includes(p) ? parts().filter((x) => x !== p) : PARTS.filter((x) => x === p || parts().includes(x)))
</script>

<template>
  <div class="stack">
    <SelectField :model-value="str('type') || 'none'" :label="t('integrations.auth.type')" :hint="t('integrations.auth.type_hint')" :help="t('integrations.auth.type_help')" :disabled="disabled" :options="TYPES.map((x) => ({ value: x, label: t(`integrations.auth.type.${x}`) }))" @update:model-value="setType" />
    <template v-if="str('type') === 'api_key'">
      <div class="form-row">
        <SelectField :model-value="str('in')" :label="t('integrations.auth.in')" :hint="t('integrations.auth.in_hint')" :disabled="disabled" :options="['header', 'query'].map((x) => ({ value: x, label: t(`integrations.auth.in.${x}`) }))" @update:model-value="set('in', $event)" />
        <TextField :model-value="str('name')" :label="t('integrations.auth.name')" :hint="t('integrations.auth.name_hint')" :example="t('integrations.auth.name_example')" mono required :disabled="disabled" @update:model-value="set('name', $event)" />
      </div>
    </template>
    <TextField v-if="str('type') === 'basic'" :model-value="str('username')" :label="t('integrations.auth.username')" :hint="t('integrations.auth.username_hint')" required :disabled="disabled" @update:model-value="set('username', $event)" />
    <template v-if="str('type') === 'oauth2_client_credentials'">
      <TextField :model-value="str('tokenUrl')" :label="t('integrations.auth.token_url')" :hint="t('integrations.auth.token_url_hint')" :help="t('integrations.auth.token_url_help')" :example="t('integrations.auth.token_url_example')" mono required :disabled="disabled" @update:model-value="set('tokenUrl', $event)" />
      <div class="form-row">
        <TextField :model-value="str('clientId')" :label="t('integrations.auth.client_id')" :hint="t('integrations.auth.client_id_hint')" mono required :disabled="disabled" @update:model-value="set('clientId', $event)" />
        <TextField :model-value="Array.isArray(auth.scopes) ? (auth.scopes as string[]).join(' ') : ''" :label="t('integrations.auth.scopes')" :hint="t('integrations.auth.scopes_hint')" :example="t('integrations.auth.scopes_example')" mono :disabled="disabled" @update:model-value="set('scopes', $event.split(/\s+/).filter(Boolean))" />
      </div>
    </template>
    <template v-if="str('type') === 'hmac'">
      <div class="form-row">
        <SelectField :model-value="str('algorithm')" :label="t('integrations.auth.algorithm')" :hint="t('integrations.auth.algorithm_hint')" :disabled="disabled" :options="['hmac-sha256', 'hmac-sha512'].map((x) => ({ value: x, label: x }))" @update:model-value="set('algorithm', $event)" />
        <TextField :model-value="str('header')" :label="t('integrations.auth.header')" :hint="t('integrations.auth.header_hint')" :example="t('integrations.auth.header_example')" mono required :disabled="disabled" @update:model-value="set('header', $event)" />
        <SelectField :model-value="str('signatureFormat')" :label="t('integrations.auth.format')" :hint="t('integrations.auth.format_hint')" :disabled="disabled" :options="['hex', 'prefixed_hex', 'base64'].map((x) => ({ value: x, label: t(`integrations.format.${x}`) }))" @update:model-value="set('signatureFormat', $event)" />
      </div>
      <fieldset class="parts">
        <legend>{{ t('integrations.auth.parts') }}</legend>
        <label v-for="p in PARTS" :key="p" class="part"><input type="checkbox" :checked="parts().includes(p)" :disabled="disabled" @change="togglePart(p)" /> {{ t(`integrations.auth.part.${p}`) }}</label>
        <p class="small muted">{{ t('integrations.auth.parts_hint') }}</p>
      </fieldset>
    </template>
    <TextField v-if="str('type') !== 'none'" :model-value="str('secretRef')" :label="t('integrations.auth.secret_ref')" :hint="t('integrations.auth.secret_ref_hint')" :help="t('integrations.auth.secret_ref_help')" :example="t('integrations.auth.secret_ref_example')" mono required :disabled="disabled" @update:model-value="set('secretRef', $event)" />
  </div>
</template>

<style scoped>
.parts { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-2); }
.parts legend { font-weight: 600; padding-inline: var(--sp-1); }
.part { display: flex; gap: var(--sp-2); align-items: center; }
</style>
