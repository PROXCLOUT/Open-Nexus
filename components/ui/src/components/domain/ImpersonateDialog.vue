<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Hourglass, ScanEye, UserRoundCog } from 'lucide-vue-next'
import { startImpersonation, type ImpersonationMode } from '@/api/impersonation'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { enterCustomerPortal } from '@/composables/useImpersonation'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import Skeleton from '@/components/ui/Skeleton.vue'

/**
 * "Als Kunde ansehen": an operator opens the portal exactly as one customer user sees it. Needs a reason, is limited in time,
 * is visible to the customer and audited. Reauth is requested by the global interceptor when the session is created.
 */
const props = defineProps<{ customerId: string; userId?: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const route = useRoute()

const users = ref<{ userId: string; name: string | null; email: string; role: string }[] | null>(null)
const userId = ref(props.userId ?? '')
const mode = ref<ImpersonationMode>('view')
const reason = ref('')
const minutes = ref(30)
const busy = ref(false)
const error = ref('')
const pending = ref(false)

onMounted(async () => {
  try {
    const res = await unwrap(api.GET('/customers/{customerId}/users', { params: { path: { customerId: props.customerId } } }))
    const list = (res as unknown as { items?: typeof users.value }).items ?? (res as unknown as typeof users.value) ?? []
    users.value = (list ?? []).filter((u) => (u as { status?: string }).status !== 'invited')
    if (!userId.value) userId.value = users.value.find((u) => u.role === 'owner')?.userId ?? users.value[0]?.userId ?? ''
  } catch (e) {
    error.value = errorMessage(e)
    users.value = []
  }
})

const options = computed(() => (users.value ?? []).map((u) => ({ value: u.userId, label: `${u.name ?? u.email} (${u.email})` })))
const reasonError = computed(() => (reason.value.length > 0 && reason.value.trim().length < 10 ? t('impersonation.reason_short') : ''))
const valid = computed(() => !!userId.value && reason.value.trim().length >= 10 && reason.value.length <= 500)
const steps: HowStep[] = [
  { id: 'reason', label: t('impersonation.step_reason'), icon: UserRoundCog },
  { id: 'reauth', label: t('impersonation.step_reauth'), icon: ScanEye },
  { id: 'portal', label: t('impersonation.step_portal'), icon: ScanEye },
]

async function submit() {
  if (!valid.value) return
  busy.value = true
  error.value = ''
  try {
    const s = await startImpersonation({ targetUserId: userId.value, reason: reason.value.trim(), mode: mode.value, durationMinutes: minutes.value })
    if (s.status === 'pending_approval') { pending.value = true; return }
    await enterCustomerPortal(s, route.fullPath)
    emit('close')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog :title="t('impersonation.title')" @close="emit('close')">
    <template v-if="pending">
      <p class="wait"><Hourglass :size="20" aria-hidden="true" /> <strong>{{ t('impersonation.pending_title') }}</strong></p>
      <p class="muted">{{ t('impersonation.pending_text') }}</p>
    </template>
    <form v-else id="imp-form" class="form" @submit.prevent="submit">
      <StepIntro :what="t('impersonation.what')" :next="t('impersonation.next')" />
      <HowItWorks :steps="steps" :label="t('impersonation.title')" />
      <Skeleton v-if="!users" :lines="2" />
      <SelectField
        v-else v-model="userId" required :label="t('impersonation.user')" :options="options"
        :hint="t('impersonation.user_hint')" :help="t('impersonation.user_help')" :example="t('impersonation.user_example')"
      />
      <fieldset class="modes">
        <legend>{{ t('impersonation.mode') }}</legend>
        <label class="mode" :class="{ on: mode === 'view' }">
          <input v-model="mode" type="radio" value="view" class="sr-only" />
          <ScanEye :size="20" aria-hidden="true" />
          <span><strong>{{ t('impersonation.mode_view') }}</strong><small>{{ t('impersonation.mode_view_text') }}</small></span>
        </label>
        <label class="mode" :class="{ on: mode === 'act' }">
          <input v-model="mode" type="radio" value="act" class="sr-only" />
          <UserRoundCog :size="20" aria-hidden="true" />
          <span><strong>{{ t('impersonation.mode_act') }}</strong><small>{{ t('impersonation.mode_act_text') }}</small></span>
        </label>
      </fieldset>
      <TextField
        v-model="reason" multiline :rows="3" required :label="t('impersonation.reason')" :error="reasonError"
        :hint="t('impersonation.reason_hint')" :help="t('impersonation.reason_help')" :example="t('impersonation.reason_example')"
      />
      <Field v-slot="{ id, describedby }" :label="t('impersonation.duration', { minutes })" :hint="t('impersonation.duration_hint')" :help="t('impersonation.duration_help')" :example="t('impersonation.duration_example')">
        <input :id="id" v-model.number="minutes" type="range" min="5" max="60" step="5" :aria-describedby="describedby" />
      </Field>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </form>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ pending ? t('common.close') : t('common.cancel') }}</Button>
      <Button v-if="!pending" variant="primary" type="submit" form="imp-form" :busy="busy" :disabled="!valid" safe>{{ t('impersonation.start') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.modes { display: grid; gap: var(--sp-2); border: 0; padding: 0; margin: 0; }
legend { font-weight: 600; font-size: var(--fs-s); margin-bottom: var(--sp-1); }
.mode { display: flex; gap: var(--sp-3); align-items: flex-start; padding: var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); cursor: pointer; }
.mode span { display: grid; gap: 2px; }
.mode small { color: var(--text-2); }
.mode.on { border-color: var(--accent); background: var(--accent-soft); }
.mode:has(input:focus-visible) { outline: 2px solid var(--focus); outline-offset: 2px; }
.wait { display: flex; gap: var(--sp-2); align-items: center; margin: 0; }
input[type=range] { width: 100%; }
</style>
