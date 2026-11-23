<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { HardDrive, CloudUpload } from 'lucide-vue-next'
import Badge from '@/components/ui/Badge.vue'
import type { AiLocation } from '@/api/types'

/** One assistant model with an unmistakable sentence about where the data goes (ADR-0009): stays on this server, or goes to a named provider. */
defineProps<{ name: string; location: AiLocation; provider?: string; isDefault?: boolean }>()
const { t } = useI18n()
</script>

<template>
  <div class="model" :class="location">
    <span class="ic" aria-hidden="true"><component :is="location === 'local' ? HardDrive : CloudUpload" :size="22" /></span>
    <div class="txt">
      <strong>{{ name }} <Badge v-if="isDefault" tone="info">{{ t('ai.default_model') }}</Badge></strong>
      <span class="where">{{ location === 'local' ? t('cust.ai.local') : t('cust.ai.external', { provider: provider ?? t('ai.location.external_unknown') }) }}</span>
    </div>
  </div>
</template>

<style scoped>
.model { --tone: var(--ok); display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); min-height: var(--touch); }
.model.external { --tone: var(--warn); }
.ic { flex: none; display: grid; place-items: center; width: 2.75rem; height: 2.75rem; border-radius: 50%; color: var(--tone); background: color-mix(in srgb, var(--tone) 14%, var(--surface)); }
.txt { display: grid; gap: 0.1rem; min-width: 0; }
.where { color: var(--tone); font-weight: 600; }
</style>
