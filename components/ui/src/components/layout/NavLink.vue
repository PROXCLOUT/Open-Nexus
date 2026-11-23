<script setup lang="ts">
import type { Component } from 'vue'
import { useI18n } from 'vue-i18n'

/** One sidebar row: icon, label, optional counter (number) and optional status dot; icon only when `collapsed`. */
defineProps<{
  to: string; icon: Component; label: string; active?: boolean; collapsed?: boolean
  count?: number; dot?: 'ok' | 'warn' | 'danger'
}>()
const emit = defineEmits<{ navigate: [] }>()
const { t } = useI18n()
</script>

<template>
  <RouterLink :to="to" class="item" :class="{ on: active, collapsed }" :aria-current="active ? 'page' : undefined" :title="collapsed ? label : undefined" @click="emit('navigate')">
    <component :is="icon" :size="18" aria-hidden="true" class="ic" />
    <span class="lb" :class="{ 'sr-only': collapsed }">{{ label }}</span>
    <span v-if="dot" class="sdot" :class="`d-${dot}`"><span class="sr-only">{{ t(`nav.ctx.dot_${dot}`) }}</span></span>
    <span v-if="count" class="count" :class="{ dot: collapsed }">
      <span aria-hidden="true">{{ collapsed ? '' : count > 99 ? '99+' : count }}</span>
      <span class="sr-only">{{ t('nav.badge', { count }) }}</span>
    </span>
  </RouterLink>
</template>

<style scoped>
.item { position: relative; display: flex; align-items: center; gap: var(--sp-3); min-height: 2.5rem; padding: 0 var(--sp-3); border-radius: var(--radius); color: var(--text-2); text-decoration: none; font-weight: 500; transition: background var(--ease), color var(--ease); }
.item:hover { background: var(--surface-2); color: var(--text); }
.item.on { background: var(--accent-soft); color: var(--accent); }
.item.on::before { content: ''; position: absolute; left: -0.75rem; top: 0.5rem; bottom: 0.5rem; width: 3px; border-radius: 0 3px 3px 0; background: var(--accent); }
.ic { flex: none; }
.lb { flex: 1; min-width: 0; line-height: 1.25; }
.count { flex: none; min-width: 1.35rem; padding: 0 0.4rem; border-radius: 999px; background: var(--accent-fill); color: var(--on-accent); font-size: var(--fs-xs); font-weight: 700; text-align: center; line-height: 1.35rem; font-variant-numeric: tabular-nums; }
.sdot { flex: none; width: 0.55rem; height: 0.55rem; border-radius: 50%; background: var(--ok); }
.sdot.d-warn { background: var(--warn); }
.sdot.d-danger { background: var(--danger); }
.item.collapsed { justify-content: center; padding: 0; min-height: var(--touch); }
.item.collapsed .count.dot { position: absolute; top: 0.55rem; right: 0.7rem; min-width: 0.6rem; width: 0.6rem; height: 0.6rem; padding: 0; line-height: 0; border: 2px solid var(--surface); box-sizing: content-box; }
.item.collapsed .sdot { position: absolute; top: 0.55rem; right: 0.8rem; }
</style>
