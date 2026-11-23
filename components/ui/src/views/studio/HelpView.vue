<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import Field from '@/components/Field.vue'
import Button from '@/components/Button.vue'

const { t } = useI18n()
</script>

<template>
  <h1>{{ t('studio.help.title') }}</h1>
  <p>{{ t('studio.help.intro') }}</p>
  <form class="card stack" @submit.prevent>
    <Field v-slot="{ id }" :label="t('studio.help.message_label')">
      <textarea :id="id" disabled />
    </Field>
    <p class="muted">{{ t('studio.help.context_note') }}</p>
    <p role="note"><strong>{{ t('studio.help.coming_soon') }}</strong></p>
    <div class="row"><Button variant="primary" type="submit" disabled>{{ t('studio.help.send') }}</Button></div>
  </form>
</template>

<style scoped>
.card { max-width: 40rem; }
</style>
