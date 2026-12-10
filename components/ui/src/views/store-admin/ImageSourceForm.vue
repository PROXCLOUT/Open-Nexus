<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, BadgeCheck, Box, Plus, ScanSearch, ShieldAlert, ShieldCheck, Trash2, Wand2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import IconButton from '@/components/ui/IconButton.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'
import { examplePreset, imageDiskTotal, imageProblems, IMAGE_TRUST, newImageEnv, newImagePort, newImageVolume, type ImageDraft } from '@/components/store/storeAdmin'

/**
 * Source "Container-Image" (ADR-0028): one image, pinned by digest, curated by the operator. The digest is never typed from memory: "Digest auflösen" asks
 * the server (`POST /images/resolve`), which asks nexusd for metadata only (nothing is started or pulled). Everything the image says about itself
 * (entrypoint, ports, volumes) is data of a stranger and is shown as text, never as markup. The registry allowlist is no trust control.
 */
const image = defineModel<ImageDraft>({ required: true })
const { t } = useI18n()

const info = ref<S['ImageInfo'] | null>(null)
const resolving = ref(false)
const error = ref('')
const problems = computed(() => imageProblems(image.value))
const num = (v: string) => v.replace(/[^0-9.]/g, '')

async function resolve() {
  resolving.value = true
  error.value = ''
  try {
    const name = image.value.name.trim()
    const tag = image.value.tag.trim()
    info.value = await unwrap(api.POST('/images/resolve', { body: { name, tag: tag || 'latest' } }))
    image.value.digest = info.value.digest
    image.value.trust = info.value.trust
  } catch (e) { error.value = errorMessage(e); info.value = null } finally { resolving.value = false }
}
const trustTone = (v: string) => (v === 'official' ? 'ok' : v === 'verified' ? 'info' : 'warn')
const trustIcon = (v: string) => (v === 'official' ? ShieldCheck : v === 'verified' ? BadgeCheck : ShieldAlert)
const loadPreset = () => { info.value = null; Object.assign(image.value, examplePreset()) }
const hasHttpsPanel = computed(() => image.value.ports.some((p) => p.upstream === 'https'))
const cut = (list: string[] | undefined) => (list ?? []).join(' ')
</script>

