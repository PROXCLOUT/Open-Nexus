<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowUpCircle, AlertTriangle, History, Trash2 } from 'lucide-vue-next'
import { api } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Dialog from '@/components/ui/Dialog.vue'
import JobLog from '@/components/ui/JobLog.vue'
import StoreUpdateDialog from './StoreUpdateDialog.vue'
import type { Service } from '@/api/types'

/**
 * The update state of a service from a Store template on its overview: "Update verfügbar: 1.0.0 → 1.0.1" with "Aktualisieren", the failure of the last
 * update with the way back (snapshot) and, after the guided reinstall, the hint to delete the old service.
 */
const props = defineProps<{ service: Service }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const info = computed(() => props.service.storeUpdate)
const open = ref<'update' | 'reinstall' | null>(null)
const logOpen = ref(false)
const available = computed(() => info.value?.updateAvailable === true && !info.value.replacedBy)
const blocked = computed(() => !!info.value?.blocked)
const canManage = computed(() => can('service.manage'))
const failure = computed(() => info.value?.lastFailure ?? null)
const show = computed(() => available.value || !!failure.value || !!info.value?.replacedBy)

function restore() {
  const id = failure.value?.backupId
  if (!id) return
  confirmPlan({ title: t('storeupdate.restore_title'), request: (confirm) => api.POST('/backups/{backupId}/restore', { params: { path: { backupId: id } }, body: { confirm, overwrite: false } }), onDone: () => emit('changed') })
}
function deleteOld() {
  confirmPlan({
    title: t('storeupdate.delete_old_title', { name: props.service.name }),
    request: (confirm) => api.DELETE('/services/{serviceId}', { params: { path: { serviceId: props.service.id } }, body: { confirm } }),
    onDone: () => emit('changed'),
  })
}
function done() {
  push(t('storeupdate.done', { name: props.service.name, to: info.value?.latestVersion ?? '' }))
  emit('changed')
}
</script>

<template>
  <Card v-if="info && show" :title="t('storeupdate.card_title')" data-test="store-update-card">
    <div v-if="available" class="block">
      <p class="row">
        <Badge tone="info" :icon="ArrowUpCircle" data-test="store-update-badge">{{ t('storeupdate.badge', { from: info.installedVersion, to: info.latestVersion ?? '' }) }}</Badge>
      </p>
      <p class="muted">{{ blocked ? t(info.blocked === 'no_update_script' ? 'storeupdate.blocked_script' : 'storeupdate.blocked_stack') : t('storeupdate.intro') }}</p>
      <div v-if="canManage" class="row">
        <Button v-if="!blocked" variant="primary" :icon="ArrowUpCircle" :disabled="service.status !== 'online'" data-test="store-update-open" @click="open = 'update'">{{ t('storeupdate.update') }}</Button>
        <Button v-else variant="primary" :icon="ArrowUpCircle" data-test="store-reinstall-open" @click="open = 'reinstall'">{{ t(info.blocked === 'no_update_script' ? 'storeupdate.reinstall_plain' : 'storeupdate.reinstall') }}</Button>
      </div>
    </div>

    <div v-if="failure" class="block fail" role="alert" data-test="store-update-failure">
      <p class="row"><AlertTriangle :size="16" aria-hidden="true" /> <strong>{{ t('storeupdate.failed_title') }}</strong></p>
      <p class="muted">{{ t('storeupdate.failed_text', { from: info.installedVersion, to: failure.toVersion ?? '' }) }}</p>
      <div class="row">
        <Button v-if="failure.backupId && canManage" size="s" :icon="History" data-test="store-update-restore" @click="restore">{{ t('storeupdate.restore') }}</Button>
        <Button v-if="failure.jobId" size="s" variant="ghost" @click="logOpen = true">{{ t('storeupdate.log') }}</Button>
      </div>
    </div>

    <div v-if="info.replacedBy" class="block" data-test="store-update-replaced">
      <p class="muted">{{ t('storeupdate.replaced_by', { name: info.replacedBy.name }) }}</p>
      <div class="row">
        <Button size="s" variant="secondary" :to="`/services/${info.replacedBy.id}`">{{ t('storeupdate.open_new') }}</Button>
        <Button v-if="can('service.manage')" size="s" variant="danger" :icon="Trash2" data-test="store-update-delete-old" @click="deleteOld">{{ t('storeupdate.delete_old') }}</Button>
      </div>
    </div>

    <StoreUpdateDialog v-if="open" :key="open" :service="service" :mode="open" @close="open = null; emit('changed')" @done="done" @reinstall="open = null; $nextTick(() => (open = 'reinstall'))" />
    <Dialog v-if="logOpen && failure?.jobId" :title="t('storeupdate.failed_title')" @close="logOpen = false"><JobLog :job-id="failure.jobId" /></Dialog>
  </Card>
</template>

<style scoped>
.block { display: grid; gap: var(--sp-2); }
.block + .block { border-top: 1px dashed var(--border); padding-top: var(--sp-3); margin-top: var(--sp-3); }
.row { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin: 0; }
.fail { color: var(--danger); }
.fail .muted { color: var(--text-2); }
</style>
