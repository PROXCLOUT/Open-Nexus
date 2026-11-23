<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Fingerprint } from 'lucide-vue-next'
import { api } from '@/api/client'
import type { ApprovalRequestState } from '@/api/gate'
import { errorMessage, unwrap } from '@/composables/useApi'
import { getAssertion, webauthnSupported } from '@/utils/webauthn'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/**
 * Second signature (N5, `x-approval`): the passkey signs a challenge bound to operation and target. The assertion goes
 * unchanged into the `approval` field of the confirm body; nexusd verifies it itself.
 */
const props = defineProps<{ request: ApprovalRequestState }>()
const { t } = useI18n()
const busy = ref(false)
const error = ref('')
const supported = webauthnSupported()

async function sign() {
  busy.value = true
  error.value = ''
  try {
    const ch = await unwrap(api.POST('/auth/approval-challenge', { body: { op: props.request.op, target: props.request.target } }))
    const credential = await getAssertion(ch.publicKey)
    props.request.settle({ optionsId: ch.optionsId, credential, nonce: ch.nonce, notAfter: ch.expiresAt })
  } catch (e) {
    error.value = e instanceof DOMException ? t('approval.failed') : errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog :title="t('approval.title')" size="s" @close="request.settle(null)">
    <StepIntro :what="t('approval.what')" :next="t('approval.next')" />
    <p class="muted">{{ t(`approval.target.${request.target.type}`) }}</p>
    <p v-if="!supported" class="err" role="alert">{{ t('approval.unsupported') }}</p>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template #footer>
      <Button variant="ghost" @click="request.settle(null)">{{ t('common.cancel') }}</Button>
      <Button variant="primary" :icon="Fingerprint" :busy="busy" :disabled="!supported" @click="sign">{{ t('approval.sign') }}</Button>
    </template>
  </Dialog>
</template>
