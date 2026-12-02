# Деплой на alwaysdata (Free, 256 МБ)

Коротко: на alwaysdata **нет Docker** (он только на Private Cloud), а на тарифе **Free**
запрещены фоновые *Services*. Поэтому локальная архитектура из `start.sh`
(4 контейнера + постоянный `bin/worker` + WebSocket-сервис) туда не встанет.

Проект уже адаптирован: один PHP-сайт + managed PostgreSQL + cron-задача.
Все модели остаются **бесплатными** (`:free` на OpenRouter), локальных моделей в памяти нет,
пиковое потребление — десятки МБ.

---

## Что изменилось в коде (по сравнению с Docker-запуском)

| Было (Docker / Plus) | Стало (alwaysdata Free) |
| --- | --- |
| Python-сервис `/extract` (uvicorn) | `EXTRACTOR_MODE=local` — чистый PHP: `smalot/pdfparser` для PDF, `ZipArchive`/встроенный ZIP-ридер для DOCX |
| `vector(640)` + HNSW (pgvector) | **Оставляем**, если отметить `pgvector` при создании БД. Иначе `schema:bootstrap` создаёт `embedding text` + точный косинус на PHP |
| WebSocket-сервис `rapord-ws` | `LIVE_MODE=poll` — браузер раз в 5 с делает `GET /admin/snapshot` |
| Постоянный `bin/worker` | `bin/console queue:run 20` в cron раз в минуту |

Локальный `./start.sh` продолжает работать как прежде (режимы по умолчанию
`EXTRACTOR_MODE=python`, `LIVE_MODE=ws`, pgvector). Переключение — только через `.env`.

> pgvector **рекомендуется**: отметьте его галочкой при создании БД, и
> `schema:bootstrap` применит обычные миграции (`vector(640)` + HNSW). Если галочку
> не поставить, команда сама создаст text-схему с PHP-поиском — рабочий фолбэк.
> Выбор делается один раз, автоматически, по наличию расширения; в рантайме тип
> колонки определяется через `Database::hasVectorColumn()`, так что включить
> pgvector позже (уже после text-схемы) безопасно: приложение продолжит писать
> и искать по тексту, пока вы не пересоздадите схему. На 136 чанках разница
> незаметна, на тысячах — pgvector заметно экономит CPU/RAM.

---

## 1. Подготовка аккаунта

Понадобится: имя аккаунта `[account]`, SSH-доступ, тариф Free.

