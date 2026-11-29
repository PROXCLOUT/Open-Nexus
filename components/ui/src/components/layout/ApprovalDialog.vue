<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { Fingerprint, ExternalLink, Loader } from 'lucide-vue-next'
import type { ApprovalRequestState } from '@/api/gate'
import { useApprovalStep } from '@/composables/useApprovalStep'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/**
 * Second signature (N5, `x-approval`). Two ways, the server decides by `approvalUrl` of the challenge:
 *  - with `approvalUrl`: the approval page of nexusd (own origin) shows what is signed and does the passkey ceremony;
 *    it opens as a popup and hands the result back by postMessage (accepted only from the approval origin), which goes unchanged
 *    into `approval.envelope` (the panel only relays, B-04); blocked popup: button; fallback: paste the text it shows;
 *  - without: the passkey of this browser signs a challenge bound to operation and target (`credential`).
 * With several cells of one server (`request.batch`) one signature covers all of them (batch approval, ADR-0017).
 * The passkey prompt starts by itself when the dialog opens (one click less); it shows what it waits for, why it failed and can be repeated.
 * nexusd verifies everything itself.
 */
const props = defineProps<{ request: ApprovalRequestState }>()
const { t } = useI18n()
const { busy, waiting, error, retry, page, pasted, popupBlocked, sign, openPage, submitEnvelope, dismiss, cancel } = useApprovalStep(props.request)

onMounted(() => { void sign() })
onBeforeUnmount(cancel)
</script>

<template>
  <Dialog
    :title="request.batch && request.step?.server ? t('approval.title_batch_server', { n: request.step.n, of: request.step.of, server: request.step.server }) : request.batch ? t('approval.title_batch', { n: request.batch.length }) : request.step ? t('approval.title_step', { n: request.step.n, of: request.step.of }) : t('approval.title')"
    size="s" @close="dismiss"
  >
    <p v-if="request.batch" class="step" role="status" data-test="approval-batch">{{ request.step?.server ? t('approval.batch_server_hint', { n: request.batch.length, server: request.step.server, step: request.step.n, of: request.step.of }) : t('approval.batch_hint', { n: request.batch.length }) }}</p>
    <p v-else-if="request.step" class="step" role="status" data-test="approval-step">{{ t('approval.step_hint', { n: request.step.n, of: request.step.of }) }}</p>
    <template v-if="page">
      <StepIntro :what="t('approval.page.what')" :next="t('approval.page.next')" />
      <p v-if="popupBlocked" class="muted" role="status" data-test="approval-popup-blocked">{{ t('approval.page.blocked') }}</p>
      <p v-else class="waiting" role="status" data-test="approval-page-waiting"><Loader :size="16" class="spin" aria-hidden="true" /> {{ t('approval.page.waiting') }}</p>
      <p><Button variant="secondary" :icon="ExternalLink" data-test="approval-open-page" @click="openPage">{{ t('approval.page.open') }}</Button></p>
      <label class="field">
        <span>{{ t('approval.page.paste') }}</span>
        <textarea v-model="pasted" rows="5" spellcheck="false" autocomplete="off" />
      </label>
    </template>
    <template v-else>
      <StepIntro :what="t('approval.what')" :next="t('approval.next')" />
      <p v-if="!request.batch" class="muted">{{ t(`approval.target.${request.target.type}`) }}</p>
      <p v-if="waiting" class="waiting" role="status" data-test="approval-waiting"><Loader :size="16" class="spin" aria-hidden="true" /> {{ t('approval.waiting') }}</p>
    </template>
    <p v-if="error" class="err" role="alert" data-test="approval-error">{{ error }}</p>
    <template #footer>
      <Button variant="ghost" @click="dismiss">{{ t('common.cancel') }}</Button>
      <Button v-if="page" variant="primary" :icon="Fingerprint" :disabled="!pasted.trim()" @click="submitEnvelope">{{ t('approval.page.submit') }}</Button>
      <Button v-else variant="primary" :icon="Fingerprint" :busy="busy || waiting" data-test="approval-sign" @click="sign">{{ retry ? t('approval.retry') : t('approval.sign') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.waiting { display: flex; align-items: center; gap: var(--sp-2); margin: 0; font-weight: 600; }
.spin { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation: none; } }
</style>
