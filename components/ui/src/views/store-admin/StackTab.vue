<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Database, Globe, Package, Server } from 'lucide-vue-next'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import { DB_ENGINES, DB_FORMATS, NODE_VERSIONS, PHP_EXTENSIONS, PHP_VERSIONS, SYSTEM_PACKAGES, stackProblems, type Draft } from '@/components/store/storeAdmin'

/**
 * Tab "Stack" (templates only): the services the installation creates next to the template's own service and how they are linked. The customer
 * sees every one of them in the install plan; the connection string of the database is built by the control plane (never typed, never shown).
 */
const draft = defineModel<Draft>({ required: true })
const { t } = useI18n()

const st = computed(() => draft.value.stack)
const problems = computed(() => stackProblems(st.value, draft.value.inputs.map((i) => i.key)))
const err = (code: string) => (problems.value.includes(code) ? t(`storeadmin.stack.problem.${code}`) : undefined)
const toggle = (ext: string, on: boolean) => {
  const set = new Set(st.value.extensions)
  on ? set.add(ext) : set.delete(ext)
  st.value.extensions = PHP_EXTENSIONS.filter((e) => set.has(e))
}
const togglePackage = (name: string, on: boolean) => {
  const set = new Set(st.value.systemPackages)
  on ? set.add(name) : set.delete(name)
  st.value.systemPackages = SYSTEM_PACKAGES.filter((p) => set.has(p))
}
// a template has one web service: the PHP website and the Node.js app exclude each other
const websiteOn = (on: boolean) => { st.value.website = on; if (on) st.value.app = false }
const appOn = (on: boolean) => { st.value.app = on; if (on) st.value.website = false }
function engine(value: string) {
  const previous = DB_FORMATS[st.value.engine]
  st.value.engine = value as (typeof DB_ENGINES)[number]
  if (st.value.format === previous) st.value.format = DB_FORMATS[st.value.engine] // keep a hand-written format
}
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('storeadmin.stack.intro') }}</p>
    <p v-if="draft.stack.enabled && draft.inputs.some((i) => i.key === st.as)" class="err" role="alert">{{ t('storeadmin.stack.problem.as_is_input') }}</p>
    <Switch v-model="st.enabled" :label="t('storeadmin.stack.enabled')" :hint="t('storeadmin.stack.enabled_hint')" :help="t('storeadmin.stack.enabled_help')" :example="t('storeadmin.stack.enabled_example')" />
    <p v-if="err('empty')" class="err" role="alert">{{ err('empty') }}</p>

    <template v-if="st.enabled">
      <fieldset class="block">
        <legend><Globe :size="16" aria-hidden="true" /> {{ t('storeadmin.stack.website') }}</legend>
        <Switch :model-value="st.website" :label="t('storeadmin.stack.website_on')" :hint="t('storeadmin.stack.website_on_hint')" :help="t('storeadmin.stack.website_on_help')" :example="t('storeadmin.stack.website_on_example')" @update:model-value="websiteOn" />
        <template v-if="st.website">
          <div class="form-row">
            <TextField v-model="st.documentRoot" mono required :label="t('storeadmin.stack.document_root')" :hint="t('storeadmin.stack.document_root_hint')" :help="t('storeadmin.stack.document_root_help')" example="public" :error="err('document_root')" />
            <SelectField
              v-model="st.phpVersion" required :label="t('storeadmin.stack.php_version')" :options="PHP_VERSIONS.map((v) => ({ value: v, label: `PHP ${v}` }))"
              :hint="t('storeadmin.stack.php_version_hint')" :help="t('storeadmin.stack.php_version_help')" example="8.4"
            />
          </div>
          <fieldset class="exts">
            <legend>{{ t('storeadmin.stack.extensions') }}</legend>
            <p class="small muted">{{ t('storeadmin.stack.extensions_hint') }}</p>
            <label v-for="e in PHP_EXTENSIONS" :key="e" class="ext">
              <input type="checkbox" :checked="st.extensions.includes(e)" @change="toggle(e, ($event.target as HTMLInputElement).checked)" />
              <code>{{ e }}</code>
            </label>
            <p class="small muted">{{ t('storeadmin.stack.extensions_help') }}</p>
          </fieldset>
          <SelectField
            v-model="st.node" :label="t('storeadmin.stack.node')" :empty="t('storeadmin.stack.node_none')" :options="NODE_VERSIONS.map((v) => ({ value: v, label: `Node.js ${v}` }))"
            :hint="t('storeadmin.stack.node_hint')" :help="t('storeadmin.stack.node_help')" example="22"
          />
          <TextField v-model="st.urlAs" mono :label="t('storeadmin.stack.url_as')" :hint="t('storeadmin.stack.url_as_hint')" :help="t('storeadmin.stack.url_as_help')" example="APP_URL" :error="err('url_as')" />
        </template>
      </fieldset>

      <fieldset class="block" data-test="stack-app">
        <legend><Server :size="16" aria-hidden="true" /> {{ t('storeadmin.stack.app') }}</legend>
        <Switch :model-value="st.app" :label="t('storeadmin.stack.app_on')" :hint="t('storeadmin.stack.app_on_hint')" :help="t('storeadmin.stack.app_on_help')" :example="t('storeadmin.stack.app_on_example')" @update:model-value="appOn" />
        <template v-if="st.app">
          <div class="form-row">
            <SelectField
              v-model="st.appNode" required :label="t('storeadmin.stack.app_node')" :options="NODE_VERSIONS.map((v) => ({ value: v, label: `Node.js ${v}` }))"
              :hint="t('storeadmin.stack.app_node_hint')" :help="t('storeadmin.stack.app_node_help')" example="22"
            />
            <TextField v-model="st.appPort" mono :label="t('storeadmin.stack.app_port')" :hint="t('storeadmin.stack.app_port_hint')" :help="t('storeadmin.stack.app_port_help')" example="3000" :error="err('app_port')" />
          </div>
          <TextField v-model="st.appStart" mono required :label="t('storeadmin.stack.app_start')" :hint="t('storeadmin.stack.app_start_hint')" :help="t('storeadmin.stack.app_start_help')" example="sh /srv/project/app/opennexus/start.sh" :error="err('app_start')" />
          <div class="form-row">
            <TextField v-model="st.appHealth" mono :label="t('storeadmin.stack.app_health')" :hint="t('storeadmin.stack.app_health_hint')" :help="t('storeadmin.stack.app_health_help')" example="/api/health" :error="err('app_health')" />
            <TextField v-model="st.appUrlAs" mono :label="t('storeadmin.stack.app_url_as')" :hint="t('storeadmin.stack.app_url_as_hint')" :help="t('storeadmin.stack.app_url_as_help')" example="APP_URL" :error="err('url_as')" />
          </div>
        </template>
      </fieldset>

      <fieldset class="block" data-test="stack-packages">
        <legend><Package :size="16" aria-hidden="true" /> {{ t('storeadmin.stack.system_packages') }}</legend>
        <p class="small muted">{{ t('storeadmin.stack.system_packages_hint') }}</p>
        <div class="exts">
          <label v-for="p in SYSTEM_PACKAGES" :key="p" class="ext">
            <input type="checkbox" :checked="st.systemPackages.includes(p)" @change="togglePackage(p, ($event.target as HTMLInputElement).checked)" />
            <code>{{ p }}</code>
          </label>
        </div>
        <p class="small muted">{{ t('storeadmin.stack.system_packages_help') }}</p>
      </fieldset>

      <fieldset class="block">
        <legend><Database :size="16" aria-hidden="true" /> {{ t('storeadmin.stack.database') }}</legend>
        <Switch v-model="st.database" :label="t('storeadmin.stack.database_on')" :hint="t('storeadmin.stack.database_on_hint')" :help="t('storeadmin.stack.database_on_help')" :example="t('storeadmin.stack.database_on_example')" />
        <template v-if="st.database">
          <div class="form-row">
            <SelectField
              :model-value="st.engine" required :label="t('storeadmin.stack.engine')" :options="DB_ENGINES.map((e) => ({ value: e, label: t(`services.wizard.engine_${e}`) }))"
              :hint="t('storeadmin.stack.engine_hint')" :help="t('storeadmin.stack.engine_help')" example="MariaDB" @update:model-value="engine"
            />
            <TextField v-model="st.minVersion" mono :label="t('storeadmin.stack.min_version')" :hint="t('storeadmin.stack.min_version_hint')" :help="t('storeadmin.stack.min_version_help')" example="10.11" :error="err('version')" />
            <TextField v-model="st.version" mono :label="t('storeadmin.stack.version')" :hint="t('storeadmin.stack.version_hint')" :help="t('storeadmin.stack.version_help')" example="11.8" />
          </div>
          <TextField v-model="st.as" mono required :label="t('storeadmin.stack.as')" :hint="t('storeadmin.stack.as_hint')" :help="t('storeadmin.stack.as_help')" example="DATABASE_URL" :error="err('as') ?? err('as_is_input')" />
          <TextField v-model="st.format" mono required multiline :rows="2" :label="t('storeadmin.stack.format')" :hint="t('storeadmin.stack.format_hint')" :help="t('storeadmin.stack.format_help')" :example="DB_FORMATS[st.engine]" :error="err('format')" />
        </template>
      </fieldset>
      <p class="muted small">{{ t('storeadmin.stack.timeout_note', { seconds: draft.timeoutSeconds }) }}</p>
    </template>
  </div>
</template>

<style scoped>
.block { display: grid; gap: var(--sp-3); padding: var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-l); }
.block > legend { display: inline-flex; align-items: center; gap: var(--sp-2); padding: 0 var(--sp-2); font-weight: 600; }
.exts { display: flex; flex-wrap: wrap; gap: var(--sp-2) var(--sp-4); border: 0; padding: 0; margin: 0; }
.exts > legend { font-weight: 600; }
.exts > p { flex-basis: 100%; margin: 0; }
.ext { display: inline-flex; align-items: center; gap: var(--sp-2); cursor: pointer; }
</style>
