<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialogs } from '@/composables/useDialogs'
import { api } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Standby waehlen (oder Replikation abschalten); danach Plan und Bestaetigung. */
const props = defineProps<{ server: S['MailServer']; servers: S['MailServer'][] }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const standby = ref(props.server.replication.role === 'primary' ? (props.server.replication.peerServerId ?? '') : '')
const options = computed(() => props.servers.filter((s) => s.id !== props.server.id).map((s) => ({ value: s.id, label: s.name })))

function submit() {
  const id = standby.value || null
  confirmPlan({
    title: t(id ? 'mailadmin.repl.title_set' : 'mailadmin.repl.title_off', { name: props.server.name }),
    request: (confirm) => api.PUT('/mail/servers/{mailServerId}/replication' as never, { params: { path: { mailServerId: props.server.id } }, body: { standbyServerId: id, confirm } } as never) as never,
    onDone: () => { push(t('mailadmin.repl.done')); emit('changed') },
  })
  emit('close')
}
</script>

<template>
  <FormDialog :title="t('mailadmin.repl.dialog_title', { name: server.name })" :submit-label="t('mailadmin.repl.next')" size="s" @close="emit('close')" @submit="submit">
    <SelectField v-model="standby" :label="t('mailadmin.repl.standby')" :hint="t('mailadmin.repl.standby_hint')" :example="t('mailadmin.repl.standby_example')" :options="options" :empty="t('mailadmin.repl.off')" />
  </FormDialog>
</template>
