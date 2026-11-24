<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Sparkles } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import type { S } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import EvidenceList from '@/components/domain/EvidenceList.vue'
import LocationBadge from '@/components/domain/LocationBadge.vue'

/** "Was ist hier los?" for a failed job: the assistant explains it from the job's own data; it never acts. Hidden without KI permission. */
const props = defineProps<{ jobId: string }>()
const { t } = useI18n()
const { can } = useAuth()

const busy = ref(false)
const error = ref('')
const answer = ref<S['AssistantAnswer']>()

async function ask() {
  busy.value = true
  error.value = ''
  try {
    answer.value = await unwrap(api.POST('/assistant/ask', { body: { question: t('job.ask_ai_question'), context: { jobId: props.jobId } } }))
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <div v-if="can('ai.use')" class="ask">
    <Button v-if="!answer" size="s" variant="ghost" :icon="Sparkles" :busy="busy" @click="ask">{{ t('job.ask_ai') }}</Button>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <div v-if="answer" class="a" aria-live="polite">
      <p class="txt">{{ answer.answer }}</p>
      <EvidenceList v-if="answer.evidence.length" :items="answer.evidence" :label="t('assistant.evidence')" />
      <div class="model">
        <Badge tone="neutral" :icon="Sparkles">{{ answer.model.displayName }}</Badge>
        <LocationBadge :location="answer.model.location" :provider="answer.model.displayName" compact />
      </div>
      <p class="small faint">{{ t('job.ask_ai_note') }}</p>
    </div>
  </div>
</template>

<style scoped>
.ask { display: grid; gap: var(--sp-2); }
.a { display: grid; gap: var(--sp-2); }
.txt { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.model { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
</style>
