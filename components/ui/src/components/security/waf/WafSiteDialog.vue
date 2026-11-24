<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/**
 * Change the WAF of one website (`PATCH /sites/{domainId}/waf`). The effective value is the stricter one of the server floor and this setting
 * ("Decke-Prinzip"); switching to "off" needs re-authentication (asked for by the API client).
 */
const props = defineProps<{ domainId: string; hostname: string; waf: S['SiteWaf'] }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { push } = useToasts()

const mode = ref<string>(props.waf.mode)
const paranoia = ref(String(props.waf.paranoia))
const crs = ref(props.waf.crsVersion)
const busy = ref(false)
const error = ref('')
const floor = ref<{ minParanoia: number; allowSiteOff: boolean } | null>(null)

onMounted(async () => {
  if (!can('waf.system.read')) return
  try { const s = await unwrap(api.GET('/system/waf')); floor.value = { minParanoia: s.minParanoia, allowSiteOff: s.allowSiteOff } } catch { /* the server enforces the floor anyway */ }
})

const modeOptions = computed(() => (['block', 'detect', 'off'] as const)
  .filter((m) => m !== 'off' || floor.value?.allowSiteOff !== false)
  .map((m) => ({ value: m, label: t(`secwaf.mode.${m}`) })))
const paranoiaOptions = computed(() => [1, 2, 3, 4].filter((n) => n >= (floor.value?.minParanoia ?? 1)).map((n) => ({ value: String(n), label: t(`secwaf.paranoia.${n}`) })))
const crsOptions = computed(() => ['default', ...(props.waf.availableCrsVersions ?? [])].map((v) => ({ value: v, label: v === 'default' ? t('secwaf.site.crs_default') : v })))
const eff = computed(() => props.waf.effective)
const turningOff = computed(() => mode.value === 'off' && props.waf.mode !== 'off')

async function submit() {
  const body: S['SiteWafUpdate'] = {}
  if (mode.value !== props.waf.mode) body.mode = mode.value as S['WafMode']
  if (Number(paranoia.value) !== props.waf.paranoia) body.paranoia = Number(paranoia.value)
  if (crs.value !== props.waf.crsVersion) body.crsVersion = crs.value
  if (!Object.keys(body).length) { emit('close'); return }
  busy.value = true
  error.value = ''
  try {
    const res = await unwrap(api.PATCH('/sites/{domainId}/waf', { params: { path: { domainId: props.domainId } }, body }))
    push('domainId' in res ? t('secwaf.site.saved') : t('secwaf.site.applying'))
    emit('saved')
    emit('close')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('secwaf.site.edit_title', { host: hostname })" :busy="busy" :error="error" @close="emit('close')" @submit="submit">
    <p class="muted">{{ simple ? t('secwaf.site.edit_intro_simple') : t('secwaf.site.edit_intro') }}</p>
    <SelectField v-model="mode" :label="t('secwaf.site.mode')" :hint="t('secwaf.site.mode_hint')" :help="t('secwaf.site.mode_help')" :example="t('secwaf.site.mode_example')" :options="modeOptions" />
    <p v-if="turningOff" class="warn" role="alert"><AlertTriangle :size="16" aria-hidden="true" /> {{ t('secwaf.site.off_warning') }}</p>
    <template v-if="!simple">
      <SelectField v-model="paranoia" :label="t('secwaf.site.paranoia')" :hint="t('secwaf.site.paranoia_hint')" :help="t('secwaf.site.paranoia_help')" :example="t('secwaf.site.paranoia_example')" :options="paranoiaOptions" />
      <SelectField v-model="crs" :label="t('secwaf.site.crs')" :hint="t('secwaf.site.crs_hint')" :help="t('secwaf.site.crs_help')" :example="t('secwaf.site.crs_example')" :options="crsOptions" />
    </template>
    <div class="eff">
      <strong>{{ t('secwaf.site.effective') }}</strong>
      <span>{{ t('secwaf.site.effective_value', { mode: t(`secwaf.mode.${eff.mode}`), paranoia: eff.paranoia, crs: eff.crsVersion }) }}</span>
      <span class="muted">{{ t(`secwaf.site.from_${eff.inheritedFrom}`) }}</span>
      <span class="muted">{{ t('secwaf.site.ceiling') }}</span>
    </div>
  </FormDialog>
</template>

<style scoped>
.warn { display: flex; gap: var(--sp-2); align-items: start; margin: 0; color: var(--danger); font-size: var(--fs-s); }
.eff { display: grid; gap: var(--sp-1); background: var(--surface-2); border-radius: var(--radius); padding: var(--sp-3); font-size: var(--fs-s); }
</style>
