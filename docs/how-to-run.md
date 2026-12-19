# How to Run LacakWaskitha Locally

LacakWaskitha needs three long-running processes: the web server (with Vite), the queue worker, and Laravel Reverb. If the queue worker is not running, background work — including AI assistant replies and incident analysis — stays queued.

## Requirements

- PHP 8.5
- Composer
- Node.js and npm
- SQLite (default local database)

## First-time setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate:fresh --seed
```

Configure at least `OPENAI_API_KEY`, `OPENAI_URL`, and `OPENAI_MODEL` in `.env` for AI assistant replies and incident analysis.

## Run the services

Start each process in its own terminal:

```bash
# Terminal 1 — web server and Vite HMR
composer dev

# Terminal 2 — queue worker for ingestion, correlation, and AI agents
php artisan queue:work --queue=ingestion,correlation,agents --sleep=1 --tries=3 --timeout=60

# Terminal 3 — Laravel Reverb WebSocket server
php artisan reverb:start
```

Open `http://localhost:8000`.

## Troubleshooting

### AI assistant is stuck on “Queued — assistant is starting…”

This means the assistant message was saved and `RunAssistantMessageJob` was dispatched to the `agents` queue, but no queue worker picked it up.

Check whether a worker is running:

```bash
ps aux | grep "queue:work"
```

Start the documented worker if it is missing:

```bash
php artisan queue:work --queue=ingestion,correlation,agents --sleep=1 --tries=3 --timeout=60
```

You can inspect pending and failed jobs with:

```bash
php artisan tinker --execute="echo 'jobs='.DB::table('jobs')->count().' failed='.DB::table('failed_jobs')->count().PHP_EOL;"
```

While the worker is running, an assistant reply should transition from `PENDING` to `RUNNING` to `COMPLETED` (or `FAILED` with the error shown in the chat). The frontend polls the conversation every 1.5 seconds until the reply reaches a terminal status.

If a single queued job needs to be processed once for debugging:

```bash
php artisan queue:work --queue=agents --once --tries=1 -v
```

Check `storage/logs/laravel.log` for assistant job errors.

### Production

Do not rely on a manually started worker in production. Run `php artisan queue:work --queue=ingestion,correlation,agents --sleep=1 --tries=3 --timeout=60` under a process supervisor (for example Supervisor or systemd) so it restarts after crashes and reboots.
