<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Copy, Check } from 'lucide-vue-next'
import { useToasts } from '@/composables/useToasts'

const props = defineProps<{ value: string; label?: string; multiline?: boolean }>()
const { t } = useI18n()
const { push } = useToasts()
const done = ref(false)

async function copy() {
  try {
    await navigator.clipboard.writeText(props.value)
    done.value = true
    push(t('common.copied'))
    setTimeout(() => (done.value = false), 1800)
  } catch {
    push(t('common.copy_failed'), 'danger')
  }
}
</script>

<template>
  <div class="copy">
    <span v-if="label" class="lbl">{{ label }}</span>
    <div class="box">
      <code class="val" :class="{ multi: multiline }">{{ value }}</code>
      <button type="button" class="btn" :aria-label="t('common.copy')" :title="t('common.copy')" @click="copy">
        <Check v-if="done" :size="16" aria-hidden="true" />
        <Copy v-else :size="16" aria-hidden="true" />
      </button>
    </div>
  </div>
</template>

<style scoped>
.copy { display: grid; gap: 0.25rem; min-width: 0; }
.lbl { font-size: var(--fs-s); color: var(--text-2); font-weight: 600; }
.box { display: flex; align-items: stretch; border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface-2); min-width: 0; }
.val { flex: 1; min-width: 0; padding: 0.55rem var(--sp-3); overflow-x: auto; white-space: nowrap; align-self: center; user-select: all; }
.val.multi { white-space: pre-wrap; word-break: break-all; }
.btn { flex: none; display: grid; place-items: center; width: var(--touch); border: 0; border-left: 1px solid var(--border); background: transparent; cursor: pointer; color: var(--text-2); border-radius: 0 var(--radius) var(--radius) 0; }
.btn:hover { background: var(--surface-3); color: var(--text); }
</style>
