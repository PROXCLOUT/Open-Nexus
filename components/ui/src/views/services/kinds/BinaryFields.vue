<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import { binaryArgsValid, binaryEntryValid, binaryShaValid, binaryUrlValid, type BinaryForm } from '../binaryForm'

/** Fields of the new-service wizard for a prebuilt program (runtime binary); edits the given form object in place. */
const props = defineProps<{ form: BinaryForm }>()
const { t } = useI18n()

const archives = ['none', 'tar.gz', 'zip'].map((a) => ({ value: a, label: t(`services.wizard.binary_archive_${a === 'tar.gz' ? 'tgz' : a}`) }))
// show a message only once something was typed
const urlError = computed(() => (props.form.url && !binaryUrlValid(props.form.url) ? t('services.wizard.binary_url_invalid') : ''))
const shaError = computed(() => (props.form.sha256 && !binaryShaValid(props.form.sha256) ? t('services.wizard.binary_sha256_invalid') : ''))
const entryError = computed(() => (!binaryEntryValid(props.form.archive, props.form.entrypoint) ? t('services.wizard.binary_entrypoint_invalid') : ''))
const argsError = computed(() => (!binaryArgsValid(props.form.args) ? t('services.wizard.binary_args_invalid') : ''))
</script>

<template>
  <div class="fields">
    <p class="small muted">{{ t('services.wizard.binary_note') }}</p>
    <TextField v-model="form.url" :label="t('services.wizard.binary_url')" :hint="t('services.wizard.binary_url_hint')" :help="t('services.wizard.binary_url_help')" :placeholder="'https://github.com/org/app/releases/download/v1.0/app-linux-x86_64'" :error="urlError" mono required />
    <TextField v-model="form.sha256" :label="t('services.wizard.binary_sha256')" :hint="t('services.wizard.binary_sha256_hint')" :help="t('services.wizard.binary_sha256_help')" :placeholder="'e3b0c44298fc1c149afbf4c8996fb924…'" :error="shaError" mono required />
    <div class="form-row">
      <SelectField v-model="form.archive" :label="t('services.wizard.binary_archive')" :hint="t('services.wizard.binary_archive_hint')" :options="archives" />
      <TextField v-model="form.entrypoint" :label="t('services.wizard.binary_entrypoint')" :hint="t('services.wizard.binary_entrypoint_hint')" :help="t('services.wizard.binary_entrypoint_help')" :example="form.archive === 'none' ? 'app' : 'bin/app'" :error="entryError" mono :required="form.archive !== 'none'" />
    </div>
    <TextField v-model="form.args" :label="t('services.wizard.binary_args')" :hint="t('services.wizard.binary_args_hint')" :help="t('services.wizard.binary_args_help')" :example="'--data-dir=/srv/project/data'" :error="argsError" multiline mono />
    <div class="form-row">
      <TextField v-model="form.port" type="number" :min="1" :max="65535" :label="t('services.wizard.port')" required />
      <TextField v-model="form.health" :label="t('services.wizard.health_path')" mono />
    </div>
    <Switch v-model="form.tls" :label="t('services.wizard.binary_tls')" :hint="t('services.wizard.binary_tls_hint')" />
  </div>
</template>

<style scoped>
.fields { display: grid; gap: var(--sp-4); }
</style>
