<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowUpCircle, CheckCircle2, DatabaseBackup } from 'lucide-vue-next'
import { api } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { withUpdates, type WpInstall } from '@/utils/wordpress'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'

/** What can be updated: choose core, plugins and themes, see which updates change a lot, update with a backup first and an automatic way back. */
const props = defineProps<{ site: WpInstall; environmentId: string; manage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const items = computed(() => withUpdates(props.site))
const chosen = ref<Record<string, boolean>>({})
const core = ref(false)
const acknowledge = ref(false)
const key = (type: string, slug: string) => `${type}:${slug}`
const selectedPlugins = computed(() => items.value.filter((i) => i.type === 'plugin' && chosen.value[key(i.type, i.c.slug)]).map((i) => i.c.slug))
const selectedThemes = computed(() => items.value.filter((i) => i.type === 'theme' && chosen.value[key(i.type, i.c.slug)]).map((i) => i.c.slug))
const count = computed(() => selectedPlugins.value.length + selectedThemes.value.length + (core.value ? 1 : 0))
const breaking = computed(() => (core.value && props.site.updateType === 'major') || items.value.some((i) => chosen.value[key(i.type, i.c.slug)] && i.c.updateBreaking))
const auto = computed(() => [...(props.site.plugins ?? []), ...(props.site.themes ?? [])].filter((c) => c.autoUpdate).length)

function selectAll() {
  core.value = !!props.site.updateVersion && props.site.updateType !== 'major'
  chosen.value = Object.fromEntries(items.value.filter((i) => !i.c.updateBreaking).map((i) => [key(i.type, i.c.slug), true]))
}
function start() {
  confirmPlan({
    title: t('wordpress.updates_plan_title', { count: count.value }),
    request: (confirm) => api.POST('/environments/{environmentId}/wordpress/{installId}/updates', {
      params: { path: { environmentId: props.environmentId, installId: props.site.id } },
      body: { core: core.value, plugins: selectedPlugins.value, themes: selectedThemes.value, acknowledgeBreaking: acknowledge.value, confirm } as never,
    }),
    onDone: () => { push(t('wordpress.updates_done')); chosen.value = {}; core.value = false; acknowledge.value = false; emit('changed') },
  })
}
</script>

<template>
  <div class="stack" role="tabpanel">
    <Card :title="t('wordpress.updates_title')">
      <p>{{ simple ? t('wordpress.updates_help.simple') : t('wordpress.updates_help') }}</p>
      <p class="how small muted"><DatabaseBackup :size="16" aria-hidden="true" /> {{ t('wordpress.updates_safety') }}</p>
      <p v-if="!site.updateVersion && items.length === 0" class="ok-line"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('wordpress.updates_none') }}</p>
      <template v-else>
        <ul class="plain list">
          <li v-if="site.updateVersion" class="row">
            <label><input v-model="core" type="checkbox" :disabled="!manage"> <strong>{{ t('wordpress.title') }}</strong> {{ site.version }} → {{ site.updateVersion }}</label>
            <Badge v-if="site.updateType === 'major'" tone="warn">{{ t('wordpress.breaking') }}</Badge>
            <span class="small muted">{{ t(site.updateType === 'major' ? 'wordpress.core_major_help' : 'wordpress.core_patch_help') }}</span>
          </li>
          <li v-for="i in items" :key="key(i.type, i.c.slug)" class="row">
            <label><input v-model="chosen[key(i.type, i.c.slug)]" type="checkbox" :disabled="!manage"> <strong>{{ i.c.name }}</strong> {{ i.c.version }} → {{ i.c.updateVersion }}</label>
            <Badge tone="neutral">{{ t(`wordpress.${i.type}`) }}</Badge>
            <Badge v-if="i.c.updateBreaking" tone="warn">{{ t('wordpress.breaking') }}</Badge>
            <Badge v-if="i.c.vulnerabilities?.length" tone="danger">{{ t('wordpress.vulnerable', { count: i.c.vulnerabilities.length }) }}</Badge>
            <span v-if="i.c.tested" class="small muted">{{ t('wordpress.tested_up_to', { v: i.c.tested }) }}</span>
          </li>
        </ul>
        <Switch v-if="breaking" v-model="acknowledge" :label="t('wordpress.acknowledge')" :hint="t('wordpress.acknowledge_hint')" :help="t('wordpress.acknowledge_help')" :example="t('wordpress.acknowledge_example')" />
        <div v-if="manage" class="actions">
          <Button variant="ghost" @click="selectAll">{{ t('wordpress.select_safe') }}</Button>
          <Button variant="primary" :icon="ArrowUpCircle" :disabled="count === 0 || (breaking && !acknowledge)" @click="start">{{ t('wordpress.update_selected', { count }) }}</Button>
        </div>
      </template>
    </Card>
    <Card :title="t('wordpress.auto_title')">
      <p class="small">{{ auto > 0 ? t('wordpress.auto_some', { count: auto }) : t('wordpress.auto_none') }}</p>
      <p class="small muted">{{ t('wordpress.auto_help') }}</p>
      <RouterLink to="/software">{{ t('wordpress.auto_link') }}</RouterLink>
    </Card>
  </div>
</template>

<style scoped>
.list { display: grid; gap: var(--sp-2); margin-bottom: var(--sp-3); }
.row { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.row label { display: inline-flex; gap: var(--sp-2); align-items: center; min-height: var(--touch); }
.actions { display: flex; gap: var(--sp-2); justify-content: flex-end; flex-wrap: wrap; margin-top: var(--sp-3); }
.how { display: flex; gap: var(--sp-2); align-items: center; }
.ok-line { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); }
</style>
