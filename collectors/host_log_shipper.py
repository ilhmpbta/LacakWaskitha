#!/usr/bin/env python3
"""Tail host log files and forward each line to the LacakWaskitha SOC.

The SOC ingests by push: POST /api/telemetry/logs, one line per request, with the
parsing done server side. This program is the missing producer — it tails a
monitored host's auth and nginx logs and ships them.

    python3 collectors/host_log_shipper.py \
        --url https://soc.example.com/api \
        --token "$APP_AGENT_SECRET" \
        --host my-app-server \
        --source auth.log --source nginx.access.log

Run with --help for the full option list. See collectors/README.md.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import logging
import os
import re
import signal
import socket
import sys
import threading
from concurrent.futures import ThreadPoolExecutor
from dataclasses import dataclass
from datetime import datetime, timezone
from glob import glob
from pathlib import Path

try:
    import requests
except ImportError:  # pragma: no cover - dependency guard
    print("Install the requests package first: pip install requests", file=sys.stderr)
    sys.exit(1)

LOG = logging.getLogger("host_log_shipper")

# The ingest API accepts a fixed set of source names; anything else is a 422.
# Each canonical name carries its conventional path on a Debian/Ubuntu host.
SOURCE_PATHS = {
    "auth.log": "/var/log/auth.log",
    "nginx.access.log": "/var/log/nginx/access.log",
    "kern.log": "/var/log/kern.log",
    "syslog": "/var/log/syslog",
}

# Sources with no location that can be assumed. Laravel's log lives in the
# application's storage directory, which is wherever the app was deployed, so a
# bare --source laravel.log would silently pick a path that does not exist.
REQUIRES_EXPLICIT_PATH = {"laravel.log"}

# Everything the API accepts, whether or not it has a conventional path.
KNOWN_SOURCES = set(SOURCE_PATHS) | REQUIRES_EXPLICIT_PATH

SOURCE_ALIASES = {
    "laravel": "laravel.log",
    "app": "laravel.log",
    "auth": "auth.log",
    "auth_log": "auth.log",
    "nginx": "nginx.access.log",
    "nginx_access": "nginx.access.log",
    "kern": "kern.log",
    "system": "syslog",
    "system_log": "syslog",
}

DEFAULT_STATE_PATH = Path(__file__).with_name("shipper-state.json")

# Syslog-style leading timestamps: "Dec 14 03:48:10" (no year).
SYSLOG_STAMP = re.compile(r"^([A-Z][a-z]{2}\s+\d{1,2}\s+\d{2}:\d{2}:\d{2})")
# Nginx access-log timestamps: 14/Dec/2026:03:48:10 +0000.
NGINX_STAMP = re.compile(r"\[(\d{2}/[A-Z][a-z]{2}/\d{4}:\d{2}:\d{2}:\d{2}\s+[+-]\d{4})]")
# journald / rsyslog high-precision leading timestamps, which is what a line
# written by `logger` on a modern Debian/Ubuntu host actually looks like:
# "2026-12-14T06:50:11.911277+00:00". Without this, every such line ships with
# no timestamp and the server stamps it with now(), so a file's whole history
# lands inside one correlation window and threshold rules fire spuriously.
JOURNALD_STAMP = re.compile(r"^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2}))")

STOP = threading.Event()


# --------------------------------------------------------------------------- #
# Pure helpers — unit tested without a network.
# --------------------------------------------------------------------------- #

def canonical_source(source: str) -> str:
    """Map an alias to a canonical source name, or raise for an unknown one."""
    name = SOURCE_ALIASES.get(source.strip().lower(), source.strip().lower())

    if name not in KNOWN_SOURCES:
        accepted = ", ".join(sorted(set(SOURCE_PATHS) | set(SOURCE_ALIASES)))
        raise ValueError(f"Unsupported log source {source!r}. Accepted: {accepted}")

    return name


def resolve_source(spec: str) -> tuple[str, str]:
    """Turn a --source value into a (path, source) pair.

    Accepts a bare name ("auth.log" -> /var/log/auth.log) or an explicit
    "path=name" pair ("/var/log/custom.log=nginx.access.log").
    """
    if "=" in spec:
        path, _, source = spec.partition("=")
        path = path.strip()
    else:
        source, path = spec.strip(), ""

    name = canonical_source(source)

    if not path and name in REQUIRES_EXPLICIT_PATH:
        accepted = ", ".join(sorted(SOURCE_PATHS))
        raise ValueError(
            f"{name} has no conventional path — give it explicitly as "
            f"PATH={name} (e.g. /var/www/app/storage/logs/{name}). "
            f"Conventional paths exist only for: {accepted}"
        )

    return (path or SOURCE_PATHS[name], name)


def parse_timestamp(line: str, year: int | None = None) -> str | None:
    """Best-effort ISO-8601 for a log line's own timestamp, else None.

    None lets the server use its own clock, which is the safe default: a wrong
    timestamp silently corrupts correlation windows.
    """
    match = NGINX_STAMP.search(line)
    if match:
        try:
            stamp = datetime.strptime(match.group(1), "%d/%b/%Y:%H:%M:%S %z")
            return _iso(stamp.astimezone(timezone.utc))
        except ValueError:
            return None

    # Already-ISO timestamps need no guessing at all, so take them verbatim.
    match = JOURNALD_STAMP.match(line)
    if match:
        return _iso_datetime(match.group(1))

    match = SYSLOG_STAMP.match(line)
    if match:
        # Syslog timestamps carry no year; the current year is the best guess.
        year = year or datetime.now(timezone.utc).year
        try:
            stamp = datetime.strptime(f"{match.group(1)} {year}", "%b %d %H:%M:%S %Y")
            return _iso(stamp.replace(tzinfo=timezone.utc))
        except ValueError:
            return None

    return None


def _iso(stamp: datetime) -> str:
    # timespec is explicit: datetime.isoformat() silently drops a zero
    # microsecond field, so timestamps would alternate between two shapes for no
    # reason a reader could predict.
    return stamp.isoformat(timespec="microseconds").replace("+00:00", "Z")


def _iso_datetime(value: str) -> str | None:
    """Normalise an already-ISO timestamp to a Z-suffixed UTC string."""
    text = value.strip()

    if text.endswith("Z"):
        text = f"{text[:-1]}+00:00"

    try:
        stamp = datetime.fromisoformat(text)
    except ValueError:
        return None

    if stamp.tzinfo is None:
        stamp = stamp.replace(tzinfo=timezone.utc)

    return _iso(stamp.astimezone(timezone.utc))


def build_event(host: str, source: str, line: str, year: int | None = None) -> dict[str, str]:
    """Build one ingest request body. The server derives everything else."""
    event: dict[str, str] = {
        "host": host,
        "source": source,
        "payload": line,
    }
    stamp = parse_timestamp(line, year)
    if stamp is not None:
        event["timestamp"] = stamp

    return event


def line_identity(path: str, line_number: int) -> str:
    """Stable id for a line, for our own logs.

    The ingest API assigns its own id, so this is never sent — it exists so a
    retried line can be recognised in the output rather than silently
    double-shipped.
    """
    return hashlib.sha256(f"{path}:{line_number}".encode()).hexdigest()[:16]


# --------------------------------------------------------------------------- #
# File tailing
# --------------------------------------------------------------------------- #

@dataclass(frozen=True)
class TailRead:
    """One read from a file: the complete lines and where the next read starts."""

    lines: list[tuple[int, str]]
    offsets: list[int]  # byte offset immediately after the line at the same index
    base_offset: int
    inode: int
    device: int
    rotated: bool

    @property
    def end_offset(self) -> int:
        return self.base_offset + (self.offsets[-1] if self.offsets else 0)


def split_complete_lines(chunk: bytes) -> tuple[list[bytes], list[int]]:
    """Split a byte chunk into whole lines and where each line ends.

    A trailing partial line is left unread so the next poll can complete it, so
    the caller can commit exactly as far as it has shipped.
    """
    pieces = chunk.split(b"\n")
    pieces.pop() if pieces else None  # the trailing remainder, never a whole line
    remainder = chunk.split(b"\n")[-1]

    offsets: list[int] = []
    position = 0
    for piece in pieces:
        position += len(piece) + 1
        offsets.append(position)

    return pieces, offsets


class FileTail:
    """Reads newly appended lines from one file, resumable across restarts.

    State advances only when the caller reports success, so a failed send is
    retried rather than dropped. Rotation (inode change or truncation) restarts
    from the beginning of the new file.
    """

    def __init__(self, path: str, source: str, start_at_end: bool = False):
        self.path = path
        self.source = source
        # The file this tail is actually reading, which for a glob is whichever
        # match is newest. State is keyed on the pattern, not the file, so a
        # rotation to a new file reads that file from the beginning.
        self._resolved: str | None = None
        self._start_at_end = start_at_end
        self._primed = not start_at_end
        self.offset = 0
        self.line_number = 0
        self.inode: int | None = None
        self.device: int | None = None

    def _current_file(self) -> str | None:
        """Resolve a glob pattern to its newest match, or return the path.

        Log rotation renames files, so the newest match is the live one. A
        pattern that matches nothing means the log has not been written yet,
        which is not an error. A literal path is returned unchanged whether or
        not it exists — the open below decides that.
        """
        if not any(char in self.path for char in "*?["):
            return self.path

        matches = glob(self.path)

        if not matches:
            return None

        return max(matches, key=os.path.getmtime)

    def restore(self, state: dict) -> None:
        """Resume from a saved position, if the file has one.

        save_state() writes an entry for every tail as soon as any tail ships a
        line, so a file that has never been read still has one: offset zero and
        no inode. Treating that placeholder as a position resumes at byte zero
        and re-sends the whole file — 25,000 lines were re-ingested that way
        after a restart on a live host, which is what --start-at-end exists to
        prevent.

        A real position has one of two shapes: committed, which records the
        inode together with the offset, or primed at the end of the file before
        anything was sent, which has no inode but a non-zero offset. Only zero
        with no inode is a placeholder, and it is ignored so the tail primes
        itself again.
        """
        if state.get("inode") is None and int(state.get("offset", 0)) == 0:
            return

        self.offset = int(state.get("offset", 0))
        self.line_number = int(state.get("line_number", 0))
        self.inode = state.get("inode")
        self.device = state.get("device")
        self._primed = True

    def state(self) -> dict:
        return {
            "offset": self.offset,
            "line_number": self.line_number,
            "inode": self.inode,
            "device": self.device,
        }

    def _rotated(self, stat: os.stat_result) -> bool:
        if self.inode is None:
            return False
        if self.inode != stat.st_ino or self.device != stat.st_dev:
            return True

        return stat.st_size < self.offset

    def read(self, max_bytes: int) -> TailRead | None:
        """Read up to max_bytes of complete new lines. Does not advance state.

        The one exception is the first sight of a file under --start-at-end,
        where skipping the existing contents is the whole point, so the primed
        position is remembered here rather than left to be re-derived.
        """
        target = self._current_file()

        if target is None:
            return None

        if self._resolved is not None and self._resolved != target:
            LOG.info(
                "%s now resolves to %s; reading the new file from the beginning",
                self.path,
                target,
            )
            self.offset = 0
            self.line_number = 0
            self.inode = None
            self.device = None
            self._primed = True

        try:
            with open(target, "rb") as handle:
                stat = os.fstat(handle.fileno())
                rotated = self._rotated(stat)

                if rotated:
                    base_offset, base_line = 0, 0
                elif not self._primed:
                    base_offset, base_line = handle.seek(0, os.SEEK_END), 0
                    self.offset = base_offset
                    self._primed = True
                else:
                    base_offset, base_line = self.offset, self.line_number

                handle.seek(base_offset)
                chunk = handle.read(max_bytes)

            self._resolved = target

            pieces, offsets = split_complete_lines(chunk)
            lines = [
                (base_line + index + 1, piece.decode("utf-8", errors="replace").rstrip("\r"))
                for index, piece in enumerate(pieces)
            ]

            return TailRead(
                lines=lines,
                offsets=offsets,
                base_offset=base_offset,
                inode=stat.st_ino,
                device=stat.st_dev,
                rotated=rotated,
            )
        except FileNotFoundError:
            return None
        except OSError as error:
            LOG.warning("cannot read %s: %s", self.path, error)
            return None

    def commit(self, read: TailRead, up_to: int | None = None) -> None:
        """Advance persisted state after a successful send.

        `up_to` commits only the first N lines of the read, so a batch that was
        only partly shipped advances exactly as far as it shipped and the
        remainder is read again rather than lost.
        """
        count = len(read.lines) if up_to is None else max(0, min(up_to, len(read.lines)))

        if count:
            self.line_number = read.lines[count - 1][0]
            self.offset = read.base_offset + read.offsets[count - 1]

        self.inode = read.inode
        self.device = read.device
        self._primed = True


# --------------------------------------------------------------------------- #
# Shipping
# --------------------------------------------------------------------------- #

class Shipper:
    """One tail per source, batched and sent through a bounded thread pool."""

    def __init__(
        self,
        url: str,
        token: str,
        host: str,
        tails: list[FileTail],
        sender=None,
        state_path: Path = DEFAULT_STATE_PATH,
        interval: float = 5.0,
        concurrency: int = 2,
        max_bytes: int = 8 * 1024 * 1024,
        timeout: int = 10,
        dry_run: bool = False,
    ):
        self.url = url
        self.token = token
        self.host = host
        self.tails = tails
        self.sender = sender or self._http_send
        self.state_path = state_path
        self.interval = max(0.1, interval)
        self.concurrency = max(1, concurrency)
        self.max_bytes = max(1024, max_bytes)
        self.timeout = timeout
        self.dry_run = dry_run
        self.sent_total = 0
        self.failed_total = 0

    # -- transport --------------------------------------------------------- #

    def endpoint(self) -> str:
        return f"{self.url.rstrip('/')}/api/telemetry/logs"

    def _http_send(self, event: dict) -> tuple[int, str]:
        response = requests.post(
            self.endpoint(),
            json=event,
            headers={
                "Authorization": f"Bearer {self.token}",
                "Accept": "application/json",
            },
            timeout=self.timeout,
        )
        return response.status_code, response.text[:500]

    # -- sending ----------------------------------------------------------- #

    def _send_batch(self, tail: FileTail, read: TailRead) -> tuple[int, int]:
        """Send a batch concurrently; return (shipped prefix, failures).

        Delivery is at-least-once. Only the contiguous run of 2xx results is
        committed, so a failure never advances the offset past an unshipped line
        — the remainder is read again on the next poll.
        """
        if self.dry_run:
            for number, text in read.lines:
                event = build_event(self.host, tail.source, text)
                LOG.info(
                    "[dry-run] %s #%d %d bytes %s",
                    tail.path,
                    number,
                    len(event["payload"]),
                    json.dumps(event),
                )
            return len(read.lines), 0

        if not read.lines:
            return 0, 0

        statuses: list[int] = []
        with ThreadPoolExecutor(max_workers=self.concurrency) as pool:
            futures = [
                pool.submit(self.sender, build_event(self.host, tail.source, text))
                for _number, text in read.lines
            ]
            for index, future in enumerate(futures):
                try:
                    status, _body = future.result()
                except Exception as error:  # transport-level failure
                    status = 599
                    # Logged at WARNING, not DEBUG: a suppressed exception here is
                    # what made a total shipping outage look like an empty SOC.
                    LOG.warning(
                        "send raised for %s line %d (%s): %s: %s",
                        tail.path,
                        read.lines[index][0],
                        line_identity(tail.path, read.lines[index][0]),
                        type(error).__name__,
                        error,
                    )
                statuses.append(status)

        shipped = 0
        for status in statuses:
            if 200 <= status < 300:
                shipped += 1
                continue
            break

        failed = 0
        for index, status in enumerate(statuses):
            if 200 <= status < 300:
                continue
            failed += 1
            # 599 means "the request never produced a response" (connection
            # refused, DNS, TLS, timeout) rather than an HTTP status, so say so
            # instead of printing a port number that was never used.
            detail = "transport failure (see the raised warning above)" if status == 599 else f"HTTP {status}"
            LOG.warning(
                "send failed for %s line %d (%s): %s",
                tail.path,
                read.lines[index][0],
                line_identity(tail.path, read.lines[index][0]),
                detail,
            )

        self.sent_total += shipped
        self.failed_total += failed

        return shipped, failed

    def poll_once(self) -> bool:
        """One pass over every tail. Returns True when any line was read."""
        progressed = False

        for tail in self.tails:
            read = tail.read(self.max_bytes)
            if read is None or not read.lines:
                continue

            progressed = True
            shipped, _failed = self._send_batch(tail, read)

            # Commit only what shipped. Committing nothing at all on a total
            # failure matters for more than the offset: commit() also records the
            # file's inode, and stamping an inode we have not consumed would hide
            # a rotation that happened in the meantime.
            if shipped or self.dry_run:
                tail.commit(read, up_to=shipped)

            if shipped < len(read.lines):
                LOG.warning(
                    "%s shipped %d of %d lines; the rest are read again next poll",
                    tail.path,
                    shipped,
                    len(read.lines),
                )

            if not self.dry_run:
                self.save_state()

        return progressed

    # -- state ------------------------------------------------------------- #

    def load_state(self) -> None:
        if not self.state_path.exists():
            return
        try:
            stored = json.loads(self.state_path.read_text())
        except (OSError, ValueError) as error:
            LOG.warning("ignoring unreadable state file %s: %s", self.state_path, error)
            return

        for tail in self.tails:
            entry = stored.get(tail.path)
            if isinstance(entry, dict):
                tail.restore(entry)
                LOG.info("resuming %s at offset %d", tail.path, tail.offset)

    def save_state(self) -> None:
        payload = {tail.path: tail.state() for tail in self.tails}
        temporary = self.state_path.with_suffix(".tmp")
        try:
            self.state_path.parent.mkdir(parents=True, exist_ok=True)
            temporary.write_text(json.dumps(payload, indent=2))
            temporary.replace(self.state_path)
        except OSError as error:
            LOG.warning("could not save state to %s: %s", self.state_path, error)

    # -- main loop --------------------------------------------------------- #

    def run(self) -> None:
        self.load_state()
        LOG.info(
            "shipping %s to %s as %r (poll %.1fs, %d workers, cap %d bytes)",
            ", ".join(t.path for t in self.tails),
            self.endpoint() if not self.dry_run else "(dry-run)",
            self.host,
            self.interval,
            self.concurrency,
            self.max_bytes,
        )

        backoff = self.interval
        while not STOP.is_set():
            try:
                read_something = self.poll_once()
                backoff = self.interval
            except Exception as error:  # a shipper that dies is worse than none
                LOG.warning("poll cycle failed: %s", error)
                read_something = False
                backoff = min(backoff * 2, 60)

            # Only sleep when there was nothing to do; otherwise poll again at once
            # so the first request on a warm connection is not delayed.
            if not read_something:
                STOP.wait(backoff)

        self.save_state()
        LOG.info(
            "stopped cleanly — %d sent, %d failed", self.sent_total, self.failed_total
        )


# --------------------------------------------------------------------------- #
# CLI
# --------------------------------------------------------------------------- #

def build_parser() -> argparse.ArgumentParser:
    accepted = ", ".join(sorted(set(SOURCE_PATHS) | set(SOURCE_ALIASES)))
    parser = argparse.ArgumentParser(
        description="Tail host logs and forward them to the LacakWaskitha SOC.",
        epilog=f"accepted sources: {accepted}",
    )
    parser.add_argument(
        "--url",
        default=os.getenv("INGEST_URL", os.getenv("APP_URL", "http://localhost:8000")),
        help="SOC base URL (default: $INGEST_URL or $APP_URL)",
    )
    parser.add_argument(
        "--token",
        default=os.getenv("INGEST_TOKEN", os.getenv("APP_AGENT_SECRET")),
        help="the SOC's APP_AGENT_SECRET (default: $INGEST_TOKEN or $APP_AGENT_SECRET)",
    )
    parser.add_argument(
        "--host",
        default=os.getenv("INGEST_HOST", socket.gethostname()),
        help="name this server reports as (default: $INGEST_HOST or hostname)",
    )
    parser.add_argument(
        "--source",
        action="append",
        metavar="[PATH=]SOURCE",
        help="repeatable; e.g. auth.log or /var/log/custom.log=nginx.access.log",
    )
    parser.add_argument(
        "--state",
        type=Path,
        default=Path(os.getenv("SHIPPER_STATE", str(DEFAULT_STATE_PATH))),
        help="resume state file (default: %(default)s)",
    )
    parser.add_argument(
        "--interval", type=float, default=5.0, help="seconds between polls (default: %(default)s)"
    )
    parser.add_argument(
        # Two, not four: the SOC writes to SQLite, which serialises writers, so
        # extra parallelism produces lock contention and request timeouts rather
        # than throughput. Raise it only against a database that takes concurrent
        # writers.
        "--concurrency", type=int, default=2, help="parallel sends per batch (default: %(default)s)"
    )
    parser.add_argument(
        "--max-bytes",
        type=int,
        default=8 * 1024 * 1024,
        help="cap read per file per poll (default: %(default)s)",
    )
    parser.add_argument("--timeout", type=int, default=10, help="per-request timeout in seconds")
    parser.add_argument(
        "--start-at-end",
        action="store_true",
        help="skip the existing contents on first sight (useful for a huge log)",
    )
    parser.add_argument(
        "--dry-run", action="store_true", help="print what would be sent and send nothing"
    )
    parser.add_argument("-v", "--verbose", action="store_true", help="debug logging")
    return parser


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    logging.basicConfig(
        level=logging.DEBUG if args.verbose else logging.INFO,
        format="%(asctime)s %(levelname)-7s %(message)s",
        stream=sys.stderr,
    )

    if not args.token and not args.dry_run:
        LOG.error("no ingest token: pass --token or set INGEST_TOKEN / APP_AGENT_SECRET")
        return 2

    try:
        sources = args.source or ["auth.log"]
        tails = [
            FileTail(path, source, start_at_end=args.start_at_end)
            for path, source in (resolve_source(spec) for spec in sources)
        ]
    except ValueError as error:
        LOG.error("%s", error)
        return 2

    signal.signal(signal.SIGINT, _stop)
    signal.signal(signal.SIGTERM, _stop)

    Shipper(
        url=args.url,
        token=args.token,
        host=args.host,
        tails=tails,
        state_path=args.state,
        interval=args.interval,
        concurrency=args.concurrency,
        max_bytes=args.max_bytes,
        timeout=args.timeout,
        dry_run=args.dry_run,
    ).run()

    return 0


def _stop(*_signal_number) -> None:
    STOP.set()


if __name__ == "__main__":
    sys.exit(main())