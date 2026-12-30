import { useEffect, useRef, useState } from 'react'
import type { CSSProperties, MouseEvent, ReactNode } from 'react'
import type { CouncilMessage, CouncilSeat, PrivateContextMode } from '../../shared/api/types'
import { VoiceMicButton } from './VoiceMicButton'
import { useAutoGrow } from './useAutoGrow'

/** A fragment the author quotes from a message, with whose words it was. */
export interface ChatQuote {
  text: string
  author: string
}

interface PrivateChatPanelProps {
  seats: CouncilSeat[]
  activeSeatId: string
  /** All session messages; the active seat's private thread is picked here. */
  messages: CouncilMessage[]
  mode: PrivateContextMode
  pendingSeatIds: string[]
  quote: ChatQuote | null
  /** The table is talking right now: sending would collide with the live discussion. */
  locked: boolean
  onSelectSeat: (seatId: string) => void
  onModeChange: (mode: PrivateContextMode) => void
  onClearQuote: () => void
  onSend: (text: string) => void
  onShare: (msg: CouncilMessage) => void
  onClose: () => void
  onError: (msg: string) => void
  onTextSelect: (e: MouseEvent<HTMLDivElement>) => void
  renderBody: (msg: CouncilMessage) => ReactNode
  renderReasoning?: (msg: CouncilMessage) => ReactNode
  renderVoice: (msg: CouncilMessage) => ReactNode
}

function isThreadOf(msg: CouncilMessage, seatId: string): boolean {
  return msg.visibility === 'private' && msg.thread_seat_id === seatId
}

/**
 * «🔒 Личные чаты»: one-on-one threads between the author and each seat.
 * Nobody else at the table sees them (filtered server-side). A message can be carried
 * to the public table with «📢 В общий стол».
 */
