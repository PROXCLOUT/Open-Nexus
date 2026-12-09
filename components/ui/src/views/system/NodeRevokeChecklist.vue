<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ListChecks } from 'lucide-vue-next'
import { api, unwrap, errorMessage } from '@/composables/useApi'
import type { components } from '@/api/schema'

/**
 * After revoking a worker (ADR-0029, MN-33): what to rotate. Everything its cells held or could read counts as known; the list comes from the cells the
 * control plane placed there. Nothing is rotated automatically, the operator ticks the steps off (local only, not stored).
 */
type Checklist = components['schemas']['NodeRevokeChecklist']
const props = defineProps<{ nodeId: string }>()
const { t } = useI18n()
const list = ref<Checklist>()
const error = ref('')
const done = ref<Record<string, boolean>>({})

onMounted(async () => {
  try {
    list.value = await unwrap(api.GET('/system/nodes/{nodeId}/revoke-checklist', { params: { path: { nodeId: props.nodeId } } }))
  } catch (e) {
    error.value = errorMessage(e)
  }
})
</script>

<template>
  <section class="stack" data-test="revoke-checklist" :aria-label="t('servers.revoke_checklist.title')">
    <h3 class="h"><ListChecks :size="16" aria-hidden="true" /> {{ t('servers.revoke_checklist.title') }}</h3>
    <p class="small muted">{{ t('servers.revoke_checklist.intro') }}</p>
    <p v-if="error" class="err small" role="alert">{{ error }}</p>
    <template v-if="list">
      <p v-if="list.projects.length" class="small">
        {{ t('servers.revoke_checklist.projects') }}: {{ list.projects.map((p) => p.name).join(', ') }}
      </p>
      <ul class="items">
        <li v-for="item in list.items" :key="item.key">
          <label class="chk">
            <input v-model="done[item.key]" type="checkbox" :data-test="`revoke-item-${item.key}`" />
            <span>{{ t(`servers.${item.key}`) }}</span>
          </label>
        </li>
      </ul>
    </template>
  </section>
</template>

<style scoped>
.h { display: flex; gap: var(--sp-1); align-items: center; font-size: 1rem; margin: 0; }
.items { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-2); }
.chk { display: flex; gap: var(--sp-2); align-items: flex-start; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; margin-top: 0.2rem; }
</style>
