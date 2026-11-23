<script setup lang="ts">
import type { Component } from 'vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Loader2 } from 'lucide-vue-next'
import { viewOnly } from '@/api/impersonation'

const props = withDefaults(defineProps<{
  variant?: 'primary' | 'secondary' | 'ghost' | 'danger'
  size?: 'm' | 's'
  busy?: boolean
  disabled?: boolean
  icon?: Component
  to?: string
  /** External link (opens in a new tab) */
  href?: string
  type?: 'button' | 'submit'
  /** Not a write action: stays usable while an operator only views a customer's portal. */
  safe?: boolean
}>(), { variant: 'secondary', size: 'm', type: 'button' })
const { t } = useI18n()
// Impersonation in view mode: actions that change something are disabled up front (primary, danger and submit buttons).
const blocked = computed(() => viewOnly.value && !props.safe && !props.to && !props.href && (props.type === 'submit' || props.variant === 'primary' || props.variant === 'danger'))
</script>

<template>
  <component
    :is="to ? 'RouterLink' : href ? 'a' : 'button'" :to="to" :href="href" :target="href ? '_blank' : undefined" :rel="href ? 'noopener noreferrer' : undefined" :type="to || href ? undefined : type"
    class="btn" :class="[`v-${variant}`, `s-${size}`, { busy }]" :disabled="to || href ? undefined : disabled || busy || blocked" :aria-busy="busy || undefined" :title="blocked ? t('impersonation.blocked') : undefined"
  >
    <Loader2 v-if="busy" :size="16" class="spin" aria-hidden="true" />
    <component :is="icon" v-else-if="icon" :size="16" aria-hidden="true" />
    <span v-if="$slots.default" class="label"><slot /></span>
  </component>
</template>

<style scoped>
.btn { display: inline-flex; align-items: center; justify-content: center; gap: var(--sp-2); min-height: var(--control-h); padding: 0 var(--sp-4);
  border-radius: var(--radius); border: 1px solid var(--border-strong); background: var(--surface); color: var(--text); font-weight: 600; font-size: var(--fs);
  cursor: pointer; text-decoration: none; white-space: nowrap; transition: background var(--ease), border-color var(--ease), filter var(--ease), box-shadow var(--ease); box-shadow: var(--shadow-1); }
.btn:hover:not(:disabled) { background: var(--surface-2); }
.s-s { min-height: 2rem; padding: 0 var(--sp-3); font-size: var(--fs-s); }
@media (pointer: coarse) { .btn { min-height: var(--touch); } }
.v-primary { background: var(--accent-fill); border-color: var(--accent-fill); color: var(--on-accent); }
.v-primary:hover:not(:disabled) { background: var(--accent-fill); filter: brightness(1.1); }
.v-danger { background: var(--surface); border-color: var(--danger); color: var(--danger); }
.v-danger:hover:not(:disabled) { background: color-mix(in srgb, var(--danger) 10%, var(--surface)); }
.btn:active:not(:disabled) { transform: translateY(0.5px); }
.v-ghost { border-color: transparent; background: transparent; box-shadow: none; }
.btn:disabled { opacity: 0.55; cursor: not-allowed; }
.spin { animation: spin 0.9s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
</style>
