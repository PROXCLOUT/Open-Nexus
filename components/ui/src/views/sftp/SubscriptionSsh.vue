<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { SquareTerminal } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { useLoad } from '@/composables/useApi'
import { accessAllowed, type AccessSwitches } from '@/utils/access'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import { loadStructure } from '@/views/structure/useStructure'
import SftpAccess from './SftpAccess.vue'

/**
 * "SSH & SFTP" of a subscription: pick the environment, then users, keys, password, connection data (host, port, login,
 * copy buttons, example command) and the way to the web terminal. The access itself is the environment's `SftpAccess`.
 */
const props = defineProps<{ subscriptionId: string; access?: AccessSwitches }>()
const { t } = useI18n()
const { can, isOperator } = useAuth()
const { data, loading, error, reload } = useLoad(() => loadStructure(props.subscriptionId))

const options = computed<Option[]>(() => (data.value ?? []).flatMap((p) => p.environments.map((e) => ({ value: e.id, label: `${p.name} / ${e.name}` }))))
const envId = ref('')
watch(options, (o) => { if (!o.some((x) => x.value === envId.value)) envId.value = o[0]?.value ?? '' }, { immediate: true })
const terminalOn = computed(() => can('terminal.use') && accessAllowed(props.access, 'terminal', isOperator.value))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
    <EmptyState v-if="options.length === 0" :icon="SquareTerminal" :title="t('sftp.sub_empty_title')" :text="t('sftp.sub_empty_text')" />
    <div v-else class="stack">
      <Card :title="t('sftp.sub_title')">
        <p class="muted">{{ t('sftp.sub_text') }}</p>
        <div class="pick">
          <SelectField v-model="envId" :label="t('sftp.sub_environment')" :options="options" :hint="t('sftp.sub_environment_hint')" class="grow" />
          <Button v-if="terminalOn" :icon="SquareTerminal" :to="`/environments/${envId}/terminal`">{{ t('sftp.open_terminal') }}</Button>
        </div>
      </Card>
      <SftpAccess :key="envId" :environment-id="envId" />
    </div>
  </LoadState>
</template>

<style scoped>
.pick { display: flex; gap: var(--sp-3); align-items: end; flex-wrap: wrap; }
.grow { flex: 1; min-width: 14rem; }
</style>
