# Log shipper

`host_log_shipper.py` tails a host's logs and forwards each line to the
LacakWaskitha ingest API. It is the producer the SOC has been missing: the app
ingests by push, so without this nothing on a monitored host is ever seen.

```
collectors/
├── host_log_shipper.py
└── test_host_log_shipper.py
```

## Quick start

```bash
pip install requests

python3 collectors/host_log_shipper.py \
    --url https://soc.example.com/api \
    --token "$APP_AGENT_SECRET" \
    --host my-app-server \
    --source auth.log --source nginx.access.log
```

`--token` or `INGEST_TOKEN` is required; it is the value of `APP_AGENT_SECRET`
from the SOC's `.env` (on the server, `shared/.env`).

Use `--dry-run` first. It prints the exact JSON that would be sent and sends
nothing.

## Options

| Option           | Default                               | Meaning                                                    |
| ---------------- | ------------------------------------- | ---------------------------------------------------------- |
| `--url`          | `$INGEST_URL` → `$APP_URL` → local    | SOC base URL; `/api/telemetry/logs` is appended            |
| `--token`        | `$INGEST_TOKEN` → `$APP_AGENT_SECRET` | the ingest token                                           |
| `--host`         | `$INGEST_HOST` → hostname             | the `source_server` the logs are attributed to             |
| `--source`       | `auth.log`                            | repeatable; see below                                      |
| `--state`        | `collectors/shipper-state.json`       | resume state (byte offsets per file)                       |
| `--interval`     | `5`                                   | seconds between polls when there was nothing to read       |
| `--concurrency`  | `4`                                   | parallel sends per batch (the API is one line per request) |
| `--max-bytes`    | `8388608`                             | cap read per file per poll                                 |
| `--timeout`      | `10`                                  | per-request timeout in seconds                             |
| `--start-at-end` | off                                   | skip existing contents on first sight — use on a big log   |
| `--dry-run`      | off                                   | print what would be sent, send nothing                     |
| `-v`             | off                                   | debug logging                                              |

### `--source`

A bare name maps to its conventional Debian/Ubuntu path:

| Value              | Path                        | Server-side parser |
| ------------------ | --------------------------- | ------------------ |
| `auth.log`         | `/var/log/auth.log`         | AuthLogParser      |
| `nginx.access.log` | `/var/log/nginx/access.log` | NginxLogParser     |
| `kern.log`         | `/var/log/kern.log`         | SyslogParser       |
| `syslog`           | `/var/log/syslog`           | SyslogParser       |

Aliases (`auth`, `nginx`, `auth_log`, `nginx_access`, `kern`, `system`,
`system_log`) resolve to the same parsers. Anything else is refused before a
single request is made, because the API answers `422 Unsupported log source`.

A non-standard path is given as `PATH=SOURCE`:

```bash
--source /var/log/my-app/access.log=nginx.access.log
```

## Nginx error logs

The API accepts `nginx.access.log` as its nginx source, and
`NginxLogParser` handles both the access-log format and the error-log format.
Ship the error log by pointing it at the same source name:

```bash
--source /var/log/nginx/error.log=nginx.access.log
```

## Behaviour you can rely on

- **Resumable.** Byte offsets and inodes are persisted per file; a restart
  continues where it stopped and never replays.
- **Rotation-aware.** logrotate renames or truncates the file: the shipper
  detects the inode change or the shrink and reads the new file from the start.
- **At-least-once.** An offset advances only after the lines it covers are
  actually shipped. If a send fails, the bytes are read again on the next poll —
  so a line can be shipped twice, and never dropped. The ingest API assigns its
  own id per line, so a retry is not deduplicated server-side; keep the volume of
  failures low and this stays rare.
- **Never dies.** A failed poll backs off exponentially to 60s and keeps going.
  A shipper that exits on the first hiccup is worse than no shipper.
- **Clean shutdown.** `SIGTERM`/`SIGINT` (what systemd sends) finishes the
  in-flight batch, saves state, and exits.

## The server parses, not the client

