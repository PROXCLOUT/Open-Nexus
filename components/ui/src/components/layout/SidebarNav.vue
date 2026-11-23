<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import { navLayout } from '@/nav'
import { contextOfRoute } from '@/navContext'
import { useObjectState } from '@/composables/useObjectContext'
import GlobalNav from './GlobalNav.vue'
import ContextNav from './ContextNav.vue'
import NavLink from './NavLink.vue'

/**
 * Sidebar = f(route): global level (short main list + "Mehr") or, inside an object (`meta.context`), the object's own
 * sections with "← Zurück zu <Eltern>" on top. Help and docs stay at the foot on both levels.
 */
defineProps<{ collapsed?: boolean; large?: boolean }>()
const emit = defineEmits<{ navigate: [] }>()
const { t } = useI18n()
const route = useRoute()
const { capabilities, simple } = useAuth()
const { object } = useObjectState()

const context = computed(() => contextOfRoute(route))
// Switching animation keyed by the object (not by section): moving between sections of one object does not animate.
const key = computed(() => (context.value ? `${context.value.type}:${context.value.id}` : 'global'))
const footer = computed(() => navLayout(capabilities.value, simple.value).footer)
const active = (to: string) => route.path === to || route.path.startsWith(`${to}/`)
const announce = computed(() => (context.value ? t('nav.ctx.sections', { name: object.value?.name ?? '' }) : t('common.navigation')))
</script>

<template>
  <div class="sb">
    <Transition name="ctx" mode="out-in">
      <ContextNav v-if="context" :key="key" :object="context" :collapsed="collapsed" :large="large" @navigate="emit('navigate')" />
      <GlobalNav v-else key="global" :collapsed="collapsed" @navigate="emit('navigate')" />
    </Transition>
    <p class="sr-only" role="status" aria-live="polite">{{ announce }}</p>
    <ul v-if="footer.length" class="plain foot">
      <li v-for="item in footer" :key="item.id">
        <NavLink :to="item.to" :icon="item.icon" :label="t(item.label)" :active="active(item.to)" :collapsed="collapsed" @navigate="emit('navigate')" />
      </li>
    </ul>
  </div>
</template>

<style scoped>
.sb { display: flex; flex-direction: column; min-height: 100%; }
.sb > :first-child { flex: 1; }
.foot { display: grid; gap: 2px; padding: var(--sp-2) var(--sp-3) var(--sp-3); border-top: 1px solid var(--border); }
@media (prefers-reduced-motion: no-preference) {
  .ctx-enter-active, .ctx-leave-active { transition: opacity 0.14s ease, transform 0.14s ease; }
  .ctx-enter-from { opacity: 0; transform: translateX(0.75rem); }
  .ctx-leave-to { opacity: 0; transform: translateX(-0.75rem); }
}
</style>
