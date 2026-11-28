<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Fingerprint, ExternalLink } from 'lucide-vue-next'
import { api } from '@/api/client'
import { envelopeFromPage, type ApprovalRequestState } from '@/api/gate'
import { errorMessage, unwrap } from '@/composables/useApi'
import { getAssertion, webauthnSupported } from '@/utils/webauthn'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/**
 * Second signature (N5, `x-approval`). Two ways, the server decides by `approvalUrl` of the challenge:
 *  - with `approvalUrl`: the approval page of nexusd (own origin) shows what is signed and does the passkey ceremony;
 *    the person pastes the text it gives back, which goes unchanged into `approval.envelope` (the panel only relays, B-04);
 *  - without: the passkey of this browser signs a challenge bound to operation and target (`credential`).
 * nexusd verifies everything itself.
 */
const props = defineProps<{ request: ApprovalRequestState }>()
const { t } = useI18n()
const busy = ref(false)
const error = ref('')
const supported = webauthnSupported()
const page = ref<{ url: string; optionsId: string; nonce: string; notAfter: string } | null>(null)
const pasted = ref('')

async function sign() {
  busy.value = true
  error.value = ''
  try {
    const ch = await unwrap(api.POST('/auth/approval-challenge', { body: { op: props.request.op, target: props.request.target } }))
    if (ch.approvalUrl) {
      page.value = { url: ch.approvalUrl, optionsId: ch.optionsId, nonce: ch.nonce, notAfter: ch.expiresAt }
      return
    }
    if (!supported) {
      error.value = t('approval.unsupported')
      return
    }
    const credential = await getAssertion(ch.publicKey)
    props.request.settle({ optionsId: ch.optionsId, credential, nonce: ch.nonce, notAfter: ch.expiresAt })
  } catch (e) {
    error.value = e instanceof DOMException ? t('approval.failed') : errorMessage(e)
  } finally {
    busy.value = false
  }
}

/** The text of the approval page is JSON with exactly the fields nexusd expects; anything else is refused here already. */
function submitEnvelope() {
  error.value = ''
  const p = page.value
  if (!p) return
  const envelope = envelopeFromPage(pasted.value, p.nonce, p.notAfter)
  if (!envelope) {
    error.value = t('approval.page.invalid')
    return
  }
  props.request.settle({ optionsId: p.optionsId, envelope, nonce: p.nonce, notAfter: p.notAfter })
}
</script>

<template>
  <Dialog :key="`${request.target.type}:${request.target.id}`" :title="request.step ? t('approval.title_step', { n: request.step.n, of: request.step.of }) : t('approval.title')" size="s" @close="request.settle(null)">
    <p v-if="request.step" class="step" role="status" data-test="approval-step">{{ t('approval.step_hint', { n: request.step.n, of: request.step.of }) }}</p>
    <template v-if="page">
      <StepIntro :what="t('approval.page.what')" :next="t('approval.page.next')" />
      <p><a :href="page.url" target="_blank" rel="noopener noreferrer"><ExternalLink :size="14" aria-hidden="true" /> {{ t('approval.page.open') }}</a></p>
      <label class="field">
        <span>{{ t('approval.page.paste') }}</span>
        <textarea v-model="pasted" rows="5" spellcheck="false" autocomplete="off" />
      </label>
    </template>
    <template v-else>
      <StepIntro :what="t('approval.what')" :next="t('approval.next')" />
      <p class="muted">{{ t(`approval.target.${request.target.type}`) }}</p>
    </template>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template #footer>
      <Button variant="ghost" @click="request.settle(null)">{{ t('common.cancel') }}</Button>
      <Button v-if="page" variant="primary" :icon="Fingerprint" :disabled="!pasted.trim()" @click="submitEnvelope">{{ t('approval.page.submit') }}</Button>
      <Button v-else variant="primary" :icon="Fingerprint" :busy="busy" @click="sign">{{ t('approval.sign') }}</Button>
    </template>
  </Dialog>
</template>
