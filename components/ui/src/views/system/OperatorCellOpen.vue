<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { SquareTerminal } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import TerminalPanel from '@/views/terminal/TerminalPanel.vue'
import { rootReasonValid } from './systemshell'

/**
 * "Zelle öffnen": the operator picks any customer, subscription, project and environment and opens the normal cell terminal. With
 * `content.access` the shell can run as root INSIDE the cell (reason required; recorded in the audit and visible to the customer, ADR-0021).
 * Nothing here reaches the host.
 */
const { t } = useI18n()
const { can } = useAuth()
const customerId = ref('')
const subscriptionId = ref('')
const projectId = ref('')
const environmentId = ref('')
const asRoot = ref(false)
const reason = ref('')
const started = ref<{ environmentId: string; asRoot: boolean; reason: string } | null>(null)

const mayRoot = computed(() => can('content.access'))
const ready = computed(() => environmentId.value !== '' && (!asRoot.value || rootReasonValid(reason.value)))

watch(customerId, () => { subscriptionId.value = ''; projectId.value = ''; environmentId.value = ''; started.value = null })
watch(subscriptionId, () => { projectId.value = ''; environmentId.value = ''; started.value = null })
watch(projectId, () => { environmentId.value = ''; started.value = null })
watch(environmentId, () => { started.value = null })

function open() { started.value = { environmentId: environmentId.value, asRoot: asRoot.value, reason: reason.value.trim() } }
</script>

<template>
  <Card :title="t('sysshell.cell.title')">
    <p class="muted intro">{{ t('sysshell.cell.intro') }}</p>
    <div class="grid">
      <EntityPicker v-model="customerId" kind="customer" no-create :empty="t('sysshell.cell.choose')" :label="t('sysshell.cell.customer')" :hint="t('sysshell.cell.customer_hint')" :help="t('sysshell.cell.customer_help')" :example="t('sysshell.cell.customer_example')" />
      <EntityPicker
        :key="`s-${customerId}`" v-model="subscriptionId" kind="subscription" no-create :customer-id="customerId || undefined" :empty="t('sysshell.cell.choose')"
        :label="t('sysshell.cell.subscription')" :hint="t('sysshell.cell.subscription_hint')" :help="t('sysshell.cell.subscription_help')" :example="t('sysshell.cell.subscription_example')" :disabled="!customerId"
      />
      <EntityPicker
        :key="`p-${subscriptionId}`" v-model="projectId" kind="project" no-create :subscription-id="subscriptionId || undefined" :empty="t('sysshell.cell.choose')"
        :label="t('sysshell.cell.project')" :hint="t('sysshell.cell.project_hint')" :help="t('sysshell.cell.project_help')" :example="t('sysshell.cell.project_example')" :disabled="!subscriptionId"
      />
      <EntityPicker
        :key="`e-${projectId}`" v-model="environmentId" kind="environment" no-create :project-id="projectId || undefined" :empty="t('sysshell.cell.choose')"
        :label="t('sysshell.cell.environment')" :hint="t('sysshell.cell.environment_hint')" :help="t('sysshell.cell.environment_help')" :example="t('sysshell.cell.environment_example')" :disabled="!projectId"
      />
    </div>
    <template v-if="mayRoot">
      <Switch v-model="asRoot" :label="t('sysshell.cell.as_root')" :hint="t('sysshell.cell.as_root_hint')" :help="t('sysshell.cell.as_root_help')" :example="t('sysshell.cell.as_root_example')" />
      <TextField
        v-if="asRoot" v-model="reason" multiline :rows="2" required :label="t('sysshell.cell.reason')" :hint="t('sysshell.cell.reason_hint')" :help="t('sysshell.cell.reason_help')"
        :example="t('sysshell.cell.reason_example')" :placeholder="t('sysshell.cell.reason_example')"
      />
      <p v-if="asRoot" class="muted small">{{ t('sysshell.cell.visible_to_customer') }}</p>
    </template>
    <div class="actions"><Button variant="primary" :icon="SquareTerminal" :disabled="!ready" @click="open">{{ t('sysshell.cell.open') }}</Button></div>
    <TerminalPanel v-if="started" :key="`${started.environmentId}-${started.asRoot}-${started.reason}`" :environment-id="started.environmentId" :can-use="true" :as-root="started.asRoot" :reason="started.reason" />
  </Card>
</template>

<style scoped>
.intro { margin-top: 0; }
.grid { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); margin-bottom: var(--sp-3); }
.actions { margin: var(--sp-3) 0; }
.small { margin: 0 0 var(--sp-3); }
</style>
