<script setup lang="ts">
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { BookOpen, ListTree, Printer } from 'lucide-vue-next'
import type MiniSearch from 'minisearch'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/domain/PageHeader.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Drawer from '@/components/ui/Drawer.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import DocsAssets from '@/components/docs/DocsAssets.vue'
import DocsNav from '@/components/docs/DocsNav.vue'
import DocsSearch from '@/components/docs/DocsSearch.vue'
import DocsContent from '@/components/docs/DocsContent.vue'
import { docsUrl, loadDocs, searchDocs, visiblePages, type DocHit, type DocPage, type DocStatus, type DocsIndex } from '@/components/docs/docsData'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { isTechnical } = useAuth()

const index = shallowRef<DocsIndex | null>(null)
const search = shallowRef<MiniSearch | null>(null)
const failed = ref(false)
const query = ref('')
const drawer = ref(false)

onMounted(async () => {
  try {
    const d = await loadDocs()
    index.value = d.index
    search.value = d.search
  } catch {
    failed.value = true
  }
})

const pages = computed<DocPage[]>(() => visiblePages(index.value?.pages ?? [], isTechnical.value))
const pageId = computed(() => {
  const p = route.params.path
  const id = Array.isArray(p) ? p.join('/') : (p ?? '')
  return id || 'start'
})
const page = computed(() => pages.value.find((p) => p.id === pageId.value) ?? null)
const hash = computed(() => decodeURIComponent(route.hash.replace(/^#/, '')))
const hits = computed<DocHit[]>(() => (search.value ? searchDocs(search.value, pages.value, query.value) : []))

const TONE: Record<DocStatus, Tone> = { available: 'ok', wip: 'warn', planned: 'info', info: 'neutral' }
const toc = computed(() => page.value?.headings ?? [])

watch(page, (p) => { document.title = p ? `${p.title} · ${t('docs.title')}` : t('docs.title') }, { immediate: true })

function pick(h: DocHit) {
  query.value = ''
  void router.push(docsUrl(h.pageId, h.slug))
}
function goHeading(slug: string) {
  void router.push({ path: route.path, hash: `#${slug}` })
}
function print() { window.print() }
</script>

<template>
  <div class="docs">
    <PageHeader :title="t('docs.title')" :subtitle="t('docs.subtitle')">
      <Button :icon="Printer" variant="ghost" safe @click="print">{{ t('docs.print') }}</Button>
    </PageHeader>

    <div class="bar">
      <DocsSearch v-model:query="query" :hits="hits" @pick="pick" />
      <Button class="menu" :icon="ListTree" safe @click="drawer = true">{{ t('docs.nav.open') }}</Button>
    </div>

    <Drawer v-if="drawer" :title="t('docs.nav.label')" @close="drawer = false">
      <div class="drawer-nav"><DocsNav :pages="pages" :active-id="pageId" @navigate="drawer = false" /><DocsAssets /></div>
    </Drawer>

    <p v-if="failed" class="fail" role="alert">{{ t('docs.loadFailed') }}</p>
    <Skeleton v-else-if="!index" :lines="8" />
    <div v-else class="grid">
      <aside class="side">
        <DocsNav :pages="pages" :active-id="pageId" />
        <DocsAssets />
      </aside>

      <main id="docs-main" class="main">
        <template v-if="page">
          <div class="meta">
            <Badge v-if="page.status" :tone="TONE[page.status]">{{ t(`docs.status.${page.status}`) }}</Badge>
            <span v-if="page.stand" class="stand">{{ page.stand }}</span>
          </div>
          <DocsContent :html="page.html" :hash="hash" />
        </template>
        <EmptyState v-else :icon="BookOpen" :title="t('docs.notFound')" :text="t('docs.notFound.hint')" />
      </main>

      <nav v-if="toc.length" class="toc" :aria-label="t('docs.toc.title')">
        <h2>{{ t('docs.toc.title') }}</h2>
        <ul>
          <li v-for="h in toc" :key="h.slug" :class="`l${h.level}`">
            <a :href="`#${h.slug}`" :aria-current="hash === h.slug ? 'location' : undefined" @click.prevent="goHeading(h.slug)">{{ h.text }}</a>
          </li>
        </ul>
      </nav>
    </div>
  </div>
</template>

<style scoped>
.docs { max-width: var(--page-w); }
.bar { display: flex; gap: var(--sp-3); align-items: center; margin-bottom: var(--sp-4); }
.menu { display: none; }
.grid { display: grid; grid-template-columns: 16rem minmax(0, 1fr) 13rem; gap: var(--sp-6); align-items: start; }
.side, .toc { position: sticky; top: calc(var(--topbar-h) + var(--sp-3)); max-height: calc(100dvh - var(--topbar-h) - var(--sp-5)); overflow: auto; }
.main { min-width: 0; padding-bottom: var(--sp-7); }
.meta { display: flex; flex-wrap: wrap; align-items: center; gap: var(--sp-2); margin-bottom: var(--sp-3); }
.stand { color: var(--text-2); font-size: var(--fs-s); }
.fail { color: var(--danger); }
.toc h2 { margin: 0 0 var(--sp-2); font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-3); }
.toc ul { list-style: none; margin: 0; padding: 0; }
.toc a { display: block; padding: 0.2rem 0 0.2rem var(--sp-2); border-left: 2px solid var(--border); color: var(--text-2); font-size: var(--fs-s); text-decoration: none; }
.toc a:hover, .toc a[aria-current] { color: var(--accent); border-left-color: var(--accent); }
.toc a:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.toc .l3 a { padding-left: var(--sp-4); }
.drawer-nav { padding: var(--sp-3); }

@media (max-width: 1180px) {
  .grid { grid-template-columns: 15rem minmax(0, 1fr); }
  .toc { display: none; }
}
@media (max-width: 860px) {
  .grid { grid-template-columns: minmax(0, 1fr); }
  .side { display: none; }
  .menu { display: inline-flex; }
}
@media print {
  .bar, .side, .toc, :deep(.page-title .actions) { display: none; }
  .grid { display: block; }
}
</style>
