<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Flag, CheckCircle2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import TextField from '@/components/ui/TextField.vue'
import { useSubscriptionPick } from './useSubscriptionPick'

/** "Verdacht melden": creates a help request that starts with a fixed security subject; the operator sees it like any other request. */
const { t } = useI18n()
const { selected, options } = useSubscriptionPick()
const message = ref('')
const busy = ref(false)
const error = ref('')
const sent = ref(false)

async function send() {
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.POST('/subscriptions/{subscriptionId}/help-requests', { params: { path: { subscriptionId: selected.value } }, body: { subject: t('accountsec.report.subject'), message: message.value.trim() } }))
    sent.value = true
    message.value = ''
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <Card :title="t('accountsec.report.title')">
    <StepIntro :what="t('accountsec.report.what')" :next="t('accountsec.report.next')" />
    <form class="form" @submit.prevent="send">
      <SelectField v-if="options.length > 1" v-model="selected" :label="t('accountsec.pick')" :options="options" :hint="t('accountsec.pick_hint')" :help="t('accountsec.pick_help')" :example="t('accountsec.pick_example')" />
      <TextField
        v-model="message" multiline :rows="5" required :label="t('accountsec.report.message')" :hint="t('accountsec.report.message_hint')" :help="t('accountsec.report.message_help')"
        :example="t('accountsec.report.message_example')"
      />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <p v-if="sent" class="ok" role="status"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('accountsec.report.sent') }}</p>
      <div><Button type="submit" variant="primary" :icon="Flag" :busy="busy" :disabled="!selected || !message.trim()">{{ t('accountsec.report.send') }}</Button></div>
    </form>
  </Card>
</template>

<style scoped>
.ok { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
</style>
