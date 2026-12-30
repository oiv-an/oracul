import { apiData } from './client'
import type { Account, CouncilSeat, ReasoningEffort, ReplyMode, RoomListItem, RoomSettings, ServerRoom } from './types'

/**
 * Server rooms API (thin WebApp client). The engine runs on the server: these calls only
 * create rooms, send actions and poll the current state.
 */

export type RoomAction =
  | 'message'
  | 'reply'
  | 'continue'
  | 'summaries'
  | 'synthesis'
  | 'stop'
  | 'share'
  | 'settings'
  | 'seats'
  | 'voice'
  | 'delete'

export interface RoomActionParams {
  text?: string
  seat_id?: string
  mode?: ReplyMode
  quote?: string
  quote_author?: string
  reply_to_id?: string
  message_id?: string
  message_ids?: string[]
  scope?: 'all' | 'conclusions' | 'latest'
  telegram?: boolean
  oracle_model?: string
  oracle_reasoning_effort?: ReasoningEffort
  settings?: Partial<RoomSettings>
  seats?: CouncilSeat[]
}

export async function listRooms(): Promise<{ rooms: RoomListItem[]; settings: RoomSettings; account?: Account }> {
  return apiData('/api/rooms/list')
}

export async function createRoom(
  question: string,
  seats: CouncilSeat[],
  settings: Partial<RoomSettings>
): Promise<ServerRoom> {
  return apiData('/api/rooms/create', { question, seats, settings })
}

/** Polling: returns null when nothing changed since `sinceVersion`. */
export async function getRoom(uid: string, sinceVersion = 0): Promise<ServerRoom | null> {
  const data = await apiData<({ changed: false; version: number }) | (ServerRoom & { changed: true })>(
    '/api/rooms/get',
    { room: uid, since_version: sinceVersion }
  )
  return data.changed ? data : null
}

export async function roomAction(uid: string, action: RoomAction, params: RoomActionParams = {}): Promise<ServerRoom> {
  return apiData('/api/rooms/action', { room: uid, action, ...params })
}

export async function deleteRoom(uid: string): Promise<void> {
  await apiData('/api/rooms/action', { room: uid, action: 'delete' })
}

export async function updateUserSettings(settings: Partial<RoomSettings>): Promise<RoomSettings> {
  const data = await apiData<{ settings: RoomSettings }>('/api/rooms/settings', { settings })
  return data.settings
}

/** One-time move of the old browser-only discussions (localStorage) to the server. */
export async function importSessions(sessions: unknown[]): Promise<{ imported: number; skipped: number }> {
  return apiData('/api/rooms/import', { sessions })
}
