<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { ADVANCED_TYPES, COMMON_TYPES, emptyForm, fromRecord, toInput, toUpdate, validateRecord, type DnsType } from '@/utils/dns'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import { useAuth } from '@/composables/useAuth'
import type { S } from '@/api/types'

/**
 * Add (no `record`) or change a DNS record. The form follows the type: IP for A/AAAA, host name for CNAME/MX/NS,
 * priority for MX, quote-free text for TXT, service/weight/port for SRV, tag + value for CAA.
 * Every field says in plain words what it is (hint), why (help) and gives an example. Editing a protected record
 * needs an explicit tick (`acknowledgeProtected`).
 */
const props = defineProps<{ zoneId: string; zoneDomain?: string; record?: S['DnsRecord']; simple?: boolean; cloudflare?: boolean }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t, te } = useI18n()
const { push } = useToasts()
const { isOperator } = useAuth()
const locked = ref(props.record?.isLocked ?? false)
const syncEnabled = ref(props.record?.syncEnabled ?? true)
/** "@" is passed in as {apex}: message files must not contain it (vue-i18n syntax) */
const P = { apex: '@' }

const form = reactive(props.record ? fromRecord(props.record, props.zoneDomain) : emptyForm('A'))
const acknowledged = ref(false)
const showAdvanced = ref(!props.simple || (!!props.record && ADVANCED_TYPES.includes(props.record.type)))
const touched = ref(false)
const busy = ref(false)
const failure = ref('')

const editing = computed(() => !!props.record)
const errors = computed(() => validateRecord(form))
const shown = (k: keyof typeof errors.value) => (touched.value && errors.value[k] ? t(`dns.err.${errors.value[k]}`, P) : undefined)
const typeOptions = computed(() => [...COMMON_TYPES, ...(showAdvanced.value ? ADVANCED_TYPES : [])].map((v) => ({ value: v, label: label(v) })))
const protectedEdit = computed(() => !!props.record?.protected)

function label(type: DnsType) { return props.simple && te(`dns.type.${type}.simple`) ? t(`dns.type.${type}.simple`) : t(`dns.type.${type}`) }
function hint(key: string) { return props.simple && te(`${key}.simple`) ? t(`${key}.simple`, P) : t(key, P) }

