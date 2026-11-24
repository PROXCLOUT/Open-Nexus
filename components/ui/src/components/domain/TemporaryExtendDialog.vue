<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { EXPIRY_PRESETS, expiryFor, type ExpiryPreset } from '@/utils/temporary'
import FormDialog from '@/components/ui/FormDialog.vue'
import Field from '@/components/ui/Field.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { Domain } from '@/api/types'

/** "Verlängern": a new end counted from now (24 Stunden, 7 Tage, 30 Tage) or no end at all. */
const props = defineProps<{ domain: Domain }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()
const { push } = useToasts()

const expiry = ref<ExpiryPreset>('7d')
const busy = ref(false)
const error = ref('')

async function submit() {
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.POST('/domains/{domainId}/extend', { params: { path: { domainId: props.domain.id } }, body: { expiresAt: expiryFor(expiry.value) } }))
    push(t('temporary.extended'))
    emit('changed')
    emit('close')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('temporary.extend_title', { hostname: domain.hostname })" :submit-label="t('temporary.extend')" :busy="busy" :error="error" size="s" @close="emit('close')" @submit="submit">
    <StepIntro :what="t('temporary.extend_what')" :next="t('temporary.extend_next')" />
    <Field v-slot="{ id }" :label="t('temporary.expiry_from_now')" :hint="t('temporary.expiry_hint')" :help="t('temporary.expiry_help')" :example="t('temporary.expiry_example')">
      <div :id="id" class="presets" role="radiogroup" :aria-label="t('temporary.expiry_from_now')">
        <label v-for="p in EXPIRY_PRESETS" :key="p" class="chk"><input v-model="expiry" type="radio" name="ext-expiry" :value="p" /><span>{{ t(`temporary.preset.${p}`) }}</span></label>
      </div>
    </Field>
  </FormDialog>
</template>

<style scoped>
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
.presets { display: flex; gap: var(--sp-3); flex-wrap: wrap; }
</style>
