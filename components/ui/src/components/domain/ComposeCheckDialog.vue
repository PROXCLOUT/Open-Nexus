<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, XCircle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Dry run of a Compose file against the fixed security rules (nothing is started). Violations name rule, service and location. */
const props = defineProps<{ environmentId: string }>()
const emit = defineEmits<{ close: [] }>()
const { t, te } = useI18n()
const compose = ref('')
const busy = ref(false)
const error = ref('')
const result = ref<S['ComposeCheckResult']>()

async function check() {
  busy.value = true
  error.value = ''
  try {
    result.value = await unwrap(api.POST('/environments/{environmentId}/compose-check', { params: { path: { environmentId: props.environmentId } }, body: { compose: compose.value } }))
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
const title = (key?: string, rule?: string) => (key && te(key) ? t(key) : rule)
</script>

<template>
  <Dialog :title="t('environment.compose_title')" size="l" @close="emit('close')">
    <StepIntro :what="t('environment.compose_what')" :next="t('environment.compose_next')" />
    <TextField
      v-model="compose" multiline :rows="10" mono :label="t('environment.compose_label')" :hint="t('environment.compose_hint')" :help="t('environment.compose_help')"
      :example="t('environment.compose_example')"
    />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <div v-if="result" role="status" class="res">
      <p v-if="result.ok" class="ok"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('environment.compose_ok') }}</p>
      <template v-else>
        <p class="bad"><XCircle :size="18" aria-hidden="true" /> {{ t('environment.compose_violations', { count: result.violations.length }) }}</p>
        <ul class="plain list">
          <li v-for="(v, i) in result.violations" :key="i">
            <strong>{{ title(v.titleKey, v.ruleId) }}</strong>
            <span v-if="v.service" class="small muted"> · {{ t('environment.compose_service', { service: v.service }) }}</span>
            <code v-if="v.path" class="small"> {{ v.path }}</code>
          </li>
        </ul>
      </template>
    </div>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.close') }}</Button>
      <Button variant="primary" :busy="busy" :disabled="!compose.trim()" @click="check">{{ t('environment.compose_run') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.ok, .bad { display: flex; gap: var(--sp-2); align-items: center; margin: 0; font-weight: 600; }
.ok { color: var(--ok); } .bad { color: var(--danger); }
.list { display: grid; gap: var(--sp-2); margin-top: var(--sp-2); }
.list li { padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
</style>
