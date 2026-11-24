<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/composables/useApi'
import { jobSecrets, useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/** "WordPress installieren": the one-click store template with the recommended hardening; shows the plan, the administrator password appears once at the end. */
const props = defineProps<{ environmentId: string }>()
const emit = defineEmits<{ close: []; installed: [] }>()
const { t } = useI18n()
const { confirmPlan, showSecrets } = useDialogs()
const { push } = useToasts()

const siteTitle = ref('')
const adminEmail = ref('')
const adminUser = ref('')
const locale = ref('de_DE')
const hardening = ref('recommended')
const touched = ref(false)

const emailOk = computed(() => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(adminEmail.value))
const userOk = computed(() => adminUser.value === '' || (/^[A-Za-z0-9._-]{3,60}$/.test(adminUser.value) && adminUser.value.toLowerCase() !== 'admin'))
const userError = computed(() => (touched.value && !userOk.value ? t(adminUser.value.toLowerCase() === 'admin' ? 'wordpress.admin_name_forbidden' : 'wordpress.install_user_invalid') : ''))
const mailError = computed(() => (touched.value && !emailOk.value ? t('wordpress.install_email_invalid') : ''))
const languages = computed(() => ['de_DE', 'en_US', 'fr_FR', 'es_ES'].map((v) => ({ value: v, label: t(`wordpress.locale.${v}`) })))
const hardeningOptions = computed(() => ['recommended', 'none'].map((v) => ({ value: v, label: t(`wordpress.install_hardening_${v}`) })))

function submit() {
  touched.value = true
  if (!siteTitle.value.trim() || !emailOk.value || !userOk.value) return
  const body = { siteTitle: siteTitle.value.trim(), adminEmail: adminEmail.value.trim(), ...(adminUser.value ? { adminUser: adminUser.value } : {}), locale: locale.value, hardening: hardening.value }
  confirmPlan({
    title: t('wordpress.install_plan_title', { site: body.siteTitle }),
    request: (confirm) => api.POST('/environments/{environmentId}/wordpress', { params: { path: { environmentId: props.environmentId } }, body: { ...body, confirm } as never }),
    onDone: (job) => {
      const secrets = jobSecrets(job)
      secrets && showSecrets({ title: t('wordpress.install_secret_title'), secrets: { [t('wordpress.install_secret_user')]: secrets.adminUser ?? '', [t('wordpress.install_secret_password')]: secrets.adminPassword ?? '' }, text: t('wordpress.install_secret_text') })
      push(t('wordpress.install_started'))
      emit('installed')
    },
  })
  emit('close')
}
</script>

<template>
  <FormDialog novalidate :title="t('wordpress.install')" :submit-label="t('wordpress.install_review')" :disabled="!siteTitle.trim()" @close="emit('close')" @submit="submit">
    <StepIntro :what="t('wordpress.install_what')" :next="t('wordpress.install_next')" />
    <TextField v-model="siteTitle" required :label="t('wordpress.install_title')" :hint="t('wordpress.install_title_hint')" :help="t('wordpress.install_title_help')" :example="t('wordpress.install_title_example')" />
    <TextField
      v-model="adminEmail" required type="email" autocomplete="off" :label="t('wordpress.install_email')" :error="mailError"
      :hint="t('wordpress.install_email_hint')" :help="t('wordpress.install_email_help')" example="chef@example.com"
    />
    <TextField
      v-model="adminUser" autocomplete="off" :label="t('wordpress.install_user')" :error="userError"
      :hint="t('wordpress.install_user_hint')" :help="t('wordpress.install_user_help')" :example="t('wordpress.install_user_example')"
    />
    <SelectField v-model="locale" :label="t('wordpress.install_locale')" :options="languages" :hint="t('wordpress.install_locale_hint')" :help="t('wordpress.install_locale_help')" :example="t('wordpress.install_locale_example')" />
    <SelectField v-model="hardening" :label="t('wordpress.install_hardening')" :options="hardeningOptions" :hint="t('wordpress.install_hardening_hint')" :help="t('wordpress.install_hardening_help')" :example="t('wordpress.install_hardening_example')" />
  </FormDialog>
</template>
