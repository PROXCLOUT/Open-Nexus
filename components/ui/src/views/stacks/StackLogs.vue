<script setup lang="ts">
import { computed, nextTick, onUnmounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Pause, Play, RefreshCw, ShieldAlert } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import { ansiSegments } from '@/utils/ansi'
import type { ComposeStack, LogLine } from '@/api/types'

/** Log of ONE Compose service (like the logs of a service). The output of an image is data: it is shown as text, never interpreted. */
const props = defineProps<{ stack: ComposeStack }>()
const { t, d } = useI18n()

const names = computed(() => [...new Set([...Object.keys(props.stack.config?.services ?? {}), ...(props.stack.inspection?.services ?? []).map((s) => s.name)])])
const service = ref(names.value[0] ?? '')
const count = ref('200')
const follow = ref(false)
const lines = ref<LogLine[]>([])
const loading = ref(false)
const error = ref('')
const truncated = ref(false)
const box = useTemplateRef<HTMLElement>('box')
let timer: ReturnType<typeof setInterval> | undefined

async function load() {
  if (!service.value) return
  loading.value = lines.value.length === 0
  try {
    const res = await unwrap(api.GET('/stacks/{stackId}/logs', { params: { path: { stackId: props.stack.id }, query: { service: service.value, lines: Number(count.value) } } }))
    lines.value = res.items
    truncated.value = !!res.truncated
    error.value = ''
    if (follow.value) { await nextTick(); box.value?.scrollTo({ top: box.value.scrollHeight }) }
  } catch (e) { error.value = errorMessage(e); lines.value = [] } finally { loading.value = false }
}
void load()
watch([service, count], () => { lines.value = []; void load() })
watch(follow, (on) => {
  clearInterval(timer)
  if (on) timer = setInterval(() => { if (document.visibilityState !== 'hidden') void load() }, 3000)
})
onUnmounted(() => clearInterval(timer))
</script>

<template>
  <div class="stack" data-test="stack-logs">
    <div class="row between">
      <div class="row">
        <SelectField v-model="service" :label="t('stacks.logs.service')" :options="names.map((n) => ({ value: n, label: n }))" />
        <SelectField v-model="count" :label="t('logs.lines')" :options="['100', '200', '500', '1000'].map((v) => ({ value: v, label: v }))" />
        <Switch v-model="follow" :label="t('logs.follow')" />
      </div>
      <Button :icon="RefreshCw" @click="load">{{ t('common.refresh') }}</Button>
    </div>
    <p class="small faint row" role="note"><ShieldAlert :size="12" aria-hidden="true" /> {{ t('logs.untrusted') }}</p>
    <LoadState :loading="loading" :error="error" :ready="!loading" :lines="8" @retry="load">
      <div ref="box" class="log" tabindex="0" role="log" :aria-label="t('logs.title')">
        <p v-if="!lines.length" class="pad">{{ t('logs.empty') }}</p>
        <div v-for="(l, i) in lines" :key="i" class="ln" :class="`st-${l.stream}`">
          <time v-if="l.time" :datetime="l.time" class="tm">{{ d(new Date(l.time), 'time') }}</time>
          <span class="tx"><span v-for="(seg, j) in ansiSegments(l.text)" :key="j" :class="seg.classes">{{ seg.text }}</span></span>
        </div>
      </div>
      <p v-if="truncated" class="small faint">{{ t('logs.truncated') }}</p>
      <p v-if="follow" class="small faint row"><Play :size="12" aria-hidden="true" /> {{ t('logs.following') }}</p>
      <p v-else class="small faint row"><Pause :size="12" aria-hidden="true" /> {{ t('logs.paused') }}</p>
    </LoadState>
  </div>
</template>

<style scoped>
.log { background: #0f1317; color: #e6e8ea; border-radius: var(--radius); padding: var(--sp-3); max-height: 32rem; min-height: 10rem; overflow: auto; font-family: var(--mono); font-size: 0.78rem; line-height: 1.5; }
.ln { display: grid; grid-template-columns: auto 1fr; gap: var(--sp-3); }
.ln:not(:has(.tm)) { grid-template-columns: 1fr; }
.tm { color: #8b95a1; white-space: nowrap; }
.tx { white-space: pre-wrap; overflow-wrap: anywhere; }
.st-stderr .tx { color: #ff9b93; }
.st-system .tx { color: #8bb8ff; }
.pad { padding: var(--sp-3); margin: 0; color: #b5bcc4; }
.ansi-black { color: #8b95a1; } .ansi-red { color: #ff7b72; } .ansi-green { color: #7ee787; } .ansi-yellow { color: #e3b341; }
.ansi-blue { color: #79c0ff; } .ansi-magenta { color: #d2a8ff; } .ansi-cyan { color: #76e3ea; } .ansi-white { color: #e6e8ea; }
.ansi-bright-black { color: #a5aeb8; } .ansi-bright-red { color: #ffa198; } .ansi-bright-green { color: #a6f0b0; } .ansi-bright-yellow { color: #f2cc60; }
.ansi-bright-blue { color: #a5d6ff; } .ansi-bright-magenta { color: #e2c5ff; } .ansi-bright-cyan { color: #b3f0ff; } .ansi-bright-white { color: #ffffff; }
.ansi-bold { font-weight: 700; } .ansi-dim { opacity: 0.65; } .ansi-italic { font-style: italic; } .ansi-underline { text-decoration: underline; }
</style>
