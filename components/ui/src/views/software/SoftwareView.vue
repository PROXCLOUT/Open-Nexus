<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, query, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/domain/PageHeader.vue'
import Card from '@/components/ui/Card.vue'
import SelectField from '@/components/ui/SelectField.vue'
import SoftwareUpdates from './SoftwareUpdates.vue'
import UpdatePolicyForm from './UpdatePolicyForm.vue'

/** Software updates for everything the person may see: plain sentences for customers, versions and levels for developers and operators. */
const { t } = useI18n()
const { simple, can } = useAuth()

const showPolicy = computed(() => can('software.policy.manage'))
const subs = useLoad(async () => (showPolicy.value ? (await unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100, sort: 'name' }) } }))).items : []))
const subscriptionId = ref('')
watch(() => subs.data.value, (list) => { if (list?.length && !subscriptionId.value) subscriptionId.value = list[0].id }, { immediate: true })
</script>

<template>
  <PageHeader :title="t('software.title')" :subtitle="simple ? t('software.subtitle.simple') : t('software.subtitle')" />
  <div class="stack">
    <SoftwareUpdates />
    <Card v-if="showPolicy && subs.data.value?.length" :title="t('software.policy.title')">
      <div class="stack">
        <SelectField
          v-if="subs.data.value.length > 1" v-model="subscriptionId" :label="t('software.policy.subscription')" :hint="t('software.policy.subscription_hint')"
          :options="subs.data.value.map((s) => ({ value: s.id, label: s.name }))"
        />
        <UpdatePolicyForm v-if="subscriptionId" :key="subscriptionId" scope="subscription" :id="subscriptionId" />
      </div>
    </Card>
  </div>
</template>
