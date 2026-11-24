<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Tabs from '@/components/ui/Tabs.vue'
import TextField from '@/components/ui/TextField.vue'
import ScriptEditor from '@/components/store/ScriptEditor.vue'
import { PHASES, type Draft, type Phase } from '@/components/store/storeAdmin'
import type { S } from '@/api/types'

/**
 * Tab "Skripte": install, update, uninstall and healthcheck as POSIX shell. They run only inside the target project cell as the
 * unprivileged project user (never on the host). The check is static; warnings do not block, errors do.
 */
const draft = defineModel<Draft>({ required: true })
const props = defineProps<{ findings: S['StoreScriptFinding'][]; docKey: string }>()
const emit = defineEmits<{ findings: [list: S['StoreScriptFinding'][]] }>()
const { t, te } = useI18n()

const phase = ref<Phase>('install')
const items = computed(() => PHASES.map((p) => ({ id: p, label: t(`storeadmin.phase.${p}`), badge: draft.value.scripts[p].trim() ? undefined : undefined })))
const checking = ref(false)
const error = ref('')
const checked = ref(false)

async function check() {
  checking.value = true
  error.value = ''
  try {
    const scripts = Object.fromEntries(PHASES.map((p) => [p, draft.value.scripts[p].trim() === '' ? null : draft.value.scripts[p]])) as S['StoreScripts']
    const r = await unwrap(api.POST('/system/store/scripts/check', { body: { scripts, egress: draft.value.egress } }))
    emit('findings', r.findings)
    checked.value = true
  } catch (e) { error.value = errorMessage(e) } finally { checking.value = false }
}
const finding = (f: S['StoreScriptFinding']) => (te(f.rule) ? t(f.rule, f.params ?? {}) : f.rule)
const where = (f: S['StoreScriptFinding']) => [f.phase ? t(`storeadmin.phase.${f.phase}`) : '', f.line ? t('storeadmin.scripts.line', { line: f.line }) : ''].filter(Boolean).join(', ')
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('storeadmin.scripts.intro') }}</p>
    <Tabs v-model="phase" :items="items" :label="t('storeadmin.scripts.phases')" />
    <div class="stack-s">
      <h3 class="ph">{{ t(`storeadmin.phase.${phase}`) }}</h3>
      <p class="muted small">{{ t(`storeadmin.phase.${phase}.what`) }}</p>
      <ScriptEditor v-model="draft.scripts[phase]" :doc-key="`${docKey}:${phase}`" :label="t(`storeadmin.phase.${phase}`)" />
    </div>
    <TextField
      :model-value="draft.timeoutSeconds" type="number" :min="1" :max="1800" required :label="t('storeadmin.scripts.timeout')" :hint="t('storeadmin.scripts.timeout_hint')"
      :help="t('storeadmin.scripts.timeout_help')" example="300" @update:model-value="draft.timeoutSeconds = Math.max(1, Math.min(1800, Number($event) || 300))"
    />
    <div class="check">
      <Button :icon="ShieldCheck" :busy="checking" @click="check">{{ t('storeadmin.scripts.check') }}</Button>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <p v-else-if="checked && !props.findings.length" class="ok" role="status">{{ t('storeadmin.scripts.check_clean') }}</p>
    </div>
    <ul v-if="props.findings.length" class="plain findings" :aria-label="t('storeadmin.scripts.findings')">
      <li v-for="(f, i) in props.findings" :key="i">
        <Badge :tone="f.severity === 'error' ? 'danger' : 'warn'">{{ t(`storeadmin.finding.${f.severity}`) }}</Badge>
        <span>{{ finding(f) }}</span>
        <span v-if="where(f)" class="small muted">{{ where(f) }}</span>
      </li>
    </ul>
    <p class="muted small">{{ t('storeadmin.scripts.env_note') }}</p>
  </div>
</template>

<style scoped>
.ph { margin: 0; }
.check { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.ok { color: var(--ok); margin: 0; font-weight: 600; }
.findings { display: grid; gap: var(--sp-2); }
.findings li { display: flex; gap: var(--sp-2); align-items: baseline; flex-wrap: wrap; }
</style>
