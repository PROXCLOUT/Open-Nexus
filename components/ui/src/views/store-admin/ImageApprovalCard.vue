<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, Clock, Copy, RefreshCw, ServerOff, ShieldAlert, ShieldCheck } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import LoadState from '@/components/domain/LoadState.vue'
import type { Tone } from '@/components/ui/Badge.vue'

/**
 * Step "Auf Server freigeben" of the publish flow for image templates (BC-04, ADR-0028). Every server keeps its OWN list of approved images; the panel
 * can only READ it (there is no button that approves). It shows per server whether the image is on the list and the one command the operator runs on
 * the server. Re-checking is a read.
 */
const props = defineProps<{ itemId: string; reloadKey?: number }>()
const emit = defineEmits<{ complete: [value: boolean] }>()
const { t } = useI18n()
const { push } = useToasts()

const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/system/store/items/{storeItemId}/image-approval', { params: { path: { storeItemId: props.itemId } } })))
watch(() => props.reloadKey, () => { void reload() })
const ready = computed(() => !!data.value)
// publishing needs the approval everywhere: tell the page, and look again every few seconds while a server is missing (the operator is typing the command on the server)
watch(() => data.value?.complete, (c) => { if (c !== undefined) emit('complete', c) }, { immediate: true })
const POLL_MS = 10_000
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => { timer = setInterval(() => { if (data.value && !data.value.complete && !loading.value) void reload() }, POLL_MS) })
onBeforeUnmount(() => clearInterval(timer))
// the exact servers that still need the command
const missing = computed(() => (data.value?.nodes ?? []).filter((n) => n.state !== 'approved').map((n) => n.name).join(', '))

const STATE: Record<string, { tone: Tone; icon: typeof Clock }> = {
  approved: { tone: 'ok', icon: CheckCircle2 },
  pending: { tone: 'warn', icon: Clock },
  insecure: { tone: 'danger', icon: ShieldAlert },
  unreachable: { tone: 'neutral', icon: ServerOff },
}
const copied = ref(false)
async function copy() {
  if (!data.value) return
  try {
    await navigator.clipboard.writeText(data.value.command)
    copied.value = true
    push(t('storeadmin.approval.copied'))
    setTimeout(() => { copied.value = false }, 1800)
  } catch { push(t('files.copy_failed'), 'danger') }
}
</script>

<template>
  <Card :title="t('storeadmin.approval.title')" data-test="image-approval">
    <template #actions>
      <Button variant="ghost" :icon="RefreshCw" :busy="loading" data-test="approval-recheck" @click="reload">{{ t('storeadmin.approval.recheck') }}</Button>
    </template>
    <div class="stack">
      <p class="row"><ShieldCheck :size="16" aria-hidden="true" /> <span>{{ t('storeadmin.approval.intro') }}</span></p>
      <HelpDisclosure :text="`${t('storeadmin.approval.help')}\n\n${t('storeadmin.approval.example', { at: '@' })}`" />
      <LoadState :loading="loading && !data" :error="error" :ready="ready" :lines="3" @retry="reload">
        <ol v-if="data" class="steps" data-test="approval-steps">
          <li>
            <strong>{{ t('storeadmin.approval.step_login') }}</strong>
            <p v-if="missing" class="muted small" data-test="approval-missing">{{ t('storeadmin.approval.step_login_where', { servers: missing }) }}</p>
          </li>
          <li>
            <strong>{{ t('storeadmin.approval.step_command') }}</strong>
            <div class="cmd row">
              <code data-test="approval-command">{{ data.command }}</code>
              <Button variant="ghost" :icon="Copy" data-test="approval-copy" @click="copy">{{ copied ? t('storeadmin.approval.copied') : t('storeadmin.approval.copy') }}</Button>
            </div>
            <p class="muted small" data-test="approval-verify">{{ t('storeadmin.approval.verify_digest') }}</p>
          </li>
          <li>
            <strong>{{ t('storeadmin.approval.step_check') }}</strong>
            <p v-if="data.nodes.length === 0" class="muted">{{ t('storeadmin.approval.no_nodes') }}</p>
            <ul v-else class="plain nodes">
              <li v-for="n in data.nodes" :key="n.id" class="row between" :data-test="`approval-node-${n.state}`">
                <span>{{ n.name }}</span>
                <Badge :tone="STATE[n.state]?.tone" :icon="STATE[n.state]?.icon">{{ t(`storeadmin.approval.state.${n.state}`) }}</Badge>
              </li>
            </ul>
            <p :class="data.complete ? 'ok' : 'muted'" role="status">{{ data.complete ? t('storeadmin.approval.complete') : t('storeadmin.approval.incomplete') }}</p>
          </li>
        </ol>
      </LoadState>
    </div>
  </Card>
</template>

<style scoped>
.cmd { align-items: center; gap: var(--sp-3); flex-wrap: wrap; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); }
.cmd code { overflow-wrap: anywhere; user-select: all; }
.steps { display: grid; gap: var(--sp-4); padding-left: 1.25rem; margin: 0; }
.steps > li { display: grid; gap: var(--sp-2); }
.nodes { display: grid; gap: var(--sp-2); }
.ok { color: var(--ok); margin: 0; }
</style>
