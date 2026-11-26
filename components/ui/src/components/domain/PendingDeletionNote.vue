<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Trash2 } from 'lucide-vue-next'
import type { S } from '../../api/types'
import { pendingDeletionRows } from '../../utils/pendingDeletion'

/** Under the usage bars: what sits in the grace period (deleted environments/projects) and therefore does not count against the limits. */
const props = defineProps<{ usage: S['Usage'] | undefined }>()
const { t } = useI18n()
const rows = computed(() => pendingDeletionRows(props.usage))
</script>

<template>
  <section v-if="rows.length" class="pending" data-test="pending-deletion" :aria-label="t('limits.pending.title')">
    <h4><Trash2 :size="15" aria-hidden="true" /> {{ t('limits.pending.title') }}</h4>
    <ul class="plain">
      <li v-for="r in rows" :key="r.key"><span>{{ t(`limits.pending.${r.key}`) }}</span> <strong class="tabular">{{ r.count }}</strong></li>
    </ul>
    <p class="hint">{{ t('limits.pending.hint') }}</p>
  </section>
</template>

<style scoped>
.pending { margin-top: var(--sp-4); padding-top: var(--sp-3); border-top: 1px dashed var(--border); display: grid; gap: var(--sp-2); }
h4 { margin: 0; display: flex; align-items: center; gap: 0.4rem; font-size: var(--fs-s); color: var(--text-2); }
ul { display: flex; flex-wrap: wrap; gap: var(--sp-2) var(--sp-4); margin: 0; padding: 0; list-style: none; font-size: var(--fs-s); color: var(--text-2); }
.hint { margin: 0; font-size: var(--fs-s); color: var(--text-3); }
</style>
