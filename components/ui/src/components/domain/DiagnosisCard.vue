<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { TriangleAlert, ArrowRightCircle, LifeBuoy, Globe } from 'lucide-vue-next'
import { rawCall } from '@/api/client'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import EvidenceList from './EvidenceList.vue'
import Button from '@/components/ui/Button.vue'
import type { Job, S } from '@/api/types'

/**
 * N13: every known error state shows cause in one sentence, evidence and a next step with a button.
 * Customers without developer role read the `.simple` variants and get no raw evidence unless asked.
 * `nextStep.call` is a normal API request: it runs through plan and confirmation, never silently.
 */
const props = defineProps<{ diagnosis: S['ErrorDiagnosis']; compact?: boolean }>()
const emit = defineEmits<{ done: [job: Job] }>()
const { t, te } = useI18n()
const { simple, can } = useAuth()
const { confirmPlan } = useDialogs()

function text(key: string, params: Record<string, unknown> | undefined, fallback: string): string {
  const k = simple.value && te(`${key}.simple`) ? `${key}.simple` : te(key) ? key : fallback
  return t(k, params ?? {})
}
const cause = computed(() => text(props.diagnosis.causeKey, props.diagnosis.params, 'error_state.unknown.cause'))
const next = computed(() => text(props.diagnosis.nextStep.key, { ...props.diagnosis.params, ...props.diagnosis.nextStep.params }, 'error_state.unknown.next'))
const call = computed(() => props.diagnosis.nextStep.call)
const toHelp = computed(() => !call.value && /help|unknown/.test(`${props.diagnosis.nextStep.actionId}${props.diagnosis.state}`))
// No call because the zone is not managed by a DNS provider yet (found on the first real host: mail DNS could not be set
// automatically and nothing told the operator why): operators who may connect a provider get the way there.
const toDnsSetup = computed(() => !call.value && props.diagnosis.nextStep.actionId === 'mail.dns.publish' && can('dns.provider.read'))
const evidence = computed(() => (simple.value ? [] : props.diagnosis.evidence))

function run() {
  const c = call.value
  if (!c?.method || !c.path) return
  confirmPlan({
    title: next.value,
    request: (confirm) => rawCall(c.method ?? 'POST', c.path ?? '', { ...(c.body ?? {}), confirm }),
    onDone: (job) => emit('done', job),
  })
}
</script>

<template>
  <section class="diag" :class="{ compact }" :aria-label="t('diag.title')" data-test="diagnosis">
    <h3 class="cause"><TriangleAlert :size="18" aria-hidden="true" /> <span class="sr-only">{{ t('diag.cause') }}: </span>{{ cause }}</h3>
    <div v-if="evidence.length && !compact" class="evi">
      <p class="small muted">{{ t('diag.evidence') }}</p>
      <EvidenceList :items="evidence" :label="t('diag.evidence')" />
    </div>
    <div class="next">
      <p><ArrowRightCircle :size="18" aria-hidden="true" /> <span><strong>{{ t('diag.next') }}</strong> {{ next }}</span></p>
      <Button v-if="call" variant="primary" size="s" @click="run">{{ t('diag.do_it') }}</Button>
      <Button v-else-if="toDnsSetup" size="s" :icon="Globe" to="/system/dns" data-test="diag-dns-setup">{{ t('diag.connect_dns') }}</Button>
      <Button v-else-if="toHelp" size="s" :icon="LifeBuoy" to="/help">{{ t('diag.ask_help') }}</Button>
    </div>
  </section>
</template>

<style scoped>
.diag { display: grid; gap: var(--sp-3); padding: var(--sp-4); border: 1px solid color-mix(in srgb, var(--danger) 45%, var(--border)); border-radius: var(--radius); background: color-mix(in srgb, var(--danger) 6%, var(--surface)); }
.diag.compact { padding: var(--sp-3); gap: var(--sp-2); }
.cause { display: flex; gap: var(--sp-2); align-items: flex-start; font-size: var(--fs); color: var(--danger); margin: 0; }
.cause svg { flex: none; margin-top: 0.15rem; }
.evi p { margin: 0 0 var(--sp-1); }
.next { display: flex; gap: var(--sp-3); align-items: center; justify-content: space-between; flex-wrap: wrap; }
.next p { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; flex: 1 1 16rem; }
.next svg { flex: none; color: var(--accent); margin-top: 0.1rem; }
</style>
