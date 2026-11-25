<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { changedFields, isHostname } from '@/utils/mailadmin'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import type { NexusNode, S } from '@/api/types'

/** Anlegen (ohne `server`) oder Relay und Limits bearbeiten (mit `server`). */
const props = defineProps<{ server?: S['MailServer'] }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t } = useI18n()

const editing = !!props.server
const form = reactive({
  name: props.server?.name ?? '',
  type: (props.server?.type ?? 'local-cell') as S['MailServerType'],
  nodeId: props.server?.nodeId ?? '',
  hostname: props.server?.hostname ?? '',
  relayMode: (props.server?.relay.mode ?? 'direct') as 'direct' | 'smarthost',
  relayHost: props.server?.relay.host ?? '',
  relayTls: (props.server?.relay.port === 465 ? 'tls' : 'starttls') as 'starttls' | 'tls',
  relayUser: props.server?.relay.username ?? '',
  relayPassword: '',
  sendLimit: String(props.server?.sendLimitPerHour ?? 500),
  isDefault: props.server?.isDefault ?? false,
})
const nodes = ref<NexusNode[]>([])
const busy = ref(false)
const error = ref('')
const errors = reactive<Record<string, string>>({})

const needsNode = computed(() => form.type !== 'external-provider')
const typeOptions = computed(() => (['local-cell', 'remote-node', 'external-provider'] as const).map((v) => ({ value: v, label: t(`mailadmin.type.${v}`) })))
const nodeOptions = computed(() => nodes.value.map((n) => ({ value: n.id, label: n.name })))
const tlsOptions = computed(() => (['starttls', 'tls'] as const).map((v) => ({ value: v, label: t(`mailadmin.relay_section.tls_${v}`) })))
const modeOptions = computed(() => (['direct', 'smarthost'] as const).map((v) => ({ value: v, label: t(`mailadmin.relay.${v}`) })))

onMounted(async () => {
  try {
    const page = await unwrap(api.GET('/system/nodes', { params: { query: { perPage: 100 } as never } }))
    nodes.value = (page as { items: NexusNode[] }).items
  } catch { /* Auswahl bleibt leer; der Server meldet den Fehler beim Speichern */ }
})

function relayBody(): S['MailRelay'] {
  if (form.relayMode === 'direct') return { mode: 'direct', host: null, port: null, username: null }
  const r: S['MailRelay'] = { mode: 'smarthost', host: form.relayHost.trim(), port: form.relayTls === 'tls' ? 465 : 587, username: form.relayUser.trim() || null }
  if (form.relayPassword) r.password = form.relayPassword
  return r
}

function validate(): boolean {
  for (const k of Object.keys(errors)) delete errors[k]
  if (!editing && !form.name.trim()) errors.name = t('mailadmin.err.required')
  if (!isHostname(form.hostname)) errors.hostname = t('mailadmin.err.hostname')
  if (!editing && needsNode.value && !form.nodeId) errors.nodeId = t('mailadmin.err.required')
  if (form.relayMode === 'smarthost' && !form.relayHost.trim()) errors.relayHost = t('mailadmin.err.required')
  const limit = Number(form.sendLimit)
  if (!Number.isInteger(limit) || limit < 1) errors.sendLimit = t('mailadmin.err.number')
  return Object.keys(errors).length === 0
}

