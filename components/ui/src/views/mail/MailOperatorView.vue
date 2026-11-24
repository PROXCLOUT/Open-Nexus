<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import Tabs from '@/components/ui/Tabs.vue'
import ServersPanel from './operator/ServersPanel.vue'
import QueuePanel from './operator/QueuePanel.vue'
import MailSettingsPanel from './operator/MailSettingsPanel.vue'
import SpamPanel from './operator/SpamPanel.vue'
import type { S } from '@/api/types'

const { t } = useI18n()
const allowed = ['servers', 'queue', 'spam', 'webmail', 'settings']
const tab = useTabQuery(ref(allowed))
const tabs = computed(() => allowed.map((x) => ({ id: x, label: t(`mailadmin.tab.${x}`) })))

const servers = ref<S['MailServer'][]>([])
const loading = ref(true)
const error = ref('')
async function load() {
  try {
    const res = await unwrap(api.GET('/mail/servers', { params: { query: query({ perPage: 100 }) } }))
    servers.value = res.items
    error.value = ''
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
void load()
</script>

<template>
  <PageHeader :title="t('mailadmin.title')" :subtitle="t('mailadmin.subtitle')" />
  <Tabs v-model="tab" :items="tabs" :label="t('mailadmin.title')" />
  <p v-if="error" class="err" role="alert">{{ error }}</p>
  <ServersPanel v-if="tab === 'servers'" :servers="servers" :loading="loading" @changed="load" />
  <QueuePanel v-else-if="tab === 'queue'" :servers="servers" />
  <MailSettingsPanel v-else-if="tab === 'settings' || tab === 'webmail'" />
  <SpamPanel v-else :servers="servers" />
</template>
