<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, Copy, KeyRound, RefreshCw, ShieldCheck, Trash2, XCircle } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import type { S, Service } from '@/api/types'
import { gitSourceOf } from './gitSource'

/**
 * Deploy key of a service with a private GitHub repository (ADR-0031). Only the PUBLIC key is ever shown; the private half stays on the server.
 * The steps name the exact GitHub path, and write access must stay off (a read-only key is the smallest right GitHub knows).
 */
const props = defineProps<{ service: Service }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()

const source = computed(() => gitSourceOf(props.service))
const id = computed(() => props.service.id)
const key = useLoad(() => unwrap(api.GET('/services/{serviceId}/git-key', { params: { path: { serviceId: id.value } } })))
const current = ref<S['GitKey']>()
const shown = computed(() => current.value ?? key.data.value)
const checking = ref(false)
const result = ref<S['GitKeyCheck']>()
const error = ref('')
const rotating = ref(false)
const removing = ref(false)
const copied = ref(false)

async function copy() {
  if (!shown.value) return
  try {
    await navigator.clipboard.writeText(shown.value.publicKey)
    copied.value = true
    push(t('privategit.copied'))
    setTimeout(() => { copied.value = false }, 1800)
  } catch { push(t('files.copy_failed'), 'danger') }
}

async function check() {
  checking.value = true
  error.value = ''
  result.value = undefined
  try {
    result.value = await unwrap(api.POST('/services/{serviceId}/git-key/check', { params: { path: { serviceId: id.value } } }))
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    checking.value = false
  }
}

async function rotate() {
  current.value = await unwrap(api.POST('/services/{serviceId}/git-key/rotate', { params: { path: { serviceId: id.value } } }))
  result.value = undefined
}

async function remove() {
  await unwrap(api.DELETE('/services/{serviceId}/git-key', { params: { path: { serviceId: id.value } } }))
  emit('changed')
}
</script>

<template>
  <Card v-if="source?.private" :title="t('privategit.title')" data-test="git-key-card">
    <div class="stack">
      <p class="small faint">{{ t('privategit.intro') }}</p>
      <p v-if="key.error.value && !shown" class="error" role="alert" data-test="git-key-error">{{ key.error.value }}</p>
      <template v-if="shown">
        <label class="lbl" for="git-pubkey">{{ t('privategit.public_key') }}</label>
        <div class="row">
          <textarea id="git-pubkey" class="pub" readonly rows="3" :value="shown.publicKey" data-test="git-key-public" />
          <Button variant="secondary" :icon="Copy" data-test="git-key-copy" @click="copy">{{ copied ? t('privategit.copied') : t('privategit.copy') }}</Button>
        </div>
        <dl class="kv">
          <dt>{{ t('privategit.fingerprint') }}</dt><dd><code data-test="git-key-fingerprint">{{ shown.fingerprint }}</code></dd>
          <dt>{{ t('privategit.repository') }}</dt><dd><code>{{ shown.repository }}</code></dd>
          <dt>{{ t('privategit.host_key') }}</dt><dd><ShieldCheck :size="14" aria-hidden="true" /> <code class="small">{{ shown.hostKeyFingerprint }}</code></dd>
        </dl>
        <ol class="steps" data-test="git-key-steps">
          <li>{{ t('privategit.step_open') }}</li>
          <li>{{ t('privategit.step_add') }}</li>
          <li><strong>{{ t('privategit.step_readonly') }}</strong></li>
          <li>{{ t('privategit.step_check') }}</li>
        </ol>
        <div v-if="can('service.manage')" class="row">
          <Button :icon="KeyRound" :loading="checking" data-test="git-key-check" @click="check">{{ t('privategit.check') }}</Button>
          <Button variant="secondary" :icon="RefreshCw" data-test="git-key-rotate" @click="rotating = true">{{ t('privategit.rotate') }}</Button>
          <Button variant="danger" :icon="Trash2" data-test="git-key-delete" @click="removing = true">{{ t('privategit.delete') }}</Button>
        </div>
        <p v-if="result?.ok" class="ok row" role="status" data-test="git-key-ok"><CheckCircle2 :size="16" aria-hidden="true" /> <span>{{ t('privategit.check_ok') }}<template v-if="result.commit"> <code class="small">{{ result.commit.slice(0, 12) }}</code></template></span></p>
        <p v-else-if="result" class="error row" role="alert" data-test="git-key-failed"><XCircle :size="16" aria-hidden="true" /> <span>{{ t(`${result.code}`) }}</span></p>
        <p v-if="error" class="error" role="alert">{{ error }}</p>
      </template>
    </div>
    <ConfirmDialog v-if="rotating" :title="t('privategit.rotate_title')" :text="t('privategit.rotate_text')" :confirm-label="t('privategit.rotate')" :action="rotate" @close="rotating = false" />
    <ConfirmDialog v-if="removing" :title="t('privategit.delete_title')" :text="t('privategit.delete_text')" :confirm-label="t('privategit.delete')" danger :action="remove" @close="removing = false" />
  </Card>
</template>

<style scoped>
.pub { flex: 1; font-family: var(--font-mono); font-size: var(--fs-sm); resize: none; padding: var(--sp-2); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); color: var(--text); }
.lbl { font-weight: 600; }
.kv { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; }
.kv dt { color: var(--text-2); }
.kv dd { margin: 0; overflow-wrap: anywhere; }
.steps { margin: 0; padding-inline-start: var(--sp-5); display: grid; gap: var(--sp-1); }
.ok { color: var(--ok); margin: 0; }
.error { color: var(--danger); margin: 0; }
</style>
