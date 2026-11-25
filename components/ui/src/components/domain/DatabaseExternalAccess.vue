<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Globe, Lock, ShieldCheck, ShieldOff } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { parseSources } from '@/utils/dbaccess'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import CopyField from '@/components/ui/CopyField.vue'
import TextField from '@/components/ui/TextField.vue'
import type { components } from '@/api/schema'

/**
 * "Zugriff von außen" of a database (ADR-0024). Databases are reachable locally only. This section is the customer's switch for the
 * case an operator allowed external access for the subscription: without that it only explains why it is off.
 */
const props = defineProps<{ serviceId: string; disabled?: boolean }>()
const { can } = useAuth()
const readonly = computed(() => props.disabled || !can('service.manage'))
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const state = ref<components['schemas']['DatabaseExternalAccess'] | null>(null)
const sourcesText = ref('')
const loadError = ref('')
const parsed = computed(() => parseSources(sourcesText.value, state.value?.maxSources ?? 20, state.value?.allowAnySource ?? false))
const sourcesError = computed(() => (sourcesText.value.trim() === '' ? '' : t(`dbaccess.err_${parsed.value.error}`, { entry: parsed.value.entry ?? '', max: state.value?.maxSources ?? 20 })))
const canEnable = computed(() => !readonly.value && parsed.value.error === null && parsed.value.sources.length > 0)

async function load() {
  try {
    state.value = await unwrap(api.GET('/services/{serviceId}/database/external-access', { params: { path: { serviceId: props.serviceId } } }))
    loadError.value = ''
  } catch (e) {
    loadError.value = errorMessage(e)
  }
}
onMounted(load)
watch(() => props.serviceId, load)

const done = (msg: string) => () => { push(msg); void load(); emit('changed') }

function enable() {
  const sources = parsed.value.sources
  confirmPlan({
    title: t('dbaccess.enable_title'),
    request: (confirm) => api.PUT('/services/{serviceId}/database/external-access', { params: { path: { serviceId: props.serviceId } }, body: { confirm, enabled: true, sources } }),
    onDone: done(t('dbaccess.enabled_done')),
  })
}
function disable() {
  confirmPlan({
    title: t('dbaccess.disable_title'),
    request: (confirm) => api.PUT('/services/{serviceId}/database/external-access', { params: { path: { serviceId: props.serviceId } }, body: { confirm, enabled: false } }),
    onDone: done(t('dbaccess.disabled_done')),
  })
}
</script>

<template>
  <section class="ext" :aria-label="t('dbaccess.title')">
    <h3 class="h"><Globe :size="16" aria-hidden="true" /> {{ t('dbaccess.title') }}</h3>
    <p v-if="loadError" class="small muted" role="alert">{{ loadError }}</p>

    <template v-else-if="state">
      <!-- default: local only, not allowed for this subscription -->
      <template v-if="!state.allowed">
        <p class="small muted"><Lock :size="14" aria-hidden="true" /> {{ t('dbaccess.local_only') }}</p>
        <p class="small muted">{{ t('dbaccess.not_allowed') }}</p>
      </template>

      <!-- allowed, switched on -->
      <template v-else-if="state.enabled">
        <p class="row"><Badge tone="warn" :icon="Globe">{{ t('dbaccess.badge_open') }}</Badge><Badge tone="ok" :icon="ShieldCheck">{{ t('dbaccess.badge_tls') }}</Badge></p>
        <div class="form-row conn-fields">
          <CopyField :label="t('dbaccess.host')" :value="state.host ?? ''" />
          <CopyField :label="t('dbaccess.port')" :value="String(state.port ?? '')" />
        </div>
        <CopyField :label="t('dbaccess.connection_string')" :value="state.connectionString ?? ''" multiline />
        <p class="small muted">{{ t('dbaccess.password_not_shown') }}</p>
        <p class="small"><strong>{{ t('dbaccess.sources') }}</strong></p>
        <ul class="small plain src"><li v-for="s in state.sources" :key="s"><code>{{ s }}</code></li></ul>
        <div class="row"><Button :icon="ShieldOff" :disabled="readonly" @click="disable">{{ t('dbaccess.disable') }}</Button></div>
      </template>

      <!-- allowed, switched off -->
      <template v-else>
        <p class="small muted"><Lock :size="14" aria-hidden="true" /> {{ t('dbaccess.local_only') }}</p>
        <TextField
          v-model="sourcesText" multiline mono :rows="4" :label="t('dbaccess.sources_label')" :hint="t('dbaccess.sources_hint', { max: state.maxSources })"
          :help="state.allowAnySource ? t('dbaccess.sources_help_any') : t('dbaccess.sources_help')" :example="t('dbaccess.sources_example')" :error="sourcesError || undefined" :disabled="readonly"
        />
        <p class="small muted">{{ t('dbaccess.tls_note') }}</p>
        <div class="row"><Button variant="primary" :icon="Globe" :disabled="!canEnable" @click="enable">{{ t('dbaccess.enable') }}</Button></div>
      </template>
    </template>
  </section>
</template>

<style scoped>
.ext { display: grid; gap: var(--sp-3); margin-top: var(--sp-4); padding-top: var(--sp-4); border-top: 1px solid var(--border); }
.h { margin: 0; font-size: var(--fs-m); display: flex; align-items: center; gap: var(--sp-2); }
.row { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.src { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
</style>
