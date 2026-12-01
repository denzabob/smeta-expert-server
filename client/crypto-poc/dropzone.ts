/**
 * Поле выбора файла с перетаскиванием. Работает поверх обычного <input type="file">:
 * файлы попадают в input.files, а изменения сообщаются стандартным событием change,
 * поэтому остальной код читает выбранный файл как раньше.
 */
export function enhanceDropzones(root: ParentNode = document): void {
  root.querySelectorAll<HTMLElement>('[data-dropzone]').forEach(enhanceDropzone)
  preventAccidentalFileOpen()
}

function enhanceDropzone(zone: HTMLElement): void {
  const input = zone.querySelector<HTMLInputElement>('input[type="file"]')
  const empty = zone.querySelector<HTMLElement>('.dropzone__empty')
  const selected = zone.querySelector<HTMLElement>('.dropzone__file')
  const name = zone.querySelector<HTMLElement>('[data-file-name]')
  const meta = zone.querySelector<HTMLElement>('[data-file-meta]')
  const clear = zone.querySelector<HTMLButtonElement>('[data-file-clear]')
  if (!input || !empty || !selected || !name || !meta || !clear) return

  const render = (): void => {
    const file = input.files?.[0]
    empty.hidden = Boolean(file)
    selected.hidden = !file
    if (!file) return
    name.textContent = file.name
    name.title = file.name
    meta.textContent = formatSize(file.size)
  }

  input.addEventListener('change', render)

  clear.addEventListener('click', () => {
    input.value = ''
    input.dispatchEvent(new Event('change', { bubbles: true }))
    input.focus()
  })

  let depth = 0
  const setDragover = (active: boolean): void => {
    zone.classList.toggle('dropzone--dragover', active)
  }

  zone.addEventListener('dragenter', (event) => {
    if (input.disabled || !hasFiles(event)) return
    event.preventDefault()
    depth += 1
    setDragover(true)
  })
  zone.addEventListener('dragover', (event) => {
    if (input.disabled || !hasFiles(event)) return
    event.preventDefault()
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy'
  })
  zone.addEventListener('dragleave', () => {
    depth = Math.max(0, depth - 1)
    if (depth === 0) setDragover(false)
  })
  zone.addEventListener('drop', (event) => {
    event.preventDefault()
    depth = 0
    setDragover(false)
    const files = event.dataTransfer?.files
    if (input.disabled || !files?.length) return
    // Поле принимает один файл: берём первый, как и при выборе через диалог.
    const transfer = new DataTransfer()
    transfer.items.add(files[0])
    input.files = transfer.files
    input.dispatchEvent(new Event('change', { bubbles: true }))
  })

  render()
}

/** Файл, брошенный мимо поля, иначе откроется во вкладке вместо страницы. */
function preventAccidentalFileOpen(): void {
  for (const type of ['dragover', 'drop'] as const) {
    window.addEventListener(type, (event) => {
      if (!hasFiles(event)) return
      const target = event.target instanceof Element ? event.target : null
      if (!target?.closest('[data-dropzone]')) {
        event.preventDefault()
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'none'
      }
    })
  }
}

function hasFiles(event: DragEvent): boolean {
  return Array.from(event.dataTransfer?.types ?? []).includes('Files')
}

export function formatSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} Б`
  const units = ['КиБ', 'МиБ', 'ГиБ']
  let value = bytes / 1024
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit += 1
  }
  return `${value.toLocaleString('ru-RU', { maximumFractionDigits: value < 10 ? 1 : 0 })} ${units[unit]}`
}
