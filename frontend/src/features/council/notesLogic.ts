/**
 * «📝 Заметки» text format. One block per commented post:
 *
 *   → Стив Джобс · раунд 2
 *   ❝Начало поста или выделенный кусок…❞
 *   comment of the author
 *
 * Every block names the person and the moment and quotes the post (the selected text, or its
 * beginning), so it is clear which post a comment is about.
 */

/** First line of a block. */
export const NOTE_PREFIX = '→ '
const QUOTE_OPEN = '❝'
const QUOTE_CLOSE = '❞'
const PREVIEW_CHARS = 140
const MAX_QUOTE_CHARS = 300

export interface NoteTarget {
  name: string
  /** Moment of the post: «первичное мнение», «раунд 2»… */
  label: string
  /** Selected text or the beginning of the post. */
  quote: string
}

/** Beginning of a post as plain text, cut at a word boundary. */
export function previewOf(markdown: string, max = PREVIEW_CHARS): string {
  const plain = markdown
    .replace(/```[\s\S]*?```/g, ' ')
    .replace(/^#{1,6}\s*/gm, '')
    .replace(/^\s*(?:[-*+]|\d+\.)\s+/gm, '')
    .replace(/^\s*>\s?/gm, '')
    .replace(/\[([^\]]+)\]\([^)]+\)/g, '$1')
    .replace(/[*_`~]+/g, '')
    .replace(/\s+/g, ' ')
    .trim()
  if (plain.length <= max) return plain
  const cut = plain.slice(0, max)
  const space = cut.lastIndexOf(' ')
  return `${(space > max * 0.6 ? cut.slice(0, space) : cut).replace(/[\s,.;:—-]+$/, '')}…`
}

function blockHead(t: NoteTarget): string {
  const quote = t.quote.replace(/\s+/g, ' ').trim()
  const short = quote.length > MAX_QUOTE_CHARS ? `${quote.slice(0, MAX_QUOTE_CHARS)}…` : quote
  return `${NOTE_PREFIX}${t.name}${t.label ? ` · ${t.label}` : ''}\n${QUOTE_OPEN}${short}${QUOTE_CLOSE}`
}

/**
 * Adds a block for the post (or finds the one already there) and returns the new text plus the
 * caret position: on the empty line under the quote, where the comment goes.
 */
export function addNoteBlock(text: string, target: NoteTarget): { text: string; caret: number } {
  const head = blockHead(target)
  const at = text.indexOf(head)
  if (at >= 0) {
    const afterHead = at + head.length
    const nextHeader = text.indexOf(`\n${NOTE_PREFIX}`, afterHead)
    const end = nextHeader >= 0 ? nextHeader : text.length
    const caret = at + text.slice(at, end).trimEnd().length
    if (caret === afterHead) {
      // No comment yet: reuse the empty line under the quote if it is already there
      const rest = text.slice(afterHead)
      if (/^\n\n?$/.test(rest) || rest.startsWith('\n\n\n')) {
        return { text, caret: afterHead + 1 }
      }
      return { text: `${text.slice(0, afterHead)}\n${rest}`, caret: afterHead + 1 }
    }
    return { text, caret }
  }
  const base = text.trimEnd()
  const next = `${base ? `${base}\n\n` : ''}${head}\n`
  return { text: next, caret: next.length }
}

function isHeader(line: string): boolean {
  return line.startsWith(NOTE_PREFIX)
}

/** A header in the old one-line form «→ Имя: комментарий» carries its own comment. */
function headerHasComment(line: string): boolean {
  return /^→ [^\n:]+:\s*\S/.test(line)
}

function isQuote(line: string): boolean {
  return line.trimStart().startsWith(QUOTE_OPEN)
}

/** Number of commented posts in the notes. */
export function countAddressees(text: string): number {
  return text.split('\n').filter(isHeader).length
}

/** Text that goes to the table: blocks left without a comment are dropped. */
export function cleanNotes(text: string): string {
  const lines = text.split('\n')
  const parts: string[] = []
  let block: string[] = []

  const flush = () => {
    if (block.length === 0) return
    const [first, ...rest] = block
    const commented = isHeader(first)
      ? headerHasComment(first) || rest.some((l) => l.trim() !== '' && !isQuote(l))
      : block.some((l) => l.trim() !== '')
    if (commented) parts.push(block.join('\n').trim())
    block = []
  }

  for (const line of lines) {
    if (isHeader(line)) flush()
    block.push(line)
  }
  flush()

  return parts.join('\n\n').replace(/\n{3,}/g, '\n\n').trim()
}
