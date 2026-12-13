<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import PrivateRepoField from './PrivateRepoField.vue'

/** Fields of the new-service wizard for one service kind; edits the given form object in place. */
defineProps<{ environmentId: string; form: { url: string; private: boolean; branch: string; build: 'auto' | 'dockerfile' | 'compose'; port: string; health: string; runtime: 'container' | 'node'; nodeVersion: string; installCommand: string; buildCommand: string; startCommand: string } }>()
const { t } = useI18n()
</script>

<template>
  <div class="fields">
        <TextField v-model="form.url" :label="t('services.wizard.git_url')" :placeholder="'https://github.com/org/app.git'" mono required />
        <PrivateRepoField v-model="form.private" :environment-id="environmentId" :url="form.url" />
        <div class="form-row">
          <TextField v-model="form.branch" :label="t('services.wizard.branch')" mono />
          <SelectField v-model="form.runtime" :label="t('services.wizard.app_runtime')" :hint="t('services.wizard.app_runtime_hint')" :help="t('services.wizard.app_runtime_help')" :options="['container', 'node'].map((r) => ({ value: r, label: t(`services.wizard.app_runtime_${r}`) }))" />
        </div>
        <SelectField v-if="form.runtime === 'container'" v-model="form.build" :label="t('services.wizard.build')" :options="['auto', 'dockerfile', 'compose'].map((r) => ({ value: r, label: t(`services.wizard.build_${r}`) }))" />
        <template v-else>
          <SelectField v-model="form.nodeVersion" :label="t('services.wizard.node_version')" :hint="t('services.wizard.node_version_hint')" :help="t('services.wizard.node_version_help')" :options="['24', '22', '20', '18'].map((v) => ({ value: v, label: `Node.js ${v}` }))" />
          <TextField v-model="form.installCommand" :label="t('services.wizard.node_install')" :hint="t('services.wizard.node_install_hint')" :help="t('services.wizard.node_install_help')" example="npm ci" mono required />
          <TextField v-model="form.buildCommand" :label="t('services.wizard.node_build')" :hint="t('services.wizard.node_build_hint')" :help="t('services.wizard.node_build_help')" example="npm run build" mono />
          <TextField v-model="form.startCommand" :label="t('services.wizard.node_start')" :hint="t('services.wizard.node_start_hint')" :help="t('services.wizard.node_start_help')" example="node dist/server.js" mono required />
        </template>
        <div class="form-row">
          <TextField v-model="form.port" type="number" :min="1" :max="65535" :label="t('services.wizard.port')" required />
          <TextField v-model="form.health" :label="t('services.wizard.health_path')" mono />
        </div>
  </div>
</template>

<style scoped>
.fields { display: grid; gap: var(--sp-4); }
</style>
