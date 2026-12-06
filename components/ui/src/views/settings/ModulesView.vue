<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Power, PowerOff } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import type { S } from '@/api/types'

/**
 * Einstellungen › Module (HP-10): one switch per area. Off = the server answers its routes with 404 `module.disabled`, the panel hides its pages,
 * background work stops. Data is never deleted. Changing a switch asks for a fresh confirmation (the API client does that on its own).
 */
const { t } = useI18n()
const { can, fetchMe } = useAuth()
const { push } = useToasts()
const canEdit = computed(() => can('settings.manage'))

const list = useLoad(() => unwrap(api.GET('/system/modules')))
const pending = ref<S['Module'] | null>(null)

async function apply(m: S['Module']): Promise<void> {
  await unwrap(api.PUT('/system/modules/{moduleId}', { params: { path: { moduleId: m.id } }, body: { enabled: !m.enabled } }))
  await Promise.all([list.reload(), fetchMe()]) // the navigation follows the switch at once
  push(t(m.enabled ? 'modules.off_done' : 'modules.on_done', { name: t(`modules.${m.id}.name`) }))
}
</script>

<template>
  <PageHeader :title="t('modules.title')" :subtitle="t('modules.subtitle')" />
  <LoadState :loading="list.loading.value" :error="list.error.value" :ready="!!list.data.value" :lines="6" @retry="list.reload">
    <p class="muted intro">{{ t('modules.intro') }}</p>
    <div class="stack">
      <Card v-for="m in list.data.value?.items ?? []" :key="m.id" :title="t(`modules.${m.id}.name`)">
        <div class="row">
          <div class="text">
            <p>{{ t(`modules.${m.id}.desc`) }}</p>
            <p class="muted small">{{ t(m.default ? 'modules.default_on' : 'modules.default_off') }}</p>
            <p v-if="m.enabled && !m.default" class="muted small">{{ t('modules.enabled_by_operator') }}</p>
          </div>
          <div class="side">
            <Badge :tone="m.enabled ? 'ok' : 'neutral'" dot>{{ t(m.enabled ? 'modules.state_on' : 'modules.state_off') }}</Badge>
            <Button v-if="canEdit" :variant="m.enabled ? 'secondary' : 'primary'" :icon="m.enabled ? PowerOff : Power" @click="pending = m">
              {{ t(m.enabled ? 'modules.switch_off' : 'modules.switch_on') }}
            </Button>
          </div>
        </div>
      </Card>
    </div>
  </LoadState>
  <ConfirmDialog
    v-if="pending"
    :title="t(pending.enabled ? 'modules.off_title' : 'modules.on_title', { name: t(`modules.${pending.id}.name`) })"
    :text="t(pending.enabled ? 'modules.off_text' : 'modules.on_text', { name: t(`modules.${pending.id}.name`) })"
    :confirm-label="t(pending.enabled ? 'modules.switch_off' : 'modules.switch_on')"
    :danger="pending.enabled"
    :action="() => apply(pending as S['Module'])"
    @close="pending = null"
  />
</template>

<style scoped>
.intro { max-width: 60ch; margin-bottom: var(--space-3, 1rem); }
.stack { display: grid; gap: var(--space-3, 1rem); }
.row { display: flex; justify-content: space-between; gap: 1rem; align-items: flex-start; flex-wrap: wrap; }
.text { flex: 1 1 22rem; min-width: 0; }
.side { display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap; }
.small { font-size: var(--fs-xs); }
</style>
