<script setup lang="ts">
import { Plus, Trash2 } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import Button from '@/components/ui/Button.vue'
import IconButton from '@/components/ui/IconButton.vue'
import TextField from '@/components/ui/TextField.vue'
import { MAX_LINKS, isHttpsUrl, type InputLink } from './storeAdmin'

/** Editor for the help links of one input: label and https address, at most 5; the server validates again. */
const model = defineModel<InputLink[] | undefined>()
const { t } = useI18n()
const EXAMPLE_URL = 'https://github.com/settings/personal-access-tokens/new'

const add = () => { model.value = [...(model.value ?? []), { label: '', url: '' }] }
const remove = (n: number) => { model.value = (model.value ?? []).filter((_, i) => i !== n) }
const set = (n: number, patch: Partial<InputLink>) => { model.value = (model.value ?? []).map((l, i) => (i === n ? { ...l, ...patch } : l)) }
const urlError = (url: string) => (url !== '' && !isHttpsUrl(url) ? t('storeadmin.links.url_invalid') : undefined)
</script>

<template>
  <div class="linkedit">
    <strong class="small">{{ t('storeadmin.links.title') }}</strong>
    <p class="muted small">{{ t('storeadmin.links.hint') }}</p>
    <div v-for="(l, n) in model ?? []" :key="n" class="form-row linkrow">
      <TextField :model-value="l.label" :label="t('storeadmin.links.label')" :hint="t('storeadmin.links.label_hint')" :help="t('storeadmin.links.label_help')" :example="t('storeadmin.links.label_example')" @update:model-value="set(n, { label: $event })" />
      <TextField :model-value="l.url" mono type="url" :label="t('storeadmin.links.url')" :error="urlError(l.url)" :hint="t('storeadmin.links.url_hint')" :help="t('storeadmin.links.url_help')" :example="EXAMPLE_URL" @update:model-value="set(n, { url: $event })" />
      <IconButton :icon="Trash2" :label="t('storeadmin.links.remove')" @click="remove(n)" />
    </div>
    <div><Button size="s" :icon="Plus" :disabled="(model?.length ?? 0) >= MAX_LINKS" @click="add">{{ t('storeadmin.links.add') }}</Button></div>
  </div>
</template>

<style scoped>
.linkedit { display: grid; gap: var(--sp-2); }
.linkrow { align-items: end; }
</style>