async function submit() {
  if (!validate()) return
  busy.value = true
  error.value = ''
  try {
    if (props.server) {
      const orig = { name: props.server.name, hostname: props.server.hostname, relay: { mode: props.server.relay.mode, host: props.server.relay.host ?? null, port: props.server.relay.port ?? null, username: props.server.relay.username ?? null }, sendLimitPerHour: props.server.sendLimitPerHour ?? 500, isDefault: props.server.isDefault ?? false }
      const relay = relayBody()
      const draft = { name: form.name.trim(), hostname: form.hostname.trim(), relay: { ...relay, password: undefined }, sendLimitPerHour: Number(form.sendLimit), isDefault: form.isDefault }
      const diff = changedFields(orig, draft) as Record<string, unknown>
      if (relay.password) diff.relay = { ...relay }
      if (Object.keys(diff).length === 0) { emit('close'); return }
      await unwrap(api.PATCH('/mail/servers/{mailServerId}', { params: { path: { mailServerId: props.server.id } }, body: diff as never }))
    } else {
      await unwrap(api.POST('/mail/servers', { body: {
        name: form.name.trim(), type: form.type, nodeId: needsNode.value ? form.nodeId : null, hostname: form.hostname.trim(), relay: relayBody(),
        sendLimitPerHour: Number(form.sendLimit), managedMailboxes: needsNode.value, isDefault: form.isDefault,
      } }))
    }
    emit('saved')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="editing ? t('mailadmin.server.edit_title', { name: server?.name ?? '' }) : t('mailadmin.server.create_title')" :busy="busy" :error="error" novalidate @close="emit('close')" @submit="submit">
    <TextField v-model="form.name" :label="t('mailadmin.field.name')" :hint="t('mailadmin.field.name_hint')" :example="t('mailadmin.field.name_example')" :error="errors.name" required />
    <template v-if="!editing">
      <SelectField v-model="form.type" :label="t('mailadmin.field.type')" :hint="t('mailadmin.field.type_hint')" :example="t('mailadmin.field.type_example')" :options="typeOptions" />
      <SelectField v-if="needsNode" v-model="form.nodeId" :label="t('mailadmin.field.node')" :hint="t('mailadmin.field.node_hint')" :example="t('mailadmin.field.node_example')" :options="nodeOptions" :empty="t('mailadmin.field.node_empty')" :error="errors.nodeId" required />
    </template>
    <TextField v-model="form.hostname" :label="t('mailadmin.field.hostname')" :hint="t('mailadmin.field.hostname_hint')" :example="t('mailadmin.field.hostname_example')" :error="errors.hostname" required mono />
    <SelectField v-model="form.relayMode" :label="t('mailadmin.field.relay_mode')" :hint="t('mailadmin.field.relay_mode_hint')" :example="t('mailadmin.field.relay_mode_example')" :options="modeOptions" />
    <HelpDisclosure :text="t('mailadmin.relay_section.when')" />
    <template v-if="form.relayMode === 'smarthost'">
      <TextField v-model="form.relayHost" :label="t('mailadmin.field.relay_host')" :hint="t('mailadmin.field.relay_host_hint')" :example="t('mailadmin.field.relay_host_example')" :error="errors.relayHost" mono required />
      <SelectField v-model="form.relayTls" :label="t('mailadmin.field.relay_tls')" :hint="t('mailadmin.field.relay_tls_hint')" :example="t('mailadmin.field.relay_tls_example')" :options="tlsOptions" />
      <TextField v-model="form.relayUser" :label="t('mailadmin.field.relay_user')" :hint="t('mailadmin.field.relay_user_hint')" :example="t('mailadmin.field.relay_user_example')" autocomplete="off" />
      <TextField v-model="form.relayPassword" type="password" :label="t('mailadmin.field.relay_password')" :hint="server?.relay.passwordSet ? t('mailadmin.field.relay_password_set') : t('mailadmin.field.relay_password_hint')" :example="t('mailadmin.field.relay_password_example')" autocomplete="new-password" />
    </template>
    <TextField v-model="form.sendLimit" type="number" :min="1" :label="t('mailadmin.field.send_limit')" :hint="t('mailadmin.field.send_limit_hint')" :example="t('mailadmin.field.send_limit_example')" :error="errors.sendLimit" />
    <Switch v-model="form.isDefault" :label="t('mailadmin.field.is_default')" :hint="t('mailadmin.field.is_default_hint')" :example="t('mailadmin.field.is_default_example')" />
  </FormDialog>
</template>
