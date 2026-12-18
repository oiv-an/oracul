# Oracul — AI roundtable

[Русский ↓](#русский) · Self-hosted · PHP 8.4 / Symfony / React / MySQL

Ask one question of 2–8 simulated guests. Each guest answers independently before seeing the others’ arguments. They can challenge each other, pass, answer follow-ups or produce a final joint recommendation. Choose among 84 preset personas, invite a custom guest, and assign a different provider and model to every seat. The interface and council prompts are currently in Russian. Simulations do not represent the actual people’s views.

## Run locally

Requires Docker with Compose v2 (`--wait` support), a POSIX shell and OpenSSL. Run from the repository root on Linux, macOS or WSL:

```sh
sh setup.sh
```

Open [localhost:8788](http://localhost:8788). Copy the generated `ORACUL_ACCESS_PASSWORD` from `backend/.env` into the login form. No Telegram account, domain or host PHP installation is required. The installer creates missing secrets, builds the frontend and backend, starts MySQL, applies migrations and starts the queue worker. Re-running it preserves your configuration and data.

1. Open **Провайдеры** → **+ OpenRouter** or another compatible service. Enter your own API key. Model usage can cost money; more seats and rounds mean more calls.
2. Enter chat model IDs, one per line, or leave the list empty to fetch the provider’s catalogue. **Проверить каталог** requests the model list; it does not test chat. Some services require manual IDs. Use **Сохранить**.
3. Choose guests and models. For a first run, try two guests and one round. Enter a question and select **Запустить Совет**. Use **Подвести итог** for individual summaries and **Итог стола** for a synthesis.

Chat uses the OpenAI-compatible Chat Completions protocol. Presets are endpoint shortcuts, not guarantees that every model supports this protocol or tool calling. For additional trusted HTTPS endpoints add exact comma-separated base URLs without trailing slashes to `ORACUL_PROVIDER_URLS`. An optional `LLM_BASE_URL` + `LLM_API_KEY` provides an extra server catalogue for a local owner or Telegram admins only. `ORACUL_MODEL_FILTER` restricts that catalogue with a regular expression. A removed provider cannot answer in its old rooms; keep its entry and update the key instead.

Optional: ElevenLabs for speech, Groq for transcription, Exa and Parallel for web search. The text council only needs a chat provider. Cost figures use estimates based on OpenRouter’s public catalogue and configured rates, not actual invoices.

## Privacy and operation

- Default `local` authentication is one password-protected owner, **not** a multi-user public login. Keep the loopback binding. If placing this behind a proxy, use HTTPS and rate-limit login. Use a separate database for a separate installation.
- `ORACUL_KEYS_MODE=server`: each account’s provider settings are encrypted in MySQL with libsodium secretbox. Keep `APP_SECRET` private and backed up separately; replacing it makes existing settings unreadable. The server decrypts credentials to make requests. Empty key fields preserve a stored key only for the same provider ID and URL.
- `ORACUL_KEYS_MODE=browser`: non-admin keys are held in browser storage, sent to the server with requests, not saved in the vault. Work pauses after outstanding requests finish when the page closes. Use a trusted browser and server, never log headers or bodies, and enter keys again in a different browser. Admins retain server mode.
- Room history is stored in MySQL. Providers receive the relevant prompts, messages, searches or audio. Do not send sensitive information to untrusted providers. Avoid sharing the browser profile. Rotate `ORACUL_SESSION_SALT` to invalidate sessions.
- Keep both `.env` files and the MySQL volume private. Use `docker compose stop` to stop, `docker compose up -d --build --wait` to resume or apply configuration changes. **Do not remove the database volume** if you need your history. The generated password and keys are not recoverable from Git.

## Optional Telegram login

Use a dedicated bot and an HTTPS reverse proxy to port 8788. Enable topics for private chats on the bot. Set `ORACUL_AUTH_MODE=telegram`, `ORACUL_PUBLIC_URL` (your HTTPS origin), `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME` (without @), and `ORACUL_ALLOWED_TG_IDS` (comma-separated numeric IDs) in `backend/.env`. Only set `ORACUL_ADMIN_TG_IDS` for trusted administrators. For open registration use `ORACUL_ALLOWED_TG_IDS=*` together with browser mode. Recreate the app and configure the bot:

```sh
docker compose up -d --wait
docker compose exec -u www-data app php bin/console oracul:telegram-setup
```

This changes the bot’s webhook and menu. Open the bot and use `/start` or `/login`. Do not reuse a production bot configured for another app.

## Русский

Оракул — круглый стол из 2–8 ИИ-персонажей. Сначала каждый отвечает самостоятельно, затем участники видят аргументы других, спорят или пропускают ход. Доступны 84 готовых персонажа и создание своих. Это симуляция, а не реальные высказывания людей.

**Запуск:** нужны Docker с Compose v2, OpenSSL и оболочка sh (Linux, macOS или WSL). В корне проекта выполните `sh setup.sh`. Откройте [localhost:8788](http://localhost:8788) и введите пароль из `ORACUL_ACCESS_PASSWORD` в `backend/.env`. Бот и домен не нужны. Повторный запуск сохраняет настройки и историю.

1. В «Провайдерах» добавьте OpenRouter или другой совместимый сервис, введите свой ключ. Укажите модели по одной в строке или оставьте поле пустым для автоматической загрузки. «Проверить каталог» проверяет список моделей, а не генерацию. Нажмите «Сохранить».
2. Выберите по модели для каждого места. Для первого запуска хватит двух участников и одного круга. Задайте вопрос и нажмите «Запустить Совет». Можно уточнить ответ, попросить личные итоги участников или общий вывод.
3. Озвучка ElevenLabs, распознавание Groq и поиск Exa/Parallel подключаются отдельно. Сервисы могут брать плату за запросы. Расходы в интерфейсе — оценка.

По умолчанию это личный экземпляр с паролем, доступный только с этого компьютера. В режиме `server` ключи хранятся в MySQL в зашифрованном виде. Сохраните оба файла окружения и резервную копию базы. Без исходного `APP_SECRET` расшифровать ключи не получится. Остановка: `docker compose stop`. Перезапуск после изменения настроек: `docker compose up -d --build --wait`.

Для нескольких пользователей настройте отдельного Telegram-бота с темами и HTTPS по инструкции выше. При открытом доступе включите режим `browser`: у пользователей, кроме администраторов, ключи сохраняются в браузере и передаются серверу с запросами. Для продолжения обсуждения держите страницу открытой. На другом устройстве ключи нужно ввести заново. История остаётся в базе, а текст и аудио обрабатывают выбранные провайдеры.
