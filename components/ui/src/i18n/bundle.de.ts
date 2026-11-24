// Eigener Chunk je Sprache: Basisdatei plus alle Teildateien (parts/<bereich>.de.json); Schlüssel sind eindeutig.
import base from './de.json'

const parts = import.meta.glob('./parts/*.de.json', { eager: true, import: 'default' }) as Record<string, Record<string, string>>

export default Object.assign({}, base as Record<string, string>, ...Object.values(parts)) as Record<string, string>
