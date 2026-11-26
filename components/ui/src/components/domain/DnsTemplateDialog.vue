<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { emptyRule, placeholder, ruleFromApi, ruleToApi, scopesFor, TEMPLATE_KINDS, TEMPLATE_SCOPES, validateRule, VARIABLES, type RuleForm } from '@/utils/dnsmanage'
import { ALL_TYPES } from '@/utils/dns'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/**
 * Create or change a DNS template (operators). Each rule has a type, a name relative to the target host, a content with variables and a scope.
 * A change creates a new version; zones follow only after a preview and apply. MX, TXT, CAA, NS and SRV never apply to all subdomains (server rule).
 * The built-in templates cannot be changed: "Kopieren" makes an editable copy.
 */
const props = defineProps<{ template?: S['DnsTemplate'] }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t } = useI18n()
const { push } = useToasts()

const form = reactive({
  name: props.template?.name ?? '', description: props.template?.description ?? '', kind: (props.template?.kind ?? 'custom') as S['DnsTemplateKind'], scope: (props.template?.scope ?? 'global') as S['DnsTemplateScope'],
  customerId: props.template?.customerId ?? '', planId: props.template?.planId ?? '', isDefault: props.template?.isDefault ?? false,
})
const rules = ref<RuleForm[]>(props.template ? props.template.records.map(ruleFromApi) : [{ ...emptyRule(), content: placeholder('SERVER_IPV4') }])
const customers = ref<{ value: string; label: string }[]>([])
const plans = ref<{ value: string; label: string }[]>([])
const touched = ref(false)
const busy = ref(false)
const failure = ref('')
const editing = computed(() => !!props.template)

onMounted(async () => {
  try {
    const [c, p] = await Promise.all([unwrap(api.GET('/customers', { params: { query: { perPage: 100 } as never } })), unwrap(api.GET('/plans', { params: { query: { perPage: 100 } as never } }))])
    customers.value = c.items.map((x) => ({ value: x.id, label: x.name }))
    plans.value = p.items.map((x) => ({ value: x.id, label: x.name }))
  } catch { /* the lists are optional: global templates need neither */ }
})

const errors = computed(() => rules.value.map(validateRule))
const nameError = computed(() => (form.name.trim() ? undefined : t('dnsx.tpl.err.name')))
const valid = computed(() => !nameError.value && errors.value.every((e) => Object.keys(e).length === 0) && (form.scope !== 'customer' || !!form.customerId) && (form.scope !== 'plan' || !!form.planId))
const typeOptions = ALL_TYPES.map((v) => ({ value: v, label: v }))
const show = (i: number, k: keyof ReturnType<typeof validateRule>) => (touched.value && errors.value[i][k] ? t(`dnsx.rule.err.${errors.value[i][k]}`) : undefined)
const scopeOptions = (r: RuleForm) => scopesFor(r.type).map((v) => ({ value: v, label: t(`dns.template.rule_scope.${v}`) }))
const hostsNeeded = (r: RuleForm) => r.scope === 'selected_subdomains' || r.scope === 'specific_hostname'

function addRule() { rules.value.push(emptyRule()) }
function removeRule(i: number) { rules.value.splice(i, 1) }
function typeChanged(r: RuleForm) { if (!scopesFor(r.type).includes(r.scope)) r.scope = 'apex' }
function insert(r: RuleForm, v: string) { r.content = `${r.content}${placeholder(v)}` }

