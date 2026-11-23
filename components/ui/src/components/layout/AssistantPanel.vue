<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Sparkles, Send, X, ListChecks } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { rawCall } from '@/api/client'
import { useDialogs } from '@/composables/useDialogs'
import { usePrefs } from '@/composables/usePrefs'
import type { S } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import IconButton from '@/components/ui/IconButton.vue'
import EvidenceList from '@/components/domain/EvidenceList.vue'
import LocationBadge from '@/components/domain/LocationBadge.vue'

/** Assistant: asks with the context of the current page, shows evidence and a model badge; plans run only after confirmation. */
withDefaults(defineProps<{ drawer?: boolean }>(), { drawer: false })
interface Turn { question: string; answer?: S['AssistantAnswer']; error?: string; pending: boolean }

const { t } = useI18n()
const route = useRoute()
const { confirmPlan } = useDialogs()
const { assistantOpen } = usePrefs()

const question = ref('')
const turns = ref<Turn[]>([])
const scroller = useTemplateRef<HTMLElement>('scroller')

const context = computed(() => {
  const id = route.params.id as string | undefined
  if (!id) return undefined
  if (route.meta.context === 'service') return { serviceId: id }
  if (route.meta.context === 'subscription') return { subscriptionId: id }
  return undefined
})
const contextLabel = computed(() => (context.value?.serviceId ? t('assistant.context_service') : context.value?.subscriptionId ? t('assistant.context_subscription') : ''))

async function ask() {
  const q = question.value.trim()
  if (!q) return
  turns.value.push({ question: q, pending: true })
  const turn = turns.value[turns.value.length - 1] // reactive proxy, so later assignments re-render
  question.value = ''
  await scroll()
  try {
    turn.answer = await unwrap(api.POST('/assistant/ask', { body: { question: q, context: context.value } }))
  } catch (e) {
    turn.error = errorMessage(e)
  } finally {
    turn.pending = false
    await scroll()
  }
}

async function scroll() {
  await nextTick()
  scroller.value?.scrollTo({ top: scroller.value.scrollHeight })
}

function review(plan: S['AssistantPlan']) {
  confirmPlan({
    title: t('assistant.plan_title'),
    initialPlan: plan,
    // The call comes from the server's proposal; it runs with the user's own rights only after "confirm".
    request: (confirm) => rawCall(plan.call.method, plan.call.path, { ...(plan.call.body ?? {}), confirm }),
  })
}
</script>

<template>
  <section class="asst" :aria-label="t('assistant.title')">
    <header v-if="!drawer" class="head">
      <h2><Sparkles :size="18" aria-hidden="true" /> {{ t('assistant.title') }}</h2>
      <IconButton :icon="X" :label="t('common.close')" @click="assistantOpen = false" />
    </header>
    <div ref="scroller" class="log" aria-live="polite">
      <div v-if="!turns.length" class="intro">
        <p class="muted">{{ t('assistant.intro') }}</p>
        <p class="small faint">{{ t('assistant.never_acts') }}</p>
      </div>
      <article v-for="(turn, i) in turns" :key="i" class="turn">
        <p class="q">{{ turn.question }}</p>
        <p v-if="turn.pending" class="muted" role="status">{{ t('assistant.thinking') }}</p>
        <p v-if="turn.error" class="err" role="alert">{{ turn.error }}</p>
        <div v-if="turn.answer" class="a">
          <p class="txt">{{ turn.answer.answer }}</p>
          <template v-if="turn.answer.evidence.length">
            <h3 class="small">{{ t('assistant.evidence') }}</h3>
            <EvidenceList :items="turn.answer.evidence" :label="t('assistant.evidence')" />
          </template>
          <div v-if="turn.answer.plan" class="plan">
            <p class="small"><ListChecks :size="14" aria-hidden="true" /> {{ t('assistant.plan_proposed') }}</p>
            <Button size="s" variant="primary" @click="review(turn.answer.plan)">{{ t('assistant.review_plan') }}</Button>
          </div>
          <div class="model">
            <Badge tone="neutral" :icon="Sparkles">{{ turn.answer.model.displayName }}</Badge>
            <LocationBadge :location="turn.answer.model.location" :provider="turn.answer.model.displayName" compact />
          </div>
        </div>
      </article>
    </div>
    <form class="ask" @submit.prevent="ask">
      <p v-if="contextLabel" class="ctx small faint">{{ t('assistant.context', { what: contextLabel }) }}</p>
      <label class="sr-only" for="asst-q">{{ t('assistant.placeholder') }}</label>
      <textarea id="asst-q" v-model="question" class="control" rows="2" :placeholder="t('assistant.placeholder')" @keydown.enter.exact.prevent="ask" />
      <Button type="submit" variant="primary" :icon="Send" :disabled="!question.trim()">{{ t('assistant.ask') }}</Button>
    </form>
  </section>
</template>

<style scoped>
.asst { display: flex; flex-direction: column; height: 100%; min-height: 0; }
.head { display: flex; justify-content: space-between; align-items: center; padding: var(--sp-2) var(--sp-3) var(--sp-2) var(--sp-4); border-bottom: 1px solid var(--border); }
.head h2 { display: flex; align-items: center; gap: var(--sp-2); font-size: var(--fs); }
.log { flex: 1; overflow: auto; padding: var(--sp-4); display: grid; gap: var(--sp-4); align-content: start; }
.turn { display: grid; gap: var(--sp-2); }
.q { margin: 0; justify-self: end; max-width: 90%; background: var(--accent-soft); border-radius: var(--radius) var(--radius) 2px var(--radius); padding: var(--sp-2) var(--sp-3); overflow-wrap: anywhere; }
.a { display: grid; gap: var(--sp-2); }
.txt { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.plan { display: flex; align-items: center; gap: var(--sp-3); flex-wrap: wrap; border: 1px dashed var(--border-strong); border-radius: var(--radius); padding: var(--sp-2) var(--sp-3); }
.plan p { margin: 0; display: flex; gap: var(--sp-1); align-items: center; }
.model { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.ask { display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border-top: 1px solid var(--border); }
.ctx { margin: 0; }
</style>
