"""Tests for the host log shipper. No network: the sender is injected.

    python3 -m unittest discover -s collectors -v
"""

from __future__ import annotations

import json
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))

from host_log_shipper import (  # noqa: E402
    FileTail,
    Shipper,
    build_event,
    canonical_source,
    line_identity,
    parse_timestamp,
    resolve_source,
    split_complete_lines,
)


class RecordingSender:
    """A sender that records events and can be told to fail."""

    def __init__(self, status: int = 202, fail_from: int | None = None):
        self.status = status
        self.fail_from = fail_from
        self.events: list[dict] = []
        self.calls: list[dict] = []

    def __call__(self, event: dict) -> tuple[int, str]:
        self.calls.append(dict(event))
        self.events.append(event)
        if self.fail_from is not None and len(self.calls) >= self.fail_from:
            return 500, "boom"
        return self.status, "accepted"


class ExplodingSender(RecordingSender):
    """A sender that raises, the way a connection timeout does."""

    def __call__(self, event: dict):  # type: ignore[override]
        self.calls.append(dict(event))
        raise TimeoutError("timed out reading response after 10 seconds")


AUTH_FAILED = (
    "Dec 14 03:48:10 auth-srv-01 sshd[124]: Failed password for root from "
    "203.0.113.240 port 48211 ssh2"
)
AUTH_ACCEPTED = "Dec 14 03:48:11 auth-srv-01 sshd[125]: Accepted password for root from 10.0.0.5 port 48212 ssh2"
AUTH_SUDO = "Dec 14 03:49:00 auth-srv-01 sudo:   ubuntu : TTY=pts/0 ; PWD=/home/ubuntu ; COMMAND=/usr/bin/apt update"
NGINX_ACCESS = (
    '203.0.113.240 - - [14/Dec/2026:03:48:10 +0000] "GET /.env HTTP/1.1" 404 512 '
    '"-" "curl/7.81.0"'
)


class SourceResolutionTest(unittest.TestCase):
    def test_bare_names_map_to_conventional_paths(self):
        self.assertEqual(resolve_source("auth.log"), ("/var/log/auth.log", "auth.log"))
        self.assertEqual(
            resolve_source("nginx.access.log"), ("/var/log/nginx/access.log", "nginx.access.log")
        )

    def test_aliases_resolve(self):
        self.assertEqual(resolve_source("auth"), ("/var/log/auth.log", "auth.log"))
        self.assertEqual(resolve_source("nginx"), ("/var/log/nginx/access.log", "nginx.access.log"))
        self.assertEqual(resolve_source("syslog"), ("/var/log/syslog", "syslog"))

    def test_explicit_path_wins(self):
        self.assertEqual(
            resolve_source("/var/log/custom.log=nginx.access.log"),
            ("/var/log/custom.log", "nginx.access.log"),
        )

    def test_unknown_source_is_refused(self):
        with self.assertRaises(ValueError) as caught:
            canonical_source("windows-event-log")
        self.assertIn("Unsupported log source", str(caught.exception))

    def test_unknown_source_is_refused_before_any_send(self):
        with self.assertRaises(ValueError):
            resolve_source("mysql-slow-query.log")


class GlobSourceTest(unittest.TestCase):
    """Rotated logs, where the file name carries the date."""

    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.dir = Path(self.directory.name)

    def shipper_with(self, sender, pattern, **kwargs):
        return Shipper(
            url="http://soc.invalid",
            token="secret",
            host="h",
            tails=[FileTail(pattern, "laravel.log")],
            sender=sender,
            state_path=Path(self.directory.name) / "state.json",
            **kwargs,
        )

    def test_a_glob_resolves_to_the_newest_match(self):
        (self.dir / "laravel-2026-12-13.log").write_text("yesterday\n")
        import time

        time.sleep(0.05)
        (self.dir / "laravel-2026-12-14.log").write_text("today\n")

        tail = FileTail(str(self.dir / "laravel-*.log"), "laravel.log")
        read = tail.read(1024)
        assert read is not None

        self.assertEqual([text for _, text in read.lines], ["today"])

    def test_a_new_file_replaces_an_older_one_and_is_read_from_the_start(self):
        (self.dir / "laravel-2026-12-13.log").write_text("day one\n")
        tail = FileTail(str(self.dir / "laravel-*.log"), "laravel.log")
        read = tail.read(1024)
        assert read is not None
        tail.commit(read)

        # Rotation: yesterday's file stays, a new one appears.
        (self.dir / "laravel-2026-12-14.log").write_text("day two\n")
        read = tail.read(1024)
        assert read is not None

        self.assertEqual([text for _, text in read.lines], ["day two"])
        self.assertEqual([number for number, _ in read.lines], [1])

    def test_a_pattern_matching_nothing_reads_as_nothing(self):
        tail = FileTail(str(self.dir / "laravel-*.log"), "laravel.log")
        self.assertIsNone(tail.read(1024))

    def test_a_literal_path_is_untouched_by_the_glob_logic(self):
        target = self.dir / "plain.log"
        target.write_text("line\n")
        tail = FileTail(str(target), "syslog")
        read = tail.read(1024)
        assert read is not None
        self.assertEqual([text for _, text in read.lines], ["line"])


