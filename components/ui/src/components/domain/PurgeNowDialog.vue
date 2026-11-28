<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, Flame, KeyRound } from 'lucide-vue-next'
import { purgeNowApproval, purgeNowRequest, type PurgeNowSpec } from '@/composables/usePurgeNow'
import { useToasts } from '@/composables/useToasts'
import { useDeletionPolicy } from '@/composables/useDeletionPolicy'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import PlanConfirm from '@/components/ui/PlanConfirm.vue'

/**
 * "Endgültig löschen" (operator with `system.purge`): reason and the typed name first, then the plan (what exactly is destroyed), then the
 * re-authentication and, where nexusd wants it, the second signature with a passkey. Nothing is executed before the last confirmation.
 */
const props = defineProps<{ spec: PurgeNowSpec }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const { push } = useToasts()
const { policy, reasonRequired } = useDeletionPolicy()
const reason = ref('')
const typed = ref('')
const planning = ref(false)

const nameMatches = computed(() => typed.value.trim().toLowerCase() === props.spec.name.toLowerCase())
const valid = computed(() => (reason.value.trim().length >= 3 || (!reasonRequired.value && reason.value.trim() === '')) && nameMatches.value)
const typedError = computed(() => (typed.value && !nameMatches.value ? t('purge.name_mismatch') : ''))
const request = computed(() => purgeNowRequest(props.spec, { reason: reason.value.trim(), confirmName: typed.value.trim() }))

function done() {
  push(t('purge.done', { name: props.spec.name }))
  props.spec.onDone?.()
  emit('done')
}
</script>

<template>
  <PlanConfirm v-if="planning" :title="t('purge.title', { name: spec.name })" :request="request" :approval="purgeNowApproval(spec)" policy-handled @close="emit('close')" @done="done" />
  <Dialog v-else :title="t('purge.title', { name: spec.name })" @close="emit('close')">
    <p class="warn"><AlertTriangle :size="18" aria-hidden="true" /> <strong>{{ t(`purge.warning.${spec.kind}`) }}</strong></p>
    <p class="muted">{{ t('purge.intro') }}</p>
    <TextField
      v-model="reason" multiline :rows="3" :required="reasonRequired" :label="t('purge.reason')" :hint="t('purge.reason_hint')" :help="t('purge.reason_help')" :example="t('purge.reason_example')"
      :placeholder="t('purge.reason_example')"
    />
    <TextField
      v-model="typed" required mono :label="t('purge.type_name', { name: spec.name })" :hint="t('purge.type_name_hint')" :help="t('purge.type_name_help')" :example="spec.name"
      :placeholder="spec.name" :error="typedError" autocomplete="off"
    />
    <p v-if="policy?.operator" class="why muted small" data-test="deletion-policy">
      <KeyRound :size="14" aria-hidden="true" /> {{ t(reasonRequired ? 'deletion.policy.reason_required' : 'deletion.policy.reason_optional') }} {{ t(policy.confirmMethod === 'passkey' ? 'deletion.policy.method_passkey' : 'deletion.policy.method_password') }}
    </p>
    <p class="why muted small"><KeyRound :size="14" aria-hidden="true" /> {{ t('purge.why_second_signature') }}</p>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button variant="danger" :icon="Flame" :disabled="!valid" @click="planning = true">{{ t('purge.show_plan') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--danger); margin: 0; }
.why { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; }
</style>