export function PrivateChatPanel({
  seats,
  activeSeatId,
  messages,
  mode,
  pendingSeatIds,
  quote,
  locked,
  onSelectSeat,
  onModeChange,
  onClearQuote,
  onSend,
  onShare,
  onClose,
  onError,
  onTextSelect,
  renderBody,
  renderReasoning,
  renderVoice,
}: PrivateChatPanelProps) {
  const [drafts, setDrafts] = useState<Record<string, string>>({})
  const endRef = useRef<HTMLDivElement | null>(null)
  const inputRef = useRef<HTMLTextAreaElement | null>(null)

  const seat = seats.find((s) => s.seat_id === activeSeatId) ?? seats[0]
  const seatId = seat?.seat_id ?? ''
  const thread = messages.filter((m) => isThreadOf(m, seatId))
  const sharedIds = new Set(messages.map((m) => m.shared_from_id).filter(Boolean))
  const pending = pendingSeatIds.includes(seatId)
  const draft = drafts[seatId] ?? ''

  // The input grows with the text and shrinks back after sending
  useAutoGrow(inputRef, draft, 140)

  // Keep the newest message in view
  useEffect(() => {
    endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' })
  }, [thread.length, pending, seatId])

  // A fresh quote means the author wants to write about it: focus the input
  useEffect(() => {
    if (quote) inputRef.current?.focus()
  }, [quote])

  function setDraft(text: string) {
    setDrafts((prev) => ({ ...prev, [seatId]: text }))
  }

  function submit() {
    const text = draft.trim()
    if (!text || locked || !seatId) return
    onSend(text)
    setDraft('')
  }

  if (!seat) return null

  return (
    <aside className="private-panel" aria-label="Личные чаты">
      <div className="pc-header">
        <div className="pc-title">🔒 Личные чаты</div>
        <button type="button" className="pc-close" onClick={onClose} title="Закрыть">
          ✕
        </button>
      </div>

      <div className="pc-tabs">
        {seats.map((s) => {
          const count = messages.filter((m) => isThreadOf(m, s.seat_id)).length
          const busy = pendingSeatIds.includes(s.seat_id)
          return (
            <button
              key={s.seat_id}
              type="button"
              className={`pc-tab ${s.seat_id === seatId ? 'active' : ''}`}
              style={{ '--msg-color': s.persona.color } as CSSProperties}
              onClick={() => onSelectSeat(s.seat_id)}
              title={s.persona.name}
            >
              <span className="pc-tab-badge">{s.persona.initials}</span>
              <span className="pc-tab-name">{s.persona.name}</span>
              {busy ? <span className="pc-tab-dot">✍️</span> : count > 0 ? <span className="pc-tab-count">{count}</span> : null}
            </button>
          )
        })}
      </div>

      <div className="pc-mode">
        <button
          type="button"
          className={`pc-mode-btn ${mode === 'full' ? 'active' : ''}`}
          onClick={() => onModeChange('full')}
          title="Видит всё обсуждение за столом и вашу личную переписку"
        >
          👁 Видит весь стол
        </button>
        <button
          type="button"
          className={`pc-mode-btn ${mode === 'own' ? 'active' : ''}`}
          onClick={() => onModeChange('own')}
          title="Видит только свои выступления и вашу личную переписку"
        >
          🤝 Один на один
        </button>
      </div>
      <div className="pc-mode-hint">
        {mode === 'full'
          ? `${seat.persona.name} помнит всё, что звучало за столом. Остальные вашу беседу не слышат.`
          : `${seat.persona.name} видит только свои слова и вашу беседу — без мнений остальных.`}
      </div>

      <div className="pc-thread" onMouseUp={onTextSelect}>
        {thread.length === 0 && !pending && (
          <div className="pc-empty">
            Напиши лично — {seat.persona.name} ответит только тебе.
            <br />
            Выдели текст в любом сообщении, чтобы процитировать его.
          </div>
        )}

        {thread.map((m) => (
          <div
            key={m.id}
            data-msg-id={m.id}
            className={`pc-bubble ${m.role === 'user' ? 'mine' : 'theirs'}`}
            style={{ '--msg-color': m.color } as CSSProperties}
          >
            {m.quote && (
              <blockquote className="msg-quote">
                ❝{m.quote}❞
                {m.quote_author && <span className="msg-quote-author"> — {m.quote_author}</span>}
              </blockquote>
            )}
            {m.role !== 'user' && renderReasoning ? renderReasoning(m) : null}
            {m.role === 'user' ? <div className="msg-body plain">{m.content}</div> : renderBody(m)}
            {m.role === 'seat' && renderVoice(m)}
            <div className="pc-meta">
              <span>
                {m.role === 'user' ? 'Ты' : m.persona_name}
                {m.context_mode === 'own' ? ' · один на один' : ' · видит весь стол'}
              </span>
              {sharedIds.has(m.id) ? (
                <span className="pc-shared">✅ в общем столе</span>
              ) : (
                <button
                  type="button"
                  className="pc-share"
                  onClick={() => onShare(m)}
                  disabled={locked}
                  title="Показать это сообщение всем за столом (вместе с вопросом, на который оно отвечает)"
                >
                  📢 В общий стол
                </button>
              )}
            </div>
          </div>
        ))}

        {pending && (
          <div className="pc-bubble theirs typing" style={{ '--msg-color': seat.persona.color } as CSSProperties}>
            ✍️ {seat.persona.name} пишет…
          </div>
        )}
        <div ref={endRef} />
      </div>

      <div className="pc-composer">
        {locked && <div className="pc-locked">Стол сейчас говорит — отправить можно, когда договорят.</div>}
        {quote && (
          <div className="quote-preview">
            <span className="quote-preview-text">
              ❝{quote.text}❞ <span className="msg-quote-author">— {quote.author}</span>
            </span>
            <button type="button" className="chip-x" onClick={onClearQuote} title="Убрать цитату">
              ✕
            </button>
          </div>
        )}
        <div className="pc-input-row">
          <textarea
            ref={inputRef}
            className="text-field pc-input"
            rows={2}
            placeholder={`Лично для: ${seat.persona.name}…`}
            value={draft}
            onChange={(e) => setDraft(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault()
                submit()
              }
            }}
          />
          <VoiceMicButton
            disabled={locked}
            onTranscribed={(txt) => setDraft(draft ? `${draft} ${txt}` : txt)}
            onError={onError}
          />
          <button
            type="button"
            className="btn btn-primary"
            onClick={submit}
            disabled={locked || !draft.trim()}
          >
            ➤
          </button>
        </div>
      </div>
    </aside>
  )
}
