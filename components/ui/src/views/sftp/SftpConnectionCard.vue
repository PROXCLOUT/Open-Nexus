<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plug, ShieldCheck } from 'lucide-vue-next'
import type { S } from '@/api/types'
import Card from '@/components/ui/Card.vue'
import CopyField from '@/components/ui/CopyField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import Badge from '@/components/ui/Badge.vue'
import { gatewayUser, sftpCommand, slugFromExample } from './sftpPayload'

/** Connection data for FileZilla and the command line: host, port, protocol, login name. Copy buttons on every value. */
const props = defineProps<{ info: S['EnvironmentSsh']; users: S['SshUser'][]; simple: boolean }>()
const { t } = useI18n()

const chosen = ref('')
watch(() => props.users, (u) => { if (!u.some((x) => x.username === chosen.value)) chosen.value = u[0]?.username ?? '' }, { immediate: true })
const slug = computed(() => slugFromExample(props.info.exampleCommand))
const login = computed(() => gatewayUser(props.info.usernamePattern, chosen.value || '<benutzer>', slug.value ?? '<umgebungs-slug>'))
const command = computed(() => sftpCommand(props.info.port, login.value, props.info.host))
const options = computed(() => props.users.map((u) => ({ value: u.username, label: u.username })))
const chosenUser = computed(() => props.users.find((u) => u.username === chosen.value))
</script>

<template>
  <Card :title="t('sftp.conn_title')">
    <template #actions><Badge tone="ok" :icon="ShieldCheck">{{ t('sftp.protocol_sftp') }}</Badge></template>
    <p class="muted lead">{{ simple ? t('sftp.conn_intro.simple') : t('sftp.conn_intro') }}</p>
    <SelectField v-if="users.length > 1" v-model="chosen" :label="t('sftp.conn_user')" :options="options" :hint="t('sftp.conn_user_hint')" />
    <div class="grid">
      <CopyField :label="t('sftp.host')" :value="info.host" />
      <CopyField :label="t('sftp.port')" :value="String(info.port)" />
      <CopyField :label="t('sftp.protocol')" :value="t('sftp.protocol_value')" />
      <CopyField :label="t('sftp.login')" :value="login" />
    </div>
    <p class="muted small">{{ chosenUser?.passwordAuth ? t('sftp.login_password_hint') : t('sftp.login_key_hint') }}</p>

    <h3 class="h"><Plug :size="16" aria-hidden="true" /> {{ t('sftp.fz_title') }}</h3>
    <ol class="steps">
      <li>{{ t('sftp.fz_1') }}</li>
      <li>{{ t('sftp.fz_2') }}</li>
      <li>{{ t('sftp.fz_3', { host: info.host, port: info.port }) }}</li>
      <li>{{ t('sftp.fz_4', { login }) }}</li>
      <li>{{ t('sftp.fz_5') }}</li>
    </ol>
    <HelpDisclosure :text="t('sftp.fz_help')" />

    <template v-if="!simple">
      <CopyField :label="t('sftp.command')" :value="command" />
      <div v-if="info.hostKeyFingerprints?.length" class="fp">
        <p class="muted small">{{ t('sftp.fingerprints') }}</p>
        <CopyField v-for="f in info.hostKeyFingerprints" :key="f" :value="f" />
      </div>
    </template>
    <p v-if="info.ftp.status === 'ftps'" class="muted small">{{ t('sftp.ftps_note', { host: info.ftp.host ?? info.host, port: info.ftp.port ?? 21 }) }}</p>
  </Card>
</template>

<style scoped>
.lead { margin: 0; }
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: var(--sp-3); }
.small { font-size: var(--fs-s); margin: 0; }
.h { display: flex; align-items: center; gap: var(--sp-2); margin: var(--sp-2) 0 0; font-size: var(--fs); }
.steps { margin: 0; padding-left: 1.3rem; display: grid; gap: var(--sp-1); }
.fp { display: grid; gap: var(--sp-2); }
</style>
