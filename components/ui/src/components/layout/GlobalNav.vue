<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { ChevronDown, Ellipsis } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { useNavCounts } from '@/composables/useNavCounts'
import { navLayout } from '@/nav'
import NavLink from './NavLink.vue'

/** Global level: short main list, rarely used areas under "Mehr" (opens by itself when the current page lives there). */
const props = defineProps<{ collapsed?: boolean }>()
const emit = defineEmits<{ navigate: [] }>()
const { t } = useI18n()
const route = useRoute()
const { capabilities, simple, singleOwner, modules } = useAuth()
const { badges } = useNavCounts()

const layout = computed(() => navLayout(capabilities.value, simple.value, { singleOwner: singleOwner.value, modules: modules.value }))
const moreItems = computed(() => layout.value.more.flatMap((g) => g.items))

function active(to: string) {
  return to === '/' ? route.path === '/' : route.path === to || route.path.startsWith(`${to}/`)
}
const inMore = computed(() => moreItems.value.some((i) => active(i.to)))
const moreBadge = computed(() => moreItems.value.reduce((n, i) => n + (badges.value[i.id] ?? 0), 0))
const open = ref(false)
watch(inMore, (v) => { if (v) open.value = true }, { immediate: true })
const shown = computed(() => open.value || (props.collapsed === true && inMore.value))
// the current page lives under "Mehr": keep it visible in the scrolling sidebar (long operator list)
const box = ref<HTMLElement | null>(null)
function revealCurrent() {
  void nextTick(() => box.value?.querySelector('[aria-current="page"]')?.scrollIntoView?.({ block: 'nearest' }))
}
onMounted(revealCurrent)
watch(() => route.path, revealCurrent)
</script>

<template>
  <nav :aria-label="t('common.navigation')" class="nav" :class="{ collapsed }">
    <ul class="plain">
      <li v-for="item in layout.main" :key="item.id">
        <NavLink :to="item.to" :icon="item.icon" :label="t(item.label)" :active="active(item.to)" :collapsed="collapsed" :count="badges[item.id]" @navigate="emit('navigate')" />
      </li>
    </ul>
    <template v-if="layout.more.length">
      <button type="button" class="more" :class="{ collapsed }" :aria-expanded="shown" aria-controls="nav-more" :title="collapsed ? t('nav.more') : undefined" @click="open = !open">
        <Ellipsis :size="18" aria-hidden="true" class="ic" />
        <span class="lb" :class="{ 'sr-only': collapsed }">{{ t('nav.more') }}</span>
        <span v-if="moreBadge && !shown" class="count" :class="{ dot: collapsed }"><span aria-hidden="true">{{ collapsed ? '' : moreBadge > 99 ? '99+' : moreBadge }}</span><span class="sr-only">{{ t('nav.badge', { count: moreBadge }) }}</span></span>
        <ChevronDown v-if="!collapsed" :size="16" aria-hidden="true" class="chev" :class="{ up: shown }" />
      </button>
      <div v-show="shown" id="nav-more" ref="box" class="morebox">
        <section v-for="(g, i) in layout.more" :key="g.id" class="group" :class="{ op: g.operator }">
          <h2 v-if="g.operator && !layout.more[i - 1]?.operator" class="gt operator" :class="{ sr: collapsed }">{{ t('nav.operator') }}</h2>
          <h3 class="gt sub" :class="{ sr: collapsed }">{{ t(g.label) }}</h3>
          <ul class="plain">
            <li v-for="item in g.items" :key="item.id">
              <NavLink :to="item.to" :icon="item.icon" :label="t(item.label)" :active="active(item.to)" :collapsed="collapsed" :count="badges[item.id]" @navigate="emit('navigate')" />
            </li>
          </ul>
        </section>
      </div>
    </template>
  </nav>
</template>

<style scoped>
.nav { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--sp-2); padding: var(--sp-3) var(--sp-3) var(--sp-2); align-content: start; }
ul { display: grid; gap: 2px; }
.more { all: unset; box-sizing: border-box; width: 100%; position: relative; display: flex; align-items: center; gap: var(--sp-3); min-height: 2.5rem; padding: 0 var(--sp-3); border-radius: var(--radius); color: var(--text-2); font-weight: 500; cursor: pointer; transition: background var(--ease), color var(--ease); }
.more:hover { background: var(--surface-2); color: var(--text); }
.more:focus-visible { outline: 2px solid var(--focus); outline-offset: 1px; }
.lb { flex: 1; min-width: 0; }
.chev { transition: transform var(--ease); }
.chev.up { transform: rotate(180deg); }
.count { flex: none; min-width: 1.35rem; padding: 0 0.4rem; border-radius: 999px; background: var(--accent-fill); color: var(--on-accent); font-size: var(--fs-xs); font-weight: 700; text-align: center; line-height: 1.35rem; font-variant-numeric: tabular-nums; }
.more.collapsed { justify-content: center; padding: 0; min-height: var(--touch); }
.more.collapsed .count.dot { position: absolute; top: 0.55rem; right: 0.7rem; min-width: 0.6rem; width: 0.6rem; height: 0.6rem; padding: 0; line-height: 0; }
.morebox { display: grid; gap: var(--sp-3); padding-top: var(--sp-2); border-top: 1px solid var(--border); margin-top: var(--sp-1); }
.gt { font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-3); font-weight: 650; padding: 0 var(--sp-3) var(--sp-1); margin: 0; }
.gt.operator { color: var(--accent); border-top: 1px solid var(--border); padding-top: var(--sp-3); }
.gt.sub { font-weight: 600; text-transform: none; letter-spacing: 0; font-size: var(--fs-sm); }
.group.op .gt.sub { padding-left: var(--sp-3); }
.gt.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
</style>