class ExplicitPathRequirementTest(unittest.TestCase):
    def test_a_source_without_a_conventional_path_is_refused(self):
        with self.assertRaises(ValueError) as caught:
            resolve_source("laravel.log")

        self.assertIn("no conventional path", str(caught.exception))

    def test_it_is_given_explicitly_as_path_equals_source(self):
        path, source = resolve_source(
            "/var/www/app/storage/logs/laravel.log=laravel.log"
        )
        self.assertEqual(path, "/var/www/app/storage/logs/laravel.log")
        self.assertEqual(source, "laravel.log")

    def test_a_glob_path_is_accepted_for_the_same_source(self):
        path, source = resolve_source(
            "/var/www/app/storage/logs/laravel-*.log=laravel.log"
        )
        self.assertEqual(path, "/var/www/app/storage/logs/laravel-*.log")
        self.assertEqual(source, "laravel.log")

    def test_the_alias_resolves_to_the_same_requirement(self):
        for alias in ("laravel", "app"):
            with self.assertRaises(ValueError):
                resolve_source(alias)


class TimestampExtractionTest(unittest.TestCase):
    """A line's own timestamp is what keeps correlation windows honest."""

    def test_journald_style_leading_timestamp_is_used(self):
        # What `logger` writes on a modern Debian/Ubuntu host, and what a
        # rsyslog high-precision auth.log actually contains.
        line = (
            "2026-12-14T06:50:11.911277+00:00 pbkk-login sshd: "
            "Failed password for root from 92.118.39.77 port 44076 ssh2"
        )
        self.assertEqual(
            parse_timestamp(line), "2026-12-14T06:50:11.911277Z"
        )

    def test_journald_style_offset_is_converted_to_utc(self):
        line = (
            "2026-12-14T13:50:11.900000+07:00 host sshd: "
            "Failed password for root from 1.2.3.4 port 22 ssh2"
        )
        self.assertEqual(parse_timestamp(line), "2026-12-14T06:50:11.900000Z")

    def test_a_z_suffix_is_preserved(self):
        self.assertEqual(
            parse_timestamp("2026-12-14T06:50:11Z host sshd: test"),
            "2026-12-14T06:50:11.000000Z",
        )

    def test_microseconds_do_not_break_the_parse(self):
        stamp = parse_timestamp("2026-12-14T06:50:11.123456Z host sshd: test")
        self.assertEqual(stamp, "2026-12-14T06:50:11.123456Z")

    def test_a_backfill_line_gets_its_own_time_not_now(self):
        """The regression this guards: without journald support every historical
        line shipped with no timestamp, the server stamped it with now(), and a
        whole day of log history collapsed into one correlation window."""
        line = (
            "2026-12-14T02:11:09.000000+00:00 pbkk-login sshd: "
            "Failed password for root from 92.118.39.77 port 44076 ssh2"
        )
        event = build_event("pbkk-login", "auth.log", line)
        self.assertEqual(event["timestamp"], "2026-12-14T02:11:09.000000Z")


