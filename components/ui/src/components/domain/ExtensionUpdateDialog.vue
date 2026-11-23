<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import LoadState from './LoadState.vue'
import ExtensionPermissionList from './ExtensionPermissionList.vue'
import type { S } from '@/api/types'

/**
 * Update of an installed extension. When the new version asks for more permissions or network targets, the person has to
 * accept exactly those explicitly (checkbox) before the plan can be requested; such updates never run automatically.
 */
const props = defineProps<{ projectId: string; installation: S['ExtensionInstallation'] }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()
const accepted = ref(false)

const { data: item, loading, error, reload } = useLoad(() => unwrap(api.GET('/store/{storeItemId}', { params: { path: { storeItemId: props.installation.storeItemId } } })))
const wanted = computed(() => item.value?.manifest?.permissions ?? [])
const wantedEgress = computed(() => item.value?.manifest?.network?.egress ?? [])
const addedPermissions = computed(() => wanted.value.filter((p) => !props.installation.grantedPermissions.includes(p)))
const addedEgress = computed(() => wantedEgress.value.filter((e) => !(props.installation.egress ?? []).includes(e)))
const needsConsent = computed(() => !!props.installation.updateAvailable?.permissionsChanged || addedPermissions.value.length > 0 || addedEgress.value.length > 0)

function plan() {
  const to = props.installation.updateAvailable?.version
  confirmPlan({
    title: t('extension.update_title', { name: props.installation.name }),
    request: (confirm) => api.POST('/projects/{projectId}/extensions/{installationId}/update', {
      params: { path: { projectId: props.projectId, installationId: props.installation.id } },
      body: { confirm, ...(to ? { toVersion: to } : {}), ...(needsConsent.value ? { acceptPermissions: wanted.value, acceptEgress: wantedEgress.value } : {}) },
    }),
    onDone: () => { push(t('extension.updated')); emit('done') },
  })
  emit('close')
}
</script>

<template>
  <Dialog :title="t('extension.update_title', { name: installation.name })" size="l" @close="emit('close')">
    <StepIntro :what="t('extension.update_what', { from: installation.version, to: installation.updateAvailable?.version ?? '' })" :next="t('extension.update_next')" />
    <LoadState :loading="loading" :error="error" :ready="!!item" :lines="3" @retry="reload">
      <template v-if="needsConsent">
        <p class="warn"><strong>{{ t('extension.update_new_permissions') }}</strong></p>
        <ExtensionPermissionList :permissions="addedPermissions" :egress="addedEgress" :highlight="[...addedPermissions, ...addedEgress]" />
        <label class="accept">
          <input v-model="accepted" type="checkbox" />
          <span>{{ t('extension.accept_changes') }}</span>
        </label>
      </template>
      <p v-else class="muted">{{ t('extension.update_no_new_permissions') }}</p>
    </LoadState>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button variant="primary" :disabled="!item || (needsConsent && !accepted)" @click="plan">{{ t('environment.review_plan') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.warn { margin: 0; color: var(--warn); }
.accept { display: flex; gap: var(--sp-2); align-items: flex-start; min-height: var(--touch); cursor: pointer; }
.accept input { width: 1.25rem; height: 1.25rem; margin-top: 0.15rem; flex: none; }
</style>
