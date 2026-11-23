<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Fields of the new-service wizard for one service kind; edits the given form object in place. */
defineProps<{ form: { runtime: S['WebsiteRuntime']; documentRoot: string; gitUrl: string; gitBranch: string } }>()
const { t } = useI18n()
</script>

<template>
  <div class="fields">
        <div class="form-row">
          <SelectField v-model="form.runtime" :label="t('services.wizard.runtime')" :options="['static', 'php', 'php-legacy'].map((r) => ({ value: r, label: t(`runtime.${r}`) }))" />
          <TextField v-model="form.documentRoot" :label="t('services.wizard.document_root')" mono />
        </div>
        <TextField v-model="form.gitUrl" :label="t('services.wizard.git_optional')" :hint="t('services.wizard.git_optional_hint')" :placeholder="'https://git.example.com/site.git'" mono />
        <TextField v-if="form.gitUrl" v-model="form.gitBranch" :label="t('services.wizard.branch')" mono />
  </div>
</template>

<style scoped>
.fields { display: grid; gap: var(--sp-4); }
</style>