<template>
  <div class="stack" data-test="image-form">
    <p class="muted">{{ t('storeadmin.image.intro') }}</p>
    <p class="warn row" role="note"><ShieldAlert :size="16" aria-hidden="true" /> <span>{{ t('storeadmin.image.allowlist_note') }}</span></p>
    <div class="row"><Button variant="ghost" size="s" :icon="Wand2" data-test="image-preset" @click="loadPreset">{{ t('storeadmin.image.preset') }}</Button></div>

    <section class="stack-s">
      <h3><Box :size="16" aria-hidden="true" /> {{ t('storeadmin.image.section_image') }}</h3>
      <div class="form-row">
        <TextField v-model="image.name" required mono :label="t('storeadmin.image.name')" :hint="t('storeadmin.image.name_hint')" :help="t('storeadmin.image.name_help')" example="ghcr.io/team/tool" />
        <TextField v-model="image.tag" mono :label="t('storeadmin.image.tag')" :hint="t('storeadmin.image.tag_hint')" :help="t('storeadmin.image.tag_help')" example="latest" />
      </div>
      <div class="add">
        <TextField v-model="image.digest" required mono :label="t('storeadmin.image.digest')" :hint="t('storeadmin.image.digest_hint')" :help="t('storeadmin.image.digest_help')" example="sha256:3f1a…" />
        <Button variant="secondary" :icon="ScanSearch" :busy="resolving" :disabled="!image.name.trim()" data-test="image-resolve" @click="resolve">{{ t('storeadmin.image.resolve') }}</Button>
      </div>
      <p v-if="error" class="err" role="alert" data-test="image-resolve-error">{{ error }}</p>
      <p class="row small">
        <span>{{ t('storeadmin.image.trust') }}</span>
        <Badge :tone="trustTone(image.trust)" :icon="trustIcon(image.trust)" data-test="image-trust">{{ t(`storeadmin.image.trust.${image.trust}`) }}</Badge>
      </p>
      <p v-if="image.trust === 'community'" class="warn row" role="note" data-test="image-community-warning"><AlertTriangle :size="16" aria-hidden="true" /> <span>{{ t('storeadmin.image.community_warning') }}</span></p>

      <Card v-if="info" :title="t('storeadmin.image.resolved')" data-test="image-info">
        <dl class="kv">
          <dt>{{ t('storeadmin.image.info_registry') }}</dt><dd>{{ info.registry }}</dd>
          <dt>{{ t('storeadmin.image.info_digest') }}</dt><dd><code>{{ info.digest }}</code></dd>
          <dt>{{ t('storeadmin.image.info_platform') }}</dt><dd>{{ info.os }} / {{ info.arch }}</dd>
          <dt>{{ t('storeadmin.image.info_entrypoint') }}</dt><dd><code>{{ cut(info.entrypoint) || '–' }}</code></dd>
          <dt>{{ t('storeadmin.image.info_cmd') }}</dt><dd><code>{{ cut(info.cmd) || '–' }}</code></dd>
          <dt>{{ t('storeadmin.image.info_user') }}</dt><dd><code>{{ info.user || '–' }}</code></dd>
          <dt>{{ t('storeadmin.image.info_ports') }}</dt><dd><code>{{ cut(info.exposedPorts) || '–' }}</code></dd>
          <dt>{{ t('storeadmin.image.info_volumes') }}</dt><dd><code>{{ cut(info.volumes) || '–' }}</code></dd>
          <dt>{{ t('storeadmin.image.info_size') }}</dt><dd>{{ t('storeadmin.image.info_size_value', { mb: Math.round((info.sizeBytes ?? 0) / 1048576), layers: info.layerCount ?? 0 }) }}</dd>
        </dl>
        <p class="small faint">{{ t('storeadmin.image.info_note') }}</p>
      </Card>
    </section>

    <section class="stack-s">
      <h3>{{ t('storeadmin.image.section_ports') }}</h3>
      <p class="small muted">{{ t('storeadmin.image.ports_help') }}</p>
      <div v-for="(p, i) in image.ports" :key="i" class="item" :data-test="`image-port-${i}`">
        <div class="form-row">
          <TextField v-model="p.name" required :label="t('storeadmin.image.port_name')" :hint="t('storeadmin.image.port_name_hint')" :help="t('storeadmin.image.port_name_help')" example="panel" />
          <SelectField v-model="p.proto" :label="t('storeadmin.image.port_proto')" :options="[{ value: 'tcp', label: 'TCP' }, { value: 'udp', label: 'UDP' }]" :hint="t('storeadmin.image.port_proto_hint')" :help="t('storeadmin.image.port_proto_help')" example="TCP" />
          <TextField :model-value="p.containerPort" required mono :label="t('storeadmin.image.port_container')" :hint="t('storeadmin.image.port_container_hint')" :help="t('storeadmin.image.port_container_help')" example="8443" @update:model-value="p.containerPort = num($event)" />
        </div>
        <div class="form-row">
          <Switch v-model="p.public" :label="t('storeadmin.image.port_public')" :hint="t('storeadmin.image.port_public_hint')" :help="t('storeadmin.image.port_public_help')" example="25565" />
          <TextField v-if="p.public" :model-value="p.publicPort" mono :label="t('storeadmin.image.port_public_number')" :hint="t('storeadmin.image.port_public_number_hint')" :help="t('storeadmin.image.port_public_number_help')" example="25565" @update:model-value="p.publicPort = num($event)" />
          <SelectField
            v-else v-model="p.upstream" :label="t('storeadmin.image.port_upstream')" :empty="t('storeadmin.image.port_upstream_none')" :options="[{ value: 'http', label: 'HTTP' }, { value: 'https', label: 'HTTPS' }]"
            :hint="t('storeadmin.image.port_upstream_hint')" :help="t('storeadmin.image.port_upstream_help')" example="HTTPS"
          />
          <IconButton :icon="Trash2" :label="t('storeadmin.image.remove', { name: p.name || String(i + 1) })" @click="image.ports.splice(i, 1)" />
        </div>
      </div>
      <Button size="s" variant="secondary" :icon="Plus" data-test="image-port-add" @click="image.ports.push(newImagePort())">{{ t('storeadmin.image.port_add') }}</Button>
    </section>

    <section class="stack-s">
      <h3>{{ t('storeadmin.image.section_volumes') }}</h3>
      <p class="small muted">{{ t('storeadmin.image.volumes_help') }}</p>
      <div v-for="(v, i) in image.volumes" :key="i" class="form-row item" :data-test="`image-volume-${i}`">
        <TextField v-model="v.name" required :label="t('storeadmin.image.volume_name')" :hint="t('storeadmin.image.volume_name_hint')" :help="t('storeadmin.image.volume_name_help')" example="servers" />
        <TextField v-model="v.path" required mono :label="t('storeadmin.image.volume_path')" :hint="t('storeadmin.image.volume_path_hint')" :help="t('storeadmin.image.volume_path_help')" example="/app/servers" />
        <TextField :model-value="v.sizeGB" required mono :label="t('storeadmin.image.volume_size')" :hint="t('storeadmin.image.volume_size_hint')" :help="t('storeadmin.image.volume_size_help')" example="10" @update:model-value="v.sizeGB = num($event)" />
        <IconButton :icon="Trash2" :label="t('storeadmin.image.remove', { name: v.name || String(i + 1) })" @click="image.volumes.splice(i, 1)" />
      </div>
      <Button size="s" variant="secondary" :icon="Plus" data-test="image-volume-add" @click="image.volumes.push(newImageVolume())">{{ t('storeadmin.image.volume_add') }}</Button>
    </section>

    <section class="stack-s">
      <h3>{{ t('storeadmin.image.section_env') }}</h3>
      <p class="small muted">{{ t('storeadmin.image.env_help') }}</p>
      <div v-for="(e, i) in image.env" :key="i" class="form-row item">
        <TextField v-model="e.name" required mono :label="t('storeadmin.image.env_name')" :hint="t('storeadmin.image.env_name_hint')" :help="t('storeadmin.image.env_name_help')" example="TZ" />
        <TextField v-model="e.input" mono :label="t('storeadmin.image.env_input')" :hint="t('storeadmin.image.env_input_hint')" :help="t('storeadmin.image.env_input_help')" example="TIMEZONE" />
        <TextField v-model="e.default" mono :label="t('storeadmin.image.env_default')" :hint="t('storeadmin.image.env_default_hint')" :help="t('storeadmin.image.env_default_help')" example="Europe/Berlin" />
        <IconButton :icon="Trash2" :label="t('storeadmin.image.remove', { name: e.name || String(i + 1) })" @click="image.env.splice(i, 1)" />
      </div>
      <Button size="s" variant="secondary" :icon="Plus" @click="image.env.push(newImageEnv())">{{ t('storeadmin.image.env_add') }}</Button>
    </section>

    <section class="stack-s">
      <h3>{{ t('storeadmin.image.section_resources') }}</h3>
      <div class="form-row">
        <TextField :model-value="image.memoryMB" required mono :label="t('storeadmin.image.memory')" :hint="t('storeadmin.image.memory_hint')" :help="t('storeadmin.image.resources_help')" example="4096" @update:model-value="image.memoryMB = num($event)" />
        <TextField :model-value="image.cpu" required mono :label="t('storeadmin.image.cpu')" :hint="t('storeadmin.image.cpu_hint')" :help="t('storeadmin.image.resources_help')" example="2" @update:model-value="image.cpu = num($event)" />
        <TextField :model-value="image.diskGB" required mono :label="t('storeadmin.image.disk')" :hint="t('storeadmin.image.disk_hint')" :help="t('storeadmin.image.resources_help')" example="20" @update:model-value="image.diskGB = num($event)" />
      </div>
      <p class="small muted" data-test="image-disk-total">{{ t('storeadmin.image.disk_total', { gb: imageDiskTotal(image) }) }}</p>
    </section>

    <section class="stack-s">
      <h3>{{ t('storeadmin.image.section_network') }}</h3>
      <TextField
        v-model="image.egress" multiline :rows="4" mono :label="t('storeadmin.image.egress')" :hint="t('storeadmin.image.egress_hint')" :help="t('storeadmin.image.egress_help')"
        :example="'registry.example.com:443\napi.example.com:443'"
      />
      <div class="form-row">
        <SelectField
          v-model="image.healthKind" :label="t('storeadmin.image.health')" :options="(['none', 'tcp', 'path'] as const).map((k) => ({ value: k, label: t(`storeadmin.image.health.${k}`) }))"
          :hint="t('storeadmin.image.health_hint')" :help="t('storeadmin.image.health_help')" :example="t('storeadmin.image.health.tcp')"
        />
        <TextField v-if="image.healthKind !== 'none'" v-model="image.healthValue" mono :label="t('storeadmin.image.health_value')" :hint="t('storeadmin.image.health_value_hint')" :help="t('storeadmin.image.health_help')" :example="image.healthKind === 'tcp' ? '8443' : '/health'" />
      </div>
      <Switch v-model="image.tlsInsecureInternal" :label="t('storeadmin.image.tls')" :hint="t('storeadmin.image.tls_hint')" :help="t('storeadmin.image.tls_help')" example="Example App" />
      <p v-if="image.tlsInsecureInternal" class="warn row" role="note" data-test="image-tls-warning"><AlertTriangle :size="16" aria-hidden="true" /> <span>{{ t('storeadmin.image.tls_warning') }}</span></p>
      <p v-if="image.tlsInsecureInternal && !hasHttpsPanel" class="err small" role="alert">{{ t('storeadmin.image.problem.tls') }}</p>
    </section>

    <ul v-if="problems.length" class="plain problems" role="alert" data-test="image-problems">
      <li v-for="p in problems" :key="p" class="err small">{{ t(`storeadmin.image.problem.${p}`) }}</li>
    </ul>
    <p class="small faint">{{ t('storeadmin.image.trust_levels', { levels: IMAGE_TRUST.map((l) => t(`storeadmin.image.trust.${l}`)).join(', ') }) }}</p>
  </div>
</template>

<style scoped>
h3 { display: flex; align-items: center; gap: var(--sp-2); margin: 0; font-size: var(--fs-m); }
.item { padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); display: grid; gap: var(--sp-2); align-items: end; }
.add { display: grid; grid-template-columns: 1fr auto; gap: var(--sp-3); align-items: end; }
.warn { margin: 0; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--warn); border-radius: var(--radius); background: var(--surface-2); align-items: flex-start; }
.kv { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; }
.kv dt { color: var(--text-2); }
.kv dd { margin: 0; overflow-wrap: anywhere; }
.problems { margin: 0; display: grid; gap: var(--sp-1); }
</style>
