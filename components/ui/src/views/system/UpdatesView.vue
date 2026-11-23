<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Server, Package } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import Tabs from '@/components/ui/Tabs.vue'
import PlatformUpdates from './PlatformUpdates.vue'
import SoftwareInventory from '@/views/software/SoftwareInventory.vue'
import SoftwareUpdates from '@/views/software/SoftwareUpdates.vue'

/** Updates & Wartung: the platform itself (image, channel, maintenance window) and the software of all customer services. */
const { t } = useI18n()
const { can } = useAuth()
const items = computed(() => [
  { id: 'platform', label: t('updates.tab.platform'), icon: Server },
  ...(can('software.read', 'system.read') ? [{ id: 'software', label: t('updates.tab.software'), icon: Package }] : []),
])
const tab = useTabQuery(computed(() => items.value.map((i) => i.id)))
</script>

<template>
  <PageHeader :title="t('updates.title')" :subtitle="tab === 'software' ? t('updates.subtitle_software') : t('updates.subtitle')" />
  <Tabs v-model="tab" :items="items" :label="t('updates.title')" />
  <PlatformUpdates v-if="tab === 'platform'" />
  <div v-else class="stack">
    <SoftwareInventory v-if="can('system.read')" />
    <h2 class="sub">{{ t('updates.available_updates') }}</h2>
    <SoftwareUpdates />
  </div>
</template>

<style scoped>
.sub { font-size: var(--fs-l); margin: var(--sp-3) 0 0; }
</style>
