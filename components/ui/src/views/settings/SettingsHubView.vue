<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Search, X, ChevronRight, Clock, CornerDownRight } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { HUB_GROUPS, entryAvailable, entryTo, searchHub, visibleEntries, type HubEntry, type SettingsSnapshot } from '@/settings/registry'
import PageHeader from '@/components/domain/PageHeader.vue'
import Badge from '@/components/ui/Badge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'

/**
 * "Alle Einstellungen" (like Plesk "Tools & Settings"): every settings page of the operator on one page, grouped, with a one-line
 * status where it is cheap. The list comes from `settings/registry.ts`; entries whose route does not exist yet are shown disabled.
 * Search covers titles, descriptions and the individual setting keys of the schema; `/` focuses it.
 */
const { t, te } = useI18n()
const { can, singleOwner, modules } = useAuth()
const router = useRouter()

const settings = useLoad(() => unwrap(api.GET('/system/settings')).catch(() => null))
const schema = useLoad(() => unwrap(api.GET('/system/settings/schema')).catch(() => null))
const snapshot = computed(() => (settings.data.value ?? {}) as SettingsSnapshot)

const text = (key: string) => (te(key) ? t(key) : '')
const entries = computed(() => visibleEntries((c) => can(c), { singleOwner: singleOwner.value, modules: modules.value }))
const query = ref('')
const input = ref<HTMLInputElement | null>(null)

const searchable = computed(() =>
  (schema.data.value?.sections ?? []).flatMap((s) => s.fields.map((f) => ({ section: s.id, path: f.path, labelKey: f.labelKey, hintKey: f.hintKey }))),
)
const found = computed(() => searchHub(query.value, entries.value, searchable.value, text))
const searching = computed(() => query.value.trim().length > 0)
const shown = computed(() => found.value.entries)

const groups = computed(() => HUB_GROUPS.map((id) => ({ id, items: shown.value.filter((e) => e.group === id) })).filter((g) => g.items.length))
const available = (e: HubEntry) => entryAvailable(e, router)
const status = (e: HubEntry) => (available(e) && e.status && settings.data.value ? e.status(snapshot.value, (k, p) => t(k, p ?? {})) : null)

