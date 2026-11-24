<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import type { Plan, S } from '@/api/types'

/**
 * Warteschlangen-Aktion mit Plan und Bestaetigung: erst ohne `confirm` aufrufen (Plan anzeigen),
 * dann mit `confirm: true` ausfuehren. Die Antwort ist hier kein Job, sondern {action, affected}.
 */
const props = defineProps<{ serverId: string; action: 'delete' | 'flush'; ids?: string[]; title: string }>()
const emit = defineEmits<{ close: []; done: [result: S['MailQueueActionResult']] }>()
const { t } = useI18n()

const plan = ref<Plan>()
const error = ref('')
const busy = ref(false)

const isPlan = (x: unknown): x is Plan => !!x && Array.isArray((x as Plan).steps)

async function call(confirm: boolean) {
  busy.value = true
  error.value = ''
  try {
    const body = { action: props.action, ...(props.action === 'delete' ? { ids: props.ids } : {}), confirm }
    const res = await unwrap(api.POST('/mail/servers/{mailServerId}/queue/actions', { params: { path: { mailServerId: props.serverId } }, body }))
    if (isPlan(res)) plan.value = res
    else emit('done', res as S['MailQueueActionResult'])
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
onMounted(() => call(false))
</script>

<template>
  <Dialog :title="title" @close="emit('close')">
    <Skeleton v-if="!plan && !error" :lines="3" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template v-if="plan">
      <p class="muted">{{ t('plan.intro') }}</p>
      <PlanSteps :plan="plan" />
      <p v-if="plan.destructive" class="warn"><AlertTriangle :size="16" aria-hidden="true" /> <strong>{{ t('plan.destructive_warning') }}</strong></p>
    </template>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button v-if="plan" :variant="plan.destructive ? 'danger' : 'primary'" :busy="busy" @click="call(true)">{{ t('plan.confirm') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--danger); margin: 0; }
</style>
