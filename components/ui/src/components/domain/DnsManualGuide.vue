<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Info, Network } from 'lucide-vue-next'
import CopyField from '@/components/ui/CopyField.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import type { Domain } from '@/api/types'

/**
 * Domain without our DNS zone (`dnsZoneId` null): the records are set at the registrar. This lists exactly which ones
 * (ownership TXT + the target from `dnsTarget`), each with copy buttons, and offers "DNS hier verwalten" when possible.
 */
const props = defineProps<{ domain: Domain; simple?: boolean; canCreateZone: boolean; noProvider?: boolean }>()
const emit = defineEmits<{ manage: [] }>()
const { t } = useI18n()

interface Row { id: string; type: string; name: string; value: string; note?: string }
const rows = computed<Row[]>(() => {
  const d = props.domain
  const out: Row[] = []
  if (d.verification.status !== 'verified' && d.verification.txtName && d.verification.txtValue) out.push({ id: 'txt', type: 'TXT', name: d.verification.txtName, value: d.verification.txtValue, note: t('dns.manual.note_txt') })
  const apexCname = d.dnsTarget.type === 'CNAME' && d.hostname.split('.').length <= 2
  out.push({ id: 'target', type: d.dnsTarget.type, name: d.hostname, value: d.dnsTarget.value, note: apexCname ? t('dns.manual.note_apex_cname') : t('dns.manual.note_target') })
  return out
})
</script>

<template>
  <div class="stack">
    <Card :title="t('dns.manual.title')">
      <p class="intro"><Info :size="18" aria-hidden="true" /> <span>{{ simple ? t('dns.manual.intro.simple') : t('dns.manual.intro') }}</span></p>
      <ul class="plain recs">
        <li v-for="r in rows" :key="r.id" class="rec">
          <h3><span class="type">{{ r.type }}</span> {{ t(`dns.manual.row_${r.id}`) }}</h3>
          <dl class="kv">
            <dt>{{ t('dns.col.type') }}</dt><dd><CopyField :value="r.type" :label="t('dns.col.type')" /></dd>
            <dt>{{ t('dns.col.name') }}</dt><dd><CopyField :value="r.name" :label="t('dns.col.name')" /></dd>
            <dt>{{ t('dns.col.value') }}</dt><dd><CopyField :value="r.value" :label="t('dns.col.value')" /></dd>
          </dl>
          <p v-if="r.note" class="muted note">{{ r.note }}</p>
        </li>
      </ul>
      <p class="muted">{{ t('dns.manual.wait') }}</p>
    </Card>
    <Card :title="t('dns.manual.manage_title')">
      <p>{{ simple ? t('dns.manual.manage_text.simple') : t('dns.manual.manage_text') }}</p>
      <Button v-if="canCreateZone" variant="primary" :icon="Network" @click="emit('manage')">{{ t('dns.manual.manage') }}</Button>
      <p v-else-if="noProvider" class="muted">{{ t('dns.manual.no_provider') }}</p>
    </Card>
  </div>
</template>

<style scoped>
.intro { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0 0 var(--sp-3); }
.recs { display: grid; gap: var(--sp-4); }
.rec { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); }
h3 { margin: 0; font-size: var(--fs); }
.type { display: inline-block; font-family: var(--mono); background: var(--surface-2); border-radius: var(--radius-s); padding: 0 0.4em; }
.note { margin: 0; font-size: var(--fs-s); }
</style>
