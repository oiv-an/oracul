export interface ModelOption {
  id: string
  label: string
  provider: string
  recommended: boolean
}

export type VoiceGender = 'male' | 'female'

export interface Persona {
  id: string
  name: string
  era: string
  category: string
  initials: string
  color: string
  /** Real person's gender: drives the voice casting. Missing on very old custom guests. */
  gender?: VoiceGender
  voice_id: string
  tagline: string
  persona_prompt: string
}

/** ElevenLabs premade voice with casting metadata (from /api/council/bootstrap). */
export interface VoiceOption {
  id: string
  name: string
  gender: VoiceGender
  age: 'young' | 'middle' | 'old'
  note: string
}

export type SeatStatus =
  | 'idle'
  | 'thinking'
  | 'speaking'
  | 'done'
  | 'error'
  | 'bidding'
  | 'hand'
  | 'waiting'
  | 'passed'

export type ReasoningEffort = '' | 'none' | 'minimal' | 'low' | 'medium' | 'high' | 'xhigh' | 'max'

export interface CouncilSeat {
  seat_id: string
  persona: Persona
  model: string
  reasoning_effort?: ReasoningEffort
}

export interface SearchSource {
  title: string
  url: string
}

export interface SearchTrace {
  query: string
  provider: string
  sources: SearchSource[]
}

export type MessageRole = 'seat' | 'user' | 'oracle' | 'event'
export type TurnPhase =
  | 'initial'
  | 'verdict'
  | 'discussion'
  | 'summary'
  | 'followup'
  | 'synthesis'
  | 'reply'

/** public = the whole table sees it; private = a one-on-one thread between the author and one seat. */
export type MessageVisibility = 'public' | 'private'

/**
 * What a seat sees in a private thread:
 * full = the whole public table + this thread; own = only its own speeches + this thread.
 */
export type PrivateContextMode = 'full' | 'own'

/** Where the author talks to a seat: public table, private with table context, private one-on-one. */
export type ReplyMode = 'public' | 'private_full' | 'private_own'

/** Voiceover mode: off, every speech, or only the conclusions (seat summaries + Oracle synthesis). */
export type VoiceMode = 'off' | 'all' | 'conclusions'

export type BidAction = 'raise_hand' | 'wait' | 'pass'

export interface SeatBid {
  seat_id: string
  persona_name: string
  initials: string
  color: string
  action: BidAction
  urgency: number
  intent: string
  reasoning?: string
}

/**
 * One message of a council session. The schema is client-neutral on purpose: the same objects
 * are planned to drive a Telegram bot (topic «Общий стол» + one topic per persona).
 */
export interface CouncilMessage {
  id: string
  role: MessageRole
  seat_id?: string
  persona_name: string
  initials: string
  color: string
  voice_id?: string
  model?: string
  reasoning_effort?: ReasoningEffort
  reasoning?: string
  reasoning_tokens?: number
  phase: TurnPhase
  round: number
  content: string
  intent?: string
  bids?: SeatBid[]
  searches?: SearchTrace[]
  created_at: number
  /** Missing = public (all messages created before private chats existed). */
  visibility?: MessageVisibility
  /** Private thread owner: the seat the author talks to one-on-one. */
  thread_seat_id?: string
  /** Context mode the private message was sent / answered with. */
  context_mode?: PrivateContextMode
  /** The message this one answers (author's reply to a seat, or the seat's answer to the author). */
  reply_to_id?: string
  /** Fragment the author quoted from another message, and whose words it was. */
  quote?: string
  quote_author?: string
  /** Author's message addressed to one seat: who must answer it. */
  addressed_seat_id?: string
  addressed_name?: string
  /** Public copy of a private message («📢 В общий стол»): id of the original. */
  shared_from_id?: string
  /** Discussion cycle of a seat speech (1 = everyone answers the author, then raised hands). */
  cycle?: number
  /** A seat's answer to the author: the author's name (Telegram first name). */
  reply_to_name?: string
}

export interface AuthSession {
  user_id: string
  token: string
}

