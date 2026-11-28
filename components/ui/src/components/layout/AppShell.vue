<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Menu, Search, Sparkles, PanelLeftClose, PanelLeftOpen, Hexagon, ArrowLeft } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { usePrefs } from '@/composables/usePrefs'
import { useDialogs } from '@/composables/useDialogs'
import { useShortcuts } from '@/composables/useShortcuts'
import { useCrumbState } from '@/composables/useCrumbs'
import { useObjectState, useTrailCrumbs } from '@/composables/useObjectContext'
import { CONTEXTS, contextOfRoute } from '@/navContext'
import { useNavCounts } from '@/composables/useNavCounts'
import { useContextNav } from '@/composables/useContextNav'
import { usePolling } from '@/composables/usePolling'
import IconButton from '@/components/ui/IconButton.vue'
import Breadcrumbs, { type Crumb } from '@/components/ui/Breadcrumbs.vue'
import Drawer from '@/components/ui/Drawer.vue'
import PlanConfirm from '@/components/ui/PlanConfirm.vue'
import PurgeNowDialog from '@/components/domain/PurgeNowDialog.vue'
import SecretDialog from '@/components/ui/SecretDialog.vue'
import ToastHost from '@/components/ui/ToastHost.vue'
import SidebarNav from './SidebarNav.vue'
import NotificationBell from './NotificationBell.vue'
import UserMenu from './UserMenu.vue'
import CommandPalette from './CommandPalette.vue'
import AssistantPanel from './AssistantPanel.vue'
import ImpersonationBanner from './ImpersonationBanner.vue'
import ImpersonateDialog from '@/components/domain/ImpersonateDialog.vue'
import { impersonateRequest } from '@/composables/useImpersonation'
import { isImpersonating } from '@/api/impersonation'
import BillingBanner from '@/components/domain/BillingBanner.vue'
import ReauthDialog from './ReauthDialog.vue'
import ApprovalDialog from './ApprovalDialog.vue'
import { reauthPrompt, approvalPrompt } from '@/api/gate'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { navGroups } = useAuth()
const { sidebarCollapsed, assistantOpen } = usePrefs()
const { planDialog, secretDialog, paletteOpen, closePlan, closeSecrets, purgeDialog, closePurge, startPurge } = useDialogs()
const { detailTitle, clear } = useCrumbState()
const trailCrumbs = useTrailCrumbs(t)
const { object: currentObject } = useObjectState()
const { refresh: refreshCounts } = useNavCounts()
usePolling(refreshCounts, 60_000)
const mod = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘' : 'Ctrl'

// Responsive: sidebar is a drawer below 900px, the assistant a side drawer below 1180px.
const narrow = ref(false)
const medium = ref(false)
const navOpen = ref(false)
let mqs: MediaQueryList[] = []
function sync() {
  narrow.value = mqs[0]?.matches ?? false
  medium.value = mqs[1]?.matches ?? false
}
onMounted(() => {
  mqs = [window.matchMedia('(max-width: 899px)'), window.matchMedia('(max-width: 1179px)')]
  mqs.forEach((m) => m.addEventListener('change', sync))
  sync()
})
onUnmounted(() => mqs.forEach((m) => m.removeEventListener('change', sync)))

useShortcuts({
  palette: () => { paletteOpen.value = true },
  go: (to) => { void router.push(to) },
  allowed: () => new Set(navGroups.value.flatMap((g) => g.items.map((i) => i.id))),
})

watch(() => route.fullPath, () => { navOpen.value = false })
router.afterEach((to, from) => { if (to.path !== from.path) clear() })

const crumbs = computed<Crumb[]>(() => {
  const list: Crumb[] = [{ label: t('nav.overview'), to: '/' }]
  const m = route.meta as { title?: string; parent?: { label: string; to: string }; detail?: boolean }
  const obj = currentObject.value
  const ctx = contextOfRoute(route)
  if (obj?.trail && ctx && m.detail) {
    // Abonnement > Projekt > Umgebung > Service > Bereich: the same chain on every page of the structure
    list.push(...trailCrumbs.value.map((c) => ({ label: c.label, to: c.to })))
    if (obj.crumbSection) list.push({ label: obj.name, to: CONTEXTS[ctx.type].base(ctx.id) }, { label: t(obj.crumbSection) })
    else list.push({ label: obj.name })
    return list
  }
  if (m.parent) list.push({ label: t(m.parent.label), to: m.parent.to })
  if (m.title && route.path !== '/') list.push({ label: m.detail ? detailTitle.value || t('common.loading') : t(m.title) })
  return list
})
watch(crumbs, (c) => { document.title = `${c[c.length - 1]?.label ?? ''} · ${t('app.name')}` }, { immediate: true })

