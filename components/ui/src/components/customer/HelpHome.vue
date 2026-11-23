<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowLeft, ArrowRight, Globe, Link2, DatabaseBackup, MessageCircle, Plus, Send, LifeBuoy, MailCheck, Inbox, CheckCircle2, Clock } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useLoad } from '@/composables/useApi'
import { allHelpRequests, allServices, allSubscriptions } from '@/api/lists'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import WizardShell from './WizardShell.vue'
import ChoiceCard from './ChoiceCard.vue'
import StepIntro from './StepIntro.vue'
import StateCard from './StateCard.vue'
import FriendlyEmpty from './FriendlyEmpty.vue'

/** Customer help: three short steps (what, tell us, sent) and the person's own requests as cards. Technical context is attached by the server, never asked for. */
const { t } = useI18n()
const requests = useLoad(() => allHelpRequests())
const subs = useLoad(() => allSubscriptions())
const services = useLoad(() => allServices().catch(() => []))

const writing = ref(false)
watch(() => requests.data.value, (list) => { if (list && !list.length && !writing.value && !sentOnce.value) writing.value = true }, { once: true })
const sentOnce = ref(false)

const step = ref(1)
const topic = ref('site')
const message = ref('')
const subscriptionId = ref('')
const busy = ref(false)
const error = ref('')
const topics = [{ id: 'site', icon: Globe }, { id: 'domain', icon: Link2 }, { id: 'backup', icon: DatabaseBackup }, { id: 'other', icon: MessageCircle }]
const steps = computed(() => [t('cust.help.step_topic'), t('cust.help.step_tell'), t('cust.help.step_sent')])
const subId = computed(() => subscriptionId.value || subs.data.value?.[0]?.id || '')
const options = computed(() => (subs.data.value ?? []).map((s) => ({ value: s.id, label: s.name })))

async function send() {
  busy.value = true
  error.value = ''
  const own = (services.data.value ?? []).filter((s) => s.subscriptionId === subId.value && s.kind === 'website')
  try {
    await unwrap(api.POST('/subscriptions/{subscriptionId}/help-requests', {
      params: { path: { subscriptionId: subId.value } },
      body: { subject: t(`cust.help.topic_${topic.value}`), message: message.value.trim(), serviceId: topic.value === 'site' && own.length === 1 ? own[0].id : null },
    }))
    sentOnce.value = true
    step.value = 3
    void requests.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function again() { step.value = 1; message.value = ''; writing.value = true }
function finish() { writing.value = false; step.value = 1; message.value = '' }
const stateOf = (s: string) => (s === 'resolved' ? { icon: CheckCircle2, tone: 'ok' as const } : { icon: s === 'in_progress' ? Clock : Inbox, tone: 'info' as const })
</script>

<template>
  <PageHeader :title="t('help.title')" :subtitle="t('help.subtitle.simple')">
    <Button v-if="!writing" variant="primary" :icon="Plus" @click="again">{{ t('cust.help.new') }}</Button>
  </PageHeader>
  <LoadState :loading="requests.loading.value || subs.loading.value" :error="requests.error.value" :ready="!!requests.data.value" @retry="requests.reload()">
    <WizardShell v-if="writing" :steps="steps" :current="step">
      <StepIntro v-if="step === 1" :what="t('cust.help.intro1')" :after="t('cust.help.intro1_after')" />
      <div v-if="step === 1" class="choices" role="radiogroup" :aria-label="t('cust.help.step_topic')">
        <ChoiceCard v-for="x in topics" :key="x.id" v-model="topic" name="topic" :value="x.id" :icon="x.icon" :title="t(`cust.help.topic_${x.id}`)" :hint="t(`cust.help.topic_${x.id}_hint`)" />
      </div>
      <form v-else-if="step === 2" id="hf" class="form" @submit.prevent="send">
        <StepIntro :what="t('cust.help.tell_intro')" :after="t('cust.help.intro2_after')" />
        <SelectField v-if="options.length > 1" v-model="subscriptionId" :label="t('cust.new.where')" :help="t('cust.new.where_help')" :options="options" />
        <TextField v-model="message" :label="t('cust.help.message')" :hint="t('cust.help.message_hint')" :help="t('cust.help.message_help')" :example="t('cust.help.message_example')" multiline :rows="6" required />
        <p v-if="error" class="err" role="alert">{{ error }}</p>
      </form>
      <div v-else class="sent" aria-live="polite">
        <MailCheck :size="40" class="good" aria-hidden="true" />
        <p class="big">{{ t('cust.help.sent') }}</p>
        <p class="muted">{{ t('cust.help.sent_hint') }}</p>
      </div>
      <template #actions>
        <template v-if="step === 1">
          <Button v-if="requests.data.value?.length" variant="ghost" @click="finish">{{ t('common.cancel') }}</Button><span v-else />
          <Button variant="primary" :icon="ArrowRight" @click="step = 2">{{ t('common.next') }}</Button>
        </template>
        <template v-else-if="step === 2">
          <Button variant="ghost" :icon="ArrowLeft" @click="step = 1">{{ t('common.back') }}</Button>
          <Button type="submit" form="hf" variant="primary" :icon="Send" :busy="busy" :disabled="message.trim().length < 3 || !subId">{{ t('help.send') }}</Button>
        </template>
        <template v-else><span /><Button variant="primary" @click="finish">{{ t('cust.help.see_requests') }}</Button></template>
      </template>
    </WizardShell>

    <template v-else>
      <FriendlyEmpty v-if="!requests.data.value?.length" :icon="LifeBuoy" :title="t('help.mine_empty')" :text="t('cust.help.empty_hint')">
        <Button variant="primary" :icon="Plus" @click="again">{{ t('cust.help.new') }}</Button>
      </FriendlyEmpty>
      <section v-else :aria-label="t('help.mine')">
        <h2 class="sec">{{ t('help.mine') }}</h2>
        <ul class="plain list">
          <li v-for="r in requests.data.value" :key="r.id">
            <StateCard :tone="stateOf(r.status).tone" :icon="stateOf(r.status).icon" :title="r.subject" :text="`${t(`help.status.${r.status}`)} · ${formatDate(r.createdAt, 'short')}`">
              <template #extra>
                <p class="msg">{{ r.message }}</p>
                <p v-if="r.reply" class="reply"><strong>{{ t('help.reply') }}</strong> {{ r.reply }}</p>
              </template>
            </StateCard>
          </li>
        </ul>
      </section>
    </template>
  </LoadState>
</template>

<style scoped>
.choices { display: grid; gap: var(--sp-3); }
.sent { display: grid; justify-items: center; text-align: center; gap: var(--sp-3); padding: var(--sp-4) 0; }
.sent p { margin: 0; max-width: 30rem; }
.big { font-size: var(--fs-l); font-weight: 600; }
.good { color: var(--ok); }
.sec { font-size: var(--fs-l); margin-bottom: var(--sp-3); }
.list { display: grid; gap: var(--sp-3); max-width: 62rem; }
.msg { margin: var(--sp-2) 0 0; white-space: pre-wrap; overflow-wrap: anywhere; color: var(--text); }
.reply { margin: var(--sp-3) 0 0; padding: var(--sp-3); background: var(--accent-soft); border-radius: var(--radius); white-space: pre-wrap; overflow-wrap: anywhere; }
</style>
