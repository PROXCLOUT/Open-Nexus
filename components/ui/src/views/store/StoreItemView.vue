<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Gift, Tag, Download, Plus, BadgeCheck, ShieldCheck, Users, Wrench } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useCrumbTitle } from '@/composables/useCrumbs'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import ExtensionPermissionList from '@/components/domain/ExtensionPermissionList.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import { priceBadge } from '@/utils/storePrice'
import Button from '@/components/ui/Button.vue'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'
import LocalInstallFields from '@/components/store/LocalInstallFields.vue'
import { inputValues, type InputField } from '@/components/store/storeAdmin'

/** Store entry: manifest facts, permissions in plain words and the install flow (project choice, explicit acceptance, plan). */
const props = defineProps<{ id: string }>()
const { t, te } = useI18n()
const router = useRouter()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const { data: item, loading, error, reload } = useLoad(() => unwrap(api.GET('/store/{storeItemId}', { params: { path: { storeItemId: props.id } } })))
useCrumbTitle(computed(() => item.value?.name))

const manifest = computed(() => item.value?.manifest ?? null)
const permissions = computed(() => manifest.value?.permissions ?? [])
const egress = computed(() => manifest.value?.network?.egress ?? [])
const projectId = ref('')
const accepted = ref(false)
const trustIcon = { official: BadgeCheck, verified: ShieldCheck, community: Users, local: Wrench } as const
const description = computed(() => (item.value && !item.value.description && te(item.value.descriptionKey) ? t(item.value.descriptionKey) : ''))
const isLocal = computed(() => item.value?.trust === 'local')
const localFields = computed(() => (isLocal.value ? (item.value?.inputs ?? []) as unknown as InputField[] : []))
const environmentId = ref('')
const values = ref<Record<string, string | boolean>>({})
const hasScripts = computed(() => isLocal.value)
const canInstall = computed(() => item.value?.kind === 'extension' && can('extension.manage'))

const activeProject = (p: S['Project']) => p.status === 'active'

