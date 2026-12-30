import { useEffect, useRef, useState } from 'react'
import type { CSSProperties, MouseEvent as ReactMouseEvent } from 'react'
import ReactMarkdown from 'react-markdown'
import type { Components } from 'react-markdown'
import remarkGfm from 'remark-gfm'
import {
  AuthError,
  MAX_RETRIES,
  apiCall,
  fetchCachedTtsAudioBlob,
  fetchTtsAudioBlob,
  telegramWebApp,
} from '../../shared/api/client'
import {
  createRoom,
  deleteRoom,
  getRoom,
  importSessions,
  listRooms,
  roomAction,
  updateUserSettings,
} from '../../shared/api/rooms'
import type { RoomAction, RoomActionParams } from '../../shared/api/rooms'
import { costTitle, describeCost, formatTokens, formatUsd, getBillingSummary } from '../../shared/api/billing'
import { hasLlmKey } from '../../shared/api/keys'
import { ProvidersPanel, Login } from './ProvidersPanel'
import { OpenInBrowser } from './OpenInBrowser'
import { ScrollButtons } from './ScrollButtons'
import { NotesDock } from './NotesDock'
import { addNoteBlock, cleanNotes, previewOf } from './notesLogic'
import { SphereBar } from './SphereBar'
import { ALL_SPHERE_ID, nextShuffleCount, pickSphereCouncil } from './sphereLogic'
import type {
  Account,
  BillingSummary,
  BootstrapResponse,
  CouncilMessage,
  MessageCost,
  CouncilSeat,
  ModelOption,
  Persona,
  PrivateContextMode,
  ReasoningEffort,
  ReplyMode,
  RoomListItem,
  RoomSettings,
  SeatBid,
  SeatStatus,
  ServerRoom,
  Sphere,
  VoiceGender,
  VoiceMode,
  VoiceOption,
  VoiceStatus,
} from '../../shared/api/types'
import { RoundTable } from './RoundTable'
import { PersonaPickerModal } from './PersonaPickerModal'
import { VoiceMicButton } from './VoiceMicButton'
import { useAutoGrow } from './useAutoGrow'
import { PrivateChatPanel } from './PrivateChatPanel'
import type { ChatQuote } from './PrivateChatPanel'
import './council.css'

const VOICE_MODE_STORAGE_KEY = 'oracul_voice_mode_v1'

/** Billing kinds in the «💰 Расходы» panel. */
const BILLING_KIND_LABELS: Record<string, string> = {
  llm: '🧠 Модели',
  tts: '🔊 Озвучка',
  stt: '🎙 Распознавание',
  search: '🌐 Поиск',
}

const VOICE_MODE_LABELS: Record<VoiceMode, string> = {
  off: 'ВЫКЛ',
  all: 'Всё',
  conclusions: 'Только выводы',
}

const REASONING_EFFORT_OPTIONS: { value: ReasoningEffort; label: string }[] = [
  { value: '', label: '🧠 авто' },
  { value: 'none', label: '🧠 выкл (none)' },
  { value: 'minimal', label: '🧠 мин (minimal)' },
  { value: 'low', label: '🧠 низк (low)' },
  { value: 'medium', label: '🧠 средн (medium)' },
  { value: 'high', label: '🧠 глубок (high)' },
  { value: 'xhigh', label: '🧠 xhigh' },
  { value: 'max', label: '🧠 макс (max)' },
]

function loadVoiceMode(): VoiceMode {
  try {
    const raw = localStorage.getItem(VOICE_MODE_STORAGE_KEY)
    return raw === 'all' || raw === 'conclusions' ? raw : 'off'
  } catch {
    return 'off'
  }
}

/** «🔁 Продолжать»: after a clip ends the next speaker plays automatically (default on). */
const AUTO_CONTINUE_STORAGE_KEY = 'oracul_auto_continue_v1'

function loadAutoContinue(): boolean {
  try {
    return localStorage.getItem(AUTO_CONTINUE_STORAGE_KEY) !== '0'
  } catch {
    return true
  }
}

const PLAYBACK_RATE_STORAGE_KEY = 'oracul_playback_rate_v1'
const PLAYBACK_RATES = [1, 1.25, 1.5, 1.75, 2]

/**
 * One volume / mute for every clip, set only in the left player and remembered.
 * The per-message players have no volume controls of their own.
 */
const VOLUME_STORAGE_KEY = 'oracul_volume_v1'

interface VolumeSetting {
  volume: number
  muted: boolean
}

function loadVolume(): VolumeSetting {
  try {
    const raw = localStorage.getItem(VOLUME_STORAGE_KEY)
    const parsed = raw ? (JSON.parse(raw) as Partial<VolumeSetting>) : {}
    const volume = typeof parsed.volume === 'number' && parsed.volume >= 0 && parsed.volume <= 1 ? parsed.volume : 1
    return { volume, muted: parsed.muted === true }
  } catch {
    return { volume: 1, muted: false }
  }
}

function loadPlaybackRate(): number {
  try {
    const raw = Number(localStorage.getItem(PLAYBACK_RATE_STORAGE_KEY))
    return PLAYBACK_RATES.includes(raw) ? raw : 1
  } catch {
    return 1
  }
}

function formatClock(sec: number): string {
  if (!Number.isFinite(sec) || sec < 0) return '0:00'
  const s = Math.floor(sec)
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}

/** Short label of what kind of speech a message is (for the now-playing block). */
function messageKindLabel(msg: CouncilMessage): string {
  switch (msg.phase) {
    case 'initial':
      return 'Первичное мнение'
    case 'discussion':
      return msg.cycle
        ? `Круг ${msg.cycle} · Раунд ${msg.round}`
        : `Реплика в дискуссии · Раунд ${msg.round}`
    case 'summary':
      return 'Личный итог'
    case 'synthesis':
      return 'Итог Оракула'
    case 'reply':
      return msg.visibility === 'private'
        ? '🔒 Личная беседа'
        : msg.reply_to_name
          ? `Ответ → ${msg.reply_to_name} · при всех`
          : 'Ответ автору при всех'
    default:
      return `Раунд ${msg.round}`
  }
}

/** Public messages form the shared table; private ones live only in a one-on-one thread. */
function isPublic(msg: CouncilMessage): boolean {
  return msg.visibility !== 'private'
}

const MAX_QUOTE_CHARS = 600

const DEFAULT_VOICE_ID = 'JBFqnCBsd6RMkjVDRZzb'

/** Only seat speeches and the Oracle can be voiced (not the author or event notes). */
function isVoiceable(msg: CouncilMessage): boolean {
  return (msg.role === 'seat' || msg.role === 'oracle') && msg.content.trim() !== ''
}

/** Seeks a player once its metadata is known (a fresh blob player may not have it yet). */
async function seekAudio(el: HTMLAudioElement, time: number): Promise<void> {
  if (el.readyState < 1) {
    await new Promise<void>((resolve) => {
      const done = () => {
        el.removeEventListener('loadedmetadata', done)
        resolve()
      }
      el.addEventListener('loadedmetadata', done)
      setTimeout(done, 3000)
    })
  }
  const max = Number.isFinite(el.duration) ? Math.max(0, el.duration - 0.25) : time
  el.currentTime = Math.max(0, Math.min(time, max))
}

/** A queued voice clip was dropped (Stop, manual play, new playlist) before its generation started. */
class TtsCancelledError extends Error {}

/**
 * «Озвучить весь стол»: playlist, current index (⏮/⏭ move it) and a hook that wakes the loop.
 * The list grows while the table is still talking (`notify` wakes a playlist waiting for new speech).
 */
interface VoicePlaylist {
  list: CouncilMessage[]
  epoch: number
  index: number
  wake?: () => void
  notify?: () => void
}

/** One clip waiting in the TTS queue. Upstream rejects parallel long clips (HTTP 429), so one at a time. */
interface TtsQueueItem {
  msg: CouncilMessage
  resolve: (url: string) => void
  reject: (err: unknown) => void
}

function hashString(value: string): number {
  let h = 5381
  for (let i = 0; i < value.length; i++) h = ((h << 5) + h + value.charCodeAt(i)) >>> 0
  return h
}

/** Guest's gender: explicit field, otherwise the gender of the voice they already had. */
function personaGender(persona: Persona, voices: VoiceOption[]): VoiceGender {
  if (persona.gender === 'male' || persona.gender === 'female') return persona.gender
  return voices.find((v) => v.id === persona.voice_id)?.gender ?? 'male'
}

/** Preset guests saved in localStorage are refreshed from the server (new voice, gender, prompt). */
function refreshPersona(persona: Persona, presets: Persona[]): Persona {
  return presets.find((p) => p.id === persona.id) ?? persona
}

/**
 * Voice casting for the table: voices must match the real person, at least male / female.
 * Pass 1: every guest keeps their hand-cast voice if it matches their gender and is still free.
 * Pass 2: the rest get a free voice of the same gender (same age group first), so two guests
 * at one table never sound the same while free voices of that gender remain.
 */
function castSeatVoices(seats: CouncilSeat[], voices: VoiceOption[]): Record<string, string> {
  const result: Record<string, string> = {}
  if (voices.length === 0) {
    for (const s of seats) result[s.seat_id] = s.persona.voice_id || DEFAULT_VOICE_ID
    return result
  }

  const used = new Set<string>()
  for (const seat of seats) {
    const own = voices.find((v) => v.id === seat.persona.voice_id)
    if (own && own.gender === personaGender(seat.persona, voices) && !used.has(own.id)) {
      result[seat.seat_id] = own.id
      used.add(own.id)
    }
  }

  for (const seat of seats) {
    if (result[seat.seat_id]) continue
    const gender = personaGender(seat.persona, voices)
    const own = voices.find((v) => v.id === seat.persona.voice_id)
    const free = voices.filter((v) => v.gender === gender && !used.has(v.id))
    const sameAge = own ? free.filter((v) => v.age === own.age) : []
    const pool = sameAge.length > 0 ? sameAge : free.length > 0 ? free : voices.filter((v) => v.gender === gender)
    const pick = pool.length > 0 ? pool[hashString(seat.persona.name) % pool.length].id : DEFAULT_VOICE_ID
    result[seat.seat_id] = pick
    used.add(pick)
  }

  return result
}

const CUSTOM_STORAGE_KEY = 'oracul_custom_personas_v1'
const SEATS_STORAGE_KEY = 'oracul_saved_seats_v1'
const SPHERE_STORAGE_KEY = 'oracul_sphere_v1'
/** Archive of the old browser-only version: read once to move it to the server. */
const SESSIONS_STORAGE_KEY = 'oracul_sessions_v1'
const IMPORT_DONE_KEY = 'oracul_sessions_imported_v1'
/** Server room (uid) open in the WebApp; restored after a reload. */
const ACTIVE_ROOM_KEY = 'oracul_active_room_v1'
const DRAFT_STORAGE_KEY = 'oracul_question_draft_v1'

/** Current timestamp; module-level so event handlers stay lint-pure. */
function nowMs(): number {
  return Date.now()
}

/** A discussion saved by the old browser-only version (localStorage), imported to the server once. */
interface SavedSession {
  id: string
  question: string
  seats: CouncilSeat[]
  messages: CouncilMessage[]
  current_round: number
  created_at: number
  updated_at: number
}

function loadSessions(): SavedSession[] {
  try {
    const raw = localStorage.getItem(SESSIONS_STORAGE_KEY)
    const parsed = raw ? (JSON.parse(raw) as SavedSession[]) : []
    return Array.isArray(parsed) ? parsed : []
  } catch {
    return []
  }
}

/** Old browser discussions that were not moved to the server yet. */
function countLegacySessions(): number {
  try {
    if (localStorage.getItem(IMPORT_DONE_KEY)) return 0
  } catch {
    return 0
  }
  return loadSessions().length
}

function loadActiveRoomUid(): string | null {
  try {
    return localStorage.getItem(ACTIVE_ROOM_KEY) || null
  } catch {
    return null
  }
}

function storeActiveRoomUid(uid: string | null): void {
  try {
    if (uid) localStorage.setItem(ACTIVE_ROOM_KEY, uid)
    else localStorage.removeItem(ACTIVE_ROOM_KEY)
  } catch {
    // Ignore
  }
}

/** History row for a council that was just created (until the next list refresh). */
function toListItem(room: ServerRoom): RoomListItem {
  return {
    uid: room.uid,
    question: room.question,
    seat_names: room.seats.map((s) => s.persona.name),
    status: room.status,
    current_round: room.current_round,
    has_topic: !!room.topic_url,
    speeches: room.messages.filter((m) => m.role === 'seat' || m.role === 'oracle').length,
    version: room.version,
    created_at: room.created_at,
    updated_at: room.updated_at,
  }
}

/** Opens a t.me link: inside Telegram without leaving the app, otherwise in a new tab. */
function openTelegramLink(url: string): void {
  const tg = telegramWebApp()
  if (tg?.openTelegramLink) {
    tg.openTelegramLink(url)
    return
  }
  window.open(url, '_blank', 'noreferrer')
}

function loadDraft(): string {
  try {
    return localStorage.getItem(DRAFT_STORAGE_KEY) ?? ''
  } catch {
    return ''
  }
}

/** «📝 Заметки» survive a reload; they belong to the room they were written for. */
const NOTES_STORAGE_KEY = 'oracul_notes_v1'

function loadNotes(): { room: string | null; text: string } {
  try {
    const raw = JSON.parse(localStorage.getItem(NOTES_STORAGE_KEY) ?? 'null') as {
      room?: unknown
      text?: unknown
    } | null
    if (raw && typeof raw.text === 'string') {
      return { room: typeof raw.room === 'string' ? raw.room : null, text: raw.text }
    }
  } catch {
    // Ignore
  }
  return { room: null, text: '' }
}

function saveNotes(notes: { room: string | null; text: string }) {
  try {
    if (notes.text) localStorage.setItem(NOTES_STORAGE_KEY, JSON.stringify(notes))
    else localStorage.removeItem(NOTES_STORAGE_KEY)
  } catch {
    // Ignore
  }
}

/**
 * Listening position per discussion: which message was playing, the second inside it and whether
 * it was the «Озвучить весь стол» playlist, so a page reload continues from exactly that place.
 */
const PLAYBACK_POS_STORAGE_KEY = 'oracul_playback_pos_v1'

interface PlaybackPos {
  msgId: string
  time: number
  playlist: boolean
  updated_at: number
  /** The clip was heard to the end and nothing came after it yet. */
  finished?: boolean
}

/**
 * Where ▶ in the player block continues from (also after a page reload):
 * - saved: the remembered speaker and second;
 * - next: the remembered clip was heard to the end and a newer speech exists;
 * - replay: everything was heard, the last speech can be replayed;
 * - latest: nothing listened yet, the last thing said at the table.
 */
interface ResumeTarget {
  msgId: string
  time: number
  kind: 'saved' | 'next' | 'replay' | 'latest'
}

function computeResumeTarget(pos: PlaybackPos | null, messages: CouncilMessage[]): ResumeTarget | null {
  const list = messages.filter((m) => isVoiceable(m) && isPublic(m))
  if (list.length === 0) return null
  const idx = pos ? list.findIndex((m) => m.id === pos.msgId) : -1
  if (pos && idx >= 0) {
    if (!pos.finished) return { msgId: pos.msgId, time: pos.time, kind: 'saved' }
    const next = list[idx + 1]
    return next ? { msgId: next.id, time: 0, kind: 'next' } : { msgId: pos.msgId, time: 0, kind: 'replay' }
  }
  const last = list[list.length - 1]
  return { msgId: last.id, time: 0, kind: 'latest' }
}

function loadPlaybackPositions(): Record<string, PlaybackPos> {
  try {
    const raw = localStorage.getItem(PLAYBACK_POS_STORAGE_KEY)
    const parsed = raw ? (JSON.parse(raw) as Record<string, PlaybackPos>) : {}
    return parsed && typeof parsed === 'object' ? parsed : {}
  } catch {
    return {}
  }
}

function loadPlaybackPos(sessionId: string | null): PlaybackPos | null {
  if (!sessionId) return null
  const pos = loadPlaybackPositions()[sessionId]
  return pos && typeof pos.msgId === 'string' && Number.isFinite(pos.time) ? pos : null
}

function storePlaybackPos(sessionId: string, pos: PlaybackPos | null): void {
  const all = loadPlaybackPositions()
  if (pos) {
    all[sessionId] = pos
  } else {
    delete all[sessionId]
  }
  const pruned = Object.fromEntries(
    Object.entries(all)
      .sort((a, b) => b[1].updated_at - a[1].updated_at)
      .slice(0, 60)
  )
  try {
    localStorage.setItem(PLAYBACK_POS_STORAGE_KEY, JSON.stringify(pruned))
  } catch {
    // Ignore
  }
}

