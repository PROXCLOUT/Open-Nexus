<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { XCircle } from 'lucide-vue-next'
import CopyField from '@/components/ui/CopyField.vue'
import { COMMAND_CODES, type StackErrorInfo } from './stacks'

/**
 * A failed inspection or deploy in words: the translated code, then what to do. Images that are not approved and the exact command for the
 * server are listed so they can be copied. Shown on the overview (`Stack.diagnosis`) and in the history (`StackRevision.error`).
 */
const props = defineProps<{ error: StackErrorInfo }>()
const { t, te } = useI18n()

const text = computed(() => (te(props.error.code) ? t(props.error.code, props.error.params) : t('stacks.error.unknown', { code: props.error.code })))
const showCommand = computed(() => props.error.command !== '' && COMMAND_CODES.includes(props.error.code))
const hint = computed(() => (te(`stacks.error_next.${props.error.code}`) ? t(`stacks.error_next.${props.error.code}`) : ''))
</script>

<template>
  <div class="errbox" role="alert" data-test="stack-error">
    <p class="head"><XCircle :size="16" aria-hidden="true" /> <strong data-test="stack-error-text">{{ text }}</strong></p>
    <ul v-if="error.images.length" class="list" :aria-label="t('stacks.error.images')" data-test="stack-error-images">
      <li v-for="img in error.images" :key="img"><code>{{ img }}</code></li>
    </ul>
    <ul v-if="error.variables.length" class="list" :aria-label="t('stacks.error.variables')" data-test="stack-error-variables">
      <li v-for="v in error.variables" :key="v"><code>{{ v }}</code></li>
    </ul>
    <CopyField v-if="showCommand" :label="t('stacks.error.command')" :value="error.command" multiline data-test="stack-error-command" />
    <p v-if="hint" class="small muted">{{ hint }}</p>
  </div>
</template>

<style scoped>
.errbox { display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border: 1px solid var(--danger); border-radius: var(--radius); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); }
.head { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; color: var(--danger); }
.head svg { flex: none; margin-top: 0.15rem; }
.list { margin: 0; padding-inline-start: var(--sp-5); display: grid; gap: var(--sp-1); overflow-wrap: anywhere; }
</style>