function onKey(e: KeyboardEvent) {
  const el = e.target as HTMLElement | null
  const typing = !!el && (['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) || el.isContentEditable)
  if (e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey) { e.preventDefault(); input.value?.focus() }
}
function onInputKey(e: KeyboardEvent) {
  if (e.key === 'Escape') { query.value = ''; input.value?.blur() }
  if (e.key === 'Enter') {
    const first = found.value.entries.find(available) ?? found.value.fields.find((f) => available(f.entry))?.entry
    if (first) void router.push(entryTo(first))
  }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <PageHeader :title="t('hub.title')" :subtitle="t('hub.subtitle')" />

  <div class="search" role="search">
    <Search :size="18" aria-hidden="true" class="mag" />
    <input
      ref="input" v-model="query" type="search" class="q" :placeholder="t('hub.search_placeholder')" :aria-label="t('hub.search')" autocomplete="off" spellcheck="false" @keydown="onInputKey"
    >
    <kbd v-if="!searching" class="kbd" aria-hidden="true">/</kbd>
    <button v-else type="button" class="clear" :aria-label="t('hub.search_clear')" @click="query = ''; input?.focus()"><X :size="16" aria-hidden="true" /></button>
  </div>
  <p class="sr-only" role="status" aria-live="polite">{{ searching ? t('hub.search_count', { count: shown.length + found.fields.length }) : '' }}</p>

  <div class="stack hub">
    <section v-for="g in groups" :key="g.id" :aria-labelledby="`hub-g-${g.id}`">
      <h2 :id="`hub-g-${g.id}`" class="gh">{{ t(`hub.group.${g.id}`) }}</h2>
      <ul class="plain tiles">
        <li v-for="e in g.items" :key="e.id">
          <component
            :is="available(e) ? 'a' : 'div'" class="tile" :class="{ off: !available(e) }" :href="available(e) ? router.resolve(entryTo(e)).href : undefined"
            :aria-disabled="available(e) ? undefined : 'true'" @click.prevent="available(e) && router.push(entryTo(e))"
          >
            <span class="ic" aria-hidden="true"><component :is="e.icon" :size="20" /></span>
            <span class="body">
              <span class="ti">{{ t(e.titleKey) }}<Badge v-if="!available(e)" tone="neutral" class="soon"><Clock :size="12" aria-hidden="true" /> {{ t('hub.soon') }}</Badge></span>
              <span class="de">{{ t(e.descKey) }}</span>
              <span v-if="status(e)" class="st mono">{{ status(e) }}</span>
            </span>
            <ChevronRight v-if="available(e)" :size="16" class="go" aria-hidden="true" />
          </component>
        </li>
      </ul>
    </section>

    <section v-if="searching && found.fields.length" aria-labelledby="hub-fields">
      <h2 id="hub-fields" class="gh">{{ t('hub.fields') }}</h2>
      <ul class="plain hits">
        <li v-for="f in found.fields" :key="`${f.entry.id}:${f.path}`">
          <RouterLink v-if="available(f.entry)" class="hit" :to="{ name: f.entry.route, params: f.entry.params, query: { ...f.entry.query, field: f.path } }">
            <CornerDownRight :size="14" aria-hidden="true" />
            <span class="hl">{{ text(f.labelKey) || f.path }}</span>
            <span class="muted small">{{ t(f.entry.titleKey) }}</span>
            <code class="path">{{ f.path }}</code>
          </RouterLink>
        </li>
      </ul>
    </section>

    <EmptyState v-if="searching && !groups.length && !found.fields.length" :icon="Search" :title="t('hub.no_results', { q: query })" :text="t('hub.no_results_hint')" />
  </div>
</template>

<style scoped>
.search { position: relative; display: flex; align-items: center; max-width: 36rem; margin-bottom: var(--sp-5); }
.mag { position: absolute; left: var(--sp-3); color: var(--text-3); pointer-events: none; }
.q { width: 100%; min-height: var(--touch); padding: 0 var(--sp-6) 0 calc(var(--sp-3) + 26px); border: 1px solid var(--border-strong, var(--border)); border-radius: var(--radius); background: var(--surface); color: var(--text); font: inherit; }
.q:focus-visible { outline: 2px solid var(--focus); outline-offset: 1px; }
.kbd { position: absolute; right: var(--sp-3); font-family: var(--mono-accent); font-size: var(--fs-s); color: var(--text-3); border: 1px solid var(--border); border-radius: var(--radius-s); padding: 0 0.4em; background: var(--surface-2); }
.clear { position: absolute; right: var(--sp-1); display: grid; place-items: center; width: var(--touch); height: var(--touch); border: 0; background: transparent; color: var(--text-2); cursor: pointer; border-radius: var(--radius); }
.clear:hover { color: var(--text); background: var(--surface-2); }
.hub { gap: var(--sp-6); }
.gh { font-size: var(--fs-s); letter-spacing: 0.04em; text-transform: uppercase; color: var(--text-2); margin: 0 0 var(--sp-3); font-weight: 650; }
.tiles { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fill, minmax(min(100%, 19rem), 1fr)); }
.tile { display: flex; align-items: flex-start; gap: var(--sp-3); height: 100%; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); color: var(--text); text-decoration: none; box-shadow: var(--hl), var(--shadow-1); transition: border-color var(--ease), transform var(--ease); min-width: 0; }
a.tile { cursor: pointer; }
a.tile:hover { border-color: var(--accent); }
a.tile:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.tile.off { opacity: 0.62; box-shadow: none; background: var(--surface-2); }
.ic { flex: none; display: grid; place-items: center; width: 2.25rem; height: 2.25rem; border-radius: var(--radius); background: var(--accent-soft); color: var(--accent); }
.off .ic { background: var(--surface-3, var(--surface-2)); color: var(--text-3); }
.body { display: grid; gap: 2px; min-width: 0; flex: 1; }
.ti { font-weight: 650; display: flex; flex-wrap: wrap; align-items: center; gap: var(--sp-2); }
.soon { font-weight: 600; }
.de { font-size: var(--fs-s); color: var(--text-2); }
.st { font-size: var(--fs-s); color: var(--accent); margin-top: 2px; overflow-wrap: anywhere; }
.go { flex: none; color: var(--text-3); align-self: center; }
.hits { display: grid; gap: 2px; max-width: 48rem; }
.hit { display: flex; align-items: center; gap: var(--sp-2); flex-wrap: wrap; min-height: var(--touch); padding: 0 var(--sp-3); border-radius: var(--radius); color: var(--text); text-decoration: none; }
.hit:hover { background: var(--surface-2); }
.hl { font-weight: 600; }
.path { margin-left: auto; font-size: var(--fs-s); color: var(--text-3); }
</style>
