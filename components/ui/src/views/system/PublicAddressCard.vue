<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, MinusCircle, Network, Save, Stethoscope, XCircle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { formatDate } from '@/utils/format'
import { validateAddress } from '@/utils/publicAddress'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import type { S } from '@/api/types'

/**
 * Öffentliche Adresse eines Servers: IPv4, IPv6 und Hostname. Mail und DNS brauchen sie (Web läuft über den Tunnel).
 * "Prüfen" vergleicht Hostname und Rückwärtseintrag (PTR) per DNS; es geht nie ein anderer externer Dienst an.
 */
const props = defineProps<{ node: S['Node'] }>()
const emit = defineEmits<{ saved: [node: S['Node']] }>()
const { t } = useI18n()

const form = reactive({ publicIPv4: '', publicIPv6: '', publicHostname: '' })
const errors = reactive<Record<string, string>>({})
const busy = ref(false)
const checking = ref(false)
const error = ref('')
const saved = ref(false)
const result = ref<S['NodePublicAddressCheck']>()

function fill() {
  form.publicIPv4 = props.node.publicIPv4 ?? ''
  form.publicIPv6 = props.node.publicIPv6 ?? ''
  form.publicHostname = props.node.publicHostname ?? ''
}
watch(() => props.node, fill, { immediate: true })

const dirty = computed(() => form.publicIPv4.trim() !== (props.node.publicIPv4 ?? '') || form.publicIPv6.trim() !== (props.node.publicIPv6 ?? '') || form.publicHostname.trim().toLowerCase() !== (props.node.publicHostname ?? ''))

function validate(): boolean {
  for (const k of Object.keys(errors)) delete errors[k]
  const found = validateAddress(form)
  for (const [field, kind] of Object.entries(found)) errors[field] = t(`publicaddress.err.${kind}`)
  return Object.keys(errors).length === 0
}

async function save() {
  if (!validate()) return
  busy.value = true
  error.value = ''
  saved.value = false
  try {
    const node = await unwrap(api.PATCH('/system/nodes/{nodeId}', {
      params: { path: { nodeId: props.node.id } },
      body: { publicIPv4: form.publicIPv4.trim() || null, publicIPv6: form.publicIPv6.trim() || null, publicHostname: form.publicHostname.trim().toLowerCase().replace(/\.$/, '') || null },
    }))
    saved.value = true
    result.value = undefined
    emit('saved', node)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function check() {
  checking.value = true
  error.value = ''
  try {
    result.value = await unwrap(api.POST('/system/nodes/{nodeId}/public-address/check', { params: { path: { nodeId: props.node.id } } }))
  } catch (e) { error.value = errorMessage(e) } finally { checking.value = false }
}

const icon = (status: string) => (status === 'ok' ? CheckCircle2 : status === 'skipped' ? MinusCircle : XCircle)
const hasAddress = computed(() => !!(props.node.publicIPv4 || props.node.publicIPv6))
</script>

<template>
  <Card :title="t('publicaddress.title')">
    <template #actions>
      <Button variant="secondary" :icon="Stethoscope" :busy="checking" :disabled="!hasAddress || dirty" @click="check">{{ t('publicaddress.check') }}</Button>
    </template>
    <form class="form" novalidate @submit.prevent="save">
      <p class="lead"><Network :size="16" aria-hidden="true" /> {{ t('publicaddress.lead') }}</p>
      <div class="grid">
        <TextField v-model="form.publicIPv4" :label="t('publicaddress.ipv4')" :hint="t('publicaddress.ipv4_hint')" :help="t('publicaddress.ipv4_help')" :example="t('publicaddress.ipv4_example')" :error="errors.publicIPv4" mono autocomplete="off" />
        <TextField v-model="form.publicIPv6" :label="t('publicaddress.ipv6')" :hint="t('publicaddress.ipv6_hint')" :help="t('publicaddress.ipv6_help')" :example="t('publicaddress.ipv6_example')" :error="errors.publicIPv6" mono autocomplete="off" />
      </div>
      <TextField v-model="form.publicHostname" :label="t('publicaddress.hostname')" :hint="t('publicaddress.hostname_hint')" :help="t('publicaddress.hostname_help')" :example="t('publicaddress.hostname_example')" :error="errors.publicHostname" mono autocomplete="off" />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <p v-else-if="saved && !dirty" class="ok" role="status">{{ t('publicaddress.saved') }}</p>
      <div><Button type="submit" variant="primary" :icon="Save" :busy="busy" :disabled="!dirty">{{ t('common.save') }}</Button></div>
    </form>

    <section v-if="result" class="result" :aria-label="t('publicaddress.result_title')">
      <h3>{{ t('publicaddress.result_title') }} <span class="small muted">{{ formatDate(result.checkedAt, 'short') }}</span></h3>
      <ul class="checks">
        <li v-for="c in result.checks" :key="c.id">
          <component :is="icon(c.status)" :size="16" :class="c.status === 'ok' ? 'ok' : c.status === 'skipped' ? 'muted' : 'err'" aria-hidden="true" />
          <span>
            <strong>{{ t(`publicaddress.check_${c.id}`) }}</strong>
            <span class="small"> · {{ t(`publicaddress.status_${c.status}`) }}</span>
            <span v-if="c.found.length" class="small muted"> · {{ t('publicaddress.found') }} <code>{{ c.found.join(', ') }}</code></span>
            <span v-if="c.status !== 'ok' && c.expected" class="small muted"> · {{ t('publicaddress.expected') }} <code>{{ c.expected }}</code></span>
          </span>
        </li>
      </ul>
      <p v-if="result.checks.some((c) => c.status === 'mismatch' && c.id.startsWith('hostname'))" class="small muted">{{ t('publicaddress.proxy_hint') }}</p>
    </section>

    <div class="guides">
      <HelpDisclosure :text="t('publicaddress.guide_forwarding')" />
      <HelpDisclosure :text="t('publicaddress.guide_ptr')" />
      <HelpDisclosure :text="t('publicaddress.guide_relay')" />
    </div>
  </Card>
</template>

<style scoped>
.form { display: grid; gap: var(--sp-4); }
.lead { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; color: var(--text-2); font-size: var(--fs-s); }
.grid { display: grid; gap: var(--sp-4); grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); }
.ok { color: var(--ok); }
.err { color: var(--danger); }
.muted { color: var(--text-2); }
.small { font-size: var(--fs-s); }
.result { margin-top: var(--sp-5); display: grid; gap: var(--sp-2); }
.result h3 { font-size: var(--fs); margin: 0; }
.checks { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-2); }
.checks li { display: flex; gap: var(--sp-2); align-items: flex-start; }
.checks svg { flex: none; margin-top: 0.15rem; }
.guides { margin-top: var(--sp-5); display: grid; gap: var(--sp-2); }
</style>
