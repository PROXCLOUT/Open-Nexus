<script setup lang="ts">
import { computed, ref, type Component } from 'vue'
import { useI18n } from 'vue-i18n'
import { Globe } from 'lucide-vue-next'
import { useWebmail } from '../useMail'
import Button from '@/components/ui/Button.vue'
import Drawer from '@/components/ui/Drawer.vue'
import Tabs from '@/components/ui/Tabs.vue'
import MailboxPasswordTab from './MailboxPasswordTab.vue'
import MailboxAppPasswordsTab from './MailboxAppPasswordsTab.vue'
import MailboxAutoresponderTab from './MailboxAutoresponderTab.vue'
import MailboxForwardTab from './MailboxForwardTab.vue'
import MailboxGroupwareTab from './MailboxGroupwareTab.vue'
import MailboxSettingsTab from './MailboxSettingsTab.vue'
import type { S } from '@/api/types'

/** Everything about one mailbox in a side panel; Webmail opens in a new tab through a single-use address. */
const props = defineProps<{ domain: S['MailDomain']; mailbox: S['MailMailbox']; canManage: boolean }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()
const { open, busy, devNotice } = useWebmail(() => props.domain.id)

const TABS: { id: string; component: Component }[] = [
  { id: 'password', component: MailboxPasswordTab },
  { id: 'apppw', component: MailboxAppPasswordsTab },
  { id: 'auto', component: MailboxAutoresponderTab },
  { id: 'forward', component: MailboxForwardTab },
  { id: 'groupware', component: MailboxGroupwareTab },
  { id: 'settings', component: MailboxSettingsTab },
]
const tab = ref('password')
const items = computed(() => TABS.map((x) => ({ id: x.id, label: t(`mail.mailbox.tab.${x.id}`) })))
const active = computed(() => TABS.find((x) => x.id === tab.value))
</script>

<template>
  <Drawer class="wide" :title="mailbox.address" side="right" @close="emit('close')">
    <div class="stack">
      <div class="row">
        <Button variant="primary" :icon="Globe" :busy="busy" safe @click="open(mailbox.id)">{{ t('mail.webmail.open') }}</Button>
      </div>
      <p v-if="devNotice" class="note" role="status">{{ t('mail.webmail.dev_notice') }}</p>
      <Tabs :items="items" :model-value="tab" :label="t('mail.mailbox.tab.label')" @update:model-value="tab = $event" />
      <component :is="active.component" v-if="active" :key="active.id" :domain="domain" :mailbox="mailbox" :can-manage="canManage" @changed="emit('changed')" @close="emit('close')" />
    </div>
  </Drawer>
</template>

<style scoped>
.wide { width: min(40rem, 96vw); }
.note { margin: 0; padding: var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface-2); }
</style>
