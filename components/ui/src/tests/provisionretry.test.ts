import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'

describe('Einrichtung erneut starten: Texte', () => {
  beforeAll(async () => { await setLocale('de') })

  for (const [lang, failed, stuck, retry] of [
    ['de', 'Die Einrichtung ist fehlgeschlagen.', 'Die Einrichtung hängt.', 'Einrichtung erneut starten'],
    ['en', 'Setup failed.', 'Setup is stuck.', 'Restart setup'],
    ['fr', 'La mise en place a échoué.', 'La mise en place est bloquée.', 'Relancer la mise en place'],
    ['es', 'La configuración ha fallado.', 'La configuración está bloqueada.', 'Reiniciar la configuración'],
  ] as const) {
    it(`notice and button in ${lang}`, async () => {
      await setLocale(lang)
      const t = i18n.global.t
      expect([t('subscriptions.provision_failed'), t('subscriptions.provision_stuck'), t('subscriptions.provision_retry')]).toEqual([failed, stuck, retry])
      expect(t('subscriptions.provision_hint')).not.toBe('subscriptions.provision_hint')
      expect(t('subscriptions.provision_done')).not.toBe('subscriptions.provision_done')
    })
  }
})
