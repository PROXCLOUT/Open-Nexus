<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldAlert } from 'lucide-vue-next'
import FormDialog from '@/components/ui/FormDialog.vue'
import { shortName } from '@/utils/dns'
import type { S } from '@/api/types'

/**
 * Protected records (mail, verification, certificate, ingress, system) are never deleted by accident: this dialog names the
 * consequence and needs an explicit tick before the plan is even shown. The API requires `acknowledgeProtected` on top.
 */
const props = defineProps<{ record: S['DnsRecord']; zoneDomain?: string; simple?: boolean }>()
const emit = defineEmits<{ close: []; acknowledged: [] }>()
const { t, te } = useI18n()
const ticked = ref(false)

const reason = props.record.protectedReason ?? 'system'
const consequence = props.simple && te(`dns.protected.${reason}.simple`) ? t(`dns.protected.${reason}.simple`) : t(`dns.protected.${reason}`)
</script>

<template>
  <FormDialog :title="t('dns.guard.title', { name: shortName(record.name, zoneDomain) })" :submit-label="t('dns.guard.continue')" :disabled="!ticked" @close="emit('close')" @submit="emit('acknowledged')">
    <p class="warn" role="alert"><ShieldAlert :size="18" aria-hidden="true" /> <strong>{{ t('dns.guard.warning', { type: record.type }) }}</strong></p>
    <p>{{ consequence }}</p>
    <p class="muted">{{ t('dns.guard.advice') }}</p>
    <label class="ack">
      <input v-model="ticked" type="checkbox" />
      <span>{{ t('dns.guard.ack') }}</span>
    </label>
  </FormDialog>
</template>

<style scoped>
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--danger); margin: 0; }
.ack { display: flex; gap: var(--sp-2); align-items: flex-start; font-weight: 600; }
.ack input { margin-top: 0.25rem; }
p { margin: 0; }
</style>
