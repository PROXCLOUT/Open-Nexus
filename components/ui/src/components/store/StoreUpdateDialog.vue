<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { History } from 'lucide-vue-next'
import { api, type ConfirmRequest } from '@/composables/useApi'
import { usePlanConfirm } from '@/composables/usePlanConfirm'
import { useDialogs } from '@/composables/useDialogs'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import HelpLinks from './HelpLinks.vue'
import type { Job, Service } from '@/api/types'

/**
 * "Aktualisieren" of a service from a Store template (ADR-0018, addendum Updates): plan first (versions, release notes, snapshot, script, what has to be typed
 * again), then confirm. What cannot run in place (the stack changed) says so and offers the guided reinstall next to the old service. A failed update shows the
 * log and offers the snapshot. Secrets typed here travel with this one call only.
 */
const props = defineProps<{ service: Service; mode: 'update' | 'reinstall' }>()
const emit = defineEmits<{ close: []; done: [job: Job]; reinstall: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()

const inputs = reactive<Record<string, string>>({})
const consent = ref(false)

/** What was typed (empty fields are left out: the stored value is used), and the consent to growing rights */
const typed = () => Object.fromEntries(Object.entries(inputs).filter(([, v]) => v.trim() !== ''))
const request: ConfirmRequest = (confirm) => (props.mode === 'update'
  ? api.POST('/services/{serviceId}/store-update', {
    params: { path: { serviceId: props.service.id } },
    body: { confirm, inputs: typed(), ...(consent.value ? { acceptPermissions: plan.value?.added?.permissions ?? [], acceptEgress: plan.value?.added?.egress ?? [] } : {}) },
  })
  : api.POST('/services/{serviceId}/store-reinstall', { params: { path: { serviceId: props.service.id } }, body: { confirm, inputs: typed() } }))
const { plan, jobId, finished, error, busy, load, confirm, onJobDone } = usePlanConfirm(request)
onMounted(load)

const info = computed(() => props.service.storeUpdate)
const blocked = computed(() => props.mode === 'update' && !!plan.value?.blocked)
const askFor = computed(() => (plan.value?.askFor ?? []) as { key: string; type: string; label: string; hint?: string | null; help?: string | null; example?: string | null; required: boolean; stored: boolean; links?: { label: string; url: string }[] }[])
const added = computed(() => [...(plan.value?.added?.permissions ?? []), ...(plan.value?.added?.egress ?? [])])
const canConfirm = computed(() => !blocked.value && askFor.value.every((f) => !f.required || (inputs[f.key] ?? '').trim() !== '') && (added.value.length === 0 || consent.value))
const title = computed(() => t(props.mode === 'update' ? 'storeupdate.update_title' : 'storeupdate.reinstall_title', { name: props.service.name }))

function done(job: Job) {
  onJobDone(job)
  if (job.status === 'succeeded') emit('done', job)
}

/** The snapshot the failed update took: restoring it is the way back (plan, then confirm) */
const backupId = computed(() => (finished.value?.status === 'failed' ? ((finished.value.result as { backupId?: string } | null)?.backupId ?? null) : null))
function restore() {
  const id = backupId.value
  if (!id) return
  confirmPlan({ title: t('storeupdate.restore_title'), request: (confirmed) => api.POST('/backups/{backupId}/restore', { params: { path: { backupId: id } }, body: { confirm: confirmed, overwrite: false } }) })
}
</script>

<template>
  <Dialog :title="title" @close="emit('close')">
    <Skeleton v-if="!plan && !error" :lines="4" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template v-if="plan">
      <p v-if="!blocked && !jobId" class="muted">{{ t('storeupdate.intro') }}</p>
      <p v-if="blocked" class="warn" data-test="store-update-blocked">{{ t(plan.blocked?.reason === 'no_update_script' ? 'storeupdate.blocked_script' : 'storeupdate.blocked_stack') }}</p>
      <PlanSteps :plan="plan" />
      <fieldset v-if="askFor.length && !jobId" class="inputs">
        <legend>{{ t('storeupdate.inputs_title') }}</legend>
        <p class="small muted">{{ t('storeupdate.inputs_hint') }}</p>
        <template v-for="f in askFor" :key="f.key">
          <TextField
            v-model="inputs[f.key]" :type="f.type === 'secret' ? 'password' : 'text'" :required="f.required" mono :autocomplete="f.type === 'secret' ? 'off' : undefined" :label="f.label"
            :hint="f.hint || (f.stored ? t('storeupdate.stored_hint') : t('storeupdate.inputs_hint'))" :help="f.help || t('storeupdate.field_help', { key: f.key })"
            :example="f.example ? t('storeupdate.field_example', { example: f.example }) : undefined" :data-test="`store-update-${f.key}`"
          />
          <HelpLinks :links="f.links" />
        </template>
      </fieldset>
      <label v-if="added.length && !jobId && !blocked" class="consent">
        <input v-model="consent" type="checkbox" data-test="store-update-consent">
        <span>{{ t('storeupdate.consent', { items: added.join(', ') }) }}<br><span class="small muted">{{ t('storeupdate.consent_hint') }}</span></span>
      </label>
    </template>
    <JobProgress v-if="jobId" :job-id="jobId" @done="done" />
    <template #footer>
      <Button v-if="!finished" variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button v-if="backupId" variant="secondary" :icon="History" data-test="store-update-restore" @click="restore">{{ t('storeupdate.restore') }}</Button>
      <Button v-if="blocked && !jobId" variant="primary" data-test="store-update-reinstall" @click="emit('reinstall')">{{ t(plan?.blocked?.reason === 'no_update_script' ? 'storeupdate.reinstall_plain' : 'storeupdate.reinstall') }}</Button>
      <Button v-else-if="plan && !jobId" variant="primary" :busy="busy" :disabled="!canConfirm" data-test="store-update-confirm" @click="confirm">{{ t(mode === 'update' ? 'storeupdate.update' : 'storeupdate.reinstall_plain') }}</Button>
      <Button v-if="finished" variant="primary" @click="emit('close')">{{ t('common.close') }}</Button>
    </template>
    <span class="sr-only">{{ info?.itemName }}</span>
  </Dialog>
</template>

<style scoped>
.inputs { display: grid; gap: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); margin: 0; }
.inputs legend { font-weight: 650; padding-inline: var(--sp-1); }
.consent { display: flex; gap: var(--sp-2); align-items: flex-start; }
.warn { color: var(--warn); margin: 0; }
</style>
