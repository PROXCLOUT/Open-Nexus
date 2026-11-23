<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'

/** Fields of the new-service wizard for one service kind; edits the given form object in place. */
defineProps<{ form: { url: string; branch: string; build: 'auto' | 'dockerfile' | 'compose'; port: string; health: string } }>()
const { t } = useI18n()
</script>

<template>
  <div class="fields">
        <TextField v-model="form.url" :label="t('services.wizard.git_url')" :placeholder="'https://github.com/org/app.git'" mono required />
        <div class="form-row">
          <TextField v-model="form.branch" :label="t('services.wizard.branch')" mono />
          <SelectField v-model="form.build" :label="t('services.wizard.build')" :options="['auto', 'dockerfile', 'compose'].map((r) => ({ value: r, label: t(`services.wizard.build_${r}`) }))" />
        </div>
        <div class="form-row">
          <TextField v-model="form.port" type="number" :min="1" :max="65535" :label="t('services.wizard.port')" required />
          <TextField v-model="form.health" :label="t('services.wizard.health_path')" mono />
        </div>
  </div>
</template>

<style scoped>
.fields { display: grid; gap: var(--sp-4); }
</style>