async function submit() {
  touched.value = true
  if (Object.keys(errors.value).length || (protectedEdit.value && !acknowledged.value)) return
  busy.value = true
  failure.value = ''
  try {
    if (props.record) {
      await unwrap(api.PATCH('/dns/zones/{zoneId}/records/{recordId}', { params: { path: { zoneId: props.zoneId, recordId: props.record.id } }, body: { ...toUpdate(form, acknowledged.value), syncEnabled: syncEnabled.value, ...(isOperator.value ? { isLocked: locked.value } : {}) } }))
    } else {
      await unwrap(api.POST('/dns/zones/{zoneId}/records', { params: { path: { zoneId: props.zoneId } }, body: toInput(form) }))
    }
    push(t(editing.value ? 'dns.saved' : 'dns.added'))
    emit('saved')
    emit('close')
  } catch (e) { failure.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog novalidate :title="editing ? t('dns.edit_title') : t('dns.add_title')" :submit-label="editing ? t('common.save') : t('dns.add')" :busy="busy" :error="failure" @close="emit('close')" @submit="submit">
    <StepIntro :what="simple ? t('dns.form.what.simple') : t('dns.form.what')" :next="t('dns.form.next')" />
    <p v-if="protectedEdit" class="prot" role="note">{{ hint(`dns.protected.${record?.protectedReason ?? 'system'}`) }}</p>

    <SelectField
      v-model="form.type" :label="t('dns.field.type')" :options="typeOptions" :disabled="editing" required
      :hint="hint(`dns.type_hint.${form.type}`)" :help="t(`dns.type_help.${form.type}`, P)"
    />
    <Switch v-if="!editing && simple" v-model="showAdvanced" :label="t('dns.advanced')" />

    <TextField
      v-model="form.name" mono required :label="t('dns.field.name')" :disabled="editing" :error="shown('name')"
      :hint="hint(form.type === 'SRV' ? 'dns.field.name_hint_srv' : 'dns.field.name_hint')" :help="t('dns.field.name_help')" :example="form.type === 'SRV' ? '_sip._tcp' : form.type === 'MX' || form.type === 'TXT' ? '@' : 'www'"
    />

    <template v-if="form.type === 'CAA'">
      <SelectField
        v-model="form.caaTag" :label="t('dns.field.caa_tag')" :options="['issue', 'issuewild', 'iodef'].map((v) => ({ value: v, label: t(`dns.caa.${v}`) }))"
        :hint="t('dns.field.caa_tag_hint')" :help="t('dns.field.caa_tag_help')" :example="t('dns.caa.issue')"
      />
      <TextField
        v-model="form.caaValue" mono required :label="t('dns.field.caa_value')" :error="shown('caaValue')" :hint="t('dns.field.caa_value_hint')"
        :help="t('dns.field.caa_value_help', P)" :example="form.caaTag === 'iodef' ? 'mailto:sicherheit@example.com' : 'letsencrypt.org'"
      />
    </template>
    <TextField
      v-else v-model="form.value" mono required :multiline="form.type === 'TXT'" :rows="3" :label="t(`dns.value_label.${form.type}`)" :error="shown('value')"
      :hint="hint(`dns.value_hint.${form.type}`)" :help="t(`dns.value_help.${form.type}`, P)" :example="t(`dns.value_example.${form.type}`)"
    />

    <div v-if="form.type === 'MX' || form.type === 'SRV'" class="form-row">
      <TextField
        v-model="form.priority" type="number" :min="0" :max="65535" required :label="t('dns.field.priority')" :error="shown('priority')"
        :hint="t('dns.field.priority_hint')" :help="t('dns.field.priority_help')" example="10"
      />
      <template v-if="form.type === 'SRV'">
        <TextField v-model="form.weight" type="number" :min="0" :max="65535" required :label="t('dns.field.weight')" :error="shown('weight')" :hint="t('dns.field.weight_hint')" :help="t('dns.field.weight_help')" example="5" />
        <TextField v-model="form.port" type="number" :min="1" :max="65535" required :label="t('dns.field.port')" :error="shown('port')" :hint="t('dns.field.port_hint')" :help="t('dns.field.port_help')" example="5060" />
      </template>
    </div>

    <TextField
      v-if="!simple" v-model="form.ttl" type="number" :min="30" :max="86400" :label="t('dns.field.ttl')" :error="shown('ttl')" :hint="t('dns.field.ttl_hint')"
      :help="t('dns.field.ttl_help')" example="3600"
    />
    <Switch v-if="cloudflare && ['A', 'AAAA', 'CNAME'].includes(form.type)" v-model="form.proxied" :label="t('dns.field.proxied')" :hint="t('dns.field.proxied_hint')" />
    <TextField v-if="!simple" v-model="form.comment" :label="t('dns.field.comment')" :hint="t('dns.field.comment_hint')" :example="t('dns.field.comment_example')" />

    <template v-if="editing && !simple">
      <Switch v-if="isOperator" v-model="locked" :label="t('form.dnsRecord.isLocked.label')" :hint="t('form.dnsRecord.isLocked.hint')" :help="t('form.dnsRecord.isLocked.help')" :example="t('form.dnsRecord.isLocked.example')" />
      <Switch v-model="syncEnabled" :label="t('form.dnsRecord.syncEnabled.label')" :hint="t('form.dnsRecord.syncEnabled.hint')" :help="t('form.dnsRecord.syncEnabled.help')" :example="t('form.dnsRecord.syncEnabled.example')" />
    </template>

    <label v-if="protectedEdit" class="ack">
      <input v-model="acknowledged" type="checkbox" />
      <span>{{ t('dns.ack_edit') }}</span>
    </label>
  </FormDialog>
</template>

<style scoped>
.prot { margin: 0; padding: var(--sp-2) var(--sp-3); border-radius: var(--radius); border: 1px solid var(--warn); color: var(--text); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); }
.ack { display: flex; gap: var(--sp-2); align-items: flex-start; font-weight: 600; }
.ack input { margin-top: 0.25rem; }
</style>
