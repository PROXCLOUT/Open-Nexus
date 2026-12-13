<script setup lang="ts">
import { computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import Switch from '@/components/ui/Switch.vue'
import { looksLikeCredentialUrl } from '../gitSource'

/**
 * "Privates Repository" toggle of a git source (ADR-0031). Offered only where the operator allows it for this environment
 * (`getEnvironmentPrivateGit.allowed`); a URL with credentials is refused at once with the same text the server uses.
 */
const props = defineProps<{ modelValue: boolean; environmentId: string; url: string }>()
const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>()
const { t } = useI18n()

const availability = useLoad(async () => (props.environmentId ? unwrap(api.GET('/environments/{environmentId}/private-git', { params: { path: { environmentId: props.environmentId } } })) : { enabled: false, allowed: false }))
const allowed = computed(() => availability.data.value?.allowed === true)
const credentials = computed(() => looksLikeCredentialUrl(props.url))
watch(allowed, (ok) => { if (!ok && props.modelValue) emit('update:modelValue', false) })
</script>

<template>
  <div v-if="allowed || credentials" class="field">
    <Switch v-if="allowed" :model-value="modelValue" :label="t('privategit.toggle')" :hint="t('privategit.toggle_hint')" :help="t('privategit.toggle_help')" data-test="private-repo-toggle" @update:model-value="emit('update:modelValue', $event)" />
    <p v-if="credentials" class="error" role="alert" data-test="git-credentials-error">{{ t('git.url_credentials') }}</p>
  </div>
</template>

<style scoped>
.field { display: grid; gap: var(--sp-2); }
.error { color: var(--danger); margin: 0; }
</style>
