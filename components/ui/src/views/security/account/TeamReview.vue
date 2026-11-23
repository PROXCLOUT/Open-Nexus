<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import MembersPanel from '@/components/domain/MembersPanel.vue'
import Card from '@/components/ui/Card.vue'
import SelectField from '@/components/ui/SelectField.vue'
import { useSubscriptionPick } from './useSubscriptionPick'

/** Access review: who can reach this subscription? Removing a person ends their sessions and rotates shared secrets (plan on the server). */
const { t } = useI18n()
const { can } = useAuth()
const { selected, options } = useSubscriptionPick()
</script>

<template>
  <Card :title="t('accountsec.team.title')">
    <p class="muted">{{ t('accountsec.team.intro.simple') }}</p>
    <SelectField v-if="options.length > 1" v-model="selected" :label="t('accountsec.pick')" :options="options" :hint="t('accountsec.pick_hint')" :help="t('accountsec.pick_help')" :example="t('accountsec.pick_example')" />
    <MembersPanel v-if="selected" :key="selected" scope="subscription" :id="selected" :can-manage="can('subscription.members.manage')" />
  </Card>
</template>

<style scoped>
p { margin-block: 0 var(--sp-2); }
</style>
