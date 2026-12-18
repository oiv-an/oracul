import { useEffect, useRef } from 'react'
import { VoiceMicButton } from './VoiceMicButton'
import { NOTE_PREFIX, cleanNotes, countAddressees } from './notesLogic'

/**
 * Floating notes window: the author listens to the speeches and, instead of replying to each
 * seat separately, collects comments to several posts in one text and sends it at once.
 * A button on a post adds a block addressed to that person; «Отправить» sends the notes and the
 * discussion goes on. Every block quotes its post, so it is clear which post a comment is about.
 */

interface NotesDockProps {
  open: boolean
  text: string
  /** Bumped by the parent when a post was added: focus the text and put the cursor at `caret`. */
  focusTick: number
  /** Cursor position for the last added post (null = end of the text). */
  caret: number | null
  busy: boolean
  running: boolean
  onChange: (text: string) => void
  onToggle: (open: boolean) => void
  onSend: () => void
  onClear: () => void
  onError: (msg: string) => void
}

export function NotesDock({
  open,
  text,
  focusTick,
  caret,
  busy,
  running,
  onChange,
  onToggle,
  onSend,
  onClear,
  onError,
}: NotesDockProps) {
  const areaRef = useRef<HTMLTextAreaElement | null>(null)

  useEffect(() => {
    if (!focusTick) return
    const el = areaRef.current
    if (!el) return
    el.focus()
    const pos = caret === null ? el.value.length : Math.min(caret, el.value.length)
    el.setSelectionRange(pos, pos)
    // Scroll the textarea so the line with the cursor is visible
    const before = el.value.slice(0, pos).split('\n').length
    const lineHeight = parseFloat(getComputedStyle(el).lineHeight) || 21
    el.scrollTop = Math.max(0, before * lineHeight - el.clientHeight + lineHeight * 2)
    // caret is read once per tick on purpose
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [focusTick])

  const people = countAddressees(text)
  const ready = cleanNotes(text) !== ''

  if (!open) {
    return (
      <button
        type="button"
        className={`notes-pill ${ready ? 'has-text' : ''}`}
        onClick={() => onToggle(true)}
        title="Заметки: комментарии сразу к нескольким постам одним сообщением"
      >
        📝 Заметки{people > 0 ? ` · ${people}` : ready ? ' ·' : ''}
      </button>
    )
  }

  return (
    <div className="notes-dock" role="dialog" aria-label="Заметки для стола">
      <div className="notes-head">
        <span className="notes-title">📝 Заметки для стола{people > 0 ? ` · ${people}` : ''}</span>
        <button type="button" className="chip-x" onClick={() => onToggle(false)} title="Свернуть (текст сохранится)">
          —
        </button>
      </div>
      <div className="notes-hint">
        «✍️ В заметку» под постом добавляет его начало (или выделенный кусок) — пиши комментарий под цитатой.
        Посты без комментария не уйдут. Потом отправь всё одним сообщением.
      </div>
      <textarea
        ref={areaRef}
        className="notes-area"
        value={text}
        rows={8}
        placeholder={`${NOTE_PREFIX}Стив Джобс · раунд 2\n❝Чай или кофе? Кофе даёт резкий всплеск…❞\nсогласен, но…`}
        onChange={(e) => onChange(e.target.value)}
        onKeyDown={(e) => {
          if (e.key === 'Enter' && (e.metaKey || e.ctrlKey) && ready && !busy) {
            e.preventDefault()
            onSend()
          }
        }}
      />
      <div className="notes-actions">
        <button
          type="button"
          className="btn btn-primary notes-send"
          onClick={onSend}
          disabled={busy || !ready}
          title="Ctrl/⌘ + Enter"
        >
          {running ? '💬 Вбросить в спор' : '🚀 Отправить — обсуждение продолжится'}
        </button>
        <VoiceMicButton
          onTranscribed={(txt) => {
            // Dictation goes where the cursor is (under the right quote), not to the end
            const el = areaRef.current
            const pos = el ? el.selectionStart : text.length
            const head = text.slice(0, pos)
            const sep = head && !/\s$/.test(head) ? ' ' : ''
            onChange(`${head}${sep}${txt}${text.slice(pos)}`)
          }}
          onError={onError}
        />
        <button
          type="button"
          className="btn notes-clear"
          onClick={onClear}
          disabled={busy || !text}
          title="Очистить заметки"
        >
          🗑
        </button>
      </div>
    </div>
  )
}
