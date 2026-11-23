<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ScanEye, UserRoundCog, ArrowLeft } from 'lucide-vue-next'
import { formatCountdown, secondsLeft } from '@/api/impersonation'
import { returnToOperator, useImpersonation } from '@/composables/useImpersonation'
import Button from '@/components/ui/Button.vue'

/** Persistent, non-dismissible banner while an operator uses the portal as a customer. Counts down and returns automatically. */
const { t } = useI18n()
const { impersonation } = useImpersonation()
const left = ref(0)
const busy = ref(false)
const el = useTemplateRef<HTMLElement>('el')
let timer: ReturnType<typeof setInterval> | undefined
let ro: ResizeObserver | undefined
let leaving = false

async function tick() {
  const s = impersonation.value
  if (!s) return
  left.value = secondsLeft(s.expiresAt)
  if (left.value <= 0 && !leaving) { leaving = true; await returnToOperator('expired'); leaving = false }
}
async function back() {
  busy.value = true
  try { leaving = true; await returnToOperator('manual') } finally { busy.value = false; leaving = false }
}

const view = computed(() => impersonation.value?.mode === 'view')
onMounted(() => {
  void tick()
  timer = setInterval(() => void tick(), 1000)
  if (typeof ResizeObserver !== 'undefined' && el.value) {
    ro = new ResizeObserver(() => document.documentElement.style.setProperty('--banner-h', `${el.value?.offsetHeight ?? 0}px`))
    ro.observe(el.value)
  }
})
onUnmounted(() => { clearInterval(timer); ro?.disconnect(); document.documentElement.style.removeProperty('--banner-h') })
watch(impersonation, () => { void tick() })
</script>

<template>
  <div v-if="impersonation" ref="el" class="imp" role="status" aria-live="off" data-test="impersonation-banner">
    <component :is="view ? ScanEye : UserRoundCog" :size="20" aria-hidden="true" class="ic" />
    <p class="msg">
      <strong>{{ t('impersonation.banner', { name: impersonation.target.name, customer: impersonation.target.customerName }) }}</strong>
      <span class="mode">{{ view ? t('impersonation.mode_view_short') : t('impersonation.mode_act_short') }}</span>
      <span class="why">{{ t('impersonation.banner_reason', { reason: impersonation.reason }) }}</span>
    </p>
    <span class="time" :aria-label="t('impersonation.remaining', { time: formatCountdown(left) })">{{ t('impersonation.remaining', { time: formatCountdown(left) }) }}</span>
    <Button size="s" :icon="ArrowLeft" :busy="busy" safe @click="back">{{ t('impersonation.back') }}</Button>
  </div>
</template>

<style scoped>
.imp { position: sticky; top: 0; z-index: 70; grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: var(--sp-2) var(--sp-4);
  padding: var(--sp-2) var(--sp-4); padding-top: max(var(--sp-2), env(safe-area-inset-top, 0px)); background: #1f1300; color: #ffe9b8; border-bottom: 3px solid #f5a524; }
.ic { flex: none; color: #f5a524; }
.msg { margin: 0; flex: 1 1 18rem; display: flex; flex-wrap: wrap; gap: 0 var(--sp-3); align-items: baseline; min-width: 0; }
.mode { font-weight: 700; color: #f5a524; text-transform: uppercase; font-size: var(--fs-xs); letter-spacing: 0.04em; }
.why { color: #f3d9a0; font-size: var(--fs-s); overflow-wrap: anywhere; }
.time { font-variant-numeric: tabular-nums; font-weight: 700; }
.imp :deep(.btn) { background: #ffe9b8; color: #1f1300; border-color: #ffe9b8; }
</style>
