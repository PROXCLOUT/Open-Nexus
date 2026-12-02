import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { ApiError } from '../composables/useApi'
import {
  COUNTRY_CODES, addressLines, countryOptions, hasProfile, isVatProblem, normalizeVatId, profileBody, profileForm, vatPrefixMismatch, vatPrefixOf,
} from '../utils/customerProfile'

const customer = { name: 'Acme', companyName: null, addressLine1: 'Musterstraße 1', addressLine2: null, postalCode: '1010', city: 'Wien', region: null, country: 'AT', vatId: 'ATU12345678', billingEmail: null }

describe('Adresse und USt-IdNr. des Kunden', () => {
  it('die Länderliste ist dieselbe wie im Control-Plane (TaxProfile::COUNTRIES)', () => {
    const php = readFileSync(join(__dirname, '../../../control-plane/src/Customer/TaxProfile.php'), 'utf8')
    const block = php.slice(php.indexOf('COUNTRIES = ['), php.indexOf('];', php.indexOf('COUNTRIES = [')))
    const server = [...block.matchAll(/'([A-Z]{2})'/g)].map((m) => m[1])
    expect([...COUNTRY_CODES]).toEqual(server)
  })

  it('Länderauswahl: DACH zuerst, Namen in der Oberfläche-Sprache', () => {
    const de = countryOptions('de')
    expect(de.slice(0, 3).map((o) => o.value)).toEqual(['DE', 'AT', 'CH'])
    expect(de.find((o) => o.value === 'AT')?.label).toBe('Österreich')
    expect(countryOptions('en').find((o) => o.value === 'AT')?.label).toBe('Austria')
    expect(new Set(de.map((o) => o.value)).size).toBe(COUNTRY_CODES.length)
  })

  it('normalisiert wie der Server: Großbuchstaben ohne Leerzeichen, Punkte, Bindestriche', () => {
    expect(normalizeVatId(' at u 1234.5678 ')).toBe('ATU12345678')
    expect(normalizeVatId('CHE-123.456.789 MWST')).toBe('CHE123456789MWST')
  })

  it('Präfix passt zum Land: Griechenland ist EL, Nicht-EU hat keins', () => {
    expect(vatPrefixOf('GR')).toBe('EL')
    expect(vatPrefixOf('AT')).toBe('AT')
    expect(vatPrefixOf('CH')).toBeNull()
    expect(vatPrefixMismatch('ATU12345678', 'AT')).toBeNull()
    expect(vatPrefixMismatch('EL123456789', 'GR')).toBeNull()
    expect(vatPrefixMismatch('DE123456789', 'AT')).toEqual({ vatPrefix: 'DE', expected: 'AT' })
    expect(vatPrefixMismatch('GR123456789', 'GR')).toBeNull() // kein EU-Präfix: das Format meldet der Server mit Beispiel
    expect(vatPrefixMismatch('DE123456789', 'CH')).toBeNull() // Nicht-EU-Adresse darf eine EU-Nummer führen
    expect(vatPrefixMismatch('DE123456789', '')).toBeNull()
    expect(vatPrefixMismatch('D', 'AT')).toBeNull()
  })

  it('Anlegen sendet nur Ausgefülltes, Bearbeiten löscht Leeres mit null', () => {
    const form = profileForm()
    Object.assign(form, { addressLine1: ' Musterstraße 1 ', country: 'at', vatId: 'atu 1234.5678' })
    expect(profileBody(form, { creating: true, kind: 'company' })).toEqual({ addressLine1: 'Musterstraße 1', country: 'AT', vatId: 'ATU12345678' })
    expect(profileBody(form, { creating: false, kind: 'company' })).toMatchObject({ addressLine1: 'Musterstraße 1', city: null, vatId: 'ATU12345678', billingEmail: null })
  })

  it('der Firmenname gehört nur zu Firmen: bei einer Person wird er nie gesendet, beim Bearbeiten gelöscht', () => {
    const form = profileForm()
    form.companyName = 'Acme GmbH'
    expect(profileBody(form, { creating: true, kind: 'person' })).not.toHaveProperty('companyName')
    expect(profileBody(form, { creating: false, kind: 'person' }).companyName).toBeNull()
    expect(profileBody(form, { creating: false, kind: 'company' }).companyName).toBe('Acme GmbH')
  })

  it('Formular aus dem Kunden, Anschrift als Zeilen, leere Karte', () => {
    expect(profileForm(customer).vatId).toBe('ATU12345678')
    expect(profileForm(customer).addressLine2).toBe('')
    expect(addressLines(customer, 'de')).toEqual(['Acme', 'Musterstraße 1', '1010 Wien', 'Österreich'])
    expect(addressLines({ ...customer, companyName: 'Acme Handels GmbH' }, 'de')[0]).toBe('Acme Handels GmbH')
    expect(hasProfile(customer)).toBe(true)
    expect(hasProfile({ ...customer, addressLine1: null, postalCode: null, city: null, country: null, vatId: null })).toBe(false)
  })

  it('Fehler der USt-IdNr. vom Server gehören ans Feld, andere in die Dialogleiste', () => {
    const problem = (code: string) => new ApiError({ type: 'about:blank', title: 't', status: 422, code } as never)
    expect(isVatProblem(problem('customer.vat_invalid'))).toBe(true)
    expect(isVatProblem(problem('customer.vat_country_mismatch'))).toBe(true)
    expect(isVatProblem(problem('validation.failed'))).toBe(false)
    expect(isVatProblem(new Error('x'))).toBe(false)
  })
})
