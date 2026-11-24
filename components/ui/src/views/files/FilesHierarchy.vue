<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Boxes, ChevronRight, FolderKanban, Home, Layers, Package } from 'lucide-vue-next'
import { api, query, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import LoadState from '@/components/domain/LoadState.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FileManager from '@/components/files/FileManager.vue'
import { loadStructure } from '@/views/structure/useStructure'

/**
 * File browser with the structure on top: /<Abonnement>/<Projekt>/<Umgebung>/<Service>/... The first four levels are virtual
 * folders (they map to the cells), below the service (or the environment root) the real files begin.
 * Location: `?sub=&project=&env=&service=` (service `-` = environment root); the file manager keeps `?path=&file=`.
 */
const props = defineProps<{ subscriptionId?: string }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { can } = useAuth()

const q = (k: string) => { const v = route.query[k]; return typeof v === 'string' ? v : '' }
const subId = computed(() => props.subscriptionId ?? q('sub'))
const projectId = computed(() => q('project'))
const envId = computed(() => q('env'))
const serviceId = computed(() => q('service'))

function go(next: { sub?: string; project?: string; env?: string; service?: string }) {
  const query: Record<string, string | undefined> = {}
  if (!props.subscriptionId) query.sub = next.sub
  query.project = next.project
  query.env = next.env
  query.service = next.service
  void router.push({ path: route.path, query })
}

const { data: subs, loading: subsLoading, error: subsError, reload: reloadSubs } = useLoad(async () => (props.subscriptionId ? [] : (await unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100, sort: 'name' }) } }))).items))
const { data: tree, loading, error, reload } = useLoad(async () => (subId.value ? loadStructure(subId.value) : []))

const subName = computed(() => (props.subscriptionId ? t('files.hier.this_subscription') : (subs.value ?? []).find((s) => s.id === subId.value)?.name ?? ''))
const project = computed(() => tree.value?.find((p) => p.id === projectId.value))
const env = computed(() => project.value?.environments.find((e) => e.id === envId.value))
const service = computed(() => env.value?.services.find((s) => s.id === serviceId.value))
const inFiles = computed(() => !!env.value && (serviceId.value === '-' || !!service.value))
const scope = computed(() => ({ environmentId: envId.value, serviceId: serviceId.value && serviceId.value !== '-' ? serviceId.value : null }))

interface Crumb { label: string; go?: () => void }
const crumbs = computed<Crumb[]>(() => {
  const list: Crumb[] = []
  if (!props.subscriptionId) list.push({ label: t('files.hier.root'), go: () => go({}) })
  if (subId.value && !props.subscriptionId) list.push({ label: subName.value, go: () => go({ sub: subId.value }) })
  if (project.value) list.push({ label: project.value.name, go: () => go({ sub: subId.value, project: project.value!.id }) })
  if (env.value) list.push({ label: env.value.name, go: () => go({ sub: subId.value, project: projectId.value, env: env.value!.id }) })
  if (inFiles.value) list.push({ label: service.value?.name ?? t('files.hier.env_root') })
  return list
})
const virtualPath = computed(() => `/${[subName.value && !props.subscriptionId ? subName.value : '', project.value?.name, env.value?.name, inFiles.value ? service.value?.name ?? '' : ''].filter(Boolean).join('/')}`)
</script>