// Mobile: the back button replaces the breadcrumbs; the top bar names the current location.
const { context, back, backLabel, location } = useContextNav()
const mobileBack = computed(() => {
  if (context.value && back.value) return { to: back.value.to, label: backLabel.value }
  const parent = (route.meta as { parent?: { label: string; to: string } }).parent
  return parent ? { to: parent.to, label: t('nav.ctx.back', { what: t(parent.label) }) } : null
})
const here = computed(() => location.value || crumbs.value[crumbs.value.length - 1]?.label || '')

const showAssistantAside = computed(() => assistantOpen.value && !medium.value)
const showAssistantDrawer = computed(() => assistantOpen.value && medium.value)
</script>

<template>
  <div class="shell" :class="{ collapsed: sidebarCollapsed && !narrow, 'with-asst': showAssistantAside }">
    <ImpersonationBanner v-if="isImpersonating" />
    <a class="skip-link" href="#main">{{ t('common.skip_to_content') }}</a>

    <aside v-if="!narrow" class="side">
      <RouterLink to="/" class="brand" :aria-label="t('app.name')"><Hexagon :size="22" aria-hidden="true" class="logo" /><span v-if="!sidebarCollapsed" class="name">{{ t('app.name') }}</span></RouterLink>
      <div class="scroll"><SidebarNav :collapsed="sidebarCollapsed" /></div>
      <div class="fold">
        <IconButton :icon="sidebarCollapsed ? PanelLeftOpen : PanelLeftClose" :label="sidebarCollapsed ? t('nav.expand') : t('nav.collapse')" @click="sidebarCollapsed = !sidebarCollapsed" />
      </div>
    </aside>
    <Drawer v-if="narrow && navOpen" :title="t('app.name')" side="left" @close="navOpen = false">
      <SidebarNav large @navigate="navOpen = false" />
    </Drawer>

    <div class="col">
      <header class="top">
        <IconButton v-if="narrow" :icon="Menu" :label="t('nav.open_menu')" @click="navOpen = true" />
        <p v-if="narrow" class="here">{{ here }}</p>
        <button v-if="!narrow" type="button" class="search" @click="paletteOpen = true">
          <Search :size="16" aria-hidden="true" />
          <span class="ph">{{ t('palette.placeholder') }}</span>
          <kbd class="keys">{{ mod }} K</kbd>
        </button>
        <div class="tools">
          <IconButton v-if="narrow" :icon="Search" :label="t('palette.placeholder')" @click="paletteOpen = true" />
          <IconButton :icon="Sparkles" :label="t('assistant.toggle')" :pressed="assistantOpen" @click="assistantOpen = !assistantOpen" />
          <NotificationBell />
          <UserMenu />
        </div>
      </header>
      <main id="main" class="main" tabindex="-1">
        <RouterLink v-if="narrow && mobileBack" :to="mobileBack.to" class="mback"><ArrowLeft :size="22" aria-hidden="true" /><span>{{ mobileBack.label }}</span></RouterLink>
        <Breadcrumbs v-else-if="!narrow && crumbs.length > 1" :items="crumbs" class="crumbs" />
        <BillingBanner class="billing-banner" />
        <RouterView />
      </main>
    </div>

    <aside v-if="showAssistantAside" class="asst"><AssistantPanel /></aside>
    <Drawer v-if="showAssistantDrawer" :title="t('assistant.title')" side="right" @close="assistantOpen = false"><AssistantPanel drawer /></Drawer>

    <CommandPalette v-if="paletteOpen" @close="paletteOpen = false" />
    <PurgeNowDialog v-if="purgeDialog" :spec="purgeDialog" @close="closePurge" />
    <PlanConfirm v-if="planDialog" :title="planDialog.title" :request="planDialog.request" :initial-plan="planDialog.initialPlan" :approval="planDialog.approval" :purge-now="planDialog.purgeNow" @purge-now="startPurge" @close="closePlan" @done="(j) => planDialog?.onDone?.(j)" />
    <SecretDialog v-if="secretDialog" :title="secretDialog.title" :secrets="secretDialog.secrets" :text="secretDialog.text" @close="closeSecrets" />
    <ImpersonateDialog v-if="impersonateRequest" :customer-id="impersonateRequest" @close="impersonateRequest = null" />
    <ReauthDialog v-if="reauthPrompt" :prompt="reauthPrompt" />
    <ApprovalDialog v-if="approvalPrompt" :key="approvalPrompt.id" :request="approvalPrompt" />
    <ToastHost />
  </div>
