<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import EnvironmentPicker from '@/components/domain/EnvironmentPicker.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import { refProblem, repoProblem } from './stacks'

/** Creating a stack makes the deploy key on the server; the next page shows it with the three steps (key in GitHub, approve, inspect). */
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { push } = useToasts()
const router = useRouter()

const environmentId = ref('')
const projectId = ref('')
const name = ref('')
const repo = ref('')
const ref_ = ref('')
const touched = ref(false)
const busy = ref(false)
const error = ref('')
const REPO_EXAMPLE = 'git@github.com:owner/repo.git'
const REF_EXAMPLE = 'refs/heads/main'

const nameError = computed(() => (touched.value && name.value.trim() === '' ? t('stacks.create.name_required') : ''))
const repoError = computed(() => { const p = touched.value || repo.value ? repoProblem(repo.value) : null; return p ? t(`stacks.create.repo_${p}`) : '' })
const refError = computed(() => { const p = touched.value || ref_.value ? refProblem(ref_.value) : null; return p ? t(`stacks.create.ref_${p}`) : '' })

async function submit() {
  touched.value = true
  if (!environmentId.value || name.value.trim() === '' || repoProblem(repo.value) || refProblem(ref_.value)) return
  busy.value = true
  error.value = ''
  try {
    const created = await unwrap(api.POST('/environments/{environmentId}/stacks', { params: { path: { environmentId: environmentId.value } }, body: { name: name.value.trim(), repo: repo.value.trim(), ref: ref_.value.trim() } }))
    push(t('stacks.create.done'))
    emit('close')
    void router.push(`/stacks/${created.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('stacks.create.title')" :submit-label="t('stacks.create.submit')" :busy="busy" :error="error" novalidate size="m" @close="emit('close')" @submit="submit">
    <p class="small muted">{{ t('stacks.create.intro') }}</p>
    <EnvironmentPicker v-model="environmentId" v-model:project="projectId" />
    <TextField v-model="name" :label="t('stacks.create.name')" :error="nameError" required autocomplete="off" data-test="stack-create-name" />
    <TextField v-model="repo" :label="t('stacks.create.repo')" :hint="t('stacks.create.repo_hint')" :placeholder="REPO_EXAMPLE" :error="repoError" mono required autocomplete="off" data-test="stack-create-repo" />
    <TextField v-model="ref_" :label="t('stacks.create.ref')" :hint="t('stacks.create.ref_hint')" :placeholder="REF_EXAMPLE" :error="refError" mono required autocomplete="off" data-test="stack-create-ref" />
    <ol class="small muted steps">
      <li>{{ t('stacks.guide.github') }}</li>
      <li>{{ t('stacks.guide.approve') }}</li>
      <li>{{ t('stacks.guide.inspect') }}</li>
    </ol>
  </FormDialog>
</template>

<style scoped>
.steps { margin: 0; padding-inline-start: var(--sp-5); display: grid; gap: var(--sp-1); }
</style>