<template>
  <div class="hier">
    <nav class="bar" :aria-label="t('files.hier.aria')">
      <Home :size="15" aria-hidden="true" />
      <template v-for="(c, i) in crumbs" :key="i">
        <ChevronRight v-if="i > 0" :size="14" class="sep" aria-hidden="true" />
        <button v-if="c.go && i < crumbs.length - 1" type="button" class="crumb" @click="c.go()">{{ c.label }}</button>
        <span v-else class="crumb here" :aria-current="i === crumbs.length - 1 ? 'location' : undefined">{{ c.label }}</span>
      </template>
      <code class="vpath muted">{{ virtualPath }}</code>
    </nav>

    <FileManager v-if="inFiles" :scope="scope" :can-write="can('files.write')" />

    <LoadState v-else :loading="(!subscriptionId && !subId ? subsLoading : loading)" :error="subsError || error" :ready="true" :lines="4" @retry="() => { reloadSubs(); reload() }">
      <ul v-if="!subId" class="plain list" :aria-label="t('files.hier.subscriptions')">
        <li v-for="s in subs" :key="s.id"><button type="button" class="row" @click="go({ sub: s.id })"><Package :size="18" aria-hidden="true" /><strong>{{ s.name }}</strong><span class="muted">{{ s.customerName }}</span></button></li>
        <EmptyState v-if="subs && subs.length === 0" :icon="Package" :title="t('files.hier.empty_title')" :text="t('files.hier.empty_text')" />
      </ul>
      <ul v-else-if="!project" class="plain list" :aria-label="t('files.hier.projects')">
        <li v-for="p in tree" :key="p.id"><button type="button" class="row" @click="go({ sub: subId, project: p.id })"><FolderKanban :size="18" aria-hidden="true" /><strong>{{ p.name }}</strong><span class="muted">{{ t(p.environments.length === 1 ? 'files.hier.n_envs_one' : 'files.hier.n_envs', { count: p.environments.length }) }}</span></button></li>
        <EmptyState v-if="tree && tree.length === 0" :icon="FolderKanban" :title="t('files.hier.no_projects')" :text="t('files.hier.empty_text')" />
      </ul>
      <ul v-else-if="!env" class="plain list" :aria-label="t('files.hier.environments')">
        <li v-for="e in project.environments" :key="e.id"><button type="button" class="row" @click="go({ sub: subId, project: projectId, env: e.id })"><Layers :size="18" aria-hidden="true" /><strong>{{ e.name }}</strong><span class="muted">{{ t(e.services.length === 1 ? 'files.hier.n_services_one' : 'files.hier.n_services', { count: e.services.length }) }}</span></button></li>
      </ul>
      <ul v-else class="plain list" :aria-label="t('files.hier.services')">
        <li><button type="button" class="row" @click="go({ sub: subId, project: projectId, env: envId, service: '-' })"><Home :size="18" aria-hidden="true" /><strong>{{ t('files.hier.env_root') }}</strong><span class="muted">{{ t('files.hier.env_root_hint') }}</span></button></li>
        <li v-for="s in env.services.filter((x) => x.kind !== 'database')" :key="s.id"><button type="button" class="row" @click="go({ sub: subId, project: projectId, env: envId, service: s.id })"><Boxes :size="18" aria-hidden="true" /><strong>{{ s.name }}</strong><span class="muted">{{ t(`services.kind.${s.kind}`) }}</span></button></li>
      </ul>
    </LoadState>
  </div>
</template>

<style scoped>
.hier { display: grid; gap: var(--sp-3); }
.bar { display: flex; align-items: center; flex-wrap: wrap; gap: var(--sp-1); }
.sep { color: var(--text-3); }
.crumb { all: unset; cursor: pointer; padding: 0.3rem 0.5rem; border-radius: var(--radius-s); color: var(--accent); }
button.crumb:hover { background: var(--accent-soft); }
.crumb:focus-visible { outline: 2px solid var(--focus); }
.crumb.here { cursor: default; color: var(--text); font-weight: 600; }
.vpath { margin-left: auto; font-size: var(--fs-s); }
.list { display: grid; gap: 0; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); overflow: hidden; }
.row { all: unset; box-sizing: border-box; width: 100%; display: flex; align-items: center; gap: var(--sp-3); min-height: 2.75rem; padding: 0 var(--sp-4); cursor: pointer; border-bottom: 1px solid var(--border); }
li:last-child .row { border-bottom: 0; }
.row:hover { background: var(--surface-2); }
.row:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.row .muted { margin-left: auto; font-size: var(--fs-s); }
</style>
