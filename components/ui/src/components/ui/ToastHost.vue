<script setup lang="ts">
import { CheckCircle2, XCircle, Info, X } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useToasts } from '@/composables/useToasts'

const { toasts, dismiss } = useToasts()
const { t } = useI18n()
const icons = { ok: CheckCircle2, danger: XCircle, info: Info }
</script>

<template>
  <div class="host" role="region" aria-live="polite" :aria-label="t('toast.region')">
    <div v-for="toast in toasts" :key="toast.id" class="toast" :class="`t-${toast.tone}`" :role="toast.tone === 'danger' ? 'alert' : 'status'">
      <component :is="icons[toast.tone]" :size="18" aria-hidden="true" class="ic" />
      <span class="msg">{{ toast.message }}</span>
      <button v-if="toast.action" type="button" class="act" @click="toast.action.run(); dismiss(toast.id)">{{ toast.action.label }}</button>
      <button type="button" class="x" :aria-label="t('common.close')" @click="dismiss(toast.id)"><X :size="16" aria-hidden="true" /></button>
    </div>
  </div>
</template>

<style scoped>
.host { position: fixed; z-index: 400; right: var(--sp-4); bottom: var(--sp-4); display: grid; gap: var(--sp-2); width: min(24rem, calc(100vw - 2rem)); pointer-events: none; }
.toast { pointer-events: auto; display: flex; align-items: flex-start; gap: var(--sp-3); padding: var(--sp-3) var(--sp-4); background: var(--surface); border: 1px solid var(--border); border-left: 4px solid var(--tone); border-radius: var(--radius); box-shadow: var(--shadow-2); animation: in 0.18s ease-out; }
.ic { color: var(--tone); flex: none; margin-top: 2px; }
.msg { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.x { border: 0; background: transparent; cursor: pointer; color: var(--text-2); padding: 0.2rem; border-radius: var(--radius-s); }
.act { border: 0; background: transparent; cursor: pointer; color: var(--accent); font: inherit; font-weight: 600; padding: 0.1rem 0.4rem; border-radius: var(--radius-s); }
.act:hover { background: var(--accent-soft); }
.t-ok { --tone: var(--ok); } .t-danger { --tone: var(--danger); } .t-info { --tone: var(--info); }
@keyframes in { from { transform: translateY(0.5rem); opacity: 0; } }
</style>
