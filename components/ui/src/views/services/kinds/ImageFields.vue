<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'

/** Fields of the new-service wizard for one service kind; edits the given form object in place. */
defineProps<{ form: { image: string; tag: string; port: string; health: string } }>()
const { t } = useI18n()
</script>

<template>
  <div class="fields">
        <div class="form-row">
          <TextField v-model="form.image" :label="t('services.wizard.image')" :placeholder="'nginx'" mono required />
          <TextField v-model="form.tag" :label="t('services.wizard.tag')" mono />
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
