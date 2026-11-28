<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { KeyRound } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { useApproverRegistration } from '@/composables/useApproverRegistration'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'

/** "Freigabe-Passkey einrichten": only for Administrators (`system.purge`). Opens nexusd's approval page in registration mode with a one-time access ticket. */
const { t } = useI18n()
const { can } = useAuth()
const reg = useApproverRegistration()
</script>

<template>
  <Card v-if="can('system.purge')" :title="t('approver.title')">
    <p class="muted">{{ t('approver.intro') }}</p>
    <p class="small muted">{{ t('approver.next') }}</p>
    <p v-if="reg.error.value" class="err" role="alert">{{ reg.error.value }}</p>
    <p v-if="reg.blocked.value" class="small">
      {{ t('approver.blocked') }}
      <Button size="s" variant="secondary" @click="reg.open()">{{ t('approver.open') }}</Button>
    </p>
    <Button variant="primary" :icon="KeyRound" :disabled="reg.busy.value" @click="reg.start()">{{ t('approver.setup') }}</Button>
  </Card>
</template>

<style scoped>
p { margin-block: 0 var(--sp-2); }
</style>
