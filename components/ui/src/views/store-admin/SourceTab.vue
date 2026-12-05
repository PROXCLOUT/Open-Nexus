<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import ImageSourceForm from './ImageSourceForm.vue'
import { SOURCE_TYPES, type Draft } from '@/components/store/storeAdmin'

/** Tab "Quelle": where the software comes from. Always pinned (exact versions, checksums, digests): the pin is part of the version. */
const draft = defineModel<Draft>({ required: true })
const { t } = useI18n()
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('storeadmin.source.intro') }}</p>
    <SelectField
      v-model="draft.source.type" required :label="t('storeadmin.source.type')" :options="SOURCE_TYPES.map((s) => ({ value: s, label: t(`storeadmin.source.type.${s}`) }))"
      :hint="t('storeadmin.source.type_hint')" :help="t('storeadmin.source.type_help')" :example="t('storeadmin.source.type.image')"
    />

    <template v-if="draft.source.type === 'script'">
      <p class="muted">{{ t('storeadmin.source.script_note') }}</p>
      <div class="form-row">
        <TextField v-model="draft.source.gitUrl" :label="t('storeadmin.source.git_url')" :hint="t('storeadmin.source.git_url_hint')" :help="t('storeadmin.source.git_url_help')" example="https://git.example.org/team/tool.git" />
        <TextField v-model="draft.source.gitRef" :label="t('storeadmin.source.git_ref')" :hint="t('storeadmin.source.git_ref_hint')" :help="t('storeadmin.source.git_ref_help')" example="v1.4.2" />
      </div>
      <div class="form-row">
        <TextField v-model="draft.source.imageName" mono :label="t('storeadmin.source.image_name')" :hint="t('storeadmin.source.image_name_hint')" :help="t('storeadmin.source.image_name_help')" example="registry.example.org/team/tool" />
        <TextField v-model="draft.source.imageDigest" mono :label="t('storeadmin.source.image_digest')" :hint="t('storeadmin.source.digest_hint')" :help="t('storeadmin.source.digest_help')" example="sha256:3f1a…" />
      </div>
    </template>

    <ImageSourceForm v-else-if="draft.source.type === 'image'" v-model="draft.source.image" />

    <template v-else-if="draft.source.type === 'compose'">
      <TextField v-model="draft.source.composeDigest" required mono :label="t('storeadmin.source.compose_digest')" :hint="t('storeadmin.source.digest_hint')" :help="t('storeadmin.source.digest_help')" example="sha256:9c2b…" />
      <TextField
        v-model="draft.source.composeImages" multiline :rows="4" required mono :label="t('storeadmin.source.compose_images')" :hint="t('storeadmin.source.compose_images_hint')"
        :help="t('storeadmin.source.compose_images_help')" example="docker.io/library/nginx sha256:ab12…"
      />
    </template>

    <template v-else-if="draft.source.type === 'npm'">
      <div class="form-row">
        <TextField v-model="draft.source.package" required mono :label="t('storeadmin.source.package')" :hint="t('storeadmin.source.npm_package_hint')" :help="t('storeadmin.source.npm_package_help')" example="@acme/cli" />
        <TextField v-model="draft.source.version" required mono :label="t('storeadmin.source.version')" :hint="t('storeadmin.source.version_hint')" :help="t('storeadmin.source.version_help')" example="2.3.1" />
      </div>
      <TextField v-model="draft.source.integrity" required mono :label="t('storeadmin.source.integrity')" :hint="t('storeadmin.source.integrity_hint')" :help="t('storeadmin.source.integrity_help')" example="sha512-Qm9…==" />
      <TextField v-model="draft.source.registry" :label="t('storeadmin.source.registry')" :hint="t('storeadmin.source.registry_hint')" :help="t('storeadmin.source.registry_help')" example="npm-mirror" />
    </template>

    <template v-else>
      <div class="form-row">
        <TextField v-model="draft.source.package" required mono :label="t('storeadmin.source.package')" :hint="t('storeadmin.source.apt_package_hint')" :help="t('storeadmin.source.apt_package_help')" example="imagemagick" />
        <TextField v-model="draft.source.version" required mono :label="t('storeadmin.source.version')" :hint="t('storeadmin.source.version_hint')" :help="t('storeadmin.source.version_help')" example="8:7.1.1.43+dfsg1-1" />
      </div>
      <div class="form-row">
        <TextField v-model="draft.source.snapshot" required mono :label="t('storeadmin.source.snapshot')" :hint="t('storeadmin.source.snapshot_hint')" :help="t('storeadmin.source.snapshot_help')" example="20261101T000000Z" />
        <TextField v-model="draft.source.suite" :label="t('storeadmin.source.suite')" :hint="t('storeadmin.source.suite_hint')" :help="t('storeadmin.source.suite_help')" example="trixie" />
      </div>
      <TextField v-model="draft.source.sha256" required mono :label="t('storeadmin.source.sha256')" :hint="t('storeadmin.source.sha256_hint')" :help="t('storeadmin.source.sha256_help')" example="b94d27b9…" />
    </template>
  </div>
</template>
