<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, XCircle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { formatDate } from '@/utils/format'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import DiagnosisCard from './DiagnosisCard.vue'
import type { S } from '@/api/types'

/** "Jetzt prüfen": asks the name servers and public resolvers (delegation at the registrar, serial, selected records). Changes nothing. */
const props = defineProps<{ zoneId: string; simple?: boolean }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()

const result = ref<S['DnsCheckResult']>()
const error = ref('')
const busy = ref(true)

async function run() {
  busy.value = true
  error.value = ''
  try { result.value = await unwrap(api.POST('/dns/zones/{zoneId}/check', { params: { path: { zoneId: props.zoneId } } })) } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
onMounted(run)
</script>

<template>
  <Dialog :title="t('dns.check.title')" size="l" @close="emit('close')">
    <Skeleton v-if="busy" :lines="4" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template v-if="result">
      <p class="muted">{{ t('dns.check.checked_at', { at: formatDate(result.checkedAt) }) }}</p>
      <p class="state" :class="result.delegation.status === 'ok' || result.delegation.status === 'external' ? 'ok' : 'bad'" role="status">
        <component :is="result.delegation.status === 'ok' || result.delegation.status === 'external' ? CheckCircle2 : XCircle" :size="18" aria-hidden="true" />
        <span>{{ simple ? t(`dns.delegation.${result.delegation.status}.simple`) : t(`dns.delegation.${result.delegation.status}`) }}</span>
      </p>
      <dl v-if="!simple && (result.delegation.expected?.length || result.delegation.found?.length)" class="kv">
        <template v-if="result.delegation.expected?.length"><dt>{{ t('dns.check.expected') }}</dt><dd><code>{{ result.delegation.expected.join(', ') }}</code></dd></template>
        <template v-if="result.delegation.found?.length"><dt>{{ t('dns.check.found') }}</dt><dd><code>{{ result.delegation.found.join(', ') }}</code></dd></template>
      </dl>
      <h3>{{ t('dns.check.resolvers') }}</h3>
      <ul class="plain resolvers">
        <li v-for="r in result.resolvers" :key="r.resolver">
          <p class="state" :class="r.ok ? 'ok' : 'bad'">
            <component :is="r.ok ? CheckCircle2 : XCircle" :size="16" aria-hidden="true" />
            <code>{{ r.resolver }}</code>
            <span>{{ r.ok ? t('dns.check.resolver_ok') : t('dns.check.resolver_diff') }}</span>
          </p>
          <ul v-if="r.mismatches?.length" class="plain mism">
            <li v-for="(m, i) in r.mismatches" :key="i">{{ t('dns.check.mismatch', { name: m.name, type: m.type, expected: m.expected, found: m.found ?? t('dns.check.nothing') }) }}</li>
          </ul>
        </li>
      </ul>
      <p v-if="result.resolvers.every((r) => r.ok)" class="muted">{{ t('dns.check.all_ok') }}</p>
      <p v-else class="muted">{{ t('dns.check.propagation') }}</p>
      <DiagnosisCard v-if="result.diagnosis" :diagnosis="result.diagnosis" compact />
    </template>
    <template #footer>
      <Button variant="ghost" :busy="busy" @click="run">{{ t('dns.check.again') }}</Button>
      <Button variant="primary" @click="emit('close')">{{ t('common.close') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.state { display: flex; gap: var(--sp-2); align-items: center; margin: 0; flex-wrap: wrap; }
.state.ok { color: var(--ok); font-weight: 600; }
.state.bad { color: var(--danger); font-weight: 600; }
.resolvers { display: grid; gap: var(--sp-2); }
.mism { margin: var(--sp-1) 0 0 1.5rem; font-size: var(--fs-s); color: var(--text-2); }
h3 { margin: var(--sp-2) 0 0; font-size: var(--fs); }
</style>