</template>

<style scoped>
.shell { display: grid; grid-template-columns: var(--sidebar-w) minmax(0, 1fr); min-height: 100dvh; }
.shell.collapsed { grid-template-columns: var(--sidebar-w-collapsed) minmax(0, 1fr); }
.shell.with-asst { grid-template-columns: var(--sidebar-w) minmax(0, 1fr) 24rem; }
.shell.collapsed.with-asst { grid-template-columns: var(--sidebar-w-collapsed) minmax(0, 1fr) 24rem; }
@media (max-width: 899px) { .shell, .shell.collapsed { grid-template-columns: minmax(0, 1fr); } }
@media (prefers-reduced-motion: no-preference) { .shell { transition: grid-template-columns 0.18s ease; } }
.side { position: sticky; top: var(--banner-h, 0px); height: calc(100dvh - var(--banner-h, 0px)); display: flex; flex-direction: column; background: var(--surface); border-right: 1px solid var(--border); }
.brand { color: inherit; text-decoration: none; display: flex; align-items: center; gap: var(--sp-3); height: var(--topbar-h); padding: 0 var(--sp-5); flex: none; font-weight: 700; letter-spacing: -0.01em; }
.collapsed .brand { justify-content: center; padding: 0; }
.logo { color: var(--accent); flex: none; }
.scroll { flex: 1; overflow-y: auto; }
.fold { padding: var(--sp-2) var(--sp-3); border-top: 1px solid var(--border); display: flex; }
.collapsed .fold { justify-content: center; }
.col { min-width: 0; display: flex; flex-direction: column; }
.top { position: sticky; top: var(--banner-h, 0px); z-index: 30; display: flex; align-items: center; gap: var(--sp-3); height: var(--topbar-h); padding: 0 var(--sp-5); background: var(--glass); backdrop-filter: var(--glass-blur); border-bottom: 1px solid var(--border); }
.search { flex: 1; max-width: 32rem; display: flex; align-items: center; gap: var(--sp-2); min-height: 2.5rem; padding: 0 var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); box-shadow: var(--shadow-1); color: var(--text-2); cursor: pointer; text-align: left; min-width: 0; transition: border-color var(--ease), box-shadow var(--ease); }
.search:hover { border-color: var(--border-strong); }
.ph { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.keys { display: none; color: var(--text-3); }
@media (min-width: 720px) { .keys { display: inline; } }
.tools { margin-left: auto; display: flex; align-items: center; gap: var(--sp-1); }
.main { padding: var(--sp-5) var(--sp-5) var(--sp-7); width: 100%; max-width: var(--page-w); margin: 0 auto; min-width: 0; outline: none; }
.crumbs { margin-bottom: var(--sp-3); display: block; }
.here { flex: 1; min-width: 0; margin: 0; font-weight: 650; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.mback { display: flex; align-items: center; gap: var(--sp-2); min-height: 3rem; margin-bottom: var(--sp-3); padding: 0 var(--sp-4); border-radius: var(--radius); background: var(--accent-soft); color: var(--accent); font-weight: 650; font-size: var(--fs-l); text-decoration: none; }
.mback span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.billing-banner { margin-bottom: var(--sp-4); }
@media (max-width: 600px) { .main { padding: var(--sp-4) var(--sp-4) var(--sp-6); } .top { padding: 0 var(--sp-2); gap: var(--sp-1); } }
.asst { position: sticky; top: var(--banner-h, 0px); height: calc(100dvh - var(--banner-h, 0px)); border-left: 1px solid var(--border); background: var(--surface); min-height: 0; }
</style>