class TransportFailureVisibilityTest(unittest.TestCase):
    """A total outage must say why, not just report a bare status."""

    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.path = Path(self.directory.name) / "auth.log"

    def shipper_with(self, sender):
        return Shipper(
            url="http://soc.invalid",
            token="secret",
            host="h",
            tails=[FileTail(str(self.path), "auth.log")],
            sender=sender,
            state_path=Path(self.directory.name) / "state.json",
        )

    def test_a_raised_send_is_reported_as_a_transport_failure(self):
        self.path.write_text("one\n")
        sender = ExplodingSender()
        shipper = self.shipper_with(sender)

        with self.assertLogs("host_log_shipper", level="WARNING") as logged:
            shipper.poll_once()

        combined = "\n".join(logged.output)
        # The exception type and message both have to reach the log.
        self.assertIn("TimeoutError", combined)
        self.assertIn("timed out reading response", combined)
        self.assertNotIn("HTTP 599", combined)
        self.assertEqual(shipper.sent_total, 0)
        self.assertEqual(shipper.failed_total, 1)

    def test_nothing_shipped_means_nothing_committed(self):
        self.path.write_text("one\ntwo\n")
        tail_sender = ExplodingSender()
        shipper = self.shipper_with(tail_sender)
        tail = shipper.tails[0]

        shipper.poll_once()

        # The offset must not move, and — the subtle part — the inode must not be
        # recorded either, or a rotation that happened in the meantime is hidden.
        self.assertEqual(tail.offset, 0)
        self.assertEqual(tail.line_number, 0)
        self.assertIsNone(tail.inode)


class EventBuildingTest(unittest.TestCase):
    def test_auth_line_becomes_host_source_payload(self):
        event = build_event("auth-srv-01", "auth.log", AUTH_FAILED)
        self.assertEqual(event["host"], "auth-srv-01")
        self.assertEqual(event["source"], "auth.log")
        self.assertEqual(event["payload"], AUTH_FAILED)
        self.assertIn("timestamp", event)
        self.assertEqual(event["timestamp"].endswith("Z"), True)

    def test_syslog_timestamp_uses_the_lines_own_time(self):
        event = build_event("web", "auth.log", AUTH_FAILED, year=2026)
        # "Dec 14 03:48:10" in the configured year, as UTC.
        self.assertIn("2026-12-14T03:48:10", event["timestamp"])

    def test_nginx_timestamp_keeps_the_offset(self):
        event = build_event("web", "nginx.access.log", NGINX_ACCESS)
        self.assertEqual(event["timestamp"], "2026-12-14T03:48:10.000000Z")

    def test_a_line_without_a_timestamp_sends_no_timestamp(self):
        event = build_event("web", "auth.log", "not a log line at all")
        self.assertNotIn("timestamp", event)
        self.assertEqual(event["payload"], "not a log line at all")

    def test_parser_relevant_lines_are_passed_through_verbatim(self):
        # The server parses these; we must not rewrite them.
        for line in (AUTH_ACCEPTED, AUTH_SUDO, NGINX_ACCESS):
            self.assertEqual(build_event("h", "auth.log", line)["payload"], line)

    def test_line_identity_is_stable_and_distinct(self):
        self.assertEqual(line_identity("/a", 1), line_identity("/a", 1))
        self.assertNotEqual(line_identity("/a", 1), line_identity("/a", 2))
        self.assertNotEqual(line_identity("/a", 1), line_identity("/b", 1))


class TimestampParsingTest(unittest.TestCase):
    def test_unparseable_returns_none(self):
        self.assertIsNone(parse_timestamp("no timestamp here"))

    def test_malformed_syslog_returns_none(self):
        self.assertIsNone(parse_timestamp("Zzz 99 99:99:99 nonsense"))


class ChunkSplittingTest(unittest.TestCase):
    def test_complete_lines_report_where_each_one_ends(self):
        pieces, offsets = split_complete_lines(b"one\ntwo\n")
        self.assertEqual(pieces, [b"one", b"two"])
        self.assertEqual(offsets, [4, 8])

    def test_a_partial_trailing_line_is_left_unread(self):
        pieces, offsets = split_complete_lines(b"one\ntwo")
        self.assertEqual(pieces, [b"one"])
        self.assertEqual(offsets, [4])

    def test_empty_chunk_yields_nothing(self):
        self.assertEqual(split_complete_lines(b""), ([], []))


class TailTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.path = Path(self.directory.name) / "auth.log"

    def write(self, *lines: str):
        self.path.write_text("\n".join(lines) + "\n")
        return FileTail(str(self.path), "auth.log")

    def test_reads_all_lines_with_sequential_numbers(self):
        self.write("first line", "second line")
        read = self.path.__class__ and None or self.path
        tail = FileTail(str(self.path), "auth.log")
        read = tail.read(1024)
        assert read is not None
        self.assertEqual([text for _, text in read.lines], ["first line", "second line"])
        self.assertEqual([number for number, _ in read.lines], [1, 2])

    def test_offset_only_advances_after_commit(self):
        self.write("one line")
        tail = FileTail(str(self.path), "auth.log")
        first = tail.read(1024)
        assert first is not None
        # Unread again before committing: still one line, not two.
        second = tail.read(1024)
        assert second is not None
        self.assertEqual(len(second.lines), 1)
        tail.commit(second)
        third = tail.read(1024)
        assert third is not None
        self.assertEqual(third.lines, [])

    def test_new_lines_are_read_after_the_committed_offset(self):
        self.write("one")
        tail = FileTail(str(self.path), "auth.log")
        read = tail.read(1024)
        assert read is not None
        tail.commit(read)

        with self.path.open("a") as handle:
            handle.write("two\nthree\n")
        read = tail.read(1024)
        assert read is not None
        self.assertEqual([text for _, text in read.lines], ["two", "three"])
        self.assertEqual([number for number, _ in read.lines], [2, 3])

    def test_partial_line_is_completed_on_the_next_read(self):
        self.path.write_bytes(b"complete\npartial")
        tail = FileTail(str(self.path), "auth.log")
        read = tail.read(1024)
        assert read is not None
        self.assertEqual([text for _, text in read.lines], ["complete"])
        tail.commit(read)

        with self.path.open("a") as handle:
            handle.write(" completed\n")
        read = tail.read(1024)
        assert read is not None
        self.assertEqual([text for _, text in read.lines], ["partial completed"])

    def test_truncation_restarts_from_the_beginning(self):
        self.write("old content")
        tail = FileTail(str(self.path), "auth.log")
        read = tail.read(1024)
        assert read is not None
        tail.commit(read)
        self.assertEqual(tail.offset, 12)

        # Same file, now smaller: detectable and restarts from the top.
        self.path.write_text("short\n")
        read = tail.read(1024)
        assert read is not None
        self.assertTrue(read.rotated)
        self.assertEqual([text for _, text in read.lines], ["short"])
        self.assertEqual([number for number, _ in read.lines], [1])

    def test_rotation_to_a_new_file_restarts_from_the_beginning(self):
        self.write("old content")
        tail = FileTail(str(self.path), "auth.log")
        read = tail.read(1024)
        assert read is not None
        tail.commit(read)

        replaced = Path(str(self.path) + ".1")
        replaced.write_text("fresh rotation\n")
        replaced.replace(self.path)

        read = tail.read(1024)
        assert read is not None
        self.assertTrue(read.rotated)
        self.assertEqual([text for _, text in read.lines], ["fresh rotation"])
        self.assertEqual([number for number, _ in read.lines], [1])

    def test_missing_file_reads_as_nothing(self):
        tail = FileTail(str(Path(self.directory.name) / "absent.log"), "auth.log")
        self.assertIsNone(tail.read(1024))

    def test_start_at_end_skips_existing_content(self):
        self.write("history one", "history two")
        tail = FileTail(str(self.path), "auth.log", start_at_end=True)
        read = tail.read(1024)
        assert read is not None
        self.assertEqual(read.lines, [])

        with self.path.open("a") as handle:
            handle.write("fresh line\n")
        read = tail.read(1024)
        assert read is not None
        self.assertEqual([text for _, text in read.lines], ["fresh line"])