function formatSessionDate(ts: number): string {
  return new Date(ts).toLocaleString('ru-RU', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function pickDiversifiedModels(models: ModelOption[], count: number): string[] {
  if (models.length === 0) {
    return Array.from({ length: count }, () => '')
  }

  // Spread the seats across providers first (one model of each), then fill up with the rest
  const first = new Map<string,string>()
  for (const m of models) if (!first.has(m.provider)) first.set(m.provider,m.id)
  const chosen = Array.from(new Set([...first.values(), ...models.map(m=>m.id)]))
  return Array.from({ length: count }, (_, idx) => chosen[idx % chosen.length])
}

const markdownComponents: Components = {
  a: ({ href, children }) => (
    <a href={href} target="_blank" rel="noreferrer">
      {children}
    </a>
  ),
}

export function CouncilPage() {
  const [loadingInit, setLoadingInit] = useState(true)
  const [error, setError] = useState('')
  const [copiedNotice, setCopiedNotice] = useState('')

  const [capabilities, setCapabilities] = useState({ search:false, voice:false })
  const [models, setModels] = useState<ModelOption[]>([])
  const [presets, setPresets] = useState<Persona[]>([])
  const [voices, setVoices] = useState<VoiceOption[]>([])
  const [customPersonas, setCustomPersonas] = useState<Persona[]>(() => {
    try {
      const raw = localStorage.getItem(CUSTOM_STORAGE_KEY)
      return raw ? (JSON.parse(raw) as Persona[]) : []
    } catch {
      return []
    }
  })

  const [seats, setSeats] = useState<CouncilSeat[]>([])
  const [seatStatuses, setSeatStatuses] = useState<Record<string, SeatStatus>>({})
  const [pickerSeatIndex, setPickerSeatIndex] = useState<number | null>(null)

  // Question spheres above the table + the 🎲 shuffle (first press: new faces, next presses: new size too)
  const [spheres, setSpheres] = useState<Sphere[]>([])
  const [activeSphere, setActiveSphere] = useState<string>(() => localStorage.getItem(SPHERE_STORAGE_KEY) || ALL_SPHERE_ID)
  const [shuffleStreak, setShuffleStreak] = useState(0)

  // Server council open in the WebApp (the engine runs on the server; this page only shows it)
  const [roomUid, setRoomUid] = useState<string | null>(null)
  const roomUidRef = useRef<string | null>(null)
  roomUidRef.current = roomUid
  const roomVersionRef = useRef(0)
  // Message ids already shown: only speeches that arrive later are voiced automatically
  const knownIdsRef = useRef<Set<string>>(new Set())
  const [roomVoices, setRoomVoices] = useState<Record<string, string>>({})
  const [topicUrl, setTopicUrl] = useState<string | null>(null)
  // Server voice clips: pending (being generated on the server) / ready / failed
  const [voiceStatus, setVoiceStatus] = useState<Record<string, VoiceStatus>>({})
  const voiceStatusRef = useRef<Record<string, VoiceStatus>>({})
  // Billing: what every message / the whole council cost, the balance, the «💰 Расходы» panel
  const [costs, setCosts] = useState<Record<string, MessageCost>>({})
  const [costTotal, setCostTotal] = useState<MessageCost | null>(null)
  const [account, setAccount] = useState<Account | null>(null)
  const [billingOpen, setBillingOpen] = useState(false)
  const [billing, setBilling] = useState<BillingSummary | null>(null)
  // Own keys (public install): kept only in this browser; the page drives the table (/api/pump)
  const [keysOpen, setKeysOpen] = useState(false)
  const [keysVersion, setKeysVersion] = useState(0)
  const ownKeysNeeded = Boolean(account?.own_keys)
  const hasOwnLlmKey = keysVersion >= 0 && hasLlmKey()
  const [rooms, setRooms] = useState<RoomListItem[]>([])
  const [historyOpen, setHistoryOpen] = useState(false)
  const [legacyCount, setLegacyCount] = useState(() => countLegacySessions())
  const [importing, setImporting] = useState(false)
  // An action is on its way to the server (prevents double clicks)
  const [busy, setBusy] = useState(false)
  const [authProblem, setAuthProblem] = useState<AuthError | null>(null)
  const [connectionNote, setConnectionNote] = useState('')
  const [telegramOn, setTelegramOn] = useState(true)

  const [question, setQuestion] = useState(() => loadDraft())
  const [activeQuestion, setActiveQuestion] = useState('')
  const [followupText, setFollowupText] = useState('')

  // Talking to one seat: target of the bottom composer, where (public / private) and a quote
  const [replyTarget, setReplyTarget] = useState<{ seatId: string; replyToId?: string } | null>(null)
  const [replyMode, setReplyMode] = useState<ReplyMode>('public')
  const [composerQuote, setComposerQuote] = useState<ChatQuote | null>(null)
  // «🔒 Личные чаты» side panel
  const [privateOpen, setPrivateOpen] = useState(false)
  const [privateSeatId, setPrivateSeatId] = useState('')
  const [privateMode, setPrivateMode] = useState<PrivateContextMode>('full')
  const [privateQuote, setPrivateQuote] = useState<ChatQuote | null>(null)
  // Seats answering the author right now (several replies may run in parallel)
  const [pendingReplies, setPendingReplies] = useState<
    { key: string; seatId: string; isPrivate: boolean }[]
  >([])
  const composerInputRef = useRef<HTMLTextAreaElement | null>(null)
  const questionInputRef = useRef<HTMLTextAreaElement | null>(null)
  // «📝 Заметки»: comments to several seats collected in one floating window (bound to a room)
  const [notes, setNotes] = useState<{ room: string | null; text: string }>(() => loadNotes())
  const [notesOpen, setNotesOpen] = useState(false)
  const [notesFocusTick, setNotesFocusTick] = useState(0)
  // Where the cursor goes after «✍️ В заметку» (under the quote of that post)
  const [notesCaret, setNotesCaret] = useState<number | null>(null)
  // Floating «❝ Цитировать» button over selected text
  const [selPopup, setSelPopup] = useState<{
    x: number
    y: number
    text: string
    author: string
    msgId: string
    seatId?: string
    scope: 'feed' | 'private'
  } | null>(null)

  const [webSearchEnabled, setWebSearchEnabled] = useState(true)
  const [voiceMode, setVoiceMode] = useState<VoiceMode>(() => loadVoiceMode())

  useEffect(() => {
    try {
      localStorage.setItem(VOICE_MODE_STORAGE_KEY, voiceMode)
    } catch {
      // Ignore
    }
  }, [voiceMode])

  const [messages, setMessages] = useState<CouncilMessage[]>([])
  const [running, setRunning] = useState(false)
  const [phaseLabel, setPhaseLabel] = useState('Ожидание вопроса')
  const [currentRound, setCurrentRound] = useState(0)
  // Seats are locked only while a stage is actively running; when idle, seats/models/effort can be edited live
  const seatsLocked = running
  const questionLocked = running || roomUid !== null

  // Both text fields grow with the text and shrink back after sending; the asked question
  // stays compact at the top while the council talks
  useAutoGrow(questionInputRef, roomUid ? activeQuestion : question, roomUid ? 96 : undefined)
  useAutoGrow(composerInputRef, followupText)

  const [playingMsgId, setPlayingMsgId] = useState<string | null>(null)
  // Voiceover: generated clip URLs per message (rendered as embedded players) and clips in generation
  const [audioUrls, setAudioUrls] = useState<Record<string, string>>({})
  // TTS clips waiting in the one-at-a-time generation queue or being generated right now
  const [ttsStates, setTtsStates] = useState<Record<string, 'queued' | 'generating'>>({})
  // "Озвучить весь стол": position of the clip being played in the playlist
  const [playlistInfo, setPlaylistInfo] = useState<{ index: number; total: number; id: string } | null>(
    null
  )
  const [ttsRetries, setTtsRetries] = useState<Record<string, number>>({})
  // Listening position of the current discussion (survives a reload)
  const [savedPos, setSavedPos] = useState<PlaybackPos | null>(null)
  // Now-playing block: last clip that was played, its progress and the global speed
  const [nowPlayingId, setNowPlayingId] = useState<string | null>(savedPos?.msgId ?? null)
  const [nowPlayingTime, setNowPlayingTime] = useState({ cur: savedPos?.time ?? 0, dur: 0 })
  const [playbackRate, setPlaybackRate] = useState<number>(() => loadPlaybackRate())
  const [autoContinue, setAutoContinue] = useState<boolean>(() => loadAutoContinue())
  // Known clip durations (the idle player block shows the length of the clip ▶ will play)
  const [clipDurations, setClipDurations] = useState<Record<string, number>>({})

  // Live discussion: latest bids, who holds the floor, turn limit (0 = auto: seats * 2)
  const [queue, setQueue] = useState<SeatBid[]>([])
  const [floorSeatId, setFloorSeatId] = useState<string | null>(null)
  const [maxCycles, setMaxCycles] = useState(0)

  const audioCacheRef = useRef<Map<string, string>>(new Map())
  const ttsJobsRef = useRef<Map<string, Promise<string>>>(new Map())
  const cacheCheckedRef = useRef<Set<string>>(new Set())
  const audioElsRef = useRef<Map<string, HTMLAudioElement>>(new Map())
  // Automatic voiceover queue: bumping the epoch cancels every queued clip
  const voiceEpochRef = useRef(0)
  const autoPlayingIdRef = useRef<string | null>(null)
  const playbackWaitersRef = useRef<Map<string, () => void>>(new Map())
  const playbackRateRef = useRef(playbackRate)
  const ttsQueueRef = useRef<TtsQueueItem[]>([])
  const ttsBusyRef = useRef(false)
  const playlistRef = useRef<VoicePlaylist | null>(null)
  // Saved position mirror for event handlers + a seek applied when the restored clip's player loads
  const sessionIdRef = useRef<string | null>(null)
  const posRef = useRef<PlaybackPos | null>(savedPos)
  const pendingSeekRef = useRef<{ msgId: string; time: number } | null>(
    savedPos ? { msgId: savedPos.msgId, time: savedPos.time } : null
  )
  const lastPosSaveRef = useRef(0)
  const feedEndRef = useRef<HTMLDivElement | null>(null)
  // Live mirrors for long-running loops (the playlist picks up speeches that arrive while it plays)
  const messagesRef = useRef(messages)
  messagesRef.current = messages
  const runningRef = useRef(false)
  runningRef.current = running
  // Live auto-voiceover: speeches play one after another while the next ones are already generated
  const speechChainRef = useRef<Promise<void>>(Promise.resolve())
  // Latest render's room handlers for effects (polling, restore after a reload)
  const liveRef = useRef({ applyRoom, showRoom, leaveRoom: resetRoomView })
  liveRef.current = { applyRoom, showRoom, leaveRoom: resetRoomView }
  // Something is still changing on the server (running table, replies, clips): poll faster
  const liveBusyRef = useRef(false)

  /** Scrolls the feed to the newest message, unless someone is being listened to right now. */
  function scrollFeedToEnd(delay = 0) {
    const go = () => {
      const listening = [...audioElsRef.current.values()].some((el) => !el.paused)
      if (listening || playlistRef.current) return
      feedEndRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' })
    }
    if (delay > 0) setTimeout(go, delay)
    else go()
  }
  const autoContinueRef = useRef(autoContinue)
  const [volumeSetting, setVolumeSetting] = useState<VolumeSetting>(() => loadVolume())
  const volumeRef = useRef(volumeSetting)

  /** Applies the global speed + volume to one player. */
  function applyPlayerSettings(el: HTMLAudioElement) {
    if (el.playbackRate !== playbackRateRef.current) el.playbackRate = playbackRateRef.current
    if (el.volume !== volumeRef.current.volume) el.volume = volumeRef.current.volume
    if (el.muted !== volumeRef.current.muted) el.muted = volumeRef.current.muted
  }

  // Global volume / mute: applied to every player at once and remembered
  useEffect(() => {
    volumeRef.current = volumeSetting
    for (const el of audioElsRef.current.values()) {
      el.volume = volumeSetting.volume
      el.muted = volumeSetting.muted
    }
    try {
      localStorage.setItem(VOLUME_STORAGE_KEY, JSON.stringify(volumeSetting))
    } catch {
      // Ignore
    }
  }, [volumeSetting])

  // «🔁 Продолжать»: handlers read the ref, the choice survives a reload
  useEffect(() => {
    autoContinueRef.current = autoContinue
    try {
      localStorage.setItem(AUTO_CONTINUE_STORAGE_KEY, autoContinue ? '1' : '0')
    } catch {
      // Ignore
    }
  }, [autoContinue])

  // Apply the chosen speed to every player at once and remember it
  useEffect(() => {
    playbackRateRef.current = playbackRate
    for (const el of audioElsRef.current.values()) {
      el.defaultPlaybackRate = playbackRate
      el.playbackRate = playbackRate
    }
    try {
      localStorage.setItem(PLAYBACK_RATE_STORAGE_KEY, String(playbackRate))
    } catch {
      // Ignore
    }
  }, [playbackRate])

  // Closing / reloading the tab: store the exact second of the clip being listened to
  useEffect(() => {
    const flush = () => {
      const sid = sessionIdRef.current
      const pos = posRef.current
      if (!sid || !pos) return
      const el = audioElsRef.current.get(pos.msgId)
      if (!el || el.ended || el.currentTime <= 0) return
      storePlaybackPos(sid, { ...pos, time: el.currentTime, updated_at: nowMs() })
    }
    window.addEventListener('pagehide', flush)
    return () => window.removeEventListener('pagehide', flush)
  }, [])

  // Follow the speaker in the feed: the speaking card scrolls into view, and the paragraph being
  // read right now is highlighted (estimated from the clip position by text length) and kept on screen.
  const speakingId = playlistInfo?.id ?? playingMsgId
  const speakingRef = useRef<{ id: string | null; block: Element | null }>({ id: null, block: null })
  useEffect(() => {
    const prev = speakingRef.current
    const card = speakingId ? document.getElementById(`msg-${speakingId}`) : null
    if (!card) {
      prev.block?.removeAttribute('data-speaking')
      speakingRef.current = { id: null, block: null }
      return
    }
    const newSpeaker = prev.id !== speakingId
    if (newSpeaker) {
      const top = card.getBoundingClientRect().top
      if (top < 0 || top > window.innerHeight * 0.5) {
        card.scrollIntoView({ behavior: 'smooth', block: 'start' })
      }
    }

    let block: Element | null = null
    if (nowPlayingId === speakingId && nowPlayingTime.dur > 0) {
      const blocks = [
        ...card.querySelectorAll('.msg-body :is(p, li, h1, h2, h3, h4, h5, h6, blockquote, pre, tr)'),
      ].filter((el) => !el.querySelector('p, li, blockquote, pre, tr'))
      if (blocks.length > 0) {
        const lengths = blocks.map((el) => (el.textContent ?? '').length)
        const total = lengths.reduce((a, b) => a + b, 0)
        const target = (Math.min(nowPlayingTime.cur, nowPlayingTime.dur) / nowPlayingTime.dur) * total
        let acc = 0
        block = blocks[blocks.length - 1]
        for (let i = 0; i < blocks.length; i++) {
          acc += lengths[i]
          if (acc >= target) {
            block = blocks[i]
            break
          }
        }
      }
    }
    if (block !== prev.block) {
      prev.block?.removeAttribute('data-speaking')
      block?.setAttribute('data-speaking', '1')
      // A long speech: keep the paragraph being read on screen
      if (block && !newSpeaker) {
        const r = block.getBoundingClientRect()
        if (r.top < 0 || r.bottom > window.innerHeight) {
          block.scrollIntoView({ behavior: 'smooth', block: 'center' })
        }
      }
    }
    speakingRef.current = { id: speakingId, block }
  }, [speakingId, nowPlayingId, nowPlayingTime])

  // The «❝ Цитировать» popup closes on any click outside it or on scroll
  useEffect(() => {
    if (!selPopup) return
    const close = (e: Event) => {
      if (e.target instanceof Element && e.target.closest('.sel-popup')) return
      setSelPopup(null)
    }
    document.addEventListener('mousedown', close)
    window.addEventListener('scroll', close, true)
    return () => {
      document.removeEventListener('mousedown', close)
      window.removeEventListener('scroll', close, true)
    }
  }, [selPopup])

  // Voice of every seat: an open council uses the casting fixed on the server, a new table a preview
  const seatVoices = roomUid ? { ...castSeatVoices(seats, voices), ...roomVoices } : castSeatVoices(seats, voices)
  const voiceFor = (seat: CouncilSeat): string =>
    seatVoices[seat.seat_id] || seat.persona.voice_id || DEFAULT_VOICE_ID

  // Initialize Telegram WebApp viewport if opened inside Telegram
  useEffect(() => {
    const tg = telegramWebApp()
    tg?.ready?.()
    tg?.expand?.()
  }, [])

  // Bootstrap: models, preset personalities, the user's server settings, the open council
  useEffect(() => {
    let cancelled = false

    async function loadBootstrap() {
      setLoadingInit(true)
      setError('')
      try {
        const [res, account] = await Promise.all([
          apiCall<BootstrapResponse>('/api/council/bootstrap', {}),
          listRooms(),
        ])
        if (cancelled) return
        if (!res.success || !res.data) {
          throw new Error(res.error || 'Не удалось загрузить конфигурацию Oracul')
        }

        const fetchedModels = res.data.models
        const fetchedPresets = res.data.presets
        const fetchedVoices = res.data.voices ?? []
        setCapabilities(res.data.capabilities)
        setModels(fetchedModels)
        if (!fetchedModels.length) setKeysOpen(true)
        setPresets(fetchedPresets)
        setSpheres(res.data.spheres ?? [])
        setVoices(fetchedVoices)
        setRooms(account.rooms)
        applySettings(account.settings)
        if (account.account) setAccount(account.account)

        // Restore saved seats or create default 4-seat council.
        // Any seat whose saved model is not an available alias gets a fresh alias.
        let restored: CouncilSeat[] | null = null
        try {
          const savedRaw = localStorage.getItem(SEATS_STORAGE_KEY)
          if (savedRaw) {
            const parsed = JSON.parse(savedRaw) as CouncilSeat[]
            if (Array.isArray(parsed) && parsed.length >= 2 && parsed.length <= 8) {
              const available = new Set(fetchedModels.map((m) => m.id))
              const replacements = pickDiversifiedModels(fetchedModels, parsed.length)
              restored = parsed.map((s, idx) => {
                const fresh = { ...s, persona: refreshPersona(s.persona, fetchedPresets) }
                return available.has(s.model)
                  ? fresh
                  : { ...fresh, model: replacements[idx] }
              })
            }
          }
        } catch {
          // Ignore
        }

        if (restored) {
          setSeats(restored)
        } else {
          const defaultCount = 4
          const modelDefaults = pickDiversifiedModels(fetchedModels, defaultCount)
          const initialSeats: CouncilSeat[] = Array.from(
            { length: defaultCount },
            (_, idx) => ({
              seat_id: `seat_${idx + 1}`,
              persona: fetchedPresets[idx % fetchedPresets.length],
              model: modelDefaults[idx],
            })
          )
          setSeats(initialSeats)
        }

        // The council that was open before a reload (it kept running on the server meanwhile)
        const activeUid = loadActiveRoomUid()
        if (activeUid && !cancelled) {
          await liveRef.current.showRoom(activeUid, true)
        }
      } catch (err) {
        if (!cancelled) {
          if (err instanceof AuthError) {
            setAuthProblem(err)
          } else {
            setError(err instanceof Error ? err.message : 'Ошибка подключения к API')
          }
        }
      } finally {
        if (!cancelled) {
          setLoadingInit(false)
        }
      }
    }

    void loadBootstrap()
    return () => {
      cancelled = true
    }
  }, [])

  // Live view of the open council: the page polls the server (the discussion runs there)
  useEffect(() => {
    if (!roomUid) return
    let stopped = false
    let timer: ReturnType<typeof setTimeout> | undefined

    const tick = async () => {
      try {
        const room = await getRoom(roomUid, roomVersionRef.current)
        if (stopped) return
        setConnectionNote('')
        if (room) liveRef.current.applyRoom(room)
      } catch (err) {
        if (stopped) return
        if (err instanceof AuthError) {
          setAuthProblem(err)
          return
        }
        const reason = err instanceof Error ? err.message : ''
        if (/не найден/i.test(reason)) {
          // Deleted elsewhere (another device): leave it
          liveRef.current.leaveRoom()
          return
        }
        setConnectionNote(`Нет связи с сервером — переподключаюсь… ${reason.slice(0, 120)}`)
      }
      if (stopped) return
      const fast = liveBusyRef.current && !document.hidden
      timer = setTimeout(() => void tick(), fast ? 1500 : document.hidden ? 8000 : 4000)
    }

    timer = setTimeout(() => void tick(), 1500)
    return () => {
      stopped = true
      clearTimeout(timer)
    }
  }, [roomUid])

  // Own keys (public install): this page drives the user's table. Every pump request carries the
  // keys (header) and works his AI jobs for a while after answering; closing the page pauses the table.
  useEffect(() => {
    if (!ownKeysNeeded || !hasOwnLlmKey) return
    let stopped = false
    let timer: ReturnType<typeof setTimeout> | undefined

    const pump = async () => {
      let pending = 0
      try {
        const res = await apiCall<{ pending: number; needs_keys: boolean; workers: number }>('/api/pump', {})
        if (stopped) return
        if (res.success && res.data) {
          pending = res.data.pending
          if (res.data.needs_keys) setKeysOpen(true)
        }
      } catch (err) {
        if (stopped) return
        if (err instanceof AuthError) {
          setAuthProblem(err)
          return
        }
      }
      if (stopped) return
      // Work waiting: pump often (each request adds a worker, the server caps them); idle: check rarely
      timer = setTimeout(() => void pump(), pending > 0 ? (document.hidden ? 8000 : 4000) : 12000)
    }

    timer = setTimeout(() => void pump(), 800)
    return () => {
      stopped = true
      clearTimeout(timer)
    }
  }, [ownKeysNeeded, hasOwnLlmKey, keysVersion, roomUid])

  // Persist seat layout
  useEffect(() => {
    if (seats.length >= 2) {
      try {
        localStorage.setItem(SEATS_STORAGE_KEY, JSON.stringify(seats))
      } catch {
        // Ignore
      }
    }
  }, [seats])

  // Persist custom guests
  useEffect(() => {
    try {
      localStorage.setItem(CUSTOM_STORAGE_KEY, JSON.stringify(customPersonas))
    } catch {
      // Ignore
    }
  }, [customPersonas])

  // Persist the unsent question draft
  useEffect(() => {
    try {
      localStorage.setItem(DRAFT_STORAGE_KEY, question)
    } catch {
      // Ignore
    }
  }, [question])

  // Re-attach players for clips voiced earlier: the backend keeps every clip in a disk cache,
  // so after a reload or when opening a council from history the players come back for free.
  // Clips the server is still generating are picked up the moment their status becomes ready.
  useEffect(() => {
    const pending = messages.filter(
      (m) =>
        isVoiceable(m) &&
        voiceStatus[m.id] !== 'pending' &&
        !audioCacheRef.current.has(m.id) &&
        !ttsJobsRef.current.has(m.id) &&
        !cacheCheckedRef.current.has(m.id)
    )
    if (pending.length === 0) return
    pending.forEach((m) => cacheCheckedRef.current.add(m.id))

    void (async () => {
      for (const m of pending) {
        try {
          const blob = await fetchCachedTtsAudioBlob(m.content, m.voice_id || DEFAULT_VOICE_ID)
          if (!blob || audioCacheRef.current.has(m.id)) continue
          const url = URL.createObjectURL(blob)
          audioCacheRef.current.set(m.id, url)
          setAudioUrls((prev) => ({ ...prev, [m.id]: url }))
        } catch {
          // No cached clip: the message keeps its "Озвучить" button
        }
      }
    })()
  }, [messages, voiceStatus])

  function commitSeats(nextSeats: CouncilSeat[]) {
    setSeats(nextSeats)
    const uid = roomUidRef.current
    if (uid && !runningRef.current) {
      void roomAction(uid, 'seats', { seats: nextSeats })
        .then((room) => applyRoom(room))
        .catch(handleApiError)
    }
  }

  function changeSeatCount(newCount: number) {
    if (seatsLocked || presets.length === 0) return
    const clamped = Math.max(2, Math.min(8, newCount))
    if (clamped === seats.length) return

    if (clamped < seats.length) {
      commitSeats(seats.slice(0, clamped))
      return
    }

    const modelPool = pickDiversifiedModels(models, clamped)
    const usedIds = new Set(seats.map((s) => s.persona.id))
    const availablePresets = presets.filter((p) => !usedIds.has(p.id))

    const added: CouncilSeat[] = []
    for (let i = seats.length; i < clamped; i++) {
      const nextPersona =
        availablePresets[i - seats.length] || presets[i % presets.length]
      added.push({
        seat_id: `seat_${i + 1}`,
        persona: nextPersona,
        model: modelPool[i % modelPool.length],
      })
    }
    commitSeats([...seats, ...added])
  }

  function updateSeatModel(index: number, modelId: string) {
    commitSeats(seats.map((s, idx) => (idx === index ? { ...s, model: modelId } : s)))
  }

  function updateSeatEffort(index: number, effort: ReasoningEffort) {
    commitSeats(
      seats.map((s, idx) => {
        if (idx !== index) return s
        if (!effort) {
          const rest = { ...s }
          delete rest.reasoning_effort
          return rest
        }
        return { ...s, reasoning_effort: effort }
      })
    )
  }

  function updateSeatPersona(index: number, persona: Persona, isNewCustom = false) {
    if (isNewCustom) {
      setCustomPersonas((prev) => [persona, ...prev])
    }
    commitSeats(seats.map((s, idx) => (idx === index ? { ...s, persona } : s)))
    setPickerSeatIndex(null)
  }

  /** Seats a fresh council for a sphere: random people, existing seats keep their models & reasoning effort. */
  function seatSphereCouncil(sphereId: string, count: number) {
    if (seatsLocked || presets.length === 0) return
    const people = pickSphereCouncil(sphereId, spheres, presets, count, seats.map((s) => s.persona.id))
    const modelPool = pickDiversifiedModels(models, people.length)
    commitSeats(
      people.map((persona, idx) => ({
        seat_id: seats[idx]?.seat_id || `seat_${idx + 1}`,
        persona,
        model: seats[idx]?.model || modelPool[idx % modelPool.length],
        ...(seats[idx]?.reasoning_effort ? { reasoning_effort: seats[idx].reasoning_effort } : {}),
      }))
    )
  }

  function chooseSphere(sphereId: string) {
    if (seatsLocked) return
    setActiveSphere(sphereId)
    localStorage.setItem(SPHERE_STORAGE_KEY, sphereId)
    // A new sphere starts a new streak: the next 🎲 changes faces only, later ones the size too
    setShuffleStreak(0)
    seatSphereCouncil(sphereId, seats.length || 4)
  }

  function shuffleCouncil() {
    if (seatsLocked) return
    seatSphereCouncil(activeSphere, nextShuffleCount(seats.length || 4, shuffleStreak))
    setShuffleStreak((n) => n + 1)
  }

  /** Server defaults / room settings → the header controls. */
  function applySettings(s: RoomSettings) {
    setVoiceMode(s.voice_mode)
    setWebSearchEnabled(s.web_search)
    setMaxCycles(s.max_cycles ?? 0)
    setTelegramOn(s.telegram)
  }

  function handleApiError(err: unknown) {
    if (err instanceof AuthError) {
      setAuthProblem(err)
      return
    }
    const text = err instanceof Error ? err.message.split('\n')[0].slice(0, 300) : 'Ошибка сервера'
    // The server asks for own keys: open the keys panel right away
    if (/Добавьте свои ключи/.test(text)) setKeysOpen(true)
    setError(text)
  }

  /** Keys saved / removed in «Провайдеры»: reload the models of the user's provider. */
  function onKeysChanged() {
    setKeysVersion((v) => v + 1)
    void apiCall<BootstrapResponse>('/api/council/bootstrap', {})
      .then((res) => {
        if (!res.success || !res.data) return
        const fresh = res.data.models
        setCapabilities(res.data.capabilities)
        setModels(fresh)
        if (!fresh.length) setError('Нет моделей. Проверьте ключ или укажите список вручную.')
        else setError('')
        if (fresh.length > 0) {
          const ids = new Set(fresh.map((m) => m.id))
          const pool = pickDiversifiedModels(fresh, seats.length)
          setSeats((prev) => prev.map((s, idx) => (ids.has(s.model) ? s : { ...s, model: pool[idx] })))
        }
      })
      .catch(handleApiError)
  }

  /**
   * A setting changed in the header: applied to the open council (and remembered as the default
   * for new ones), or only remembered when no council is open.
   */
  function changeSettings(patch: Partial<RoomSettings>) {
    if (patch.voice_mode !== undefined) setVoiceMode(patch.voice_mode)
    if (patch.web_search !== undefined) setWebSearchEnabled(patch.web_search)
    if (patch.max_cycles !== undefined) setMaxCycles(patch.max_cycles)
    if (patch.telegram !== undefined) setTelegramOn(patch.telegram)
    const uid = roomUidRef.current
    const request = uid
      ? roomAction(uid, 'settings', { settings: patch }).then((room) => applyRoom(room))
      : updateUserSettings(patch).then(() => undefined)
    void request.catch(handleApiError)
  }

  /**
   * Shows a server room. Everything already said is shown without autoplay; speeches that arrive
   * later are voiced live (one seat speaks while the next ones are being voiced).
   */
  function applyRoom(room: ServerRoom, opening = false) {
    if (roomUidRef.current !== room.uid) return
    // A slow poll must not roll back a newer state applied by an action
    if (!opening && room.version < roomVersionRef.current) return
    roomVersionRef.current = room.version
    const st = room.state ?? {}
    const status = room.voice_status ?? {}
    const known = knownIdsRef.current
    const fresh = opening ? [] : room.messages.filter((m) => !known.has(m.id))
    knownIdsRef.current = new Set(room.messages.map((m) => m.id))
    messagesRef.current = room.messages
    voiceStatusRef.current = status

    setMessages(room.messages)
    setSeats(room.seats)
    setVoiceStatus(status)
    setCosts(room.costs ?? {})
    setCostTotal(room.cost_total ?? null)
    if (room.account) setAccount(room.account)
    setActiveQuestion(room.question)
    setRoomVoices(st.voices ?? {})
    setTopicUrl(room.topic_url)
    setCurrentRound(room.current_round)
    setRunning(room.status === 'running')
    runningRef.current = room.status === 'running'
    setPhaseLabel(
      st.phase_label || (room.status === 'running' ? 'Идёт совещание…' : 'Обсуждение')
    )
    const speakingSeat = playingMsgId ? room.messages.find((m) => m.id === playingMsgId)?.seat_id : undefined
    setSeatStatuses(speakingSeat ? { ...(st.seat_status ?? {}), [speakingSeat]: 'speaking' } : (st.seat_status ?? {}))
    setQueue(room.status === 'running' ? (st.queue ?? []) : [])
    setFloorSeatId(room.status === 'running' ? (st.floor_seat_id ?? null) : null)
    const replies = Object.entries(st.pending_replies ?? {})
    setPendingReplies(
      replies.map(([key, seatId]) => ({
        key,
        seatId,
        isPrivate: room.messages.find((m) => m.id === key)?.visibility === 'private',
      }))
    )
    applySettings(room.settings)
    liveBusyRef.current =
      room.status === 'running' ||
      replies.length > 0 ||
      Object.values(status).includes('pending') ||
      (room.settings.telegram && !room.topic_url)

    if (fresh.length > 0) {
      for (const m of fresh) {
        // The server voices exactly what the voice mode asks for; play it the moment it is ready
        if (isVoiceable(m) && isPublic(m) && status[m.id] && status[m.id] !== 'failed') {
          queueAutoSpeech(m)
        }
      }
      if (fresh.some(isPublic)) scrollFeedToEnd(80)
    }
  }

  /** Leaves the current council view (the server keeps it). */
  function resetRoomView() {
    stopAudio()
    roomUidRef.current = null
    setRoomUid(null)
    storeActiveRoomUid(null)
    roomVersionRef.current = 0
    knownIdsRef.current = new Set()
    voiceStatusRef.current = {}
    liveBusyRef.current = false
    setMessages([])
    setVoiceStatus({})
    setCosts({})
    setCostTotal(null)
    setRoomVoices({})
    setTopicUrl(null)
    setActiveQuestion('')
    setCurrentRound(0)
    setRunning(false)
    setSeatStatuses({})
    setQueue([])
    setFloorSeatId(null)
    setPendingReplies([])
    setFollowupText('')
    setConnectionNote('')
  }

  /** Switches the page to a server room (fresh from create or loaded by uid). */
  function enterRoom(room: ServerRoom) {
    switchPlaybackSession(room.uid)
    resetRoomView()
    roomUidRef.current = room.uid
    setRoomUid(room.uid)
    storeActiveRoomUid(room.uid)
    setSeats(room.seats)
    setHistoryOpen(false)
    setError('')
    applyRoom(room, true)
  }

  /** Opens a council from history (or restores the one open before a reload). The unsent draft stays. */
  async function showRoom(uid: string, quiet = false) {
    try {
      const room = await getRoom(uid)
      if (!room) return
      enterRoom(room)
    } catch (err) {
      if (quiet && !(err instanceof AuthError)) {
        // The remembered council is gone: start clean
        storeActiveRoomUid(null)
        return
      }
      handleApiError(err)
    }
  }

  /** Sends one action of the open council to the server and shows the new state at once. */
  async function runAction(action: RoomAction, params: RoomActionParams = {}): Promise<boolean> {
    const uid = roomUidRef.current
    if (!uid) return false
    setBusy(true)
    setError('')
    setSelPopup(null)
    try {
      const room = await roomAction(uid, action, params)
      applyRoom(room)
      if (action === 'message' || action === 'reply' || action === 'share') scrollFeedToEnd(80)
      return true
    } catch (err) {
      handleApiError(err)
      return false
    } finally {
      setBusy(false)
    }
  }

  function reportTtsError(err: unknown) {
    const reason =
      err instanceof Error ? err.message.split('\n')[0].slice(0, 200) : 'неизвестная ошибка'
    setError(`Озвучка не удалась: ${reason}`)
  }

  function pauseAllAudioExcept(keepId: string | null) {
    for (const [id, el] of audioElsRef.current) {
      if (id !== keepId && !el.paused) el.pause()
    }
  }

  /** Cancels automatic voiceover (queue + playlist). Generated clips stay in their players. */
  function cancelVoiceQueue() {
    voiceEpochRef.current += 1
    autoPlayingIdRef.current = null
    playlistRef.current = null
    setPlaylistInfo(null)
    const waiters = [...playbackWaitersRef.current.values()]
    playbackWaitersRef.current.clear()
    waiters.forEach((release) => release())
  }

  function stopAudio() {
    cancelVoiceQueue()
    dropQueuedTts()
    pauseAllAudioExcept(null)
    setPlayingMsgId(null)
    speechChainRef.current = Promise.resolve()
  }

  /**
   * Live auto-voiceover: the clip is queued for generation the moment the speech arrives,
   * playback is chained in table order, and the discussion never waits for it — the next
   * speakers think and get voiced while one is playing.
   * A running «Озвучить весь стол» playlist picks new speeches up by itself instead.
   */
  function queueAutoSpeech(msg: CouncilMessage) {
    if (!isVoiceable(msg)) return
    prefetchMessageAudio(msg)
    const epoch = voiceEpochRef.current
    speechChainRef.current = speechChainRef.current
      .then(async () => {
        if (voiceEpochRef.current !== epoch || playlistRef.current) return
        // Someone is listened to by hand: do not cut them off («🔁 Продолжать» moves on later)
        if ([...audioElsRef.current.values()].some((el) => !el.paused)) return
        await playMessageAudio(msg, epoch)
      })
      .catch(reportTtsError)
  }

  // A running playlist waiting at the end of the table hears about every new speech at once
  useEffect(() => {
    playlistRef.current?.notify?.()
  }, [messages, running])

  /** Persists the listening position of the current discussion (null clears it). */
  function rememberPos(pos: Omit<PlaybackPos, 'updated_at'> | null) {
    const sid = sessionIdRef.current
    if (!sid) return
    const full: PlaybackPos | null = pos
      ? { ...pos, time: Number.isFinite(pos.time) ? Math.max(0, pos.time) : 0, updated_at: nowMs() }
      : null
    posRef.current = full
    storePlaybackPos(sid, full)
    setSavedPos(full)
  }

  /** Another discussion became active: load its listening position (or none). */
  function switchPlaybackSession(id: string | null) {
    // Reply targets / quotes / the selection popup belong to the discussion we leave
    setReplyTarget(null)
    setReplyMode('public')
    setComposerQuote(null)
    setPrivateQuote(null)
    setSelPopup(null)
    // Keep the exact second of a clip that is still audible in the discussion we leave
    const oldSid = sessionIdRef.current
    const oldPos = posRef.current
    const oldEl = oldPos ? audioElsRef.current.get(oldPos.msgId) : undefined
    if (oldSid && oldPos && oldEl && oldEl.currentTime > 0 && !oldEl.ended) {
      storePlaybackPos(oldSid, { ...oldPos, time: oldEl.currentTime, updated_at: nowMs() })
    }
    sessionIdRef.current = id
    const pos = loadPlaybackPos(id)
    posRef.current = pos
    pendingSeekRef.current = pos ? { msgId: pos.msgId, time: pos.time } : null
    setSavedPos(pos)
    setNowPlayingId(pos?.msgId ?? null)
    setNowPlayingTime({ cur: pos?.time ?? 0, dur: 0 })
  }

  /**
   * ▶ in the player block / «⏯ Продолжить»: listen from the remembered place (or the next /
   * the latest speech). With «🔁 Продолжать» on it keeps going through the whole table,
   * with it off only that one speech plays.
   */
  function resumeSavedPosition() {
    const target = computeResumeTarget(posRef.current, messages)
    if (!target) return
    if (autoContinueRef.current) {
      void handlePlayAllPodcast({ msgId: target.msgId, time: target.time })
      return
    }
    const msg = messages.find((m) => m.id === target.msgId)
    if (msg) void playMessageAudio(msg, undefined, undefined, target.time).catch(reportTtsError)
  }

  function setTtsState(id: string, state: 'queued' | 'generating' | null) {
    setTtsStates((prev) => {
      if (state === null) {
        if (!(id in prev)) return prev
        const next = { ...prev }
        delete next[id]
        return next
      }
      return prev[id] === state ? prev : { ...prev, [id]: state }
    })
  }

  /** Drops clips that are still waiting in the TTS queue (the one being generated finishes). */
  function dropQueuedTts(exceptId?: string) {
    const keep: TtsQueueItem[] = []
    for (const item of ttsQueueRef.current) {
      if (item.msg.id === exceptId) {
        keep.push(item)
        continue
      }
      ttsJobsRef.current.delete(item.msg.id)
      setTtsState(item.msg.id, null)
      item.reject(new TtsCancelledError('cancelled'))
    }
    ttsQueueRef.current = keep
  }

  /**
   * A clip the server voices by itself (voice mode of the council): wait until it lands in the
   * disk cache instead of asking for a second generation. null = the server gave up on it.
   */
  async function waitForServerClip(msg: CouncilMessage): Promise<Blob | null> {
    const deadline = nowMs() + 7 * 60_000
    while (nowMs() < deadline) {
      const status = voiceStatusRef.current[msg.id]
      if (status === 'failed' || roomUidRef.current === null) return null
      const blob = await fetchCachedTtsAudioBlob(msg.content, msg.voice_id || DEFAULT_VOICE_ID).catch(() => null)
      if (blob) return blob
      if (status !== 'pending') return null
      await new Promise((r) => setTimeout(r, 2500))
    }
    return null
  }

  /**
   * One clip at a time: the upstream TTS answers 429 when two long clips are generated in parallel
   * (seen in the logs: the second clip failed all 4 attempts while the first was still generating).
   * Clips the server is voicing anyway are awaited from its cache, never generated twice.
   */
  async function pumpTtsQueue() {
    if (ttsBusyRef.current) return
    ttsBusyRef.current = true
    try {
      for (let item = ttsQueueRef.current.shift(); item; item = ttsQueueRef.current.shift()) {
        const { msg } = item
        setTtsState(msg.id, 'generating')
        try {
          const serverVoiced = voiceStatusRef.current[msg.id]
          const fromServer =
            serverVoiced === 'pending' || serverVoiced === 'ready' ? await waitForServerClip(msg) : null
          const blob =
            fromServer ??
            (await fetchTtsAudioBlob(msg.content, msg.voice_id || DEFAULT_VOICE_ID, {
              onRetry: (attempt) => setTtsRetries((prev) => ({ ...prev, [msg.id]: attempt })),
            }))
          const url = URL.createObjectURL(blob)
          audioCacheRef.current.set(msg.id, url)
          setAudioUrls((prev) => ({ ...prev, [msg.id]: url }))
          item.resolve(url)
        } catch (err) {
          item.reject(err)
        } finally {
          ttsJobsRef.current.delete(msg.id)
          setTtsState(msg.id, null)
          setTtsRetries((prev) => {
            if (!(msg.id in prev)) return prev
            const next = { ...prev }
            delete next[msg.id]
            return next
          })
        }
      }
    } finally {
      ttsBusyRef.current = false
    }
  }

  /**
   * Generates (or reuses) the clip of a message through the serialized TTS queue.
   * `priority` (manual click, next clip of the playlist) moves it to the front of the queue.
   */
  function ensureMessageAudio(msg: CouncilMessage, priority = false): Promise<string> {
    const ready = audioCacheRef.current.get(msg.id)
    if (ready) return Promise.resolve(ready)

    const pending = ttsJobsRef.current.get(msg.id)
    if (pending) {
      if (priority) {
        const idx = ttsQueueRef.current.findIndex((it) => it.msg.id === msg.id)
        if (idx > 0) {
          const [item] = ttsQueueRef.current.splice(idx, 1)
          ttsQueueRef.current.unshift(item)
        }
      }
      return pending
    }

    const job = new Promise<string>((resolve, reject) => {
      const item: TtsQueueItem = { msg, resolve, reject }
      if (priority) ttsQueueRef.current.unshift(item)
      else ttsQueueRef.current.push(item)
    })
    // Callers that ignore the result must not produce unhandled rejections
    job.catch(() => undefined)
    ttsJobsRef.current.set(msg.id, job)
    setTtsState(msg.id, 'queued')
    void pumpTtsQueue()
    return job
  }

  /** Queues a clip in the background so playback does not wait for it later. */
  function prefetchMessageAudio(msg: CouncilMessage) {
    if (!isVoiceable(msg)) return
    void ensureMessageAudio(msg).catch(() => undefined)
  }

  /** The embedded player mounts on the render after its URL lands in state. */
  async function waitForAudioElement(id: string): Promise<HTMLAudioElement | null> {
    for (let i = 0; i < 60; i++) {
      const el = audioElsRef.current.get(id)
      if (el) return el
      await new Promise((r) => setTimeout(r, 50))
    }
    return null
  }

  /**
   * Plays a message through its embedded player.
   * With `epoch` it is a step of the automatic voiceover queue: it waits until the clip ends and
   * does nothing if the queue was cancelled meanwhile. Without `epoch` it is a manual play that
   * cancels the automatic queue.
   */
  async function playMessageAudio(
    msg: CouncilMessage,
    epoch?: number,
    stillWanted: () => boolean = () => true,
    startAt = 0
  ): Promise<void> {
    if (!isVoiceable(msg)) return
    const auto = epoch !== undefined
    if (!auto) {
      // Manual play: stop any playlist, drop clips nobody asked for, generate this one first
      cancelVoiceQueue()
      dropQueuedTts(msg.id)
    }

    // Show who is next in the now-playing block while the voice is being generated
    if (!audioCacheRef.current.has(msg.id)) setNowPlayingId(msg.id)

    try {
      await ensureMessageAudio(msg, true)
    } catch (err) {
      if (err instanceof TtsCancelledError) return
      throw err
    }
    if ((auto && voiceEpochRef.current !== epoch) || !stillWanted()) return

    const el = await waitForAudioElement(msg.id)
    if (!el || (auto && voiceEpochRef.current !== epoch) || !stillWanted()) return

    if (pendingSeekRef.current?.msgId === msg.id) pendingSeekRef.current = null
    // A manual play of the remembered clip continues from the remembered second
    if (!auto && startAt === 0 && posRef.current?.msgId === msg.id) startAt = posRef.current.time
    if (startAt > 0) {
      await seekAudio(el, startAt)
      if ((auto && voiceEpochRef.current !== epoch) || !stillWanted()) return
    } else {
      el.currentTime = 0
    }
    if (auto) autoPlayingIdRef.current = msg.id
    pauseAllAudioExcept(msg.id)
    applyPlayerSettings(el)

    const ended = auto
      ? new Promise<void>((resolve) => {
          const finish = () => {
            el.removeEventListener('ended', finish)
            el.removeEventListener('error', finish)
            playbackWaitersRef.current.delete(msg.id)
            resolve()
          }
          el.addEventListener('ended', finish)
          el.addEventListener('error', finish)
          playbackWaitersRef.current.set(msg.id, finish)
        })
      : Promise.resolve()

    try {
      await el.play()
    } catch (err) {
      playbackWaitersRef.current.get(msg.id)?.()
      if (err instanceof DOMException && err.name === 'NotAllowedError') {
        if (auto) cancelVoiceQueue()
        setError('Браузер заблокировал автозапуск звука. Нажми ▶ в плеере нужного сообщения.')
      }
    }

    await ended
    // The auto clip is over: a later manual play of the same message counts as manual
    if (auto && autoPlayingIdRef.current === msg.id) autoPlayingIdRef.current = null
  }

  function handleAudioElementPlay(msg: CouncilMessage) {
    if (autoPlayingIdRef.current !== msg.id) {
      // The user started a clip by hand: the automatic queue gives way
      cancelVoiceQueue()
    }
    pauseAllAudioExcept(msg.id)
    setPlayingMsgId(msg.id)
    setNowPlayingId(msg.id)
    const el = audioElsRef.current.get(msg.id)
    if (el) {
      applyPlayerSettings(el)
      setNowPlayingTime({ cur: el.currentTime, dur: el.duration })
      if (pendingSeekRef.current?.msgId === msg.id) pendingSeekRef.current = null
      lastPosSaveRef.current = nowMs()
      // A private chat clip is not a place in the table to resume from
      if (isPublic(msg)) {
        rememberPos({ msgId: msg.id, time: el.currentTime, playlist: playlistRef.current !== null })
      }
    }
    if (msg.seat_id) {
      const seatId = msg.seat_id
      setSeatStatuses((prev) => ({ ...prev, [seatId]: 'speaking' }))
    }
  }

  function handleAudioTimeUpdate(msgId: string, el: HTMLAudioElement) {
    // Only the clip that is actually audible drives the progress bar
    if (el.paused && msgId !== nowPlayingId) return
    if (!el.paused && msgId !== nowPlayingId) setNowPlayingId(msgId)
    setNowPlayingTime({ cur: el.currentTime, dur: el.duration })
    // Remember the listening place every ~2 s (a reload continues from here)
    if (!el.paused && posRef.current?.msgId === msgId) {
      const now = nowMs()
      if (now - lastPosSaveRef.current >= 2000) {
        lastPosSaveRef.current = now
        rememberPos({ msgId, time: el.currentTime, playlist: posRef.current.playlist })
      }
    }
  }

  /** Now-playing controls: toggle the current clip, or continue from the saved place. */
  function toggleNowPlaying() {
    const el = nowPlayingId ? audioElsRef.current.get(nowPlayingId) : undefined
    if (el && !el.paused) {
      el.pause()
      return
    }
    // Inside the playlist a paused clip just continues
    if (playlistRef.current && el) {
      void el.play().catch(() => undefined)
      return
    }
    const current = nowPlayingId ? messages.find((m) => m.id === nowPlayingId) : undefined
    // A paused private-chat clip continues on its own; the table always continues as a playlist
    if (current && !isPublic(current) && el) {
      void el.play().catch(() => undefined)
      return
    }
    // Paused mid-clip outside the playlist: remember that exact second, then go on through the table
    if (current && isPublic(current) && el && el.currentTime > 0 && !el.ended) {
      rememberPos({ msgId: current.id, time: el.currentTime, playlist: true })
    }
    resumeSavedPosition()
  }

  /**
   * Now-playing ⏮ / ⏭.
   * Inside «Озвучить весь стол» it moves through the playlist (generating clips as needed).
   * Outside it jumps to the previous / next message that already has a clip.
   */
  function skipNowPlaying(direction: 1 | -1) {
    const pl = playlistRef.current
    if (pl) {
      const target = pl.index + direction
      if (target < 0 || target >= pl.list.length) return
      const current = pl.list[pl.index]
      pl.index = target
      pauseAllAudioExcept(null)
      if (current) playbackWaitersRef.current.get(current.id)?.()
      // Wake the playlist loop even if the current clip is still being generated
      pl.wake?.()
      return
    }
    const current = messages.find((m) => m.id === nowPlayingId)
    const inPrivate = current ? !isPublic(current) : false
    const voiced = messages.filter(
      (m) =>
        audioUrls[m.id] &&
        (inPrivate ? m.thread_seat_id === current?.thread_seat_id && !isPublic(m) : isPublic(m))
    )
    const idx = voiced.findIndex((m) => m.id === nowPlayingId)
    const target = voiced[idx + direction]
    if (target) void playMessageAudio(target).catch(reportTtsError)
  }

  /**
   * Progress-bar click. While idle (`idleMsgId` = the clip ▶ will play) it moves the saved place,
   * so ▶ starts from the chosen second; otherwise it seeks the audible clip.
   */
  function seekNowPlaying(fraction: number, idleMsgId?: string) {
    const f = Math.max(0, Math.min(1, fraction))
    if (idleMsgId) {
      const el = audioElsRef.current.get(idleMsgId)
      const dur = el && Number.isFinite(el.duration) ? el.duration : (clipDurations[idleMsgId] ?? 0)
      if (!dur) return
      const time = f * dur
      if (el) el.currentTime = time
      pendingSeekRef.current = el ? null : { msgId: idleMsgId, time }
      rememberPos({ msgId: idleMsgId, time, playlist: true })
      setNowPlayingId(idleMsgId)
      setNowPlayingTime({ cur: time, dur })
      return
    }
    if (!nowPlayingId) return
    const el = audioElsRef.current.get(nowPlayingId)
    if (!el || !Number.isFinite(el.duration)) return
    el.currentTime = f * el.duration
    setNowPlayingTime({ cur: el.currentTime, dur: el.duration })
  }

  /** Native seek (or progress-bar click) on the remembered clip moves the saved place too. */
  function handleAudioSeeked(msgId: string, el: HTMLAudioElement) {
    const pos = posRef.current
    if (!pos || pos.msgId !== msgId || el.ended) return
    rememberPos({ msgId, time: el.currentTime, playlist: pos.playlist })
  }

  function handleAudioElementStop(msg: CouncilMessage, ended = false) {
    setPlayingMsgId((curr) => (curr === msg.id ? null : curr))
    if (msg.seat_id) {
      const seatId = msg.seat_id
      setSeatStatuses((prev) =>
        prev[seatId] === 'speaking' ? { ...prev, [seatId]: 'done' } : prev
      )
    }

    // Listening place: a pause keeps the second, the end of a clip moves on to the next speaker
    const pos = posRef.current
    const el = audioElsRef.current.get(msg.id)
    const voiceable = ended && isPublic(msg) ? messages.filter((m) => isVoiceable(m) && isPublic(m)) : []
    const next = ended ? voiceable[voiceable.findIndex((m) => m.id === msg.id) + 1] : undefined
    if (pos && pos.msgId === msg.id) {
      if (ended) {
        // The last clip stays in the player as «heard»: a newer speech later becomes the next one
        rememberPos(
          next
            ? { msgId: next.id, time: 0, playlist: pos.playlist }
            : { msgId: msg.id, time: 0, playlist: pos.playlist, finished: true }
        )
      } else if (el) {
        rememberPos({ msgId: msg.id, time: el.currentTime, playlist: pos.playlist })
      }
    }

    // «🔁 Продолжать»: with the switch on, a clip started by hand hands over to the next
    // speaker of the table. The playlist and the live auto-voiceover move on by themselves.
    if (
      ended &&
      next &&
      autoContinueRef.current &&
      !playlistRef.current &&
      autoPlayingIdRef.current !== msg.id
    ) {
      void handlePlayAllPodcast({ msgId: next.id, time: 0 })
    }
  }

  /**
   * «🚀 Запустить Совет»: the council is created on the server and runs there (Stage 1 — all seats
   * in parallel and blind, then the live discussion with seats × 2 turns). The bot opens a Telegram
   * topic for it. The page only shows the council and polls it; closing the page stops nothing.
   */
  async function startFullCouncilSession(overrideQuestion?: string) {
    const q = (overrideQuestion ?? question).trim()
    if (!q || busy || seats.length < 2) return
    if (!models.length || (ownKeysNeeded && !hasLlmKey())) {
      setKeysOpen(true)
      setError('Добавьте модели в разделе «Провайдеры».')
      return
    }
    setBusy(true)
    setError('')
    try {
      const room = await createRoom(q, seats, {
        voice_mode: capabilities.voice ? voiceMode : 'off',
        web_search: capabilities.search && webSearchEnabled,
        max_turns: 0,
        max_cycles: maxCycles,
        telegram: !account?.local && telegramOn,
      })
      enterRoom(room)
      setRooms((prev) => [toListItem(room), ...prev.filter((r) => r.uid !== room.uid)])
      // The question is asked: the draft is used up
      setQuestion('')
    } catch (err) {
      handleApiError(err)
    } finally {
      setBusy(false)
    }
  }

  /**
   * The author's remark to the whole table (the table argues on), or «🔄 Продолжить» without one.
   * A remark is accepted even while the table is talking: the server folds it into the live round.
   */
  async function runAdditionalRound(userRemark?: string, quote?: ChatQuote | null) {
    const text = userRemark?.trim() ?? ''
    if (!roomUidRef.current || busy) return
    if (!text) {
      if (running) return
      await runAction('continue')
      return
    }
    const ok = await runAction('message', {
      text,
      quote: quote?.text,
      quote_author: quote?.author,
    })
    if (ok) {
      setFollowupText('')
      setComposerQuote(null)
    }
  }

  /**
   * The author talks to ONE seat (reply to one, then another, then continue the discussion).
   * - public: the message and the answer go to the shared table; everyone hears them and can
   *   react later («🙋 Пусть стол отреагирует» / «Продолжить живую дискуссию»);
   * - private_full / private_own: a one-on-one thread nobody else sees (filtered server-side).
   * Several seats can answer in parallel; the live discussion itself must not be running.
   */
  async function sendToSeat(params: {
    seatId: string
    text: string
    mode: ReplyMode
    quote?: ChatQuote | null
    replyToId?: string
  }): Promise<boolean> {
    const seat = seats.find((s) => s.seat_id === params.seatId)
    const text = params.text.trim()
    if (!seat || !text || !roomUidRef.current) return false
    return runAction('reply', {
      seat_id: seat.seat_id,
      text,
      mode: params.mode,
      quote: params.quote?.text,
      quote_author: params.quote?.author,
      reply_to_id: params.replyToId,
    })
  }

  /**
   * Bottom composer: a reply to the chosen seat (public or private) or a remark to the whole table.
   * Both work while the table is talking: the server folds a remark into the live discussion.
   */
  async function submitComposer() {
    const text = followupText.trim()
    if (busy || (running && !text)) return
    if (replyTarget) {
      if (!text) return
      const target = replyTarget
      const mode = replyMode
      const ok = await sendToSeat({
        seatId: target.seatId,
        text,
        mode,
        quote: composerQuote,
        replyToId: target.replyToId,
      })
      if (!ok) return
      if (mode !== 'public') {
        // A private conversation continues in the side panel, where its thread lives
        setPrivateMode(mode === 'private_own' ? 'own' : 'full')
        setPrivateSeatId(target.seatId)
        setPrivateOpen(true)
      }
      setFollowupText('')
      setComposerQuote(null)
      setReplyTarget(null)
      setReplyMode('public')
      return
    }
    await runAdditionalRound(text, composerQuote)
  }

  /** «💬 Ответить» on a seat message: address the bottom composer to that seat. */
  function startReply(seatId: string, replyToId?: string, quote?: ChatQuote | null) {
    setReplyTarget({ seatId, replyToId })
    setReplyMode('public')
    if (quote !== undefined) setComposerQuote(quote)
    setSelPopup(null)
    setTimeout(() => {
      composerInputRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' })
      composerInputRef.current?.focus()
    }, 30)
  }

  /** Notes text of the open room (notes left from another room are not shown). */
  const notesText = notes.room === roomUid ? notes.text : ''

  function updateNotes(text: string) {
    const next = { room: roomUidRef.current, text }
    setNotes(next)
    saveNotes(next)
  }

  /** Short name of the moment a post was said, for the notes header. */
  function noteMomentLabel(msg: CouncilMessage): string {
    switch (msg.phase) {
      case 'initial':
        return 'первичное мнение'
      case 'discussion':
        return `раунд ${msg.round}`
      case 'reply':
        return 'ответ тебе'
      case 'summary':
        return 'личный итог'
      case 'synthesis':
        return 'синтез'
      default:
        return msg.round ? `раунд ${msg.round}` : ''
    }
  }

  /**
   * «✍️ В заметку»: adds a block for THIS post (name, moment, quote) and puts the cursor under it.
   * The quote is the selected text when there is a selection in the post, else its beginning.
   */
  function addPostToNotes(msgId: string, selected?: string) {
    const msg = messages.find((m) => m.id === msgId)
    if (!msg) return
    const { text, caret } = addNoteBlock(notesText, {
      name: msg.persona_name,
      label: noteMomentLabel(msg),
      quote: selected?.trim() || previewOf(msg.content),
    })
    updateNotes(text)
    setNotesCaret(caret)
    setNotesOpen(true)
    setNotesFocusTick((t) => t + 1)
    setSelPopup(null)
    window.getSelection()?.removeAllRanges()
  }

  /** Text currently selected inside the given post card ('' when the selection is elsewhere). */
  function selectionInside(msgId: string): string {
    const sel = window.getSelection()
    const text = sel ? sel.toString().replace(/\s+/g, ' ').trim() : ''
    if (!sel || !text) return ''
    const node = sel.anchorNode
    const host = (node instanceof Element ? node : node?.parentElement)?.closest('[data-msg-id]')
    return host?.getAttribute('data-msg-id') === msgId ? text : ''
  }

  /** Sends all notes as one author message: the table hears it and the discussion goes on. */
  async function submitNotes() {
    const text = cleanNotes(notesText)
    if (!text || busy || !roomUidRef.current) return
    const ok = await runAction('message', { text })
    if (ok) {
      updateNotes('')
      setNotesOpen(false)
    }
  }

  /** Last context mode used in a seat's private thread (the panel reopens in it). */
  function lastThreadMode(seatId: string): PrivateContextMode {
    for (let i = messages.length - 1; i >= 0; i--) {
      const m = messages[i]
      if (m.visibility === 'private' && m.thread_seat_id === seatId && m.context_mode) return m.context_mode
    }
    return 'full'
  }

  /** Switches the private panel to a seat's thread, restoring that thread's mode. */
  function selectPrivateSeat(seatId: string) {
    setPrivateSeatId(seatId)
    setPrivateMode(lastThreadMode(seatId))
  }

  /** Opens the «🔒 Личные чаты» panel on one seat, optionally with a quote ready. */
  function openPrivateChat(seatId: string, quote?: ChatQuote | null) {
    if (!seats.some((s) => s.seat_id === seatId)) return
    selectPrivateSeat(seatId)
    setPrivateOpen(true)
    if (quote !== undefined) setPrivateQuote(quote)
    setSelPopup(null)
  }

  /**
   * «📢 В общий стол»: a private message (and the author's question it answers) is copied
   * into the shared table, so everyone can hear it and react.
   */
  function shareToTable(msg: CouncilMessage) {
    if (msg.visibility !== 'private') return
    if (messages.some((m) => m.shared_from_id === msg.id)) return
    void runAction('share', { message_id: msg.id })
  }

  /** Text selected inside a message → floating «❝ Цитировать» button. */
  function handleTextSelect(e: ReactMouseEvent<HTMLDivElement>, scope: 'feed' | 'private') {
    const sel = window.getSelection()
    const text = sel ? sel.toString().replace(/\s+/g, ' ').trim() : ''
    if (!sel || !text || sel.rangeCount === 0) {
      setSelPopup(null)
      return
    }
    const node = sel.anchorNode
    const host = (node instanceof Element ? node : node?.parentElement)?.closest('[data-msg-id]')
    if (!host || !e.currentTarget.contains(host)) {
      setSelPopup(null)
      return
    }
    const msg = messages.find((m) => m.id === host.getAttribute('data-msg-id'))
    if (!msg || msg.role === 'event') {
      setSelPopup(null)
      return
    }
    const rect = sel.getRangeAt(0).getBoundingClientRect()
    setSelPopup({
      x: rect.left + rect.width / 2,
      y: rect.top,
      text: text.length > MAX_QUOTE_CHARS ? `${text.slice(0, MAX_QUOTE_CHARS)}…` : text,
      author: msg.role === 'user' ? 'Я' : msg.persona_name,
      msgId: msg.id,
      seatId: msg.role === 'seat' ? msg.seat_id : undefined,
      scope,
    })
  }

  /** «❝ Цитировать» in the feed: quoting a seat addresses the composer to that seat. */
  function quoteSelectionToComposer() {
    if (!selPopup) return
    const quote: ChatQuote = { text: selPopup.text, author: selPopup.author }
    if (selPopup.seatId && seats.some((s) => s.seat_id === selPopup.seatId)) {
      startReply(selPopup.seatId, selPopup.msgId, quote)
    } else {
      setComposerQuote(quote)
      setSelPopup(null)
      setTimeout(() => composerInputRef.current?.focus(), 30)
    }
    window.getSelection()?.removeAllRanges()
  }

  /** Voice button of a message (feed card or private chat bubble). */
  function renderVoiceButton(msg: CouncilMessage) {
    const isPlaying = playingMsgId === msg.id
    const ttsState = ttsStates[msg.id]
    const isLoadingVoice = ttsState === 'generating'
    const audioUrl = audioUrls[msg.id]
    return (
      <button
        type="button"
        className="btn"
        style={{ padding: '5px 10px', fontSize: '12px' }}
        onClick={() => {
          if (isPlaying) {
            audioElsRef.current.get(msg.id)?.pause()
          } else {
            void playMessageAudio(msg).catch(reportTtsError)
          }
        }}
        disabled={isLoadingVoice}
      >
        {isLoadingVoice
          ? ttsRetries[msg.id]
            ? `🔁 Голос: повтор ${ttsRetries[msg.id]}/${MAX_RETRIES}`
            : '⏳ Генерирую голос...'
          : ttsState === 'queued'
            ? '🕓 В очереди на голос'
            : isPlaying
              ? '⏸ Пауза'
              : audioUrl
                ? '▶️ Слушать'
                : '🔊 Озвучить'}
      </button>
    )
  }

  /** Embedded player of a voiced message. */
  function renderAudio(msg: CouncilMessage) {
    const audioUrl = audioUrls[msg.id]
    if (!audioUrl) return null
    return (
      <audio
        className="msg-audio"
        controls
        preload="metadata"
        src={audioUrl}
        ref={(el) => {
          if (el) {
            audioElsRef.current.set(msg.id, el)
            // Set the speed before anything can react to a rate change
            el.playbackRate = playbackRateRef.current
            el.defaultPlaybackRate = playbackRateRef.current
            el.volume = volumeRef.current.volume
            el.muted = volumeRef.current.muted
          } else {
            audioElsRef.current.delete(msg.id)
          }
        }}
        onPlay={() => handleAudioElementPlay(msg)}
        onPause={() => handleAudioElementStop(msg)}
        onEnded={() => handleAudioElementStop(msg, true)}
        onSeeked={(e) => handleAudioSeeked(msg.id, e.currentTarget)}
        onTimeUpdate={(e) => handleAudioTimeUpdate(msg.id, e.currentTarget)}
        onVolumeChange={(e) => {
          // Volume lives only in the left player: anything else changing it is undone
          const el = e.currentTarget
          if (el.volume !== volumeRef.current.volume || el.muted !== volumeRef.current.muted) {
            applyPlayerSettings(el)
          }
        }}
        onLoadedMetadata={(e) => {
          const el = e.currentTarget
          applyPlayerSettings(el)
          if (Number.isFinite(el.duration) && el.duration > 0) {
            const dur = el.duration
            setClipDurations((prev) => (prev[msg.id] === dur ? prev : { ...prev, [msg.id]: dur }))
          }
          // After a reload the remembered clip opens at the remembered second
          const seek = pendingSeekRef.current
          if (seek && seek.msgId === msg.id && el.paused) {
            pendingSeekRef.current = null
            void seekAudio(el, seek.time)
          }
          handleAudioTimeUpdate(msg.id, el)
        }}
        onRateChange={(e) => {
          // Speed changed by hand in the native player menu of the playing clip:
          // make it global. Rate events of freshly mounted / loading players
          // are ignored, otherwise they would reset the chosen speed to 1×.
          const el = e.currentTarget
          const rate = el.playbackRate
          if (el.paused || el.readyState < 1) {
            if (rate !== playbackRateRef.current) el.playbackRate = playbackRateRef.current
            return
          }
          if (PLAYBACK_RATES.includes(rate) && rate !== playbackRateRef.current) {
            setPlaybackRate(rate)
          }
        }}
      />
    )
  }

  function renderMarkdownBody(msg: CouncilMessage) {
    return (
      <div className="msg-body">
        <ReactMarkdown remarkPlugins={[remarkGfm]} components={markdownComponents}>
          {msg.content}
        </ReactMarkdown>
      </div>
    )
  }

  function renderReasoning(msg: CouncilMessage) {
    const trace = msg.reasoning?.trim()
    if (!trace) return null
    const metaParts: string[] = []
    if (msg.reasoning_effort) metaParts.push(`уровень ${msg.reasoning_effort}`)
    if (msg.reasoning_tokens && msg.reasoning_tokens > 0) metaParts.push(`${formatTokens(msg.reasoning_tokens)} ток.`)
    return (
      <details className="msg-reasoning">
        <summary className="msg-reasoning-summary">
          <span>🧠 Рассуждения модели</span>
          {metaParts.length > 0 && <span className="msg-reasoning-meta">{metaParts.join(' · ')}</span>}
        </summary>
        <div className="msg-reasoning-body">{trace}</div>
      </details>
    )
  }

  function renderQuote(msg: CouncilMessage) {
    if (!msg.quote) return null
    return (
      <blockquote className="msg-quote">
        ❝{msg.quote}❞
        {msg.quote_author && <span className="msg-quote-author"> — {msg.quote_author}</span>}
      </blockquote>
    )
  }

  /**
   * "Подвести итог": every seat receives the FULL conversation in parallel on the server and
   * writes a personal summary. With voice mode "all" or "conclusions" the server voices them and
   * the page plays each one as soon as its clip is ready.
   */
  function handleSeatSummaries() {
    if (running || busy || messages.length === 0) return
    void runAction('summaries')
  }

  /** «⚡ Итог стола»: the Oracle's synthesis of the whole discussion (on the server). */
  function handleSynthesize() {
    if (running || busy || messages.length === 0) return
    void runAction('synthesis')
  }

  /**
   * «Озвучить весь стол»: every voiced message from the very first, one after another, at the
   * chosen speed. All clips are queued upfront and generated one at a time in order, so the next
   * one is usually ready before the current one ends. A clip that fails after 3 retries is
   * skipped; the playlist never stops on an error. Pressing the button again stops it.
   */
  async function handlePlayAllPodcast(resume?: { msgId: string; time: number }) {
    if (playlistRef.current) {
      stopAudio()
      return
    }

    // The whole table = public speeches only; private chats are listened to in their panel
    const voiceableNow = () => messagesRef.current.filter((m) => isVoiceable(m) && isPublic(m))
    const playlist = voiceableNow()
    if (playlist.length === 0) {
      setError('Пока нечего озвучивать.')
      return
    }

    // A live auto-voiceover in progress is taken over by the playlist (no double playback)
    const wasRunning = running
    stopAudio()
    setError('')
    // A reload resumes from the remembered speaker and second; the button starts from the first
    const resumeIndex = resume ? playlist.findIndex((m) => m.id === resume.msgId) : -1
    const startIndex = Math.max(0, resumeIndex)
    let startAt = resumeIndex >= 0 && resume ? resume.time : 0
    const epoch = voiceEpochRef.current
    const pl: VoicePlaylist = { list: playlist, epoch, index: startIndex }
    playlistRef.current = pl
    playlist.slice(startIndex).forEach((m) => prefetchMessageAudio(m))

    const active = () => playlistRef.current === pl && voiceEpochRef.current === epoch
    const failed: string[] = []
    // While the table is still talking, new speeches join the end of the playlist and are
    // generated right away.
    const refreshList = () => {
      const known = new Set(pl.list.map((m) => m.id))
      const fresh = voiceableNow().filter((m) => !known.has(m.id))
      if (fresh.length > 0) {
        pl.list = [...pl.list, ...fresh]
        fresh.forEach((m) => prefetchMessageAudio(m))
      }
    }

    for (;;) {
      if (!active()) break
      refreshList()
      if (pl.index >= pl.list.length) {
        // Caught up with the table: wait for the next speech while the discussion goes on
        if (!(runningRef.current || wasRunning) || (resume && !autoContinueRef.current)) break
        setPlaylistInfo({ index: pl.list.length - 1, total: pl.list.length, id: pl.list[pl.list.length - 1].id })
        await new Promise<void>((resolve) => {
          const timer = setTimeout(resolve, 1500)
          pl.notify = () => {
            clearTimeout(timer)
            resolve()
          }
        })
        pl.notify = undefined
        if (!runningRef.current) {
          refreshList()
          if (pl.index >= pl.list.length) break
        }
        continue
      }
      const i = pl.index
      const msg = pl.list[i]
      const from = i === startIndex ? startAt : 0
      startAt = 0
      setPlaylistInfo({ index: i, total: pl.list.length, id: msg.id })
      setNowPlayingId(msg.id)
      rememberPos({ msgId: msg.id, time: from, playlist: true })
      // Scrolling to the speaker + highlighting is done by the follow-the-speaker effect

      // ⏮ / ⏭ resolve `skipped` and move pl.index; a skipped clip must not start later
      const skipped = new Promise<void>((resolve) => {
        pl.wake = resolve
      })
      try {
        await Promise.race([
          playMessageAudio(msg, epoch, () => active() && pl.index === i, from),
          skipped,
        ])
      } catch (err) {
        if (!(err instanceof TtsCancelledError)) {
          failed.push(msg.persona_name)
          setError(
            `Не удалось озвучить: ${failed.join(', ')} (после 3 повторов) — пропущено, слушаем дальше`
          )
        }
      }
      pl.wake = undefined
      if (!active()) break
      if (pl.index === i) {
        // «🔁 Продолжать» switched off while continuing from a place: finish this speech and stop.
        // The explicit «Озвучить весь стол» button always plays the whole table.
        if (resume && !autoContinueRef.current) break
        pl.index = i + 1
      }
    }

    if (playlistRef.current === pl) {
      // The whole table was heard: the last speech stays in the player, ▶ waits for newer ones
      if (pl.index >= pl.list.length) {
        const last = pl.list[pl.list.length - 1]
        rememberPos({ msgId: last.id, time: 0, playlist: true, finished: true })
      }
      playlistRef.current = null
      setPlaylistInfo(null)
    }
  }

  async function handleShareDigest() {
    if (messages.length === 0) return

    const lines: string[] = [
      `🔮 ORACUL — Совет Личностей`,
      `❓ Вопрос: ${activeQuestion}`,
      `👥 За столом: ${seats.map((s) => `${s.persona.name} (${s.model})`).join(', ')}`,
      '',
    ]

    for (const m of messages) {
      // Private one-on-one chats never leave the author's screen
      if (m.role === 'event' || !isPublic(m)) continue
      const tag =
        m.phase === 'initial'
          ? 'Первичное мнение'
          : m.phase === 'synthesis'
            ? 'ИТОГ'
            : m.role === 'user'
              ? m.addressed_name
                ? `Вопрос → ${m.addressed_name}`
                : 'Вброс в стол'
              : m.phase === 'reply'
                ? m.reply_to_name
                  ? `Ответ → ${m.reply_to_name}`
                  : 'Ответ автору'
                : m.phase === 'discussion'
                  ? m.cycle
                    ? `Реплика (Раунд ${m.round}, круг ${m.cycle})`
                    : `Реплика (Раунд ${m.round})`
                  : m.phase === 'summary'
                    ? 'Личный итог'
                    : `Вердикт (Раунд ${m.round})`
      const quote = m.quote ? `❝${m.quote}❞${m.quote_author ? ` — ${m.quote_author}` : ''}\n` : ''
      lines.push(`▪ ${m.persona_name} [${tag}]:\n${quote}${m.content}\n`)
    }

    const fullText = lines.join('\n')

    if (navigator.share) {
      try {
        await navigator.share({
          title: `Oracul: ${activeQuestion.slice(0, 60)}`,
          text: fullText,
        })
        return
      } catch {
        // Fallback to clipboard
      }
    }

    await navigator.clipboard.writeText(fullText)
    setCopiedNotice('Стенограмма скопирована для отправки в Telegram!')
    setTimeout(() => setCopiedNotice(''), 3000)
  }

  /** «💰 Расходы»: balance + spending today / month / all time (loaded on every open). */
  function toggleBilling() {
    if (!billingOpen) {
      void getBillingSummary()
        .then((s) => {
          setBilling(s)
          setAccount((prev) => ({ ...(prev ?? {}), balance_usd: s.balance_usd, is_admin: s.is_admin }))
        })
        .catch(handleApiError)
    }
    setBillingOpen((v) => !v)
  }

  function toggleHistory() {
    if (!historyOpen) {
      void listRooms()
        .then((res) => setRooms(res.rooms))
        .catch(handleApiError)
      setLegacyCount(countLegacySessions())
    }
    setHistoryOpen((v) => !v)
  }

  function openSession(item: RoomListItem) {
    if (item.uid === roomUidRef.current) {
      setHistoryOpen(false)
      return
    }
    void showRoom(item.uid)
  }

  async function deleteSession(uid: string) {
    if (!window.confirm('Удалить это обсуждение с сервера? Тема в Telegram останется.')) return
    try {
      await deleteRoom(uid)
      setRooms((prev) => prev.filter((r) => r.uid !== uid))
      storePlaybackPos(uid, null)
      if (uid === roomUidRef.current) startNewSession()
    } catch (err) {
      handleApiError(err)
    }
  }

  /** Clears the screen for a new question; open councils keep running on the server. */
  function startNewSession() {
    switchPlaybackSession(null)
    resetRoomView()
    setError('')
    setPhaseLabel('Ожидание вопроса')
    // The header showed the old council's settings: a new one starts from the user's defaults
    void listRooms()
      .then((res) => {
        setRooms(res.rooms)
        if (roomUidRef.current === null) applySettings(res.settings)
      })
      .catch(handleApiError)
  }

  /**
   * «⬆️ Перенести на сервер»: discussions of the old browser-only version (localStorage) are moved
   * to the server once, together with the remembered listening places.
   */
  async function importLegacySessions() {
    const sessions = loadSessions()
    if (sessions.length === 0 || importing) return
    setImporting(true)
    setError('')
    try {
      let imported = 0
      for (let i = 0; i < sessions.length; i += 5) {
        const res = await importSessions(sessions.slice(i, i + 5))
        imported += res.imported
      }
      for (const s of sessions) {
        const pos = loadPlaybackPos(s.id)
        if (pos) storePlaybackPos(`imp_${s.id.replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 50)}`, pos)
      }
      try {
        localStorage.setItem(IMPORT_DONE_KEY, String(nowMs()))
      } catch {
        // Ignore
      }
      setLegacyCount(0)
      const list = await listRooms()
      setRooms(list.rooms)
      setCopiedNotice(`Перенесено на сервер: ${imported} обсуждений`)
      setTimeout(() => setCopiedNotice(''), 4000)
    } catch (err) {
      handleApiError(err)
    } finally {
      setImporting(false)
    }
  }

  const helperModelForPersonas = seats[0]?.model || models[0]?.id || ''
  // Shown while the clip plays, and already while it is queued / generating (speed can be set upfront)
  const nowPlayingMsg =
    nowPlayingId &&
    (audioUrls[nowPlayingId] ||
      ttsStates[nowPlayingId] ||
      playlistInfo?.id === nowPlayingId ||
      savedPos?.msgId === nowPlayingId)
      ? (messages.find((m) => m.id === nowPlayingId) ?? null)
      : null
  // The shared table shows only public messages; private threads live in the side panel
  const feedMessages = messages.filter(isPublic)
  const lastFeedMsg = [...feedMessages].reverse().find((m) => m.role !== 'event') ?? null
  const privateCount = messages.length - feedMessages.length
  const replyTargetSeat = replyTarget ? (seats.find((s) => s.seat_id === replyTarget.seatId) ?? null) : null
  const publicPending = pendingReplies.filter((p) => !p.isPrivate)
  // The player block always stays: while idle it shows where ▶ continues from
  // (the remembered place, the next new speech, or the last thing said at the table)
  const resumeTarget = computeResumeTarget(savedPos, messages)
  const resumeTargetMsg = resumeTarget ? (messages.find((m) => m.id === resumeTarget.msgId) ?? null) : null
  const privatePausedClip =
    !!nowPlayingMsg && !isPublic(nowPlayingMsg) && !!audioUrls[nowPlayingMsg.id] && !playingMsgId
  const playerIdle =
    !playlistInfo && !playingMsgId && !(nowPlayingId && ttsStates[nowPlayingId]) && !privatePausedClip
  const atSavedPlace = playerIdle && !!resumeTargetMsg
  const playerMsg = atSavedPlace ? resumeTargetMsg : nowPlayingMsg
  const playerTime =
    atSavedPlace && resumeTarget
      ? {
          cur: resumeTarget.time,
          dur:
            clipDurations[resumeTarget.msgId] ??
            (resumeTarget.msgId === nowPlayingId ? nowPlayingTime.dur : 0),
        }
      : nowPlayingTime
  const resumeLabel = !resumeTarget
    ? ''
    : resumeTarget.kind === 'saved'
      ? resumeTarget.time > 0
        ? '⏯ Остановились здесь'
        : '⏯ Дальше по очереди'
      : resumeTarget.kind === 'next'
        ? '⏭ Дальше — новая реплика'
        : resumeTarget.kind === 'replay'
          ? '✅ Всё прослушано · ▶ повторить последнюю'
          : '🆕 Последнее сказанное'
  // Header shortcut «⏯ Продолжить» for a real unfinished place
  const resumeMsg =
    atSavedPlace && resumeTarget && (resumeTarget.kind === 'saved' || resumeTarget.kind === 'next')
      ? resumeTargetMsg
      : null
  const nowPlayingState: 'playing' | 'paused' | 'queued' | 'generating' = !nowPlayingMsg
    ? 'paused'
    : playingMsgId === nowPlayingMsg.id
      ? 'playing'
      : audioUrls[nowPlayingMsg.id]
        ? 'paused'
        : ttsStates[nowPlayingMsg.id] === 'generating'
          ? 'generating'
          : 'queued'
  const ttsBusy = Object.keys(ttsStates).length > 0

  if (authProblem) {
    if (authProblem.local) return <Login />
    const insideTelegram = !!telegramWebApp()?.initData
    return (
      <div className="oracul-shell">
        <div className="panel empty-hint auth-screen">
          <div className="auth-title">🔮 Оракул · Совет личностей</div>
          {authProblem.kind === 'forbidden' ? (
            <p>
              Доступ к Оракулу пока закрыт для этого аккаунта Telegram.
              <br />
              <span className="auth-detail">{authProblem.message}</span>
            </p>
          ) : (
            <>
              <p>
                Вход — через Telegram. Откройте Оракул кнопкой «🔮 Оракул» в боте @{authProblem.bot}
                {insideTelegram ? '' : ' или отправьте боту команду /login — он пришлёт ссылку для входа в браузере'}.
              </p>
              <span className="auth-detail">{authProblem.message}</span>
            </>
          )}
          <div className="auth-actions">
            <button type="button" className="btn btn-primary" onClick={() => openTelegramLink(`https://t.me/${authProblem.bot}`)}>
              Открыть @{authProblem.bot}
            </button>
            <button type="button" className="btn" onClick={() => window.location.reload()}>
              🔄 Повторить
            </button>
          </div>
        </div>
      </div>
    )
  }

  if (loadingInit) {
    return (
      <div className="oracul-shell">
        <div className="panel empty-hint">Загрузка моделей и гостей стола...</div>
      </div>
    )
  }

  return (
    <div className="oracul-shell">
      <OpenInBrowser placement="top" />
      {/* Top Bar */}
      <header className="oracul-header">
        <div className="brand">
          <div className="brand-orb">OR</div>
          <div>
            <div className="brand-title">ORACUL</div>
            <div className="brand-sub">
              Круглый стол личностей · Этап 1 (мнение) → Этап 2 (живая дискуссия)
            </div>
          </div>
        </div>

        <div className="header-controls">
          {capabilities.search && (
          <button
            type="button"
            className={`toggle-pill ${webSearchEnabled ? 'active' : ''}`}
            onClick={() => changeSettings({ web_search: !webSearchEnabled })}
            title="Каждая модель может свободно искать факты в интернете"
          >
            🌐 Интернет: {webSearchEnabled ? 'ВКЛ' : 'ВЫКЛ'}
          </button>

          )}
          {capabilities.voice && (
          <div className="voice-mode-group" title="Что озвучивать голосом (на сайте и голосовыми в Telegram)">
            <span className="voice-mode-label">🎧 Озвучка:</span>
            {(['off', 'all', 'conclusions'] as VoiceMode[]).map((mode) => (
              <button
                key={mode}
                type="button"
                className={`toggle-pill ${voiceMode === mode ? 'active' : ''}`}
                onClick={() => changeSettings({ voice_mode: mode })}
                title={
                  mode === 'all'
                    ? 'Озвучивать каждое выступление (режим в дороге) — голосовые приходят и в Telegram'
                    : mode === 'conclusions'
                      ? 'Озвучивать только итоги участников и итог Оракула'
                      : 'Не озвучивать автоматически'
                }
              >
                {VOICE_MODE_LABELS[mode]}
              </button>
            ))}
          </div>

          )}
          {!account?.local && (
          <button
            type="button"
            className={`toggle-pill ${telegramOn ? 'active' : ''}`}
            onClick={() => changeSettings({ telegram: !telegramOn })}
            title="Каждый совет получает свою тему в боте: все речи текстом и голосом, можно отвечать прямо там"
          >
            ✈️ Telegram: {telegramOn ? 'ВКЛ' : 'ВЫКЛ'}
          </button>
          )}

          <button
            type="button"
            className={`toggle-pill ${historyOpen ? 'active' : ''}`}
            onClick={toggleHistory}
            title="Все обсуждения хранятся на сервере"
          >
            📚 История{rooms.length > 0 ? ` (${rooms.length})` : ''}
          </button>

          {account && (
            <button
              type="button"
              className={`toggle-pill balance-pill ${billingOpen ? 'active' : ''} ${account.balance_usd <= 0 && !account.is_admin ? 'empty' : ''}`}
              onClick={toggleBilling}
              title={
                account.is_admin
                  ? 'Баланс (админ: расходы считаются, но стол не останавливается). Нажми — расходы по дням и моделям'
                  : 'Баланс: с него списывается каждая речь, озвучка, распознавание голоса и поиск. Нажми — расходы'
              }
            >
              💳 {formatUsd(account.balance_usd)}
            </button>
          )}

          {account && (
            <button
              type="button"
              className={`toggle-pill keys-pill ${keysOpen ? 'active' : ''} ${models.length ? '' : 'empty'}`}
              onClick={() => setKeysOpen((v) => !v)}
              title="Ваши ключи к моделям, озвучке, распознаванию и поиску."
            >
              ⚙️ Провайдеры{models.length ? '' : ' — добавьте'}
            </button>
          )}

          {roomUid && costTotal && costTotal.usd > 0 && (
            <span className="cost-pill" title={costTitle(costTotal)}>
              💰 Этот совет: {formatUsd(costTotal.usd)}
            </span>
          )}

          {topicUrl && (
            <button
              type="button"
              className="btn"
              onClick={() => openTelegramLink(topicUrl)}
              title="Это обсуждение в Telegram: текст + голосовые, можно отвечать голосом"
            >
              ✈️ Тема в Telegram
            </button>
          )}

          {roomUid && (
            <button
              type="button"
              className="btn"
              onClick={startNewSession}
              title="Собрать новый стол. Этот совет останется в истории (и продолжит работать на сервере, если ещё идёт)"
            >
              🆕 Новый вопрос
            </button>
          )}

          {messages.length > 0 && (
            <>
              {resumeMsg && resumeTarget && !running && (
                <button
                  type="button"
                  className="btn btn-emerald"
                  onClick={resumeSavedPosition}
                  title="Слушать с этого места и дальше по всему столу"
                >
                  ⏯ Продолжить: {resumeMsg.persona_name} · {formatClock(resumeTarget.time)}
                </button>
              )}
              <button
                type="button"
                className={`btn ${playlistInfo ? 'btn-danger' : ''}`}
                onClick={() => void handlePlayAllPodcast()}
                title="Все реплики по очереди с первой, на выбранной скорости"
              >
                {playlistInfo
                  ? `⏹ Остановить озвучку (${playlistInfo.index + 1}/${playlistInfo.total})`
                  : '▶️ Озвучить весь стол'}
              </button>
              <button
                type="button"
                className={`btn ${privateOpen ? 'btn-primary' : ''}`}
                onClick={() => {
                  if (!privateOpen) {
                    // Open on the seat with the most recent private message, else the current / first one
                    const lastPrivate = [...messages].reverse().find((m) => m.visibility === 'private')
                    const target = lastPrivate?.thread_seat_id || privateSeatId || seats[0]?.seat_id
                    if (target) selectPrivateSeat(target)
                  }
                  setPrivateOpen((v) => !v)
                }}
                title="Личные беседы один на один с каждым участником — остальные их не слышат"
              >
                🔒 Личные чаты{privateCount > 0 ? ` (${privateCount})` : ''}
              </button>
              <button type="button" className="btn btn-emerald" onClick={() => void handleShareDigest()}>
                📤 В Telegram / Копировать
              </button>
            </>
          )}

          {running && (
            <button
              type="button"
              className="btn btn-danger"
              onClick={() => {
                stopAudio()
                void runAction('stop')
              }}
              disabled={busy}
              title="Остановить стол на сервере (сказанное останется и дойдёт до Telegram)"
            >
              ⏹ Стоп
            </button>
          )}
          {!running && (playingMsgId || ttsBusy) && !playlistInfo && (
            <button type="button" className="btn btn-danger" onClick={stopAudio}>
              ⏹ Тишина
            </button>
          )}
        </div>
      </header>

      {connectionNote && <div className="connection-note">📡 {connectionNote}</div>}

      {copiedNotice && (
        <div
          style={{
            background: 'rgba(16, 185, 129, 0.18)',
            border: '1px solid rgba(16, 185, 129, 0.5)',
            color: '#a7f3d0',
            padding: '8px 14px',
            borderRadius: '10px',
            fontSize: '13px',
          }}
        >
          {copiedNotice}
        </div>
      )}

      {error && (
        <div className="error-banner" onClick={() => setError('')} title="Нажми, чтобы скрыть">
          <span>{error}</span>
          <span className="error-close">✕</span>
        </div>
      )}

      {/* All councils of this account (stored on the server) */}
      {historyOpen && (
        <section className="panel history-panel">
          <div className="queue-title">
            <span>История обсуждений</span>
            <span style={{ fontWeight: 600, textTransform: 'none', letterSpacing: 0, color: 'var(--text-muted)' }}>
              {rooms.length} на сервере
            </span>
          </div>
          {legacyCount > 0 && (
            <div className="legacy-import">
              <span>
                В этом браузере остались {legacyCount} обсуждений из старой версии (они хранились только здесь).
              </span>
              <button type="button" className="btn btn-emerald" onClick={() => void importLegacySessions()} disabled={importing}>
                {importing ? '⏳ Переношу…' : '⬆️ Перенести на сервер'}
              </button>
            </div>
          )}
          {rooms.length === 0 ? (
            <div className="queue-empty">Пока нет обсуждений.</div>
          ) : (
            <div className="history-list">
              {rooms.map((r) => (
                <div
                  key={r.uid}
                  className={`history-item ${r.uid === roomUid ? 'active' : ''}`}
                  onClick={() => openSession(r)}
                  title="Открыть обсуждение"
                >
                  <div className="history-q">
                    {r.status === 'running' && <span className="history-live">● идёт </span>}
                    {r.question}
                  </div>
                  <div className="history-meta">
                    {formatSessionDate(r.updated_at)} · {r.seat_names.join(', ')} · {r.speeches} реплик
                    {r.has_topic ? ' · ✈️' : ''}
                  </div>
                  <button
                    type="button"
                    className="history-del"
                    onClick={(e) => {
                      e.stopPropagation()
                      void deleteSession(r.uid)
                    }}
                    title="Удалить с сервера"
                  >
                    ✕
                  </button>
                </div>
              ))}
            </div>
          )}
        </section>
      )}

      {ownKeysNeeded && !hasOwnLlmKey && !keysOpen && (
        <div className="keys-banner keys-banner-warn">
          🔑 Чтобы запустить совет, добавьте свой ключ к моделям (OpenRouter, OpenAI, Anthropic, Gemini…). Он хранится
          только в этом браузере.{' '}
          <button type="button" className="btn btn-primary" onClick={() => setKeysOpen(true)}>
            Добавить ключи
          </button>
        </div>
      )}
      {account && keysOpen && (
        <ProvidersPanel browser={ownKeysNeeded} key={keysVersion} onSaved={onKeysChanged} onClose={() => setKeysOpen(false)} />
      )}

      {/* «💰 Расходы»: balance + what the table spent (models, voice, recognition, search) */}
      {billingOpen && (
        <section className="panel billing-panel">
          <div className="queue-title">
            <span>💰 Расходы</span>
            <span style={{ fontWeight: 600, textTransform: 'none', letterSpacing: 0, color: 'var(--text-muted)' }}>
              💳 Баланс: {formatUsd(account?.balance_usd ?? billing?.balance_usd ?? 0)}
              {(account?.is_admin ?? billing?.is_admin) ? ' · админ: стол не останавливается' : ''}
            </span>
          </div>
          {!billing ? (
            <div className="queue-empty">⏳ Загружаю…</div>
          ) : (
            <>
              <div className="billing-periods">
                {(
                  [
                    ['today', 'Сегодня'],
                    ['month', 'Этот месяц'],
                    ['all', 'Всё время'],
                  ] as const
                ).map(([key, label]) => (
                  <div key={key} className="billing-period">
                    <div className="billing-period-label">{label}</div>
                    <div className="billing-period-usd">{formatUsd(billing[key].usd)}</div>
                    <div className="billing-period-kinds">
                      {Object.entries(billing[key].by_kind).map(([kind, usd]) => (
                        <span key={kind}>
                          {BILLING_KIND_LABELS[kind] ?? kind}: {formatUsd(usd)}
                        </span>
                      ))}
                    </div>
                  </div>
                ))}
              </div>
              {billing.month.by_model.length > 0 && (
                <div className="billing-table">
                  <div className="billing-subtitle">За месяц по моделям и услугам</div>
                  {billing.month.by_model.map((row) => (
                    <div key={`${row.kind}|${row.name}`} className="billing-row">
                      <span className="billing-row-name">
                        {BILLING_KIND_LABELS[row.kind] ?? row.kind} · {row.name}
                      </span>
                      <span className="billing-row-units">
                        {row.kind === 'llm'
                          ? `вход ${formatTokens(row.tokens_in)} · выход ${formatTokens(row.tokens_out)} ток.`
                          : row.kind === 'tts'
                            ? `${formatTokens(row.units)} симв.`
                            : row.kind === 'stt'
                              ? `${Math.round(row.units)} с`
                              : `${Math.round(row.units)} запр.`}
                      </span>
                      <span className="billing-row-usd">{formatUsd(row.usd)}</span>
                    </div>
                  ))}
                </div>
              )}
              {billing.rooms.length > 0 && (
                <div className="billing-table">
                  <div className="billing-subtitle">Советы этого месяца</div>
                  {billing.rooms.map((r) => (
                    <div
                      key={r.uid}
                      className="billing-row clickable"
                      onClick={() => {
                        setBillingOpen(false)
                        if (r.uid !== roomUidRef.current) void showRoom(r.uid)
                      }}
                      title="Открыть обсуждение"
                    >
                      <span className="billing-row-name">{r.question}</span>
                      <span className="billing-row-usd">{formatUsd(r.usd)}</span>
                    </div>
                  ))}
                </div>
              )}
              <div className="billing-note">
                Цены моделей — по прайсу OpenRouter, озвучка ElevenLabs, распознавание голоса и поиск — по тарифам
                сервисов. Пополнение пока вручную у администратора.
              </div>
            </>
          )}
        </section>
      )}

      {/* Main Split Hybrid Layout */}
      <div className="oracul-grid">
        {/* LEFT: Schematic Table + Seats & Models (sticky: always visible while the feed scrolls) */}
        <section className="panel table-panel">
          <SphereBar
            key={seatsLocked ? 'locked' : 'open'}
            spheres={spheres}
            activeSphere={activeSphere}
            collapsible={seatsLocked}
            disabled={seatsLocked || presets.length === 0}
            onSphere={chooseSphere}
            onShuffle={shuffleCouncil}
          />
          <div className="seat-count-bar">
            <div style={{ fontSize: '13px', fontWeight: 700 }}>
              За столом ({seats.length} чел.)
            </div>
            <div className="seat-count-pills">
              {[2, 3, 4, 5, 6, 7, 8].map((cnt) => (
                <button
                  key={cnt}
                  type="button"
                  className={`count-btn ${seats.length === cnt ? 'active' : ''}`}
                  onClick={() => {
                    setShuffleStreak(0)
                    changeSeatCount(cnt)
                  }}
                  disabled={seatsLocked}
                >
                  {cnt}
                </button>
              ))}
            </div>
          </div>

          {/* Schematic Circle Stage */}
          <RoundTable
            seats={seats}
            seatStatuses={seatStatuses}
            phaseTitle={phaseLabel}
            centerPrompt={activeQuestion || question}
            onSelectSeat={(idx) => {
              if (!seatsLocked) setPickerSeatIndex(idx)
            }}
          />

          {/* Now playing: who is speaking, progress, speed (always visible in the sticky panel) */}
          {playerMsg && (
            <div
              className={`now-playing ${!atSavedPlace && nowPlayingState === 'playing' ? 'live' : ''}`}
              style={{ '--msg-color': playerMsg.color } as CSSProperties}
            >
              <div className="np-head">
                <div className="msg-badge" style={{ '--msg-color': playerMsg.color } as CSSProperties}>
                  {playerMsg.initials}
                </div>
                <div className="np-who">
                  <div className="np-label">
                    {atSavedPlace
                      ? resumeLabel
                      : nowPlayingState === 'playing'
                      ? '🔊 Сейчас говорит'
                      : nowPlayingState === 'generating'
                        ? ttsRetries[playerMsg.id]
                          ? `🔁 Готовлю голос · повтор ${ttsRetries[playerMsg.id]}/${MAX_RETRIES}`
                          : '⏳ Готовлю голос…'
                        : nowPlayingState === 'queued'
                          ? '🕓 Следующий в очереди'
                          : '⏸ На паузе'}
                    {playlistInfo ? ` · ${playlistInfo.index + 1} из ${playlistInfo.total}` : ''}
                  </div>
                  <div className="np-name">{playerMsg.persona_name}</div>
                  <div className="np-kind">{messageKindLabel(playerMsg)}</div>
                </div>
                <button
                  type="button"
                  className={`toggle-pill np-continue ${autoContinue ? 'active' : ''}`}
                  onClick={() => setAutoContinue((v) => !v)}
                  title={
                    autoContinue
                      ? 'После реплики сразу играет следующий по очереди. Нажми, чтобы слушать по одной'
                      : 'Играет только выбранная реплика. Нажми, чтобы после неё шёл следующий по очереди'
                  }
                >
                  🔁 Продолжать: {autoContinue ? 'ВКЛ' : 'ВЫКЛ'}
                </button>
              </div>

              <div className="np-controls">
                <button type="button" className="np-btn" onClick={() => skipNowPlaying(-1)} title="Предыдущий">
                  ⏮
                </button>
                <button
                  type="button"
                  className="np-btn np-main"
                  onClick={toggleNowPlaying}
                  title={
                    atSavedPlace
                      ? autoContinue
                        ? 'Слушать отсюда и дальше по очереди'
                        : 'Слушать эту реплику'
                      : 'Пауза / играть'
                  }
                  disabled={!atSavedPlace && !audioUrls[playerMsg.id]}
                >
                  {atSavedPlace || nowPlayingState === 'paused'
                    ? '▶️'
                    : nowPlayingState === 'playing'
                      ? '⏸'
                      : '⏳'}
                </button>
                <button type="button" className="np-btn" onClick={() => skipNowPlaying(1)} title="Следующий">
                  ⏭
                </button>
                <div
                  className="np-progress"
                  onClick={(e) => {
                    const rect = e.currentTarget.getBoundingClientRect()
                    seekNowPlaying((e.clientX - rect.left) / rect.width, atSavedPlace ? playerMsg.id : undefined)
                  }}
                  title="Перемотать"
                >
                  <div
                    className="np-progress-fill"
                    style={{
                      width: `${
                        playerTime.dur > 0 ? Math.min(100, (playerTime.cur / playerTime.dur) * 100) : 0
                      }%`,
                    }}
                  />
                </div>
                <span className="np-time">
                  {formatClock(playerTime.cur)} / {formatClock(playerTime.dur)}
                </span>
              </div>

              <div className="np-speed">
                {PLAYBACK_RATES.map((rate) => (
                  <button
                    key={rate}
                    type="button"
                    className={`count-btn ${playbackRate === rate ? 'active' : ''}`}
                    onClick={() => setPlaybackRate(rate)}
                    title="Скорость"
                  >
                    {rate}×
                  </button>
                ))}
              </div>

              <div className="np-volume">
                <button
                  type="button"
                  className={`np-btn np-mute ${volumeSetting.muted ? 'off' : ''}`}
                  onClick={() =>
                    setVolumeSetting((v) =>
                      v.muted || v.volume === 0
                        ? { volume: v.volume === 0 ? 1 : v.volume, muted: false }
                        : { ...v, muted: true }
                    )
                  }
                  title={volumeSetting.muted ? 'Включить звук' : 'Выключить звук'}
                >
                  {volumeSetting.muted || volumeSetting.volume === 0
                    ? '🔇'
                    : volumeSetting.volume < 0.5
                      ? '🔉'
                      : '🔊'}
                </button>
                <input
                  type="range"
                  className="np-volume-slider"
                  min={0}
                  max={1}
                  step={0.05}
                  value={volumeSetting.muted ? 0 : volumeSetting.volume}
                  onChange={(e) => {
                    const volume = Number(e.target.value)
                    setVolumeSetting({ volume, muted: volume === 0 })
                  }}
                  title="Громкость"
                  aria-label="Громкость"
                />
              </div>
            </div>
          )}

          {/* Round / limit of the open council (the server retries failed model calls itself) */}
          {roomUid && currentRound > 0 && (
            <div className="retry-panel">
              <div className="retry-row">
                Раунд {currentRound}
                {running ? ' · стол работает на сервере — можно закрыть страницу' : ''}
              </div>
            </div>
          )}

          {/* Live speaker queue: raised hands, waiting, passed */}
          {queue.length > 0 && (
            <div className="queue-panel">
              <div className="queue-title">
                <span>Очередь на слово</span>
                <span
                  style={{
                    fontWeight: 600,
                    textTransform: 'none',
                    letterSpacing: 0,
                    color: 'var(--text-muted)',
                  }}
                >
                  ✋ {queue.filter((b) => b.action === 'raise_hand').length} · ⏳{' '}
                  {queue.filter((b) => b.action === 'wait').length} · 🤐{' '}
                  {queue.filter((b) => b.action === 'pass').length}
                </span>
              </div>
              {queue.map((b) => {
                const isFloor = b.seat_id === floorSeatId
                const icon = isFloor
                  ? '🎤'
                  : b.action === 'raise_hand'
                    ? '✋'
                    : b.action === 'wait'
                      ? '⏳'
                      : '🤐'
                const fallback =
                  b.action === 'raise_hand'
                    ? 'хочет высказаться'
                    : b.action === 'wait'
                      ? 'слушает'
                      : 'молчит'
                const rowClass =
                  b.action === 'raise_hand' ? 'hand' : b.action === 'pass' ? 'passed' : 'waiting'
                return (
                  <div key={b.seat_id} className={`queue-row ${rowClass}`}>
                    <span className="queue-icon">{icon}</span>
                    <div>
                      <span className="queue-name" style={{ color: b.color }}>
                        {b.persona_name}
                      </span>{' '}
                      {b.action === 'raise_hand' && (
                        <span className="urgency-badge">{b.urgency}/10</span>
                      )}{' '}
                      {isFloor && <span className="urgency-badge">говорит</span>}
                      <div className="queue-intent">{b.intent || fallback}</div>
                    </div>
                  </div>
                )
              })}
            </div>
          )}

          {/* Compact Roster: Persona + Per-Seat LLM Selector */}
          <div className="seat-roster">
            {seats.map((seat, idx) => (
              <div key={seat.seat_id} className="seat-row">
                <div
                  className="seat-mini-avatar"
                  style={{ '--seat-color': seat.persona.color } as CSSProperties}
                  onClick={() => !seatsLocked && setPickerSeatIndex(idx)}
                  title="Сменить личность"
                >
                  {seat.persona.initials}
                </div>

                <div
                  className="seat-row-info"
                  onClick={() => !seatsLocked && setPickerSeatIndex(idx)}
                  title="Нажмите, чтобы выбрать другого человека или позвать своего"
                >
                  <div className="seat-row-title">{seat.persona.name} ✎</div>
                  <div className="seat-row-sub">{seat.persona.era}</div>
                  {(() => {
                    const v = voices.find((vo) => vo.id === voiceFor(seat))
                    return v ? (
                      <div className="seat-row-voice" title="Голос озвучки подобран по полу и возрасту">
                        {v.gender === 'female' ? '♀' : '♂'} голос {v.name} · {v.note}
                      </div>
                    ) : null
                  })()}
                </div>

                <div className="seat-controls">
                  <select
                    className="model-select"
                    value={seat.model}
                    onChange={(e) => updateSeatModel(idx, e.target.value)}
                    disabled={seatsLocked}
                    title={seatsLocked ? 'Стол сейчас говорит — дождитесь завершения раунда' : 'Модель ИИ для этого кресла'}
                  >
                    {models.map((m) => (
                      <option key={m.id} value={m.id}>
                        {m.label}
                      </option>
                    ))}
                  </select>
                  <select
                    className="effort-select"
                    value={seat.reasoning_effort ?? ''}
                    onChange={(e) => updateSeatEffort(idx, e.target.value as ReasoningEffort)}
                    disabled={seatsLocked}
                    title="Глубина размышлений (reasoning_effort) для этой модели"
                  >
                    {REASONING_EFFORT_OPTIONS.map((opt) => (
                      <option key={opt.value} value={opt.value}>
                        {opt.label}
                      </option>
                    ))}
                  </select>
                </div>
              </div>
            ))}
          </div>
        </section>

        {/* RIGHT: Question Input + Multi-Stage Discussion Stream */}
        <section className="panel">
          <div className="composer-box">
            <div className="question-row question-row--grow">
              <textarea
                ref={questionInputRef}
                rows={2}
                className="question-input"
                placeholder="Задай вопрос или надиктуй идею голосом (например: «Хочу запустить AI-сервис по подписке за $19 без бюджета на рекламу — как выходить на первые $10k MRR?»)"
                value={roomUid ? activeQuestion : question}
                onChange={(e) => setQuestion(e.target.value)}
                disabled={questionLocked}
              />
              <VoiceMicButton
                disabled={questionLocked}
                onTranscribed={(txt) =>
                  setQuestion((prev) => (prev ? `${prev} ${txt}` : txt))
                }
                onError={(msg) => setError(msg)}
              />
            </div>

            <div className="action-bar">
              <div style={{ display: 'flex', flexDirection: 'column', gap: '6px' }}>
                <div style={{ fontSize: '12px', color: 'var(--text-muted)' }}>
                  {roomUid
                    ? 'Совет идёт на сервере: можно закрыть страницу — обсуждение продолжится и придёт в Telegram.'
                    : 'Этап 1: все модели думают одновременно и независимо → дальше круги: после каждого круга участники поднимают руку или молчат, говорят только поднявшие руку. Твоё сообщение запускает круг, где отвечают все. Всё идёт на сервере и приходит в тему Telegram.'}
                </div>
                <label
                  className="discussion-settings"
                  title="Сколько кругов обсуждения после твоего сообщения: в 1-м отвечают все, дальше — только те, кто поднял руку"
                >
                  Кругов обсуждения:
                  <select
                    value={maxCycles}
                    onChange={(e) => changeSettings({ max_cycles: Number(e.target.value) })}
                  >
                    <option value={0}>Авто (4)</option>
                    {[1, 2, 3, 4, 5, 6].map((n) => (
                      <option key={n} value={n}>
                        {n}
                      </option>
                    ))}
                  </select>
                </label>
              </div>
              {roomUid ? (
                <button type="button" className="btn" onClick={startNewSession}>
                  🆕 Новый вопрос
                </button>
              ) : (
                <button
                  type="button"
                  className="btn btn-primary"
                  onClick={() => void startFullCouncilSession()}
                  disabled={busy || !question.trim() || seats.length < 2}
                >
                  {busy ? '⏳ Собираю совет...' : '🚀 Запустить Совет'}
                </button>
              )}
            </div>
          </div>

          {/* Deliberation Transcript */}
          {messages.length === 0 ? (
            roomUid ? (
              <div className="empty-hint">
                ⏳ Стол собрался на сервере — все {seats.length} думают одновременно. Первые мнения
                появятся здесь{topicUrl || (telegramOn && !account?.local) ? ' и в теме Telegram' : ''}.
              </div>
            ) : (
              <div className="empty-hint">
                Нажми на любой кружок за столом слева, чтобы посадить знаменитость, философа или{' '}
                <strong>позвать вообще любого человека по имени</strong>.<br />
                Выбери модель за каждым креслом и запускай разбор своего вопроса.
              </div>
            )
          ) : (
            <div
              className={`feed-list ${speakingId && feedMessages.some((m) => m.id === speakingId) ? 'has-speaker' : ''}`}
              onMouseUp={(e) => handleTextSelect(e, 'feed')}
            >
              {feedMessages.map((msg, idx) => {
                const prev = idx > 0 ? feedMessages[idx - 1] : null
                const showDivider =
                  !prev || prev.phase !== msg.phase || prev.round !== msg.round

                let dividerTitle = ''
                if (showDivider) {
                  if (msg.phase === 'initial') {
                    dividerTitle = 'Этап 1 — Независимые первичные мнения каждого'
                  } else if (msg.phase === 'discussion') {
                    dividerTitle = `Этап ${msg.round} — Обсуждение по кругам: отвечают все, дальше говорят поднявшие руку`
                  } else if (msg.phase === 'summary') {
                    dividerTitle = 'Итоги — каждый участник подводит свой итог всего обсуждения'
                  } else if (msg.phase === 'verdict') {
                    dividerTitle = `Этап ${msg.round} — Вердикты после прочтения ответов всех оппонентов`
                  } else if (msg.phase === 'followup') {
                    dividerTitle =
                      msg.role === 'user' && msg.persona_name !== 'Автор вопроса'
                        ? `${msg.persona_name} — реплика в стол`
                        : 'Реплика автора в стол'
                  } else if (msg.phase === 'reply') {
                    dividerTitle = 'Разговор с участниками — при всём столе'
                  } else if (msg.phase === 'synthesis') {
                    dividerTitle = 'Финальная выжимка и план действий'
                  }
                }

                const isPlaying = playingMsgId === msg.id
                const isCurrent = playlistInfo?.id === msg.id || isPlaying
                const msgSeatId =
                  msg.role === 'seat' && msg.seat_id && seats.some((s) => s.seat_id === msg.seat_id)
                    ? msg.seat_id
                    : null
                const offerTableReaction =
                  !running &&
                  pendingReplies.length === 0 &&
                  msg.phase === 'reply' &&
                  msg.role === 'seat' &&
                  lastFeedMsg?.id === msg.id

                return (
                  <div key={msg.id} id={`msg-${msg.id}`} className="msg-anchor">
                    {showDivider && <div className="phase-divider">{dividerTitle}</div>}

                    {msg.role === 'event' ? (
                      <div
                        className="event-note"
                        style={{ '--msg-color': msg.color } as CSSProperties}
                      >
                        <span className="event-dot" />
                        <span>{msg.content}</span>
                        {costs[msg.id] && (
                          <span className="event-cost" title={costTitle(costs[msg.id])}>
                            {describeCost(costs[msg.id])}
                          </span>
                        )}
                      </div>
                    ) : (
                    <article
                      data-msg-id={msg.id}
                      className={`msg-card ${msg.role} ${isCurrent ? 'playing' : ''}`}
                      style={{ '--msg-color': msg.color } as CSSProperties}
                    >
                      <div className="msg-head">
                        <div className="msg-author">
                          <div
                            className="msg-badge"
                            style={{ '--msg-color': msg.color } as CSSProperties}
                          >
                            {msg.initials}
                          </div>
                          <div>
                            <div className="msg-name">
                              {msg.persona_name}
                              {isCurrent && <span className="msg-speaking-pill">🔊 говорит</span>}
                            </div>
                            <div className="msg-meta">
                              {msg.model ? `${msg.model}${msg.reasoning_effort ? ` (🧠 ${msg.reasoning_effort})` : ''} · ` : ''}
                              {msg.phase === 'initial'
                                ? 'Первичное мнение'
                                : msg.phase === 'synthesis'
                                  ? 'Синтез стола'
                                  : msg.role === 'user'
                                    ? msg.addressed_name
                                      ? `→ ${msg.addressed_name} · при всём столе`
                                      : 'Вопрос / Уточнение'
                                    : msg.phase === 'reply'
                                      ? msg.reply_to_name
                                        ? `Ответ → ${msg.reply_to_name} · при всём столе`
                                        : 'Ответ автору при всём столе'
                                      : msg.phase === 'discussion'
                                        ? msg.cycle
                                          ? `Круг ${msg.cycle} · Раунд ${msg.round}`
                                          : `Реплика в дискуссии · Раунд ${msg.round}`
                                        : msg.phase === 'summary'
                                          ? 'Личный итог обсуждения'
                                          : `Вердикт · Раунд ${msg.round}`}
                              {msg.shared_from_id ? ' · 📢 вынесено из личной беседы' : ''}
                            </div>
                          </div>
                        </div>

                        {msg.role !== 'user' && renderVoiceButton(msg)}
                      </div>

                      {renderAudio(msg)}

                      {msg.intent && (
                        <div className="msg-intent">✋ Поднял руку: {msg.intent}</div>
                      )}

                      {renderQuote(msg)}

                      {msg.role !== 'user' && renderReasoning(msg)}

                      {msg.role === 'user' ? (
                        <div className="msg-body plain">{msg.content}</div>
                      ) : (
                        renderMarkdownBody(msg)
                      )}

                      {msg.searches && msg.searches.length > 0 && (
                        <div className="search-chips">
                          {msg.searches.map((sr, sIdx) => {
                            let hostLabel = ''
                            if (sr.sources[0]?.url) {
                              try {
                                hostLabel = ` (${new URL(sr.sources[0].url).hostname})`
                              } catch {
                                hostLabel = ''
                              }
                            }
                            return (
                              <span
                                key={sIdx}
                                className="search-chip"
                                title={`Источник: ${sr.provider}`}
                              >
                                🔎 «{sr.query}»{hostLabel}
                              </span>
                            )
                          })}
                        </div>
                      )}
                      {costs[msg.id] && (
                        <div className="msg-cost" title={costTitle(costs[msg.id])}>
                          {describeCost(costs[msg.id])}
                        </div>
                      )}
                      {msgSeatId && (
                        <div className="msg-actions">
                          <button
                            type="button"
                            className="msg-action"
                            onClick={() => startReply(msgSeatId, msg.id)}
                            title="Ответить этому участнику — при всех или лично"
                          >
                            💬 Ответить
                          </button>
                          <button
                            type="button"
                            className="msg-action notes-add"
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => addPostToNotes(msg.id, selectionInside(msg.id))}
                            title="Добавить в заметки комментарий к этому посту (с цитатой: выдели текст — возьмётся он) — потом отправишь всё одним сообщением"
                          >
                            ✍️ В заметку
                          </button>
                          <button
                            type="button"
                            className="msg-action"
                            onClick={() => openPrivateChat(msgSeatId)}
                            title="Личная беседа один на один — остальные не услышат"
                          >
                            🔒 Лично
                          </button>
                          {offerTableReaction && (
                            <button
                              type="button"
                              className="msg-action accent"
                              onClick={() => void runAdditionalRound()}
                              title="Остальные услышали ответ — пусть поднимают руки и реагируют"
                            >
                              🙋 Пусть стол отреагирует
                            </button>
                          )}
                        </div>
                      )}
                    </article>
                    )}
                  </div>
                )
              })}
              {publicPending.map((p) => {
                const s = seats.find((x) => x.seat_id === p.seatId)
                return s ? (
                  <div
                    key={p.key}
                    className="event-note typing-note"
                    style={{ '--msg-color': s.persona.color } as CSSProperties}
                  >
                    <span className="event-dot" />
                    <span>✍️ {s.persona.name} отвечает тебе при всём столе…</span>
                  </div>
                ) : null
              })}
              <div ref={feedEndRef} />
            </div>
          )}

          {/* Post-Round Controls: talk to one seat or the whole table, extra round, summaries */}
          {roomUid && messages.length > 0 && (
            <div className="followup-bar">
              <div className="composer-target">
                <span className="composer-label">Кому:</span>
                <select
                  className="composer-select"
                  value={replyTarget?.seatId ?? ''}
                  onChange={(e) => {
                    const v = e.target.value
                    if (v) {
                      setReplyTarget({ seatId: v })
                    } else {
                      setReplyTarget(null)
                      setReplyMode('public')
                    }
                  }}
                >
                  <option value="">🗣 Всему столу</option>
                  {seats.map((s) => (
                    <option key={s.seat_id} value={s.seat_id}>
                      {s.persona.name}
                    </option>
                  ))}
                </select>
                {replyTargetSeat && (
                  <div className="reply-modes">
                    {(
                      [
                        ['public', '📢 При всех', 'Ответ услышат все, и стол сможет на него отреагировать'],
                        ['private_full', '🔒 Лично · видит весь стол', 'Личная беседа: знает всё обсуждение, остальные вас не слышат'],
                        ['private_own', '🔒 Один на один', 'Личная беседа: видит только свои слова и вашу переписку'],
                      ] as [ReplyMode, string, string][]
                    ).map(([mode, label, hint]) => (
                      <button
                        key={mode}
                        type="button"
                        className={`pc-mode-btn ${replyMode === mode ? 'active' : ''}`}
                        onClick={() => setReplyMode(mode)}
                        title={hint}
                      >
                        {label}
                      </button>
                    ))}
                    <button
                      type="button"
                      className="chip-x"
                      onClick={() => {
                        setReplyTarget(null)
                        setReplyMode('public')
                      }}
                      title="Писать всему столу"
                    >
                      ✕
                    </button>
                  </div>
                )}
              </div>

              {composerQuote && (
                <div className="quote-preview">
                  <span className="quote-preview-text">
                    ❝{composerQuote.text}❞ <span className="msg-quote-author">— {composerQuote.author}</span>
                  </span>
                  <button type="button" className="chip-x" onClick={() => setComposerQuote(null)} title="Убрать цитату">
                    ✕
                  </button>
                </div>
              )}

              <div className="question-row question-row--grow">
                <textarea
                  ref={composerInputRef}
                  rows={1}
                  className="text-field composer-input"
                  placeholder={
                    replyTargetSeat
                      ? replyMode === 'public'
                        ? `Сказать ${replyTargetSeat.persona.name} при всех (выдели текст в сообщении, чтобы процитировать)...`
                        : `Лично для ${replyTargetSeat.persona.name}...`
                      : 'Вбросить уточнение или возражение за стол (голосом или текстом)...'
                  }
                  value={followupText}
                  onChange={(e) => setFollowupText(e.target.value)}
                  onKeyDown={(e) => {
                    // Enter sends, Shift+Enter starts a new line
                    if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
                      e.preventDefault()
                      if (followupText.trim()) void submitComposer()
                    }
                  }}
                />
                <VoiceMicButton
                  onTranscribed={(txt) =>
                    setFollowupText((prev) => (prev ? `${prev} ${txt}` : txt))
                  }
                  onError={(msg) => setError(msg)}
                />
              </div>

              <div style={{ display: 'flex', flexWrap: 'wrap', gap: '8px' }}>
                <button
                  type="button"
                  className="btn btn-primary"
                  onClick={() => void submitComposer()}
                  disabled={
                    busy ||
                    (replyTargetSeat
                      ? !followupText.trim()
                      : !followupText.trim() && (running || pendingReplies.length > 0))
                  }
                >
                  {replyTargetSeat
                    ? replyMode === 'public'
                      ? `💬 Спросить при всех: ${replyTargetSeat.persona.name}`
                      : `🔒 Написать лично: ${replyTargetSeat.persona.name}`
                    : followupText.trim()
                      ? '💬 Вбросить реплику — стол продолжит спор'
                      : running
                        ? '⏳ Стол говорит — можно вбросить реплику'
                        : '🔄 Продолжить живую дискуссию'}
                </button>

                {replyTargetSeat && (
                  <button
                    type="button"
                    className="btn"
                    onClick={() => void runAdditionalRound()}
                    disabled={busy || running || pendingReplies.length > 0}
                  >
                    🔄 Продолжить живую дискуссию
                  </button>
                )}

                <button
                  type="button"
                  className="btn btn-emerald"
                  onClick={handleSeatSummaries}
                  disabled={busy || running}
                  title="Каждый участник получит всю беседу и подведёт свой итог"
                >
                  🧾 Подвести итог{voiceMode !== 'off' ? ' 🔊' : ''}
                </button>

                <button
                  type="button"
                  className="btn btn-amber"
                  onClick={handleSynthesize}
                  disabled={busy || running}
                >
                  ⚡ Собрать общий план / Итог стола
                </button>
              </div>

              {pendingReplies.length > 0 && (
                <div className="composer-hint">
                  ✍️ Ждём ответ:{' '}
                  {pendingReplies
                    .map((p) => seats.find((s) => s.seat_id === p.seatId)?.persona.name ?? '')
                    .filter(Boolean)
                    .join(', ')}
                  . Можно писать другим участникам; живая дискуссия продолжится, когда все ответят.
                </div>
              )}
            </div>
          )}
        </section>
      </div>

      {/* Persona Selector + "Invite Anyone" Modal */}
      {pickerSeatIndex !== null && seats[pickerSeatIndex] && (
        <PersonaPickerModal
          seatIndex={pickerSeatIndex}
          currentPersonaId={seats[pickerSeatIndex].persona.id}
          presets={presets}
          customPersonas={customPersonas}
          helperModel={helperModelForPersonas}
          onPick={(persona, isNew) => updateSeatPersona(pickerSeatIndex, persona, isNew)}
          onClose={() => setPickerSeatIndex(null)}
        />
      )}

      {/* «🔒 Личные чаты»: one-on-one threads with each seat */}
      {privateOpen && seats.length > 0 && (
        <PrivateChatPanel
          seats={seats}
          activeSeatId={privateSeatId || seats[0].seat_id}
          messages={messages}
          mode={privateMode}
          pendingSeatIds={pendingReplies.filter((p) => p.isPrivate).map((p) => p.seatId)}
          quote={privateQuote}
          locked={busy}
          onSelectSeat={(id) => {
            selectPrivateSeat(id)
            setPrivateQuote(null)
          }}
          onModeChange={setPrivateMode}
          onClearQuote={() => setPrivateQuote(null)}
          onSend={(text) => {
            void sendToSeat({
              seatId: privateSeatId || seats[0].seat_id,
              text,
              mode: privateMode === 'own' ? 'private_own' : 'private_full',
              quote: privateQuote,
            })
            setPrivateQuote(null)
          }}
          onShare={shareToTable}
          onClose={() => setPrivateOpen(false)}
          onError={(m) => setError(m)}
          onTextSelect={(e) => handleTextSelect(e, 'private')}
          renderBody={renderMarkdownBody}
          renderReasoning={renderReasoning}
          renderVoice={(m) => (
            <div className="pc-voice">
              {renderVoiceButton(m)}
              {renderAudio(m)}
            </div>
          )}
        />
      )}

      {/* Floating «❝ Цитировать» over selected text */}
      {selPopup && (
        <div
          className="sel-popup"
          style={{ left: selPopup.x, top: selPopup.y }}
          onMouseDown={(e) => e.preventDefault()}
        >
          {selPopup.scope === 'private' ? (
            <button
              type="button"
              onClick={() => {
                setPrivateQuote({ text: selPopup.text, author: selPopup.author })
                setSelPopup(null)
                window.getSelection()?.removeAllRanges()
              }}
            >
              ❝ Цитировать
            </button>
          ) : (
            <>
              <button type="button" onClick={quoteSelectionToComposer}>
                ❝ Цитировать{selPopup.seatId ? ' и ответить' : ''}
              </button>
              {roomUid && (
                <button type="button" onClick={() => addPostToNotes(selPopup.msgId, selPopup.text)}>
                  ✍️ В заметку
                </button>
              )}
              {selPopup.seatId && seats.some((s) => s.seat_id === selPopup.seatId) && (
                <button
                  type="button"
                  onClick={() => {
                    const id = selPopup.seatId
                    if (id) openPrivateChat(id, { text: selPopup.text, author: selPopup.author })
                    window.getSelection()?.removeAllRanges()
                  }}
                >
                  🔒 Обсудить лично
                </button>
              )}
            </>
          )}
        </div>
      )}

      {/* «📝 Заметки»: comments to several seats, sent as one message */}
      {roomUid && messages.length > 0 && !privateOpen && (
        <NotesDock
          open={notesOpen}
          text={notesText}
          focusTick={notesFocusTick}
          caret={notesCaret}
          busy={busy}
          running={running}
          onChange={updateNotes}
          onToggle={setNotesOpen}
          onSend={() => void submitNotes()}
          onClear={() => updateNotes('')}
          onError={(m) => setError(m)}
        />
      )}

      <OpenInBrowser placement="bottom" />
      <ScrollButtons />
    </div>
  )
}
