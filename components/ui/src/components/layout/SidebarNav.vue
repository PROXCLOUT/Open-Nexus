<script setup lang="ts">
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import { useNavCounts } from '@/composables/useNavCounts'

/** Grouped navigation derived from capabilities. `collapsed` shows icons only (labels stay available to screen readers and as tooltips). */
defineProps<{ collapsed?: boolean }>()
const emit = defineEmits<{ navigate: [] }>()
const { t } = useI18n()
const route = useRoute()
const { navGroups } = useAuth()
const { badges } = useNavCounts()

function active(to: string) {
  return to === '/' ? route.path === '/' : route.path === to || route.path.startsWith(`${to}/`)
}
</script>

<template>
  <nav :aria-label="t('common.navigation')" class="nav" :class="{ collapsed }">
    <section v-for="g in navGroups" :key="g.id" class="group">
      <h2 class="gt" :class="{ sr: collapsed }">{{ t(g.label) }}</h2>
      <ul class="plain">
        <li v-for="item in g.items" :key="item.id">
          <RouterLink :to="item.to" class="item" :class="{ on: active(item.to) }" :aria-current="active(item.to) ? 'page' : undefined" :title="collapsed ? t(item.label) : undefined" @click="emit('navigate')">
            <component :is="item.icon" :size="18" aria-hidden="true" class="ic" />
            <span class="lb" :class="{ 'sr-only': collapsed }">{{ t(item.label) }}</span>
            <span v-if="badges[item.id]" class="count" :class="{ dot: collapsed }">
              <span aria-hidden="true">{{ collapsed ? '' : badges[item.id] > 99 ? '99+' : badges[item.id] }}</span>
              <span class="sr-only">{{ t('nav.badge', { count: badges[item.id] }) }}</span>
            </span>
          </RouterLink>
        </li>
      </ul>
    </section>
  </nav>
</template>

<style scoped>
.nav { display: grid; gap: var(--sp-4); padding: var(--sp-3) var(--sp-3) var(--sp-4); }
.gt { font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-3); font-weight: 650; padding: 0 var(--sp-3) var(--sp-1); margin: 0; }
.gt.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
ul { display: grid; gap: 2px; }
.item { position: relative; display: flex; align-items: center; gap: var(--sp-3); min-height: 2.5rem; padding: 0 var(--sp-3); border-radius: var(--radius); color: var(--text-2); text-decoration: none; font-weight: 500; transition: background var(--ease), color var(--ease); }
.item:hover { background: var(--surface-2); color: var(--text); }
.item.on { background: var(--accent-soft); color: var(--accent); }
.item.on::before { content: ''; position: absolute; left: -0.75rem; top: 0.5rem; bottom: 0.5rem; width: 3px; border-radius: 0 3px 3px 0; background: var(--accent); }
.ic { flex: none; }
.lb { flex: 1; min-width: 0; line-height: 1.25; }
.count { flex: none; min-width: 1.35rem; padding: 0 0.4rem; border-radius: 999px; background: var(--accent-fill); color: var(--on-accent); font-size: var(--fs-xs); font-weight: 700; text-align: center; line-height: 1.35rem; font-variant-numeric: tabular-nums; }
.collapsed .item { justify-content: center; padding: 0; min-height: var(--touch); }
.collapsed .count.dot { position: absolute; top: 0.55rem; right: 0.7rem; min-width: 0.6rem; width: 0.6rem; height: 0.6rem; padding: 0; line-height: 0; border: 2px solid var(--surface); box-sizing: content-box; }
.collapsed .group + .group { border-top: 1px solid var(--border); padding-top: var(--sp-3); }
</style>
