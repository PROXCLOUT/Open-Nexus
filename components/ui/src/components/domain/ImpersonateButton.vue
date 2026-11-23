<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ScanEye } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { isImpersonating } from '@/api/impersonation'
import Button from '@/components/ui/Button.vue'
import ImpersonateDialog from './ImpersonateDialog.vue'

/** "Als Kunde ansehen" for operators; hidden for everyone else and while already viewing as a customer. */
const props = defineProps<{ customerId: string; userId?: string; size?: 'm' | 's'; variant?: 'secondary' | 'ghost' }>()
const { t } = useI18n()
const { isOperator } = useAuth()
const open = ref(false)
const shown = computed(() => isOperator.value && !isImpersonating.value && !!props.customerId)
</script>

<template>
  <template v-if="shown">
    <Button :size="size ?? 'm'" :variant="variant ?? 'secondary'" :icon="ScanEye" safe @click="open = true">{{ t('impersonation.button') }}</Button>
    <ImpersonateDialog v-if="open" :customer-id="customerId" :user-id="userId" @close="open = false" />
  </template>
</template>