function install() {
  const it = item.value
  if (!it || !projectId.value) return
  const target = projectId.value
  confirmPlan({
    title: t('store.install_title', { name: it.name }),
    request: (confirm) => api.POST('/projects/{projectId}/extensions', {
      params: { path: { projectId: target } },
      body: {
        confirm, storeItemId: it.id, version: it.version, acceptPermissions: permissions.value, acceptEgress: egress.value,
        ...(isLocal.value ? { environmentId: environmentId.value || undefined, inputs: inputValues(values.value, localFields.value) } : {}),
      },
    }),
    onDone: () => { push(t('store.installed', { name: it.name })); void router.push(`/projects/${target}?tab=extensions`) },
  })
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!item" :lines="5" @retry="reload">
    <template v-if="item">
      <PageHeader :title="item.name" :subtitle="description || undefined">
        <template #status>
          <Badge :tone="item.trust === 'community' ? 'warn' : item.trust === 'local' ? 'neutral' : 'ok'" :icon="trustIcon[item.trust]">{{ t(`store.trust.${item.trust}`) }}</Badge>
          <Badge>{{ t(`store.kind.${item.kind}`) }}</Badge>
          <Badge :tone="priceBadge(item.pricing).tone" :icon="priceBadge(item.pricing).tone === 'ok' ? Gift : Tag">{{ t(priceBadge(item.pricing).key, priceBadge(item.pricing).params) }}</Badge>
          <s v-if="priceBadge(item.pricing).struck" class="small muted">{{ priceBadge(item.pricing).struck }}</s>
        </template>
        <template #meta>
          <dl class="facts">
            <div><dt>{{ t('store.version') }}</dt><dd>{{ item.version }}</dd></div>
            <div><dt>{{ t('store.category_label') }}</dt><dd>{{ t(`store.category.${item.category}`) }}</dd></div>
            <div v-if="item.publisher"><dt>{{ t('store.publisher') }}</dt><dd>{{ item.publisher }}</dd></div>
            <div v-if="manifest"><dt>{{ t('store.class_label') }}</dt><dd>{{ t(`store.class.${manifest.class}`) }}</dd></div>
          </dl>
        </template>
        <Button v-if="item.kind === 'template' && can('service.manage')" variant="primary" :icon="Plus" :to="`/services/new?catalog=${item.id}`">{{ t('store.use_template') }}</Button>
      </PageHeader>

      <p v-if="item.description" class="desc">{{ item.description }}</p>
      <p v-if="item.trust === 'community'" class="warn" role="note">{{ simple ? t('store.community_warning.simple') : t('store.community_warning') }}</p>

      <div class="layout-side">
        <div class="stack">
          <Card v-if="manifest" :title="t('extension.permissions')">
            <p class="muted">{{ simple ? t('extension.permissions_intro.simple') : t('extension.permissions_intro') }}</p>
            <ExtensionPermissionList :permissions="permissions" :egress="egress" />
          </Card>
          <Card v-else-if="item.minResources || item.databases" :title="t('store.needs')">
            <dl class="kv">
              <template v-if="item.minResources?.memoryMB"><dt>{{ t('limits.memoryMB') }}</dt><dd>{{ item.minResources.memoryMB }} {{ 'MB' }}</dd></template>
              <template v-if="item.minResources?.diskGB"><dt>{{ t('limits.diskGB') }}</dt><dd>{{ item.minResources.diskGB }} {{ 'GB' }}</dd></template>
              <template v-if="item.databases"><dt>{{ t('limits.maxDatabases') }}</dt><dd>{{ item.databases }}</dd></template>
            </dl>
          </Card>

          <Card v-if="canInstall" :title="t('store.install')">
            <StepIntro :what="t('store.install_what')" :next="t('store.install_next')" />
            <form class="form top" @submit.prevent="install">
              <EntityPicker
                v-model="projectId" kind="project" required :label="t('store.install_project')" :empty="t('common.choose')" :hint="t('store.install_project_hint')"
                :help="t('store.install_project_help')" :example="t('store.install_project_example')" :filter="activeProject"
                @loaded="(l) => { if (l.length === 1) projectId = (l[0] as S['Project']).id }"
              />
              <LocalInstallFields v-if="isLocal" v-model:environment-id="environmentId" v-model:values="values" :project-id="projectId" :fields="localFields" :has-scripts="hasScripts" />
              <label class="accept">
                <input v-model="accepted" type="checkbox" />
                <span>{{ t('store.accept_permissions', { count: permissions.length + egress.length }) }}</span>
              </label>
              <div><Button type="submit" variant="primary" :icon="Download" :disabled="!projectId || !accepted">{{ t('environment.review_plan') }}</Button></div>
            </form>
          </Card>
        </div>
        <Card v-if="manifest" :title="t('store.details')">
          <dl class="kv">
            <dt>{{ t('store.license') }}</dt><dd>{{ manifest.license }}</dd>
            <dt>{{ t('store.support_label') }}</dt><dd>{{ t(`store.support.${manifest.support}`) }}</dd>
            <dt>{{ t('store.channel') }}</dt><dd>{{ manifest.channel }}</dd>
            <template v-if="!simple">
              <dt>{{ t('store.digest') }}</dt><dd><code class="small">{{ manifest.digest }}</code></dd>
              <dt>{{ t('store.source') }}</dt><dd class="small">{{ manifest.source.repository }}</dd>
            </template>
          </dl>
        </Card>
      </div>
    </template>
  </LoadState>
</template>

<style scoped>
.desc { white-space: pre-wrap; max-width: 70ch; margin: 0 0 var(--sp-4); }
.top { margin-top: var(--sp-3); }
.warn { margin: 0 0 var(--sp-3); padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); color: var(--warn); font-weight: 600; background: color-mix(in srgb, var(--warn) 8%, var(--surface)); }
.accept { display: flex; gap: var(--sp-2); align-items: flex-start; min-height: var(--touch); cursor: pointer; }
.accept input { width: 1.25rem; height: 1.25rem; margin-top: 0.15rem; flex: none; }
</style>
