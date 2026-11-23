<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Fields of the new-service wizard for one service kind; edits the given form object in place. */
defineProps<{ form: { engine: S['DatabaseEngine']; version: string; databaseName: string } }>()
const { t } = useI18n()
</script>

<template>
  <div class="fields">
        <div class="form-row">
          <SelectField v-model="form.engine" :label="t('services.wizard.engine')" :options="[{ value: 'mariadb', label: t('services.wizard.engine_mariadb') }, { value: 'postgres', label: t('services.wizard.engine_postgres') }]" />
          <TextField v-model="form.version" :label="t('services.wizard.version')" mono />
        </div>
        <TextField v-model="form.databaseName" :label="t('services.wizard.db_name')" :hint="t('services.wizard.db_name_hint')" mono />
  </div>
</template>

<style scoped>
.fields { display: grid; gap: var(--sp-4); }
</style>
