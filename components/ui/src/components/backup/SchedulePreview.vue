<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CalendarClock } from 'lucide-vue-next'
import { nextRuns } from '@/utils/backupTargets'
import { formatDate } from '@/utils/format'

/** Visual preview of the next runs: a small timeline of the next 8 times (browser time; the server uses the schedule's time zone). */
const props = defineProps<{ cron: string; now?: Date }>()
const { t } = useI18n()
const runs = computed(() => nextRuns(props.cron, props.now ?? new Date(), 8))
const span = computed(() => (runs.value.length > 1 ? runs.value[runs.value.length - 1].getTime() - runs.value[0].getTime() : 1))
const left = (d: Date) => (runs.value.length > 1 ? ((d.getTime() - runs.value[0].getTime()) / span.value) * 100 : 0)
</script>

<template>
  <div class="prev" role="group" :aria-label="t('backuptargets.preview')">
    <p v-if="!runs.length" class="err small" role="alert">{{ t('backuptargets.err_cron') }}</p>
    <template v-else>
      <div class="line" aria-hidden="true"><span v-for="(r, i) in runs" :key="i" class="dot" :style="{ left: `${left(r)}%` }" /></div>
      <ol class="list">
        <li v-for="(r, i) in runs" :key="i"><CalendarClock :size="13" aria-hidden="true" /> <time :datetime="r.toISOString()">{{ formatDate(r.toISOString()) }}</time></li>
      </ol>
    </template>
  </div>
</template>

<style scoped>
.prev { display: grid; gap: var(--sp-2); }
.line { position: relative; height: 1.25rem; margin: 0 0.4rem; border-bottom: 2px solid var(--border-strong); }
.dot { position: absolute; bottom: -0.4rem; width: 0.75rem; height: 0.75rem; margin-left: -0.375rem; border-radius: 50%; background: var(--accent); border: 2px solid var(--surface); }
.list { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr)); font-size: 0.85rem; }
.list li { display: flex; gap: var(--sp-1); align-items: center; color: var(--text-2); }
</style>
