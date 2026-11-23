<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronLeft, ChevronRight } from 'lucide-vue-next'
import { pageCount } from '@/composables/useTable'

const props = defineProps<{ page: number; perPage: number; total: number }>()
const emit = defineEmits<{ 'update:page': [page: number] }>()
const { t } = useI18n()

const pages = computed(() => pageCount(props.total, props.perPage))
const from = computed(() => (props.total === 0 ? 0 : (props.page - 1) * props.perPage + 1))
const to = computed(() => Math.min(props.total, props.page * props.perPage))
</script>

<template>
  <nav class="pager" :aria-label="t('table.pagination')">
    <span class="info tabular" aria-live="polite">{{ t('table.range', { from, to, total }) }}</span>
    <div class="btns">
      <button type="button" class="pb" :disabled="page <= 1" :aria-label="t('table.prev')" @click="emit('update:page', page - 1)"><ChevronLeft :size="18" aria-hidden="true" /></button>
      <span class="cur tabular">{{ t('table.page_of', { page, pages }) }}</span>
      <button type="button" class="pb" :disabled="page >= pages" :aria-label="t('table.next')" @click="emit('update:page', page + 1)"><ChevronRight :size="18" aria-hidden="true" /></button>
    </div>
  </nav>
</template>

<style scoped>
.pager { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); flex-wrap: wrap; padding: var(--sp-2) var(--sp-4); border-top: 1px solid var(--border); font-size: var(--fs-s); color: var(--text-2); }
.btns { display: flex; align-items: center; gap: var(--sp-2); }
.pb { display: grid; place-items: center; width: var(--touch); height: 2.25rem; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); cursor: pointer; color: var(--text); }
.pb:disabled { opacity: 0.4; cursor: not-allowed; }
.pb:hover:not(:disabled) { background: var(--surface-2); }
</style>
