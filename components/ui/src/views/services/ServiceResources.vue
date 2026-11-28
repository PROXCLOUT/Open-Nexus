<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RotateCw, Wrench } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import Meter from '@/components/ui/Meter.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { Service } from '@/api/types'

/**
 * Einstellungen › Ressourcen: the limits of the environment's cell within the subscription, restart and maintenance mode.
 * The limits belong to the whole environment (all its services share the cell).
 */
const props = defineProps<{ service: Service; maintenance: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const env = useLoad(() => unwrap(api.GET('/environments/{environmentId}', { params: { path: { environmentId: props.service.environmentId } } })))
const sub = useLoad(() => unwrap(api.GET('/subscriptions/{subscriptionId}', { params: { path: { subscriptionId: props.service.subscriptionId } } })))

const form = reactive({ cpu: '', memoryMB: '', diskGB: '' })
watch(env.data, (e) => {
  if (!e) return
  form.cpu = String(e.limits.cpu)
  form.memoryMB = String(e.limits.memoryMB)
  form.diskGB = String(e.limits.diskGB)
}, { immediate: true })

const rows = computed(() => {
  const e = env.data.value
  const s = sub.data.value
  if (!e || !s) return []
  return [
    { key: 'cpu', value: e.limits.cpu, max: s.limits.cpu, text: `${e.limits.cpu} / ${s.limits.cpu} ${t('limits.cores')}` },
    { key: 'memoryMB', value: e.limits.memoryMB, max: s.limits.memoryMB, text: `${e.limits.memoryMB} / ${s.limits.memoryMB} MB` },
    { key: 'diskGB', value: e.limits.diskGB, max: s.limits.diskGB, text: `${e.limits.diskGB} / ${s.limits.diskGB} GB` },
  ]
})
const parsed = computed(() => ({ cpu: Number(form.cpu), memoryMB: Number(form.memoryMB), diskGB: Number(form.diskGB) }))
const errors = computed(() => {
  const s = sub.data.value
  const p = parsed.value
  return {
    cpu: !(p.cpu >= 0.1) || (s && p.cpu > s.limits.cpu) ? t('svcset.limit_invalid', { max: s?.limits.cpu ?? '' }) : '',
    memoryMB: !Number.isInteger(p.memoryMB) || p.memoryMB < 128 || (s && p.memoryMB > s.limits.memoryMB) ? t('svcset.limit_invalid', { max: s?.limits.memoryMB ?? '' }) : '',
    diskGB: !Number.isInteger(p.diskGB) || p.diskGB < 1 || (s && p.diskGB > s.limits.diskGB) ? t('svcset.limit_invalid', { max: s?.limits.diskGB ?? '' }) : '',
  }
})
const limitsChanged = computed(() => {
  const l = env.data.value?.limits
  return !!l && (parsed.value.cpu !== l.cpu || parsed.value.memoryMB !== l.memoryMB || parsed.value.diskGB !== l.diskGB)
})
const canLimits = computed(() => can('project.manage') && props.service.status !== 'provisioning')
const canControl = computed(() => can('service.control') && ['online', 'error'].includes(props.service.status) && props.service.kind !== 'database')
const noWorkload = computed(() => props.service.kind === 'catalog' && (props.service.catalog?.catalogId ?? '').startsWith('local.'))
const confirming = ref<'limits' | 'restart' | null>(null)

const saveLimits = () => unwrap(api.PATCH('/environments/{environmentId}', { params: { path: { environmentId: props.service.environmentId } }, body: { limits: parsed.value } }))
const restart = () => run(() => unwrap(api.POST('/services/{serviceId}/restart', { params: { path: { serviceId: props.service.id } } })), t('services.done_restart'), () => emit('changed'))

/** Maintenance mode: plan, then confirm; the edge shows the maintenance page, the service keeps running. */
function setMaintenance(enabled: boolean) {
  confirmPlan({
    title: enabled ? t('svcset.maintenance_on_title') : t('svcset.maintenance_off_title'),
    request: (confirm) => api.PUT('/services/{serviceId}/maintenance', { params: { path: { serviceId: props.service.id } }, body: { enabled, confirm } }),
    onDone: () => { push(enabled ? t('svcset.maintenance_on_done') : t('svcset.maintenance_off_done')); emit('changed') },
  })
}
</script>

<template>
  <div class="stack">
    <div v-if="rows.length" class="stack">
      <Meter v-for="r in rows" :key="r.key" :label="t(`limits.${r.key}`)" :value="r.value" :max="r.max" :text="r.text" />
      <p class="small muted">{{ t('svcset.limits_note') }}</p>
    </div>

    <form v-if="!simple && env.data.value && sub.data.value" class="form" @submit.prevent="confirming = 'limits'">
      <div class="form-row">
        <TextField v-model="form.cpu" type="number" :min="0.1" :disabled="!canLimits" :label="t('limits.cpu')" :hint="t('svcset.cpu_hint')" :help="t('svcset.cpu_help')" :example="t('svcset.cpu_example')" :error="errors.cpu" />
        <TextField v-model="form.memoryMB" type="number" :min="128" :disabled="!canLimits" :label="t('limits.memoryMB')" :hint="t('svcset.memory_hint')" :help="t('svcset.memory_help')" :example="t('svcset.memory_example')" :error="errors.memoryMB" />
        <TextField v-model="form.diskGB" type="number" :min="1" :disabled="!canLimits" :label="t('limits.diskGB')" :hint="t('svcset.disk_hint')" :help="t('svcset.disk_help')" :example="t('svcset.disk_example')" :error="errors.diskGB" />
      </div>
      <div v-if="canLimits"><Button type="submit" variant="primary" :disabled="!limitsChanged || !!errors.cpu || !!errors.memoryMB || !!errors.diskGB">{{ t('svcset.limits_apply') }}</Button></div>
    </form>

    <div v-if="canControl && !noWorkload" class="row">
      <Button :icon="RotateCw" @click="confirming = 'restart'">{{ t('services.restart') }}</Button>
      <span class="small muted">{{ t('svcset.restart_hint') }}</span>
    </div>

    <Switch
      v-if="service.kind !== 'database' && !noWorkload" :model-value="maintenance" :disabled="!can('service.manage')" :label="t('svcset.maintenance_label')" :hint="t('svcset.maintenance_hint')"
      :help="t('svcset.maintenance_help')" :example="t('svcset.maintenance_example')" @update:model-value="setMaintenance"
    />
    <p v-if="maintenance" class="small banner"><Wrench :size="14" aria-hidden="true" /> {{ t('svcset.maintenance_active') }}</p>

    <ConfirmDialog v-if="confirming === 'limits'" :title="t('svcset.limits_apply')" :text="t('svcset.limits_confirm')" :confirm-label="t('svcset.limits_apply')" :action="saveLimits" @close="confirming = null" @done="() => { push(t('svcset.limits_done')); env.reload(); emit('changed') }" />
    <ConfirmDialog v-if="confirming === 'restart'" :title="t('services.restart')" :text="t('svcset.restart_confirm', { name: service.name })" :confirm-label="t('services.restart')" :action="restart" @close="confirming = null" />
  </div>
</template>

<style scoped>
.row { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.banner { padding: var(--sp-2) var(--sp-3); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); margin: 0; }
</style>
