<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, ApiError, errorMessage, unwrap } from '@/composables/useApi'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import NoServerNotice from './NoServerNotice.vue'
import { EXAMPLE } from '@/utils/mail'
import type { Job } from '@/api/types'

/** POST /mail/domains: starts the job `mail.domain_enable`. */
const emit = defineEmits<{ close: []; created: [job: Job]; serverReady: [] }>()
const { t } = useI18n()
const form = reactive({ domain: '', subscriptionId: '', catchAll: '', defaultQuotaMB: '1024' })
const busy = ref(false)
const error = ref('')
const noServer = ref(false)
const valid = computed(() => /^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/.test(form.domain.trim()) && !!form.subscriptionId && Number(form.defaultQuotaMB) >= 1)

async function submit() {
  busy.value = true
  error.value = ''
  noServer.value = false
  try {
    const job = await unwrap(api.POST('/mail/domains', {
      body: { domain: form.domain.trim().toLowerCase(), subscriptionId: form.subscriptionId, defaultQuotaMB: Number(form.defaultQuotaMB), ...(form.catchAll.trim() ? { catchAll: form.catchAll.trim() } : {}) },
    }))
    emit('created', job as Job)
  } catch (e) {
    if (e instanceof ApiError && e.problem.code === 'mail.no_server') noServer.value = true
    else error.value = errorMessage(e)
  } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('mail.domain.enable')" :busy="busy" :error="error" :disabled="!valid" :submit-label="t('mail.domain.enable')" size="l" @close="emit('close')" @submit="submit">
    <NoServerNotice v-if="noServer" @done="emit('serverReady')" />
    <StepIntro :what="t('mail.create.what')" :next="t('mail.create.next')" />
    <TextField v-model="form.domain" required :label="t('mail.create.domain')" :hint="t('mail.create.domain_hint')" :help="t('mail.create.domain_help')" :example="t('mail.create.domain_example')" :placeholder="t('mail.create.domain_example')" autocomplete="off" />
    <EntityPicker v-model="form.subscriptionId" kind="subscription" required auto-select :label="t('mail.create.subscription')" :hint="t('mail.create.subscription_hint')" :help="t('mail.create.subscription_help')" />
    <TextField v-model="form.catchAll" type="email" :label="t('mail.create.catch_all')" :hint="t('mail.create.catch_all_hint')" :help="t('mail.create.catch_all_help')" :example="EXAMPLE.address" :placeholder="EXAMPLE.address" />
    <TextField v-model="form.defaultQuotaMB" type="number" :min="1" required :label="t('mail.create.quota')" :hint="t('mail.create.quota_hint')" :help="t('mail.create.quota_help')" :example="t('mail.create.quota_example')" />
  </FormDialog>
</template>
