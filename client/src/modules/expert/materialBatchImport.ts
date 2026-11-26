import { AsyncUnzipInflate, Unzip, type UnzipFile } from 'fflate'

const MIB = 1024 * 1024
export const MAX_EXPERT_MATERIAL_BYTES = 50 * MIB
const MAX_ZIP_BYTES = 128 * MIB
const MAX_ZIP_EXPANDED_BYTES = 256 * MIB
const MAX_ZIP_ENTRIES = 500

const supportedExtensions = new Set(['pdf', 'docx', 'xlsx', 'jpg', 'jpeg', 'png', 'webp'])
const mimeTypes: Record<string, string> = {
  pdf: 'application/pdf',
  docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  png: 'image/png',
  webp: 'image/webp',
}

export interface MaterialBatchFiles {
  files: File[]
  skippedCount: number
}

export function filterBatchMaterialFiles(files: File[]): MaterialBatchFiles {
  const accepted: File[] = []
  let skippedCount = 0

  for (const file of files) {
    if (!isSupportedMaterialName(file.name) || file.size > MAX_EXPERT_MATERIAL_BYTES) {
      skippedCount += 1
      continue
    }

    accepted.push(file)
  }

  return { files: accepted, skippedCount }
}

export function isVolumeFilenamePatternValid(pattern: string): boolean {
  return pattern.length <= 255 && pattern.split('{n}').length === 2
}

export function volumeNumberFromFilename(filename: string, pattern: string): number | null {
  if (!isVolumeFilenamePatternValid(pattern)) return null

  const [prefix, suffix] = pattern.split('{n}')
  const expression = `^${patternPartToRegex(prefix)}(\\d+)${patternPartToRegex(suffix)}$`
  const match = filename.match(new RegExp(expression, 'i'))
  if (!match) return null

  const number = Number(match[1])
  return Number.isSafeInteger(number) && number > 0 && number <= 4_294_967_295 ? number : null
}

export async function extractZipMaterialFiles(archive: File): Promise<MaterialBatchFiles> {
  if (archive.size > MAX_ZIP_BYTES) {
    throw new Error('ZIP-архив превышает допустимый размер 128 МБ.')
  }

  return new Promise<MaterialBatchFiles>((resolve, reject) => {
    const extracted: Array<File | undefined> = []
    const activeEntries = new Set<UnzipFile>()
    let entryCount = 0
    let pendingEntries = 0
    let expandedBytes = 0
    let skippedCount = 0
    let archiveEnded = false
    let settled = false
    let reader: ReadableStreamDefaultReader<Uint8Array> | undefined

    const rejectImport = (message: string) => {
      if (settled) return
      settled = true
      activeEntries.forEach((entry) => entry.terminate())
      void reader?.cancel().catch(() => undefined)
      reject(new Error(message))
    }

    const resolveWhenComplete = () => {
      if (settled || !archiveEnded || pendingEntries !== 0) return
      settled = true
      resolve({ files: extracted.filter((file): file is File => file !== undefined), skippedCount })
    }

    const unzip = new Unzip((entry) => {
      const normalizedEntryName = entry.name.replace(/\\/g, '/')
      if (settled) return

      entryCount += 1
      if (entryCount > MAX_ZIP_ENTRIES) {
        rejectImport('В ZIP-архиве больше 500 записей. Разделите его на несколько архивов.')
        return
      }
      if (normalizedEntryName.endsWith('/')) return

      const filename = (normalizedEntryName.split('/').pop() ?? '').replace(/[\u0000-\u001f\u007f]/g, '').trim()
      if (!filename || filename.length > 255 || !isSupportedMaterialName(filename)) {
        skippedCount += 1
        return
      }

      if (entry.originalSize !== undefined && entry.originalSize > MAX_EXPERT_MATERIAL_BYTES) {
        rejectImport(`Файл «${filename}» превышает допустимый размер 50 МБ.`)
        return
      }

      const index = extracted.length
      extracted.push(undefined)
      const chunks: ArrayBuffer[] = []
      let fileBytes = 0
      pendingEntries += 1
      activeEntries.add(entry)

      entry.ondata = (error, data, final) => {
        if (settled) return
        if (error) {
          rejectImport(`Не удалось распаковать файл «${filename}». Проверьте ZIP-архив и повторите попытку.`)
          return
        }

        if (data) {
          fileBytes += data.byteLength
          expandedBytes += data.byteLength
          if (fileBytes > MAX_EXPERT_MATERIAL_BYTES) {
            rejectImport(`Файл «${filename}» превышает допустимый размер 50 МБ.`)
            return
          }
          if (expandedBytes > MAX_ZIP_EXPANDED_BYTES) {
            rejectImport('Распакованный объём ZIP превышает 256 МБ. Разделите архив на несколько частей.')
            return
          }
          chunks.push(data.slice().buffer)
        }

        if (final) {
          extracted[index] = new File(chunks, filename, {
            type: mimeTypes[extensionOf(filename)] ?? '',
            // The timestamp is only used by the existing queue fingerprint.
            lastModified: archive.lastModified + index,
          })
          pendingEntries -= 1
          activeEntries.delete(entry)
          resolveWhenComplete()
        }
      }

      try {
        entry.start()
      } catch {
        rejectImport(`Формат сжатия файла «${filename}» не поддерживается.`)
      }
    })
    unzip.register(AsyncUnzipInflate)

    void (async () => {
      try {
        reader = archive.stream().getReader()
        let archiveBytes = 0

        while (!settled) {
          const { value, done } = await reader.read()
          if (done) {
            unzip.push(new Uint8Array(), true)
            archiveEnded = true
            resolveWhenComplete()
            break
          }

          archiveBytes += value.byteLength
          if (archiveBytes > MAX_ZIP_BYTES) {
            rejectImport('ZIP-архив превышает допустимый размер 128 МБ.')
            break
          }

          unzip.push(value, false)
        }
      } catch {
        rejectImport('Не удалось прочитать ZIP-архив. Убедитесь, что файл не повреждён и не защищён паролем.')
      } finally {
        reader?.releaseLock()
      }
    })()
  })
}

function isSupportedMaterialName(filename: string): boolean {
  return supportedExtensions.has(extensionOf(filename))
}

function extensionOf(filename: string): string {
  const separator = filename.lastIndexOf('.')
  return separator >= 0 ? filename.slice(separator + 1).toLowerCase() : ''
}

function patternPartToRegex(part: string): string {
  return part.split('*').map((literal) => literal.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('.*')
}
