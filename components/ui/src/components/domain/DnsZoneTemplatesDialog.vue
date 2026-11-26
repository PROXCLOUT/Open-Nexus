<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Eye, Layers, Play, Plus, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { actionTone, changeCount, clip } from '@/utils/dnsmanage'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import DataTable from '@/components/ui/DataTable.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import Switch from '@/components/ui/Switch.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/**
 * Templates of one zone: which templates are assigned to the domain or to a subdomain, the preview of what a synchronization would do
 * (create, update, delete, skipped with the reason) and applying it. Nothing is created by assigning; manual, locked and excluded records
 * are never overwritten, and obsolete records only go with the explicit switch (ADR-0025).
 */
const props = defineProps<{ zoneId: string; zoneDomain: string; simple?: boolean }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const assignments = ref<S['DnsTemplateAssignment'][]>([])
const templates = ref<S['DnsTemplate'][]>([])
const preview = ref<S['DnsTemplatePreview'] | null>(null)
const removeObsolete = ref(false)
const form = reactive({ templateId: '', host: '', mode: 'inherit' as S['DnsTemplateAssignmentMode'] })
const error = ref('')
const busy = ref(false)
const loading = ref(true)

const templateOptions = computed(() => templates.value.map((x) => ({ value: x.id, label: `${x.name} (v${x.version})` })))
const modeOptions = computed(() => (['inherit', 'override'] as const).map((v) => ({ value: v, label: t(`dns.template.mode.${v}`) })))