async function submit() {
  touched.value = true
  if (!valid.value) return
  busy.value = true; failure.value = ''
  try {
    const records = rules.value.map(ruleToApi)
    if (props.template) {
      await unwrap(api.PATCH('/dns/templates/{templateId}', { params: { path: { templateId: props.template.id } }, body: { name: form.name.trim(), description: form.description.trim() || null, isDefault: form.isDefault, records } }))
    } else {
      await unwrap(api.POST('/dns/templates', { body: {
        name: form.name.trim(), description: form.description.trim() || null, kind: form.kind, scope: form.scope, isDefault: form.isDefault, records,
        ...(form.scope === 'customer' ? { customerId: form.customerId } : {}), ...(form.scope === 'plan' ? { planId: form.planId } : {}),
      } }))
    }
    push(t(editing.value ? 'dnsx.tpl.saved' : 'dnsx.tpl.created'))
    emit('saved'); emit('close')
  } catch (e) { failure.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog novalidate size="l" :title="editing ? t('dnsx.tpl.edit_title') : t('dnsx.tpl.add_title')" :submit-label="editing ? t('common.save') : t('dnsx.tpl.add')" :busy="busy" :error="failure" @close="emit('close')" @submit="submit">
    <StepIntro :what="t('dnsx.tpl.what')" :next="t('dnsx.tpl.next')" />
    <TextField v-model="form.name" required :label="t('form.dnsTemplate.name.label')" :error="touched ? nameError : undefined" :hint="t('form.dnsTemplate.name.hint')" :help="t('form.dnsTemplate.name.help')" :example="t('form.dnsTemplate.name.example')" />
    <TextField v-model="form.description" :label="t('form.dnsTemplate.description.label')" :hint="t('form.dnsTemplate.description.hint')" :help="t('form.dnsTemplate.description.help')" :example="t('form.dnsTemplate.description.example')" />
    <div class="form-row">
      <SelectField v-model="form.kind" :disabled="editing" :label="t('form.dnsTemplate.kind.label')" :options="TEMPLATE_KINDS.map((v) => ({ value: v, label: t(`dns.template.kind.${v}`) }))" :hint="t('form.dnsTemplate.kind.hint')" :help="t('form.dnsTemplate.kind.help')" :example="t('dns.template.kind.wordpress')" />
      <SelectField v-model="form.scope" :disabled="editing" :label="t('form.dnsTemplate.scope.label')" :options="TEMPLATE_SCOPES.map((v) => ({ value: v, label: t(`dns.template.scope.${v}`) }))" :hint="t('form.dnsTemplate.scope.hint')" :help="t('form.dnsTemplate.scope.help')" :example="t('dns.template.scope.global')" />
    </div>
    <SelectField v-if="form.scope === 'customer'" v-model="form.customerId" :disabled="editing" required :empty="t('common.choose')" :label="t('form.dnsTemplate.customerId.label')" :options="customers" :hint="t('form.dnsTemplate.customerId.hint')" :help="t('form.dnsTemplate.customerId.help')" :example="t('form.dnsTemplate.customerId.example')" />
    <SelectField v-if="form.scope === 'plan'" v-model="form.planId" :disabled="editing" required :empty="t('common.choose')" :label="t('form.dnsTemplate.planId.label')" :options="plans" :hint="t('form.dnsTemplate.planId.hint')" :help="t('form.dnsTemplate.planId.help')" :example="t('form.dnsTemplate.planId.example')" />
    <Switch v-if="form.scope === 'global'" v-model="form.isDefault" :label="t('form.dnsTemplate.isDefault.label')" :hint="t('form.dnsTemplate.isDefault.hint')" :help="t('form.dnsTemplate.isDefault.help')" :example="t('form.dnsTemplate.isDefault.example')" />

    <h3>{{ t('dnsx.tpl.rules') }}</h3>
    <p class="muted">{{ t('dnsx.tpl.vars_intro') }}</p>
    <fieldset v-for="(r, i) in rules" :key="i" class="rule">
      <legend><Badge>{{ r.type }}</Badge> {{ t('dnsx.tpl.rule_n', { n: i + 1 }) }}</legend>
      <div class="form-row">
        <SelectField v-model="r.type" :label="t('form.dnsTemplateRule.type.label')" :options="typeOptions" :hint="t('form.dnsTemplateRule.type.hint')" :help="t('form.dnsTemplateRule.type.help')" :example="t('dnsx.rule.example.type')" @update:model-value="typeChanged(r)" />
        <TextField v-model="r.name" mono required :label="t('form.dnsTemplateRule.name.label')" :error="show(i, 'name')" :hint="t('form.dnsTemplateRule.name.hint')" :help="t('form.dnsTemplateRule.name.help', { apex: '@' })" example="www" />
      </div>
      <TextField v-model="r.content" mono required :label="t('form.dnsTemplateRule.content.label')" :error="show(i, 'content')" :hint="t('form.dnsTemplateRule.content.hint')" :help="t('form.dnsTemplateRule.content.help')" :example="placeholder('SERVER_IPV4')" />
      <div class="vars" role="group" :aria-label="t('dnsx.tpl.insert_variable')">
        <Button v-for="v in VARIABLES" :key="v" size="s" variant="ghost" type="button" :title="t(`dns.template.variable.${v}`)" @click="insert(r, v)">{{ placeholder(v) }}</Button>
      </div>
      <div class="form-row">
        <SelectField v-model="r.scope" :label="t('form.dnsTemplateRule.scope.label')" :error="show(i, 'scope')" :options="scopeOptions(r)" :hint="t(`dns.template.rule_scope.${r.scope}.simple`)" :help="t('form.dnsTemplateRule.scope.help')" :example="t('dns.template.rule_scope.apex')" />
        <TextField v-if="hostsNeeded(r)" v-model="r.hosts" mono required :label="t('form.dnsTemplateRule.hosts.label')" :error="show(i, 'hosts')" :hint="t('form.dnsTemplateRule.hosts.hint')" :help="t('form.dnsTemplateRule.hosts.help')" example="shop, blog" />
      </div>
      <div v-if="r.type === 'MX' || r.type === 'SRV'" class="form-row">
        <TextField v-model="r.priority" type="number" :min="0" :max="65535" required :label="t('dns.field.priority')" :error="show(i, 'priority')" :hint="t('dns.field.priority_hint')" :help="t('dns.field.priority_help')" example="10" />
        <template v-if="r.type === 'SRV'">
          <TextField v-model="r.weight" type="number" :min="0" :max="65535" required :label="t('dns.field.weight')" :error="show(i, 'weight')" :hint="t('dns.field.weight_hint')" :help="t('dns.field.weight_help')" example="5" />
          <TextField v-model="r.port" type="number" :min="1" :max="65535" required :label="t('dns.field.port')" :error="show(i, 'port')" :hint="t('dns.field.port_hint')" :help="t('dns.field.port_help')" example="5060" />
        </template>
      </div>
      <div class="form-row">
        <TextField v-model="r.ttl" type="number" :min="30" :max="86400" :label="t('dns.field.ttl')" :error="show(i, 'ttl')" :hint="t('dns.field.ttl_hint')" :help="t('dns.field.ttl_help')" example="3600" />
        <TextField v-model="r.comment" :label="t('dns.field.comment')" :hint="t('dns.field.comment_hint')" :example="t('dns.field.comment_example')" />
      </div>
      <Switch v-if="['A', 'AAAA', 'CNAME'].includes(r.type)" v-model="r.proxied" :label="t('dns.field.proxied')" :hint="t('dns.field.proxied_hint')" />
      <Button variant="ghost" size="s" type="button" :icon="Trash2" @click="removeRule(i)">{{ t('dnsx.tpl.remove_rule') }}</Button>
    </fieldset>
    <Button type="button" :icon="Plus" @click="addRule">{{ t('dnsx.tpl.add_rule') }}</Button>
  </FormDialog>
</template>

<style scoped>
h3 { margin: var(--sp-3) 0 0; font-size: var(--fs-m); }
.rule { display: grid; gap: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); margin: 0; }
.rule legend { padding: 0 var(--sp-2); font-weight: 650; display: flex; gap: var(--sp-2); align-items: center; }
.vars { display: flex; flex-wrap: wrap; gap: var(--sp-1); }
</style>