1. **Web → Sites → Add a site**
   - Address: `[account].alwaysdata.net` (на Free свой домен нельзя).
   - Type: **PHP**, версия **8.3** (или новее из списка).
   - Root directory: `/home/[account]/rapord/app/public` — **создайте её по SSH**,
     админка сама каталог не создаёт.
   - Включите **SSL** (Let's Encrypt) и редирект HTTP → HTTPS.
2. **Databases → PostgreSQL → Add a database**
   - Запомните имя БД, пользователя и пароль. Хост всегда
     `postgresql-[account].alwaysdata.net`, порт `5432` (порт `5433` — pgBouncer).
   - Locale оставьте `en_US.UTF-8` (UTF-8 нужен для кириллицы).
   - В блоке **Extensions** отметьте **только `pgvector`** — больше ничего не нужно.
     Он даёт `vector(640)` + HNSW-индекс, поиск выполняется силами PostgreSQL,
     а не в PHP (экономит RAM/CPU на тарифе 256 МБ).
   - Остальные модули (`pgcrypto`, `pg_trgm`, `hstore`, `citext`, `PostGIS` и т.д.)
     **не включайте**: `gen_random_uuid()` встроен в ядро PostgreSQL 13+, а типов
     и индексов из этих расширений приложение не использует.
   - Если `pgvector` не отметить — ничего не сломается: `schema:bootstrap`
     создаст схему с `embedding text` и точным косинус-поиском на PHP (см. ниже).
3. **Environment** (меню аккаунта): выберите PHP 8.3 по умолчанию — его же
   используют cron-задачи.
4. Включите PHP-расширения, если выключены: `pdo_pgsql`, `mbstring`, `fileinfo`,
   `iconv`, `zlib`. `zip` **не обязателен** (есть встроенный ZIP-ридер), но если
   доступен — DOCX обработается им.
5. В настройках PHP (`php.ini`) выставьте `upload_max_filesize=16M`,
   `post_max_size=17M`, `memory_limit=128M` (согласуйте с `UPLOAD_MAX_MB=15`).

---

## 2. Заливка файлов

По SSH (или через SFTP/гит):

```sh
cd /home/[account]
mkdir -p rapord
# вариант с git:
git clone <your-repo-url> rapord
cd rapord/app

# Создайте .env из шаблона (НЕ коммитьте его)
cp ../.env.alwaysdata.example .env
chmod 600 .env
```

> Если заливаете архивом, не забудьте `app/public/.htaccess` (скрытый файл).

Структура, которая должна получиться:

```
/home/[account]/rapord/
├── .env.alwaysdata.example
├── app/
│   ├── .env                 # ваши секреты, создаёте сами
│   ├── bin/console
│   ├── composer.json
│   ├── composer.lock
│   ├── db/alwaysdata_schema.sql
│   ├── public/
│   │   ├── .htaccess        # front controller
│   │   ├── index.php
│   │   └── assets/
│   ├── src/
│   ├── vendor/              # если не ставите Composer на хосте
│   └── var/sessions/        # создастся автоматически
└── storage/uploads/         # НЕ внутри public/
```

### Composer-зависимости

Два варианта:

**A. Залить готовый `vendor/`** (проще, `vendor/` в git не хранится):

```sh
# на локальной машине, где есть Docker
cd rapord/app
docker run --rm -v "$PWD":/app -w /app rapord-app:dev \
  composer install --no-dev --optimize-autoloader
# затем скопируйте app/vendor/ на хост
```

**B. Поставить на хосте** (alwaysdata предоставляет Composer):

```sh
cd /home/[account]/rapord/app
composer install --no-dev --optimize-autoloader
```

Ключевая зависимость для Free — `smalot/pdfparser` (чистый PHP, без бинарников).
Python/`ml/` и `start.sh` на хост **не нужны** — можете их не заливать.

---

## 3. `.env`

Откройте `app/.env` и замените плейсхолдеры (полный список с пояснениями —
в `.env.alwaysdata.example`):

```ini
APP_ENV=production
APP_URL=https://[account].alwaysdata.net
DATABASE_URL=postgres://[account]_[dbuser]:[dbpassword]@postgresql-[account].alwaysdata.net:5432/[account]_[dbname]
STORAGE_PATH=/home/[account]/rapord/storage/uploads

EXTRACTOR_MODE=local
LIVE_MODE=poll
SNAPSHOT_INTERVAL_MS=5000

EMBEDDING_MODEL=nvidia/nemotron-3.5-embed-1b:free
EMBEDDING_DIM=640
EMBEDDING_API_KEY=            # пусто = взять LLM_API_KEY
LLM_MODEL=nvidia/nemotron-3.5-lightning:free
LLM_API_KEY=sk-or-v1-...     # один ключ OpenRouter на всё

UPLOAD_MAX_MB=15
ADMIN_PASSWORD_HASH=         # заполните следующей командой
```

Пароль администратора:

```sh
cd /home/[account]/rapord/app
php bin/console admin:hash 'ваш-пароль'
# вставьте вывод в ADMIN_PASSWORD_HASH=... (кавычки не нужны)
```

> Переменные можно задать и в админке alwaysdata (**Environment variables**
> сайта/задачи) вместо `.env` — process environment имеет приоритет.
> Удобно для секретов: тогда `.env` можно не создавать вовсе.
> `bin/console` и `bin/worker` тоже читают process env.

---

## 4. Схема БД и администратор

**Важно:** используйте `bin/console schema:bootstrap` — она сама решит, какую
схему применить, по наличию расширения `vector` (галочка из шага 1). Не вызывайте
`migrate` вручную: пользователь БД на alwaysdata не имеет прав `CREATE EXTENSION`,
поэтому без галочки `pgvector` он упадёт с подсказкой использовать `schema:bootstrap`.
(Локально в Docker `start.sh` вызывает `migrate` — там пользователь superuser и
первая миграция сама создаёт расширение.)

```sh
cd /home/[account]/rapord/app
php bin/console schema:bootstrap     # pgvector -> миграции; без него -> embedding text
php bin/console admin:bootstrap      # создаёт/обновляет админа из ADMIN_PASSWORD_HASH
php bin/console storage:prepare      # каталоги для загрузок
php bin/console health               # проверка
```

Ожидаемый вывод `health` (если `pgvector` отметили):

```
database: ok (postgres://...postgresql-[account].alwaysdata.net:5432/...)
documents: 0
chunks: 0
embeddings: nvidia/nemotron-3.5-embed-1b:free (640d)
llm: nvidia/nemotron-3.5-lightning:free
extractor: local (PHP)
live updates: poll
pgvector extension: yes
embedding column: vector(640) + HNSW
```

Без галочки последние две строки будут `no` и `text (PHP cosine search)` — это
тоже рабочий вариант. `schema:bootstrap` идемпотентен — повторный запуск безопасен.

---

## 5. Cron-задача вместо воркера

**Advanced → Scheduled tasks → Add a task**:

- Type: **Command**
- Value:
  ```sh
  php /home/[account]/rapord/app/bin/console queue:run 20
  ```
- Frequency: **Every 1 minute** (минимум на alwaysdata).
- Environment: SSH / PHP 8.3 (версия из меню **Environment**).

Как это работает:

- за один запуск обрабатываются все `pending`-задачи, но не дольше 20 секунд
  (alwaysdata шлёт `SIGTERM`, а через 30 с `SIGKILL` — команда укладывается заранее);
- `pg_try_advisory_lock` не даёт двум запускам работать одновременно;
  если предыдущая задача ещё идёт, alwaysdata всё равно пропустит новую;
- зависшие `reserved`-задачи от убитого процесса освобождаются через 120 с;
- логи: `/home/[account]/admin/logs/jobs/`.

Проверить вручную:

```sh
php bin/console queue:run 20
php bin/console queue:stats
php bin/console documents:list
```

> Индексация документа = 1 HTTP-запрос к бесплатному embeddings API + 1 ответ LLM
> при вопросе. На Free-квотах OpenRouter возможны rate limits (HTTP 429) — джоба
> уйдёт в retry (30/120/480 с) и поднимется следующим запуском cron.

---

## 6. Проверка деплоя

1. `https://[account].alwaysdata.net/healthz` → `{"status":"ok"}`.
2. `https://[account].alwaysdata.net/admin/login` → форма входа, пароль из шага 3.
3. Загрузите небольшой **PDF с текстовым слоем** (не скан) через «База знаний».
   Статус сменится `В очереди → Индексируется → В базе знаний` в течение ~1 минуты
   (обновления приходят polling'ом, без WebSocket).
4. Создайте чат, отметьте документ, откройте ссылку и задайте вопрос.
   В ответе должны быть `[0]` и блок «Источники».

Диагностика:

| Симптом | Причина / действие |
| --- | --- |
| 500 / `composer dependencies are missing` | не залит `vendor/` или не выполнен `composer install` |
| `could not translate host name "db"` | не задан `DATABASE_URL`; проверьте `.env` / Environment variables |
| `curl`/embedding ошибки в логах | `LLM_API_KEY` пуст или OpenRouter отклонил ключ; `EMBEDDING_API_KEY` при пустом берёт его же |
| Документ висит «В очереди» | не создана cron-задача или она падает; смотрите `admin/logs/jobs/` |
| `В файле не найден текст` | это скан без текстового слоя. OCR на Free недоступен — распознайте PDF заранее (например, локально через `ocrmypdf`) и загрузите снова |
| `PDF больше 20 МБ` | уменьшите файл / `UPLOAD_MAX_MB` |
| Статусы не обновляются | проверьте, что `LIVE_MODE=poll`, а в HTML есть `data-ws-config` с `"mode":"poll"` |

Логи приложения пишутся в `error_log` (доступны в **Logs** админки).

---

## 7. Ограничения, о которых стоит знать

- **Сайт засыпает через 30 минут простоя** (Free). Первый запрос после сна
  будет медленнее; polling админки держит сайт активным, пока вкладка открыта.
- **256 МБ RAM / 1/4 CPU / 1 ГБ диска.** Никаких локальных моделей:
  эмбеддинги и ответы приходят по HTTPS с OpenRouter, в памяти живёт только
  один PDF во время разбора (~18 МБ на файл 0,7 МБ).
- **OCR сканов не работает** (нет Tesseract и нельзя держать сервис).
  Текстовые PDF и DOCX — работают.
- **Поиск O(N) по чанкам в PHP** — только если не отметили `pgvector` при
  создании БД. С отмеченным расширением используется HNSW-индекс в PostgreSQL,
  и это ограничение не действует. На Free галочка `pgvector` доступна.
- **Свой домен и фоновые сервисы** — только на Plus и старше. На Free адрес
  вида `[account].alwaysdata.net`.
- Все модели бесплатные: `nvidia/nemotron-3.5-embed-1b:free` (640d) и
  `nvidia/nemotron-3.5-lightning:free`. Не меняйте их по отдельности: векторы
  запроса и документов должны быть из одной модели. При смене — обязательно
  `php bin/console documents:reindex`.

---

## 8. Обновление кода

```sh
cd /home/[account]/rapord
git pull                       # или залейте новый архив
cd app
composer install --no-dev --optimize-autoloader   # если менялся composer.json
php bin/console health
# миграции для Free не нужны: схема создаётся один раз schema:bootstrap
```

`start.sh`, `ml/`, `docker/` на alwaysdata не используются; изменения в них
на деплой не влияют.
