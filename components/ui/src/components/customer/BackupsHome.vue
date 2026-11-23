<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Package, ShieldCheck } from 'lucide-vue-next'
import { useLoad } from '@/composables/useApi'
import { allSubscriptions } from '@/api/lists'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Button from '@/components/ui/Button.vue'
import FriendlyEmpty from './FriendlyEmpty.vue'
import TimeTravel from './TimeTravel.vue'

/** Customer backups page: reassurance first, then the time-travel timeline. */
const { t } = useI18n()
const route = useRoute()
const { data: subs, loading, error, reload } = useLoad(() => allSubscriptions(true))
const selected = ref(String(route.query.subscription ?? ''))
watch(subs, (list) => { if (list?.length && !list.some((s) => s.id === selected.value)) selected.value = list[0].id })
</script>

<template>
  <PageHeader :title="t('backups.title')" :subtitle="t('backups.subtitle.simple')" />
  <LoadState :loading="loading" :error="error" :ready="!!subs" @retry="reload">
    <FriendlyEmpty v-if="!subs?.length" :icon="Package" :title="t('backups.no_subscription')" :text="t('backups.no_subscription_hint')">
      <Button variant="primary" to="/help">{{ t('cust.empty.action') }}</Button>
    </FriendlyEmpty>
    <div v-else class="stack">
      <p class="reassure"><ShieldCheck :size="20" aria-hidden="true" /> {{ t('backups.rule.simple') }}</p>
      <SelectField v-if="subs.length > 1" v-model="selected" class="pick" :label="t('backups.subscription')" :options="subs.map((s) => ({ value: s.id, label: s.name }))" />
      <TimeTravel v-if="selected" :key="selected" :subscription-id="selected" />
    </div>
  </LoadState>
</template>

<style scoped>
.pick { max-width: 26rem; }
.reassure { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; max-width: 46rem; color: var(--text-2); font-size: var(--fs-l); }
.reassure svg { flex: none; color: var(--ok); margin-top: 0.15rem; }
</style>
