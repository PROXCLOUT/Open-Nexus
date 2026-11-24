<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Trash2, Activity } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Button from '@/components/ui/Button.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Switch from '@/components/ui/Switch.vue'
import PlanConfirm from '@/components/ui/PlanConfirm.vue'
import ConnectionPanel from './ConnectionPanel.vue'
import ActionsPanel from './ActionsPanel.vue'
import RoutesPanel from './RoutesPanel.vue'
import TestPanel from './TestPanel.vue'
import LogPanel from './LogPanel.vue'

/** One integration: connection, actions (custom API queries and event subscriptions), inbound routes, test run and log. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { can } = useAuth()
const { push } = useToasts()
const id = computed(() => String(route.params.id))
const manage = computed(() => can('integration.manage'))

const item = useLoad(() => unwrap(api.GET('/system/integrations/{integrationId}', { params: { path: { integrationId: id.value } } })))
const allowed = ref(['connection', 'actions', 'routes', 'test', 'log'])
const tab = useTabQuery(allowed)
const tabs = computed(() => allowed.value.map((x) => ({ id: x, label: t(`integrations.editor.${x}`) })))

const toggling = ref(false)
async function toggle(enabled: boolean) {
  toggling.value = true
  try {
    await unwrap(api.PATCH('/system/integrations/{integrationId}', { params: { path: { integrationId: id.value } }, body: { enabled } }))
    push(enabled ? t('integrations.switched_on') : t('integrations.switched_off'))
  } catch (e) { push(errorMessage(e), 'danger') } finally { toggling.value = false; void item.reload() }
}
const removing = ref(false)
</script>

<template>
  <LoadState :loading="item.loading.value" :error="item.error.value" :ready="!!item.data.value" @retry="item.reload()">
    <template v-if="item.data.value">
      <PageHeader :title="item.data.value.name" :subtitle="item.data.value.baseUrl">
        <template #status><StatusBadge kind="integration" :value="item.data.value.status.state" /></template>
        <Switch v-if="manage" :model-value="item.data.value.enabled" :label="t('integrations.enabled')" :hint="t('integrations.enabled_hint')" :disabled="toggling" @update:model-value="toggle" />
        <template v-if="manage" #more>
          <Button variant="ghost" :icon="Trash2" @click="removing = true">{{ t('integrations.delete') }}</Button>
        </template>
      </PageHeader>
      <p v-if="item.data.value.status.lastError" class="err small" role="status"><Activity :size="14" aria-hidden="true" /> {{ t(item.data.value.status.lastError.code ?? 'integration.unreachable', item.data.value.status.lastError.params ?? {}) }}</p>
      <Tabs v-model="tab" :items="tabs" :label="item.data.value.name" />
      <ConnectionPanel v-if="tab === 'connection'" :integration="item.data.value" @changed="item.reload()" />
      <ActionsPanel v-else-if="tab === 'actions'" :integration="item.data.value" />
      <RoutesPanel v-else-if="tab === 'routes'" :integration="item.data.value" @changed="item.reload()" />
      <TestPanel v-else-if="tab === 'test'" :integration="item.data.value" />
      <LogPanel v-else :integration="item.data.value" />
      <PlanConfirm v-if="removing" :title="t('integrations.delete_title', { name: item.data.value.name })" :request="(confirm) => api.DELETE('/system/integrations/{integrationId}', { params: { path: { integrationId: id } }, body: { confirm } })" @close="removing = false" @done="router.replace('/system/integrations')" />
    </template>
  </LoadState>
</template>
