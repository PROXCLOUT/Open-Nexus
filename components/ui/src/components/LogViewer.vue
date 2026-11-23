<script setup lang="ts">
import { nextTick, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import type { LogLine } from '@/api/types'

const props = defineProps<{ siteId: string }>()
const { t, d } = useI18n()

const lines = ref<LogLine[]>([])
const error = ref('')
const pre = useTemplateRef<HTMLElement>('pre')

usePolling(async () => {
  try {
    lines.value = await unwrap(api.GET('/sites/{siteId}/logs', { params: { path: { siteId: props.siteId }, query: { lines: 200 } } }))
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
    return
  }
  await nextTick()
  if (pre.value) pre.value.scrollTop = pre.value.scrollHeight
}, 3000)
</script>

<template>
  <p v-if="error" role="alert" class="error-text">{{ error }}</p>
  <!-- Log text is data: rendered only through text interpolation, never as HTML. -->
  <pre ref="pre" class="log" tabindex="0" :aria-label="t('workbench.logs.title')"><template v-if="lines.length"><span v-for="(l, i) in lines" :key="i" :class="l.stream">{{ l.time ? d(new Date(l.time), 'long') + ' ' : '' }}{{ l.stream === 'stderr' ? '[' + l.stream + '] ' : '' }}{{ l.text }}
</span></template><template v-else>{{ t('workbench.logs.empty') }}</template></pre>
</template>

<style scoped>
.error-text { color: var(--danger); }
</style>