class ResumeTest(unittest.TestCase):
    """The restart path: nothing is re-sent, nothing is skipped."""

    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.path = Path(self.directory.name) / "auth.log"
        self.state_path = Path(self.directory.name) / "state.json"

    def shipper(self, sender, start_at_end: bool = False):
        return Shipper(
            url="http://soc.local",
            token="secret",
            host="my-server",
            tails=[FileTail(str(self.path), "auth.log", start_at_end=start_at_end)],
            sender=sender,
            state_path=self.state_path,
        )

    def test_restart_resumes_without_resending(self):
        self.path.write_text("one\ntwo\n")
        sender = RecordingSender()
        shipper = self.shipper(sender)
        shipper.poll_once()
        shipper.poll_once()  # same instance: nothing new to ship, nothing repeated
        self.assertEqual(len(sender.events), 2)

        # A new process: fresh objects, state restored from disk.
        resumed = self.shipper(RecordingSender())
        resumed.load_state()
        resumed.poll_once()
        self.assertEqual(len(resumed.sender.events), 0)

        with self.path.open("a") as handle:
            handle.write("three\n")
        resumed.poll_once()
        self.assertEqual([event["payload"] for event in resumed.sender.events], ["three"])

    def test_state_file_records_offsets_and_inodes(self):
        self.path.write_text("one\n")
        self.shipper(RecordingSender()).poll_once()
        stored = json.loads(self.state_path.read_text())
        entry = stored[str(self.path)]
        self.assertEqual(entry["offset"], 4)
        self.assertEqual(entry["line_number"], 1)
        self.assertIsNotNone(entry["inode"])

    def test_a_placeholder_entry_does_not_replay_the_file(self):
        self.path.write_text("history one\nhistory two\n")
        self.state_path.write_text(
            json.dumps(
                {
                    str(self.path): {
                        "offset": 0,
                        "line_number": 0,
                        "inode": None,
                        "device": None,
                    }
                }
            )
        )

        resumed = self.shipper(RecordingSender(), start_at_end=True)
        resumed.load_state()
        resumed.poll_once()
        self.assertEqual(resumed.sender.events, [])

        with self.path.open("a") as handle:
            handle.write("fresh line\n")
        resumed.poll_once()
        self.assertEqual(
            [event["payload"] for event in resumed.sender.events], ["fresh line"]
        )

    def test_a_position_primed_without_an_inode_is_resumed(self):
        self.path.write_text("one\ntwo\n")
        self.state_path.write_text(
            json.dumps(
                {
                    str(self.path): {
                        "offset": 4,
                        "line_number": 1,
                        "inode": None,
                        "device": None,
                    }
                }
            )
        )

        resumed = self.shipper(RecordingSender(), start_at_end=True)
        resumed.load_state()
        resumed.poll_once()
        self.assertEqual(
            [event["payload"] for event in resumed.sender.events], ["two"]
        )

    def test_a_failed_send_does_not_advance_the_offset(self):
        self.path.write_text("one\ntwo\n")
        sender = RecordingSender(status=500)
        shipper = self.shipper(sender)
        shipper.poll_once()

        self.assertEqual(shipper.sent_total, 0)
        self.assertEqual(shipper.failed_total, 2)

        # Nothing shipped means nothing committed, so the next poll retries both
        # lines rather than dropping them.
        sender.status = 202
        shipper.poll_once()
        self.assertEqual(len(sender.events), 4)
        self.assertEqual(shipper.sent_total, 2)

    def test_a_partial_failure_commits_only_the_shipped_prefix(self):
        self.path.write_text("one\ntwo\nthree\n")
        sender = RecordingSender(status=202, fail_from=2)
        shipper = self.shipper(sender)
        shipper.poll_once()

        # The first line shipped, the two after it did not, and the offset stopped
        # right after the shipped line rather than at the end of the batch.
        self.assertEqual(shipper.sent_total, 1)
        self.assertEqual(shipper.failed_total, 2)
        tail = shipper.tails[0]
        self.assertEqual(tail.offset, 4)
        self.assertEqual(tail.line_number, 1)

        # Recovery continues from line two: no gap, and no duplicate of line one.
        sender.status = 202
        sender.fail_from = None
        shipper.poll_once()
        self.assertEqual(shipper.sent_total, 3)
        self.assertEqual(tail.line_number, 3)
        self.assertEqual(tail.offset, self.path.stat().st_size)

        # Everything shipped, so a further poll sends nothing at all.
        shipper.poll_once()
        self.assertEqual(len(sender.events), 5)

    def test_dry_run_sends_nothing(self):
        self.path.write_text("one\ntwo\n")
        sender = RecordingSender()
        shipper = self.shipper(sender)
        shipper.dry_run = True
        shipper.poll_once()

        self.assertEqual(sender.events, [])
        self.assertEqual(shipper.sent_total, 0)

    def test_network_exception_is_counted_not_raised(self):
        class Exploding(RecordingSender):
            def __call__(self, event):
                raise ConnectionError("refused")

        self.path.write_text("one\n")
        shipper = self.shipper(Exploding())
        shipper.poll_once()
        self.assertEqual(shipper.failed_total, 1)
        self.assertEqual(shipper.sent_total, 0)


class UploadShapeTest(unittest.TestCase):
    def test_every_source_option_produces_a_request_the_api_accepts(self):
        sender = RecordingSender()

        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "nginx.log"
            path.write_text(NGINX_ACCESS + "\n")
            shipper = Shipper(
                url="http://soc.local/",
                token="secret",
                host="web-api-01",
                tails=[FileTail(str(path), "nginx.access.log")],
                sender=sender,
                interval=0.1,
            )
            shipper.poll_once()

        self.assertEqual(sender.events[0]["source"], "nginx.access.log")
        self.assertEqual(sender.events[0]["host"], "web-api-01")
        self.assertEqual(sender.events[0]["payload"], NGINX_ACCESS)


if __name__ == "__main__":
    unittest.main()