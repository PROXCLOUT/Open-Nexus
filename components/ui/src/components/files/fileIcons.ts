import type { Component } from 'vue'
import {
  Database, File, FileArchive, FileAudio, FileCode, FileCog, FileImage, FileJson, FileKey, FileSpreadsheet, FileTerminal, FileText, FileVideo, Folder, Globe, Link2,
} from 'lucide-vue-next'
import type { IconKey } from '@/views/files/fileUi'

/** Lucide icon per file family (extension rules live in `fileIconKey`). */
export const FILE_ICONS: Record<IconKey, Component> = {
  folder: Folder, link: Link2, image: FileImage, archive: FileArchive, code: FileCode, json: FileJson, shell: FileTerminal, config: FileCog, text: FileText,
  sheet: FileSpreadsheet, video: FileVideo, audio: FileAudio, pdf: FileText, database: Database, key: FileKey, web: Globe, file: File,
}
