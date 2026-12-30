# Oracul — AI roundtable

[Русский ↓](#русский) · Self-hosted · PHP 8.4 / Symfony / React / MySQL · Built-in MCP server

Ask one question of 2–8 simulated guests. In Stage 1 every guest answers independently before seeing anyone else’s view; in Stage 2 they raise hands with urgency scores, challenge each other, pass, answer follow-ups or 1-on-1 private messages, and produce individual summaries plus an Oracle synthesis. The interface and council prompts are currently in Russian. Simulations do not represent the actual people’s views.

- **Characters & live table control:** Choose among 84 curated personas across spheres, or research and invite any custom person by name. While a room is idle between rounds, swap guests, add or remove seats, or switch models and thinking depth on the fly.
- **Per-seat models, thinking depth & reasoning traces:** Assign any provider and model to each seat together with its own `reasoning_effort` (`none`, `minimal`, `low`, `medium`, `high`, `xhigh`, `max`, or model default). Internal model reasoning traces (`reasoning_content` / thinking blocks) are captured and shown in collapsible blocks under each speech.
- **Voice, web search & Telegram:** Optional live web search (Exa / Parallel), Groq voice input, ElevenLabs voiceover (`off`, `conclusions`, or `all`), and dedicated Telegram bot topics with text and voice messages.
- **Built-in MCP server (`POST /mcp`):** Orchestrate the entire roundtable from Claude Code, Cursor, Codex, or any Streamable HTTP MCP client — pick or generate personas, assign per-seat models and `reasoning_effort`, read full reasoning traces and hand-raise bids, edit seats mid-session, and trigger or download ElevenLabs voiceover.

## Run locally

Requires Docker with Compose v2 (`--wait` support), a POSIX shell and OpenSSL. Run from the repository root on Linux, macOS or WSL:

```sh
sh setup.sh
```

Open [localhost:8788](http://localhost:8788). Copy the generated `ORACUL_ACCESS_PASSWORD` from `backend/.env` into the login form. No Telegram account, domain or host PHP installation is required. The installer creates missing secrets, builds the frontend and backend, starts MySQL, applies migrations and starts the queue worker. Re-running it preserves your configuration and data.

1. Open **Провайдеры** → **+ OpenRouter** or another OpenAI-compatible service. Enter your own API key. Model usage can cost money; more seats, rounds and higher `reasoning_effort` mean more tokens.
2. Enter chat model IDs, one per line, or leave the list empty to fetch the provider’s catalogue. **Проверить каталог** requests the model list; it does not test chat. Some services require manual IDs. Select **Сохранить**.
3. Pick guests, a model and optional thinking depth (`🧠 По умолч.` … `max`) for each seat. Enter a question and select **Запустить Совет**. Between rounds you can edit seats, address one guest publicly or privately (**🔒 Лично**), ask for individual summaries (**Подвести итог**) or request an action plan (**Итог стола**).

Chat uses the OpenAI-compatible Chat Completions protocol. For additional trusted HTTPS endpoints add exact comma-separated base URLs without trailing slashes to `ORACUL_PROVIDER_URLS`. An optional `LLM_BASE_URL` + `LLM_API_KEY` provides an extra server catalogue for a local owner or Telegram admins (`ORACUL_MODEL_FILTER` restricts it with a regular expression). Optional services: ElevenLabs for speech, Groq for transcription, Exa and Parallel for web search. Cost figures use estimates based on OpenRouter’s public catalogue and configured rates, not actual invoices.

## Built-in MCP server (`POST /mcp`)

Oracul includes a stateless Streamable HTTP MCP endpoint at `/mcp` (`2026-07-28` and `2025-11-25` / `2025-06-18` / `2025-03-26`). It is **disabled by default** until you set `MCP_KEY_SHA256` (requires `ORACUL_KEYS_MODE=server` or `LLM_BASE_URL` so the server can call providers without browser headers).

Generate a secret Bearer token, write only its SHA-256 hash into `backend/.env`, and restart the container:

```sh
mcp_key=$(openssl rand -hex 32)
mcp_hash=$(printf '%s' "$mcp_key" | openssl dgst -sha256 -r | awk '{print $1}')
sed -i.bak "s/^MCP_KEY_SHA256=.*/MCP_KEY_SHA256=$mcp_hash/" backend/.env && rm -f backend/.env.bak
docker compose up -d --wait
printf 'MCP Bearer token (save it in your MCP client): %s\n' "$mcp_key"
```

Connect your MCP client to `http://localhost:8788/mcp` (or `https://your-domain.example/mcp` behind HTTPS):

```json
{
  "mcpServers": {
    "oracul": {
      "type": "http",
      "url": "http://localhost:8788/mcp",
      "headers": {
        "Authorization": "Bearer <YOUR_MCP_TOKEN>"
      }
    }
  }
}
```

<details>
<summary>MCP tools & security model</summary>

- `catalog_get` — list configured models (`providerId::model`), `reasoning_effort` levels, question spheres, ElevenLabs voices and 84 preset personas (with optional `persona_prompt`).
- `persona_generate` — research any real, historical or fictional person and build a ready-to-seat persona card.
- `council_create` — launch a 2–8 seat council with per-seat persona (preset, inline custom prompt, or `auto_generate: true`), model, `reasoning_effort` and voice. Defaults for MCP rooms: `telegram: true` (when Telegram mode is active), `voice_mode: "off"`, `web_search: true`.
- `council_read` — poll live status, phase, hand-raise bids and intents, full speeches, internal model `reasoning` traces (`include_reasoning: true`), private 1-on-1 threads, web search sources, voice/Telegram status and USD cost estimates.
- `council_seats_update` — patch or replace seats in an idle room (change `model`, `reasoning_effort`, `persona_prompt`, `voice_id`, swap guests, or add/remove seats before the next round).
- `council_action` — post an author message to the table (`message`), talk to one seat publicly or privately (`reply` with `public` / `private_full` / `private_own`), publish a private reply (`share`), run another debate round (`continue`), request personal summaries (`summaries`), run the Oracle synthesis (`synthesis` with optional `oracle_model` and `oracle_reasoning_effort`), `stop`, or update `settings`.
- `council_voice` — switch `voice_mode`, queue ElevenLabs synthesis (and Telegram voice delivery) for existing speeches, or fetch a single speech’s MP3 as base64 (`download_message_id`).
- `db_schema`, `db_query` — read-only SQL inspection inside a `READ ONLY` transaction (`oracul_login_token` and encrypted `oracul_user_secret` are permanently hidden; add extra tables to `MCP_HIDDEN_TABLES`).

**Protection:** The server stores only `MCP_KEY_SHA256`. Three failed Bearer attempts from an IP block `/mcp` for that IP for 24 hours; one more failed attempt bans that IP permanently (stored in the `app_data` volume under `var/data/mcp/blocks.json`). Cross-origin browser requests are rejected. In `telegram` auth mode, MCP actions run as `ORACUL_MCP_OWNER_ID` (or the first ID in `ORACUL_ADMIN_TG_IDS` / `ORACUL_ALLOWED_TG_IDS`).

</details>

## Privacy and operation

- Default `local` authentication is one password-protected owner, **not** a multi-user public login. Keep the loopback binding (`127.0.0.1:8788:80`), or put an HTTPS reverse proxy in front of it with login rate-limiting.
- `ORACUL_KEYS_MODE=server`: each account’s provider keys are encrypted in MySQL (`oracul_user_secret`) with libsodium secretbox. Keep `APP_SECRET` private and backed up separately; replacing it makes stored provider keys unreadable.
- `ORACUL_KEYS_MODE=browser`: non-admin keys stay in browser storage and are sent with requests instead of being stored in MySQL. Keep the tab open until active requests finish; admins retain server mode.
- Keep both `.env` files and the Docker volumes (`database`, `app_data`, `tts_cache`) private. Stop with `docker compose stop`; apply changes or updates with `docker compose up -d --build --wait`. **Do not remove the database volume** if you need your history.

## Optional Telegram login & topics

Use a dedicated bot and an HTTPS reverse proxy to port 8788. Enable topics for private chats on the bot. Set `ORACUL_AUTH_MODE=telegram`, `ORACUL_PUBLIC_URL` (your HTTPS origin), `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME` (without `@`), and `ORACUL_ALLOWED_TG_IDS` (comma-separated numeric IDs) in `backend/.env`. Set `ORACUL_ADMIN_TG_IDS` only for trusted administrators (and optional `ORACUL_MCP_OWNER_ID` if you use `/mcp`). For open registration use `ORACUL_ALLOWED_TG_IDS=*` together with `ORACUL_KEYS_MODE=browser`. Recreate the app and configure the bot:

```sh
docker compose up -d --wait
docker compose exec -u www-data app php bin/console oracul:telegram-setup
```

This updates the bot’s webhook and menu. Open the bot and send `/start` or `/login`. Do not reuse a bot already serving another application.

---

## Русский

Оракул — self-hosted круглый стол из 2–8 ИИ-персонажей. На первом этапе каждый участник отвечает вслепую и независимо, затем видит аргументы остальных, поднимает руку с оценкой срочности, спорит, пропускает ход, отвечает автору лично или при всём столе, подводит личный итог, а модератор-Оракул собирает финальный план действий. Это симуляция, а не реальные высказывания людей.

- **Персонажи и управление столом на лету:** 84 готовых исторических и современных персонажа по сферам + генерация любого человека по имени. Между раундами (когда стол в статусе ожидания) можно менять состав участников, их модели и глубину размышлений прямо в текущем совете.
- **Своя модель, уровень размышлений и просмотр мыслей:** каждому креслу задаётся любая модель любого провайдера и свой уровень `reasoning_effort` (`none`, `minimal`, `low`, `medium`, `high`, `xhigh`, `max` или по умолчанию). Внутренние рассуждения моделей (`reasoning_content` / блоки размышлений) сохраняются и открываются прямо в карточке ответа («🧠 Рассуждения модели»).
- **Голос, поиск и Telegram:** живой веб-поиск (Exa / Parallel), голосовой ввод (Groq), озвучка реплик голосами ElevenLabs (`off`, `conclusions`, `all`) и отдельные темы в Telegram-боте с текстом и голосовыми сообщениями.
- **Встроенный MCP-сервер (`POST /mcp`):** полное управление Оракулом из Claude Code, Cursor, Codex и любого MCP-клиента — выбор и генерация персонажей, назначение моделей и глубины мышления под каждое кресло, чтение скрытых рассуждений и поднятых рук, пересадка участников между раундами и управление озвучкой.

### Быстрый запуск

Нужны Docker с Compose v2, OpenSSL и оболочка `sh` (Linux, macOS или WSL). В корне репозитория выполните:

```sh
sh setup.sh
```

Откройте [localhost:8788](http://localhost:8788) и введите пароль `ORACUL_ACCESS_PASSWORD` из `backend/.env`. Telegram-бот, домен и локальный PHP не требуются. Повторный запуск сохраняет настройки и базу.

1. Откройте **Провайдеры** → **+ OpenRouter** (или другой OpenAI-совместимый сервис) и вставьте свой API-ключ. Укажите ID моделей по одному в строке или оставьте список пустым для автозагрузки каталога, затем нажмите **Сохранить**.
2. Назначьте персонажей, модели и при необходимости глубину размышлений (`🧠 По умолч.` … `max`) для каждого кресла. Введите вопрос и нажмите **Запустить Совет**.
3. Между раундами можно менять модели и персонажей за столом, вести приватные беседы один на один (**🔒 Лично**), запрашивать **Подвести итог** от каждого участника и **Итог стола** от Оракула. Озвучка ElevenLabs, распознавание речи Groq и веб-поиск Exa/Parallel подключаются по желанию в том же окне «Провайдеры». Расходы в интерфейсе — расчётная оценка.

### Подключение через MCP (`POST /mcp`)

В Оракул встроен stateless Streamable HTTP MCP-сервер на `/mcp` (протоколы `2026-07-28` и `2025-11-25` / `2025-06-18` / `2025-03-26`). По умолчанию он **выключен**, пока в `backend/.env` не задан `MCP_KEY_SHA256` (для серверных вызовов нужен `ORACUL_KEYS_MODE=server` или серверный `LLM_BASE_URL`).

Сгенерируйте секретный Bearer-ключ, запишите в `backend/.env` только его SHA-256 хеш и перезапустите контейнер:

```sh
mcp_key=$(openssl rand -hex 32)
mcp_hash=$(printf '%s' "$mcp_key" | openssl dgst -sha256 -r | awk '{print $1}')
sed -i.bak "s/^MCP_KEY_SHA256=.*/MCP_KEY_SHA256=$mcp_hash/" backend/.env && rm -f backend/.env.bak
docker compose up -d --wait
printf 'MCP Bearer-ключ (сохраните в MCP-клиенте): %s\n' "$mcp_key"
```

Добавьте сервер в конфигурацию вашего MCP-клиента (`http://localhost:8788/mcp` локально или `https://ваш-домен/mcp` за HTTPS):

```json
{
  "mcpServers": {
    "oracul": {
      "type": "http",
      "url": "http://localhost:8788/mcp",
      "headers": {
        "Authorization": "Bearer <ВАШ_MCP_КЛЮЧ>"
      }
    }
  }
}
```

<details>
<summary>Инструменты MCP и защита</summary>

- `catalog_get` — доступные модели (`providerId::model`), уровни `reasoning_effort`, сферы вопросов, голоса ElevenLabs и 84 готовых персонажа (с опцией `include_prompts`).
- `persona_generate` — исследование любого реального, исторического или вымышленного человека и генерация готовой карточки персонажа.
- `council_create` — запуск нового совета (2–8 кресел) со свободным выбором персонажей (из пресетов, со своим `persona_prompt` или с `auto_generate: true`), модели и `reasoning_effort` на каждое кресло. По умолчанию для MCP-комнат: `telegram: true` (если включён режим Telegram), `voice_mode: "off"`, `web_search: true`.
- `council_read` — чтение статуса стола, поднятых рук и намерений, всех реплик, внутренних рассуждений моделей (`reasoning`, по умолчанию включено), личных переписок 1-на-1, поисковых запросов, статусов озвучки и оценки стоимости.
- `council_seats_update` — изменение состава стола между раундами: смена модели, `reasoning_effort`, голоса, системного промпта, замена персонажа или добавление/удаление кресел.
- `council_action` — реплика всему столу (`message`), публичный или приватный вопрос конкретному креслу (`reply`: `public` / `private_full` / `private_own`), вынос ответа из личного чата в общий стол (`share`), дополнительный раунд спора (`continue`), личные итоги (`summaries`), финальный синтез Оракула (`synthesis` с выбором `oracle_model` и `oracle_reasoning_effort`), остановка (`stop`) и смена настроек комнаты (`settings`).
- `council_voice` — переключение `voice_mode`, постановка реплик в очередь озвучки ElevenLabs (с отправкой голосовых в Telegram, если бот подключён) и прямое получение готового MP3 в base64 (`download_message_id`).
- `db_schema`, `db_query` — чтение структуры и данных MySQL в транзакции `READ ONLY` (таблицы токенов входа `oracul_login_token` и зашифрованных ключей `oracul_user_secret` скрыты всегда).

**Безопасность:** сервер хранит только `MCP_KEY_SHA256`. Три неверных ключа с одного IP блокируют доступ к `/mcp` для этого IP на 24 часа, четвёртая ошибка банит IP навсегда (`var/data/mcp/blocks.json` в томе `app_data`). Запросы с чужим `Origin` отклоняются. В режиме `telegram` MCP работает от имени владельца из `ORACUL_MCP_OWNER_ID` (или первого ID в `ORACUL_ADMIN_TG_IDS` / `ORACUL_ALLOWED_TG_IDS`).

</details>

### Хранение данных и Telegram-режим

По умолчанию (`ORACUL_AUTH_MODE=local`) это личный экземпляр с паролем на `127.0.0.1:8788`. В режиме `ORACUL_KEYS_MODE=server` ключи провайдеров шифруются в MySQL через libsodium (`APP_SECRET` нужен для расшифровки — храните оба `.env` и резервную копию базы в надёжном месте). Остановка: `docker compose stop`, обновление и применение настроек: `docker compose up -d --build --wait`. Том базы данных `database` удалять нельзя, если нужна история обсуждений.

Для работы через Telegram-бота с отдельными топиками на каждый совет и входом для нескольких пользователей настройте HTTPS-прокси на порт `8788`, включите темы в личных сообщениях бота у `@BotFather`, заполните `ORACUL_AUTH_MODE=telegram`, `ORACUL_PUBLIC_URL`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME` и `ORACUL_ALLOWED_TG_IDS` (при открытом доступе `*` используйте `ORACUL_KEYS_MODE=browser`), затем выполните `docker compose up -d --wait` и `docker compose exec -u www-data app php bin/console oracul:telegram-setup`.
