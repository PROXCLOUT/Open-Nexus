<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import TextField from '@/components/ui/TextField.vue'
import { egressProblem, hostProblem, parseLines } from './stacks'
import type { ComposeStack } from '@/api/types'

/** What the stack may reach from the inside (`host:port`, exact names) and which hosts the build may use (ports 80 and 443). */
const props = defineProps<{ stack: ComposeStack; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { push } = useToasts()

const egress = ref('')
const hosts = ref('')
function fill() { egress.value = (props.stack.config?.egress ?? []).join('\n'); hosts.value = (props.stack.config?.buildHosts ?? []).join('\n') }
fill()
watch(() => props.stack.config, fill)

const egressList = computed(() => parseLines(egress.value))
const hostList = computed(() => parseLines(hosts.value))
const egressErrors = computed(() => egressList.value.flatMap((e) => { const p = egressProblem(e); return p ? [t(`stacks.network.err.${p}`, { entry: e })] : [] }))
const hostErrors = computed(() => hostList.value.flatMap((e) => { const p = hostProblem(e); return p ? [t(`stacks.network.host_err.${p}`, { entry: e })] : [] }))
const invalid = computed(() => egressErrors.value.length + hostErrors.value.length > 0)
const busy = ref(false)
const error = ref('')

async function save() {
  if (invalid.value) return
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.PUT('/stacks/{stackId}/config', { params: { path: { stackId: props.stack.id } }, body: { egress: egressList.value, buildHosts: hostList.value } }))
    push(t('stacks.network.saved'))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <form class="stack" data-test="stack-network" @submit.prevent="save">
    <Card :title="t('stacks.network.egress_title')">
      <div class="stack">
        <p class="small muted">{{ t('stacks.network.egress_hint') }}</p>
        <TextField v-model="egress" :label="t('stacks.network.egress_label')" :example="t('stacks.network.egress_example')" multiline :rows="6" mono :disabled="!canManage" data-test="stack-egress" />
        <ul v-if="egressErrors.length" class="err plain" role="alert" data-test="stack-egress-errors"><li v-for="e in egressErrors" :key="e">{{ e }}</li></ul>
      </div>
    </Card>
    <Card :title="t('stacks.network.build_title')">
      <div class="stack">
        <p class="small muted">{{ t('stacks.network.build_hint') }}</p>
        <TextField v-model="hosts" :label="t('stacks.network.build_label')" :example="t('stacks.network.build_example')" multiline :rows="4" mono :disabled="!canManage" data-test="stack-buildhosts" />
        <ul v-if="hostErrors.length" class="err plain" role="alert"><li v-for="e in hostErrors" :key="e">{{ e }}</li></ul>
      </div>
    </Card>
    <p class="small muted">{{ t('stacks.services.apply_hint') }}</p>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <div v-if="canManage" class="row"><Button variant="primary" type="submit" :icon="Save" :busy="busy" :disabled="invalid" data-test="stack-network-save">{{ t('common.save') }}</Button></div>
  </form>
</template>

<style scoped>
.err { color: var(--danger); margin: 0; }
</style>
