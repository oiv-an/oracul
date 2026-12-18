/**
 * The user's own provider keys in browser mode (ORACUL_KEYS_MODE=browser, non-admin users).
 *
 * Keys live ONLY in this browser (localStorage). They are sent to the server with each request
 * in the X-Oracul-Keys header, used in memory there and never stored.
 * In server mode the «Провайдеры» panel saves settings to the encrypted server vault instead.
 */

const KEYS_STORAGE_KEY = 'oracul_keys_v1'
export const KEYS_HEADER = 'X-Oracul-Keys'

export type Provider = {id:string; name:string; base:string; key:string; models:string[]}
export interface OwnKeys {
  providers?: Provider[]
  llm?: { base: string; key: string; models: string[] }
  tts?: { key: string }
  stt?: { base: string; key: string; model: string }
  exa?: string
  parallel?: string
}

export const endpoints: Record<string,string> = {
  OpenRouter:'https://openrouter.ai/api/v1', OpenAI:'https://api.openai.com/v1',
  Anthropic:'https://api.anthropic.com/v1', Gemini:'https://generativelanguage.googleapis.com/v1beta/openai',
  Groq:'https://api.groq.com/openai/v1', xAI:'https://api.x.ai/v1', DeepSeek:'https://api.deepseek.com/v1',
}
export const STT_DEFAULT = { base: 'https://api.groq.com/openai/v1', model: 'whisper-large-v3-turbo' }

let cached: OwnKeys | null | undefined

function isFilled(keys: OwnKeys): boolean {
  return Boolean(keys.providers?.length || keys.llm?.key || keys.tts?.key || keys.stt?.key || keys.exa || keys.parallel)
}

function utf8ToBase64(text: string): string {
  const bytes = new TextEncoder().encode(text)
  let binary = ''
  bytes.forEach((b) => {
    binary += String.fromCharCode(b)
  })
  return btoa(binary)
}

export function loadOwnKeys(): OwnKeys | null {
  if (cached !== undefined) return cached
  try {
    const raw = localStorage.getItem(KEYS_STORAGE_KEY)
    const parsed = raw ? (JSON.parse(raw) as OwnKeys) : null
    cached = parsed && isFilled(parsed) ? parsed : null
  } catch {
    cached = null
  }
  return cached
}

export function saveOwnKeys(keys: OwnKeys | null): void {
  const clean = keys && isFilled(keys) ? keys : null
  cached = clean
  try {
    if (clean) localStorage.setItem(KEYS_STORAGE_KEY, JSON.stringify(clean))
    else localStorage.removeItem(KEYS_STORAGE_KEY)
  } catch {
    // Storage blocked: keys work until the page is closed
  }
}

export function hasLlmKey(): boolean {
  return Boolean(loadOwnKeys()?.providers?.length || loadOwnKeys()?.llm?.key)
}

/** Header value for every API request (null = no own keys in this browser). */
export function ownKeysHeader(): string | null {
  const keys = loadOwnKeys()
  return keys ? utf8ToBase64(JSON.stringify(keys)) : null
}

/** Headers object with the keys header added when the browser has keys. */
export function withKeysHeader(headers: Record<string, string> = {}): Record<string, string> {
  const value = ownKeysHeader()
  return value ? { ...headers, [KEYS_HEADER]: value } : headers
}