async function load() {
  loading.value = true
  try {
    const [a, tpl] = await Promise.all([
      unwrap(api.GET('/dns/zones/{zoneId}/templates', { params: { path: { zoneId: props.zoneId } } })),
      unwrap(api.GET('/dns/templates', { params: { query: { perPage: 100 } as never } })),
    ])
    assignments.value = a.items
    templates.value = tpl.items
    form.templateId ||= tpl.items[0]?.id ?? ''
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
onMounted(load)

async function assign() {
  busy.value = true; error.value = ''
  try {
    const host = form.host.trim().toLowerCase()
    await unwrap(api.POST('/dns/zones/{zoneId}/templates', { params: { path: { zoneId: props.zoneId } }, body: { templateId: form.templateId, mode: form.mode, host: host === '' ? null : host.includes('.') ? host : `${host}.${props.zoneDomain}` } }))
    push(t('dnsx.zt.assigned'))
    form.host = ''
    preview.value = null
    await load()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function unassign(a: S['DnsTemplateAssignment']) {
  try {
    await api.DELETE('/dns/zones/{zoneId}/templates/{assignmentId}', { params: { path: { zoneId: props.zoneId, assignmentId: a.id } } })
    push(t('dnsx.zt.unassigned'))
    preview.value = null
    await load()
  } catch (e) { error.value = errorMessage(e) }
}

async function runPreview() {
  busy.value = true; error.value = ''
  try { preview.value = await unwrap(api.POST('/dns/zones/{zoneId}/template-preview', { params: { path: { zoneId: props.zoneId } }, body: { removeObsolete: removeObsolete.value } })) } catch (e) { error.value = errorMessage(e); preview.value = null } finally { busy.value = false }
}

function apply() {
  confirmPlan({
    title: t('dnsx.zt.apply_title'),
    request: (confirm) => api.POST('/dns/zones/{zoneId}/apply-template', { params: { path: { zoneId: props.zoneId } }, body: { confirm, removeObsolete: removeObsolete.value } }),
    onDone: () => { push(t('dnsx.zt.applied')); preview.value = null; emit('changed') },
  })
}

const aCols = computed(() => [{ key: 'template', label: t('dnsx.zt.col.template') }, { key: 'host', label: t('dnsx.zt.col.host') }, { key: 'mode', label: t('dnsx.zt.col.mode'), hideSmall: true }, { key: 'actions', label: '', align: 'end' as const }])
const cCols = computed(() => [{ key: 'action', label: t('dnsx.zt.col.action') }, { key: 'record', label: t('dnsx.zt.col.record') }, { key: 'value', label: t('dnsx.zt.col.value'), hideSmall: true }, { key: 'reason', label: t('dnsx.zt.col.reason') }])
const short = (name: string) => (name === props.zoneDomain ? '@' : name.endsWith(`.${props.zoneDomain}`) ? name.slice(0, -props.zoneDomain.length - 1) : name)
</script>

<template>
  <Dialog :title="t('dnsx.zt.title', { domain: zoneDomain })" size="l" @close="emit('close')">
    <StepIntro :what="simple ? t('dnsx.zt.what.simple') : t('dnsx.zt.what')" :next="t('dnsx.zt.next')" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>

    <h3>{{ t('dnsx.zt.assigned_title') }}</h3>
    <DataTable v-if="assignments.length" :rows="assignments" :columns="aCols" :row-key="(r) => r.id" :caption="t('dnsx.zt.assigned_title')">
      <template #cell-template="{ row }">{{ row.templateName }} <span class="muted">v{{ row.pinnedVersion ?? row.templateVersion }}</span><Badge v-if="row.pinnedVersion" tone="info">{{ t('dnsx.zt.pinned') }}</Badge></template>
      <template #cell-host="{ row }"><code>{{ short(row.host) }}</code></template>
      <template #cell-mode="{ row }">{{ t(`dns.template.mode.${row.mode}`) }}</template>
      <template #cell-actions="{ row }"><Button size="s" variant="ghost" :icon="Trash2" :aria-label="t('dnsx.zt.unassign_named', { name: row.templateName })" @click="unassign(row)">{{ t('dnsx.zt.unassign') }}</Button></template>
    </DataTable>
    <p v-else-if="!loading" class="muted">{{ t('dnsx.zt.none') }}</p>

    <form class="assign" @submit.prevent="assign">
      <SelectField v-model="form.templateId" :label="t('dnsx.zt.field.template')" :options="templateOptions" required :hint="t('dnsx.zt.field.template_hint')" :help="t('dnsx.zt.field.template_help')" />
      <TextField v-model="form.host" mono :label="t('dnsx.zt.field.host')" :hint="t('dnsx.zt.field.host_hint')" :help="t('dnsx.zt.field.host_help')" example="shop" />
      <SelectField v-if="!simple" v-model="form.mode" :label="t('dnsx.zt.field.mode')" :options="modeOptions" :hint="t('dnsx.zt.field.mode_hint')" :help="t('dnsx.zt.field.mode_help')" />
      <Button type="submit" :icon="Plus" :busy="busy" :disabled="!form.templateId">{{ t('dnsx.zt.assign') }}</Button>
    </form>

    <template v-if="assignments.length">
      <h3>{{ t('dnsx.zt.sync_title') }}</h3>
      <Switch v-model="removeObsolete" :label="t('dnsx.zt.remove_obsolete')" :hint="t('dnsx.zt.remove_obsolete_hint')" @update:model-value="preview = null" />
      <div class="row">
        <Button :icon="Eye" :busy="busy" @click="runPreview">{{ t('dnsx.zt.preview') }}</Button>
        <Button variant="primary" :icon="Play" :disabled="!preview || changeCount(preview) === 0" @click="apply">{{ t('dnsx.zt.apply') }}</Button>
      </div>
      <template v-if="preview">
        <p class="row wrap" role="status">
          <Badge tone="ok">{{ t('dnsx.zt.count.create', { n: preview.summary.create }) }}</Badge>
          <Badge tone="info">{{ t('dnsx.zt.count.update', { n: preview.summary.update }) }}</Badge>
          <Badge :tone="preview.summary.delete ? 'danger' : 'neutral'">{{ t('dnsx.zt.count.delete', { n: preview.summary.delete }) }}</Badge>
          <Badge>{{ t('dnsx.zt.count.skipped', { n: preview.summary.skipped }) }}</Badge>
        </p>
        <DataTable v-if="preview.changes.length" :rows="preview.changes" :columns="cCols" :row-key="(r) => `${r.action}-${r.type}-${r.name}-${r.value}-${r.recordId ?? ''}`" :caption="t('dnsx.zt.sync_title')">
          <template #cell-action="{ row }"><Badge :tone="actionTone(row.action)" :icon="Layers">{{ t(`dns.template.action.${row.action}`) }}</Badge></template>
          <template #cell-record="{ row }"><Badge>{{ row.type }}</Badge> <code>{{ short(row.name) }}</code></template>
          <template #cell-value="{ row }"><code class="val">{{ row.oldValue ? `${clip(row.oldValue, 28)} → ` : '' }}{{ clip(row.value) }}</code></template>
          <template #cell-reason="{ row }"><span v-if="row.reason" :title="t(`dns.template.skip.${row.reason}`)">{{ simple ? t(`dns.template.skip.${row.reason}.simple`) : t(`dns.template.skip.${row.reason}`) }}</span></template>
        </DataTable>
        <p v-else class="muted">{{ t('dnsx.zt.nothing') }}</p>
      </template>
    </template>
  </Dialog>
</template>

<style scoped>
h3 { margin: var(--sp-4) 0 var(--sp-2); font-size: var(--fs-m); }
.assign { display: grid; gap: var(--sp-3); margin-top: var(--sp-3); }
.row { display: flex; gap: var(--sp-2); align-items: center; }
.wrap { flex-wrap: wrap; }
.val { overflow-wrap: anywhere; }
.err { color: var(--danger); }
</style>