Each request is `{"host": …, "source": …, "payload": "<one log line>"}`. The SOC
derives `event_type`, `severity`, `source_ip` and `metadata` from the line, so
this program does no parsing and cannot get the classification wrong. It adds
`timestamp` when the line carries a recognisable one, and otherwise lets the
server use its own clock — a wrong timestamp silently corrupts correlation
windows, so guessing is avoided.

## Deploying it

The deploy playbook does this for you: `ansible/playbook.yml` installs the
shipper on every deploy, so merging a change to `collectors/` on `main` puts it
on the server with the next deploy. No manual step.

What it does, in order:

1. installs `python3-requests` via apt (the shipper's only dependency),
2. copies `host_log_shipper.py` from the deployed release into
   `/opt/lacakwaskitha/collectors/`,
3. writes `/etc/lacakwaskitha/shipper.env` (mode `0600`) holding `INGEST_URL` and
   `INGEST_TOKEN` — the token is read from the app's own `shared/.env`, never
   committed,
4. installs and restarts the `log-shipper` systemd unit.

Knobs in `ansible/group_vars/all.yml`:

| Variable                  | Default                         | Meaning                                                         |
| ------------------------- | ------------------------------- | --------------------------------------------------------------- |
| `log_shipper_enabled`     | `true`                          | set `false` to not install the shipper at all                   |
| `log_shipper_url`         | `''` → derived                  | SOC URL; derived from `health_url`, else `https://<app_domain>` |
| `log_shipper_install_dir` | `/opt/lacakwaskitha/collectors` | where the script and its state live                             |
| `log_shipper_sources`     | `[auth.log, nginx.access.log]`  | becomes the unit's `--source` arguments                         |

If the install fails, the deploy **reports it loudly and continues** — the
application matters more than its telemetry — so read the deploy output for the
message rather than assuming it worked.

Checking it on the server:

```bash
systemctl status log-shipper
journalctl -u log-shipper -f     # what is being shipped, and any send failures
ls /opt/lacakwaskitha/collectors # host_log_shipper.py + shipper-state.json
```

## Running under systemd by hand

The unit the playbook installs is generated from
`ansible/templates/log-shipper.service.j2`. Its essential shape:

```ini
[Service]
Type=simple
EnvironmentFile=-/etc/lacakwaskitha/shipper.env
Environment=INGEST_HOST=this-host
WorkingDirectory=/opt/lacakwaskitha/collectors
ExecStart=/usr/bin/python3 /opt/lacakwaskitha/collectors/host_log_shipper.py \
    --source auth.log --source nginx.access.log
Restart=always
RestartSec=10
ReadWritePaths=/opt/lacakwaskitha/collectors
ReadOnlyPaths=/var/log/auth.log /var/log/syslog /var/log/kern.log /var/log/nginx
ProtectSystem=strict
NoNewPrivileges=true
```

Two things it relies on: `INGEST_TOKEN` must come from the environment file, not
the unit, so the secret stays out of the repository and out of `systemctl show`;
and the process must be able to **read host logs** — if you tighten
`ProtectSystem` or run as a user without log access, the shipper will run and ship
nothing, which looks exactly like a quiet server.

## Tests

```bash
python3 -m unittest discover -s collectors -v
```

31 tests, no network — the sender is injected. They cover the source mapping
(including refusing an unsupported one), event construction for auth/sudo/nginx
lines, timestamp extraction, partial-line handling, offset commit semantics
(nothing advances past an unshipped line), restart resume, rotation and
truncation, failure and retry accounting, and dry-run.

## Verifying it works

```bash
# 1. nothing sent, JSON printed
python3 collectors/host_log_shipper.py --dry-run --source /tmp/sample.log=auth.log

# 2. real send, then look at the SOC
python3 collectors/host_log_shipper.py --url http://localhost:8000 --token … --source /tmp/sample.log=auth.log --interval 1
```

Then check the SOC: the lines appear on `/logs`, and if enough of them match a
rule, an incident appears on `/incidents` and the agent runs against it.
