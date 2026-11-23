<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuth, type ViewName } from '@/composables/useAuth'
import { useNotifications } from '@/composables/useNotifications'
import { NAV } from '@/nav'
import NotificationBell from './NotificationBell.vue'
import UserMenu from './UserMenu.vue'
import ToastHost from './ToastHost.vue'
import CommandPalette from './CommandPalette.vue'
import Button from './Button.vue'

const props = defineProps<{ view: ViewName }>()
const { t } = useI18n()
const { views } = useAuth()
const { unread } = useNotifications()

const palette = ref(false)

function onKey(e: KeyboardEvent) {
  if (props.view === 'workbench' && e.key.toLowerCase() === 'k' && (e.ctrlKey || e.metaKey)) {
    e.preventDefault()
    palette.value = true
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

const securityUpdate = () => unread.value.some((n) => n.key === 'update.security_available')
const navActive = (to: string) => (to === `/${props.view}` ? '' : 'active')
</script>

<template>
  <div class="shell" :data-view="view">
    <a class="skip-link" href="#main">{{ t('common.skip_to_content') }}</a>
    <header class="top">
      <strong class="brand">{{ t('app.name') }}</strong>
      <nav v-if="views.length > 1" :aria-label="t('common.views')" class="switcher row">
        <RouterLink v-for="v in views" :key="v" :to="`/${v}`" :class="{ current: v === view }" :aria-current="v === view ? 'true' : undefined">{{ t(`view.${v}`) }}</RouterLink>
      </nav>
      <span class="grow" />
      <Button v-if="view === 'workbench'" variant="ghost" @click="palette = true">{{ t('workbench.palette.open') }}</Button>
      <NotificationBell />
      <UserMenu />
    </header>
    <nav class="side" :aria-label="t('common.navigation')">
      <RouterLink v-for="item in NAV[view]" :key="item.to" :to="item.to" :active-class="navActive(item.to)" exact-active-class="active">{{ t(item.label) }}</RouterLink>
    </nav>
    <main id="main" tabindex="-1">
      <div v-if="view === 'operator' && securityUpdate()" class="banner tone-danger" role="alert">
        <strong>{{ t('operator.security_banner') }}</strong>
        <Button variant="danger" to="/operator/updates">{{ t('operator.security_banner_action') }}</Button>
      </div>
      <RouterView />
    </main>
    <CommandPalette v-if="palette" @close="palette = false" />
    <ToastHost />
  </div>
</template>

<style scoped>
.shell { min-height: 100vh; display: grid; grid-template-columns: 1fr; grid-template-rows: auto auto 1fr; }
.top { display: flex; gap: .75rem; align-items: center; flex-wrap: wrap; padding: .5rem 1rem; background: var(--surface); border-bottom: 1px solid var(--border); position: relative; z-index: 10; }
.brand { font-size: 1.1em; }
.switcher a { padding: .25rem .75rem; border-radius: 999px; text-decoration: none; min-height: var(--control-h); display: inline-flex; align-items: center; }
.switcher a.current { background: var(--primary); color: var(--on-primary); font-weight: 600; }
.side { display: flex; flex-wrap: wrap; gap: .25rem; padding: .5rem 1rem; background: var(--surface); border-bottom: 1px solid var(--border); }
.side a { padding: .25rem .9rem; border-radius: calc(var(--radius) * .7); text-decoration: none; color: var(--text); min-height: var(--control-h); display: inline-flex; align-items: center; }
.side a.active { background: var(--surface-2); font-weight: 700; box-shadow: inset 0 -3px 0 var(--primary); }
main { padding: 1.25rem 1rem 4rem; max-width: 70rem; width: 100%; margin-inline: auto; display: grid; gap: var(--gap); align-content: start; }
main:focus { outline: none; }
@media (min-width: 56rem) {
  .shell { grid-template-columns: 14rem 1fr; grid-template-rows: auto 1fr; }
  .top { grid-column: 1 / -1; }
  .side { flex-direction: column; border-bottom: 0; border-right: 1px solid var(--border); padding: 1rem .75rem; }
  main { padding-inline: 2rem; }
}
</style>
