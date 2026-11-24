<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { bitsToMode, isValidMode, modeToBits, type ModeBits } from '@/views/files/filePath'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'

/** Permissions with checkboxes (owner/group/others x read/write/run) and the matching number; both stay in sync. */
const props = defineProps<{ title: string; mode: string; folders: boolean; busy?: boolean; error?: string }>()
const emit = defineEmits<{ close: []; submit: [mode: string, recursive: boolean] }>()
const { t } = useI18n()

const bits = reactive<ModeBits>(modeToBits(props.mode))
const typed = ref(bitsToMode(bits))
const recursive = ref(false)
const WHO = ['owner', 'group', 'other'] as const
const WHAT = ['r', 'w', 'x'] as const

const mode = computed(() => bitsToMode(bits))
function toggle(who: (typeof WHO)[number], what: (typeof WHAT)[number], on: boolean) {
  bits[who][what] = on
  typed.value = bitsToMode(bits)
}
function onTyped(v: string) {
  typed.value = v
  if (isValidMode(v)) Object.assign(bits, modeToBits(v))
}
const valid = computed(() => isValidMode(typed.value))
</script>

<template>
  <FormDialog :title="title" :busy="busy" :error="error" :disabled="!valid" :submit-label="t('files.apply')" @close="emit('close')" @submit="emit('submit', valid ? typed : mode, recursive)">
    <p class="muted">{{ t('files.chmod_intro') }}</p>
    <table class="grid">
      <caption class="sr-only">{{ t('files.chmod') }}</caption>
      <thead>
        <tr><th scope="col" /><th v-for="w in WHAT" :key="w" scope="col">{{ t(`files.perm_${w}`) }}</th></tr>
      </thead>
      <tbody>
        <tr v-for="who in WHO" :key="who">
          <th scope="row">{{ t(`files.who_${who}`) }}</th>
          <td v-for="w in WHAT" :key="w">
            <input type="checkbox" :checked="bits[who][w]" :aria-label="`${t(`files.who_${who}`)}: ${t(`files.perm_${w}`)}`" @change="toggle(who, w, ($event.target as HTMLInputElement).checked)" />
          </td>
        </tr>
      </tbody>
    </table>
    <TextField :label="t('files.chmod_number')" :model-value="typed" mono :hint="t('files.chmod_number_hint')" :example="'0644'" :error="valid ? undefined : t('files.chmod_invalid')" @update:model-value="onTyped" />
    <label v-if="folders" class="rec"><input v-model="recursive" type="checkbox" /> {{ t('files.chmod_recursive') }}</label>
  </FormDialog>
</template>

<style scoped>
.grid { border-collapse: collapse; }
.grid th, .grid td { padding: 0.3rem 0.9rem; text-align: center; }
.grid tbody th { text-align: left; font-weight: 600; }
.grid input { width: 1.15rem; height: 1.15rem; }
.rec { display: flex; gap: var(--sp-2); align-items: center; }
</style>