/** Per-user defaults on the server; every room copies them and can override them. */
export interface RoomSettings {
  voice_mode: VoiceMode
  web_search: boolean
  /** legacy turn limit of the old bid loop (unused by the cycle engine) */
  max_turns: number
  /** discussion cycles after the author's message: 0 = auto (4), at most 6 */
  max_cycles?: number
  /** deliver public speeches into the room's Telegram topic */
  telegram: boolean
  oracle_model?: string
  oracle_reasoning_effort?: ReasoningEffort
}

export type RoomStatus = 'idle' | 'running' | 'stopped'

/** Live state of a server room, written by the engine (see backend Engine/RoomService). */
export interface RoomState {
  phase?: string
  phase_label?: string
  seat_status?: Record<string, SeatStatus>
  floor_seat_id?: string | null
  queue?: SeatBid[]
  /** seat_id → voice_id cast for this table */
  voices?: Record<string, string>
  disc?: { turns?: number; cycle?: number; max_cycles?: number; mandatory?: boolean } | null
  /** user message uid → seat_id that is answering it */
  pending_replies?: Record<string, string>
  followup_queued?: boolean
  error?: string | null
}

export type VoiceStatus = 'pending' | 'ready' | 'failed'

/** What one message (or a whole room) cost: model tokens + its voice clip / recognition / searches. */
export interface MessageCost {
  usd: number
  tokens_in: number
  tokens_out: number
  tts_chars: number
  stt_seconds: number
  searches: number
}

/** Balance of the signed-in user; admins are metered but never blocked. */
export interface Account {
  local?: boolean
  balance_usd: number
  is_admin: boolean
  /** Blocking on an empty balance is on (ORACUL_BILLING_ENFORCE=1); off = balance is a marker only. */
  enforced?: boolean
  /** server = keys on the server; browser = public install, users bring own keys. */
  keys_mode?: 'server' | 'browser'
  /** This user must use own keys from this browser («Провайдеры»). */
  own_keys?: boolean
}

export interface BillingPeriod {
  usd: number
  by_kind: Record<string, number>
  by_model: { kind: string; name: string; usd: number; tokens_in: number; tokens_out: number; units: number }[]
}

/** «💰 Расходы»: POST /api/billing/summary */
export interface BillingSummary extends Account {
  timezone: string
  today: BillingPeriod
  month: BillingPeriod
  all: BillingPeriod
  rooms: { uid: string; question: string; usd: number }[]
}

export interface ServerRoom {
  uid: string
  question: string
  seats: CouncilSeat[]
  settings: RoomSettings
  state: RoomState
  status: RoomStatus
  current_round: number
  version: number
  topic_url: string | null
  created_at: number
  updated_at: number
  messages: CouncilMessage[]
  /** message id → server voice clip status (only messages that should be voiced) */
  voice_status: Record<string, VoiceStatus>
  /** message id → what it cost (only messages that spent money) */
  costs?: Record<string, MessageCost>
  cost_total?: MessageCost
  account?: Account
}

export interface RoomListItem {
  uid: string
  question: string
  seat_names: string[]
  status: RoomStatus
  current_round: number
  has_topic: boolean
  speeches: number
  version: number
  created_at: number
  updated_at: number
}

/** A question sphere: the chip above the table that picks people for the topic. */
export interface Sphere {
  id: string
  title: string
  emoji: string
  hint: string
  /** Preset persona ids that fit this sphere. */
  people: string[]
}

export interface BootstrapResponse {
  capabilities: { search:boolean; voice:boolean }
  models: ModelOption[]
  presets: Persona[]
  spheres?: Sphere[]
  voices: VoiceOption[]
}

export interface TurnResponse {
  seat_id: string
  persona_name: string
  phase: TurnPhase
  round: number
  model: string
  content: string
  passed?: boolean
  searches: SearchTrace[]
  usage: Record<string, unknown>
}

export interface BidResponse {
  seat_id: string
  persona_name: string
  action: BidAction
  urgency: number
  intent: string
  model: string
}

export interface SynthesizeResponse {
  model: string
  content: string
  usage: Record<string, unknown>
}
