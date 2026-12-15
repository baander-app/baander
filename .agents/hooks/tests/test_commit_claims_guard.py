"""Tests for commit-claims-guard.py, run with `python3 -m unittest discover -s .agents/hooks/tests`."""

from __future__ import annotations

import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

HOOK = Path(__file__).resolve().parents[1] / "commit-claims-guard.py"
SESSION = "11111111-2222-3333-4444-555555555555"

ORIGINAL_CONCAT = """fix(playback): gate the concat demuxer and import checked types

The disc menu encoder joins menu cells with FFmpeg's concat demuxer, so
the disc capability list names it. The store contract and the disc title
binding test import the types they reference.
"""

ORIGINAL_WORKER_IMAGE = """build(worker): install the DVD menu runtime in the worker image

Build baander-disc-menu with the metadata reader and install both in the
worker. The runtime now detects a parent that exited before its death
signal was set by comparing parent ids; the earlier check refused to
start whenever its parent was PID 1, as PHP is in a bare container.

The worker image built against the disc-enabled FFmpeg image passed its
capability gate and the runtime checks and carries no VLC packages. A
PHP process in it, running as www-data on a read-only root filesystem
with all capabilities dropped and no network, drove Harry Potter Disc 1
from first play to title 1 chapter 17 over pipes; overlays followed
each key within 11-20 ms.
"""

ORIGINAL_BINDING = """feat(playback): bind disc titles to Videos and stream the selected title

Movie scans publish each confirmed disc backup through the outbox.

The capture manifest now classifies the disc backup and binding tables,
which an earlier discovery commit left out. Focused backend runs passed
351 and 26 tests, PHPStan and Deptrac passed on the changed paths, and
the Movie Details and TV suites passed 11 tests with typecheck and lint.
"""

CORRECTED_CONCAT = """chore(playback): list the concat demuxer and use imported names

FFmpegInputClauseSourceTest requires every demuxer that an FFmpeg input
whitelists to appear in a capability list. The disc menu encoder
whitelists concat, so the disc capability list now names it. Only the
FFmpeg image build reads that list, and no image has been built with
this line yet.

The store contract and the disc title binding test referred to
ConflictException and Doctrine's Connection by fully qualified names.
They now import them, which the import check requires; behaviour is
unchanged.
"""

CORRECTED_WORKER_IMAGE = """build(worker): install the DVD menu runtime in the worker image

Build baander-disc-menu with the metadata reader and install both in the
worker.

Verified on a worker image built from the previous commit plus this
Dockerfile change, against the disc-enabled FFmpeg image. The build ran
the runtime's make check, the image passed its base capability gate,
offers the dvdvideo demuxer and bluray protocol, and has no VLC
packages. Its runtime binary still had the old parent check and exited
at startup when a PHP process running as PID 1 started it. With the
fixed binary from this commit bind-mounted over it, a PHP process in
that image, as www-data on a read-only root filesystem with all
capabilities dropped and no network, drove Harry Potter Disc 1 from
first play to title 1 chapter 17 over pipes; overlays followed each key
within 11-20 ms. An image built from this commit has not run that path.
"""

CORRECTED_BINDING = """feat(playback): bind disc titles to Videos and stream the selected title

Movie scans publish each confirmed disc backup through the outbox.

The capture manifest now classifies the disc backup and binding tables,
which an earlier discovery commit left out; its coverage test passed (6
tests). The Movie Details and TV suites passed 11 tests with typecheck
and lint. The worker that wrote the backend reported focused runs of 351
and 26 tests and clean PHPStan and Deptrac on its paths; those were not
rerun before this commit. The FFmpeg disc input, ffprobe on disc titles
and encodes from a disc have not run against real FFmpeg.
"""

FRONTEND_RUNS = [
    ("cd ui/web && yarn vitest run src/features/catalog", " Test Files  2 passed (2)\n      Tests  11 passed (11)\n"),
    ('cd ui/web && yarn typecheck >/dev/null 2>&1; echo "typecheck exit $?"', "typecheck exit 0\n"),
    ('cd ui/web && yarn lint >/dev/null 2>&1; echo "lint exit $?"', "lint exit 0\n"),
]

WORKER_IMAGE_RUNS = [
    ("php scripts/build-application.php --buildx --target worker --tag baander-worker:disc-menu > var/worker-build.log 2>&1; echo \"EXIT $?\"",
     "sha256:" + "d8" * 32 + "\nEXIT 0\n"),
    ("docker run --rm baander-worker:disc-menu ffmpeg-capability-gate /usr/bin/ffmpeg caps.txt",
     "gate: OK (48 capabilities present, shared objects resolved)\n"),
    ("docker run --rm -v src:/src builder sh -c 'make -C /tmp/w check'", "Disc metadata arithmetic checks passed\n"),
    ("docker run --rm -v tools:/s baander-worker:disc-menu php /s/spike.php",
     '3.183 << {"type":"title","title":1,"chapter":17}\nexit 0, cells 7\n'),
]


def row(kind: str, content: list[dict], sidechain: bool = False) -> dict:
    return {"type": kind, "isSidechain": sidechain, "sessionId": SESSION, "message": {"role": kind, "content": content}}


def bash_rows(runs, sidechain: bool = False) -> list[dict]:
    rows = []
    for number, run in enumerate(runs):
        command, output = run[0], run[1]
        failed = run[2] if len(run) > 2 else False
        tool_id = f"toolu_{'side' if sidechain else 'main'}_{number}"
        rows.append(row("assistant", [{"type": "tool_use", "id": tool_id, "name": "Bash", "input": {"command": command}}], sidechain))
        rows.append(row("user", [{"type": "tool_result", "tool_use_id": tool_id, "content": output, "is_error": failed}], sidechain))
    return rows


def worker_report_rows(text: str) -> list[dict]:
    """An Agent tool call whose result carries a worker's own claims; the hook must not count it."""
    return [
        row("assistant", [{"type": "tool_use", "id": "toolu_agent", "name": "Agent", "input": {"prompt": "implement the disc title binding"}}]),
        row("user", [{"type": "tool_result", "tool_use_id": "toolu_agent", "content": [{"type": "text", "text": text}]}]),
        row("assistant", [{"type": "text", "text": "PHPStan [OK] No errors. OK (351 tests, 900 assertions)"}]),
    ]


class GuardTestCase(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = tempfile.TemporaryDirectory()
        self.root = Path(self.directory.name)

    def tearDown(self) -> None:
        self.directory.cleanup()

    def transcript(self, rows: list[dict]) -> str:
        path = self.root / "session.jsonl"
        path.write_text("".join(json.dumps(entry) + "\n" for entry in rows), encoding="utf-8")
        return str(path)

    def message_file(self, text: str, name: str = "message.txt") -> str:
        path = self.root / name
        path.write_text(text, encoding="utf-8")
        return str(path)

    def run_hook(self, command: str, rows: list[dict] | None = None, transcript: str | None = None,
                 tool_name: str = "Bash") -> subprocess.CompletedProcess[str]:
        payload = {
            "session_id": SESSION,
            "transcript_path": transcript if transcript is not None else self.transcript(rows or []),
            "cwd": str(self.root),
            "hook_event_name": "PreToolUse",
            "tool_name": tool_name,
            "tool_input": {"command": command},
        }
        return subprocess.run([sys.executable, str(HOOK)], input=json.dumps(payload), capture_output=True,
                              text=True, timeout=30, check=False)

    def assertBlocked(self, result, *fragments: str) -> None:
        self.assertEqual(2, result.returncode, result.stderr)
        for fragment in fragments:
            self.assertIn(fragment, result.stderr)

    def assertAllowed(self, result) -> None:
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("", result.stderr)


class RecordedFailures(GuardTestCase):
    def test_gate_claim_without_a_gate_run_is_blocked(self) -> None:
        rows = bash_rows([("git diff --stat", " 3 files changed, 5 insertions(+)\n")])
        result = self.run_hook(f"git commit -F {self.message_file(ORIGINAL_CONCAT)}", rows)
        self.assertBlocked(result, "capability gate", "gate the concat demuxer")

    def test_worker_image_claims_without_build_or_drive_output_are_blocked(self) -> None:
        rows = bash_rows([("docker run --rm -v tools:/s baander-worker:disc-menu php /s/spike.php", "exit 1, cells 0, bytes 0\n", True)])
        result = self.run_hook(f"git commit -F {self.message_file(ORIGINAL_WORKER_IMAGE)}", rows)
        self.assertBlocked(result, "build", "capability gate", "drove Harry Potter Disc 1")

    def test_worker_reported_results_do_not_back_the_lead_message(self) -> None:
        sidechain = bash_rows([("vendor/bin/phpunit tests/Unit", "OK (351 tests, 900 assertions)\n"),
                               ("vendor/bin/phpstan analyse src", " [OK] No errors\n")], sidechain=True)
        rows = worker_report_rows("Focused runs: OK (351 tests), OK (26 tests); PHPStan [OK] No errors; Deptrac Violations 0") \
            + sidechain + bash_rows(FRONTEND_RUNS)
        result = self.run_hook(f"git commit -F {self.message_file(ORIGINAL_BINDING)}", rows)
        self.assertBlocked(result, "351 tests", "26 tests", "PHPStan", "Deptrac")
        self.assertNotIn("11 tests:", result.stderr)
        self.assertNotIn("- typecheck", result.stderr)


class CorrectedMessages(GuardTestCase):
    def test_corrected_concat_message_passes(self) -> None:
        self.assertAllowed(self.run_hook(f"git commit -F {self.message_file(CORRECTED_CONCAT)}", []))

    def test_corrected_worker_image_message_passes_with_its_runs(self) -> None:
        result = self.run_hook(f"git commit -F {self.message_file(CORRECTED_WORKER_IMAGE)}", bash_rows(WORKER_IMAGE_RUNS))
        self.assertAllowed(result)

    def test_corrected_binding_message_passes_with_its_runs(self) -> None:
        runs = [("bin/test-backend --filter CaptureManifestCoverageTest",
                 "OK, but there were issues!\nTests: 6, Assertions: 1992, PHPUnit Deprecations: 2.\n")] + FRONTEND_RUNS
        rows = worker_report_rows("351 and 26 tests passed") + bash_rows(runs)
        self.assertAllowed(self.run_hook(f"git commit -F {self.message_file(CORRECTED_BINDING)}", rows))


class Evidence(GuardTestCase):
    def test_attributed_worker_results_pass(self) -> None:
        command = ("git commit -m 'feat: add x' -m 'The worker reported 351 tests passing and clean PHPStan; "
                   "those results were not rerun before this commit.'")
        self.assertAllowed(self.run_hook(command, []))

    def test_quoted_vocabulary_is_a_mention(self) -> None:
        command = "git commit -m 'feat: x' -m 'Treat \"verified\", \"passed\" and `PHPStan passed` as claim words.'"
        self.assertAllowed(self.run_hook(command, []))

    def test_count_backed_by_runner_output_passes(self) -> None:
        rows = bash_rows([("vendor/bin/phpunit tests/Unit/Foo", "\x1b[30;42mOK (42 tests, 108 assertions)\x1b[0m\n")])
        self.assertAllowed(self.run_hook("git commit -m 'fix: x' -m 'The unit suite passed 42 tests.'", rows))

    def test_option_containing_a_display_subcommand_still_counts(self) -> None:
        rows = bash_rows([('cd "$(git rev-parse --show-toplevel)" && vendor/bin/phpunit tests/Unit/Foo',
                           "OK (42 tests, 108 assertions)\n")])
        self.assertAllowed(self.run_hook("git commit -m 'fix: x' -m 'The unit suite passed 42 tests.'", rows))

    def test_count_found_only_in_echoed_messages_is_blocked(self) -> None:
        rows = bash_rows([("git log -1 --format=%B", "Focused runs passed 42 tests.\nOK (42 tests, 1 assertion)\n")])
        self.assertBlocked(self.run_hook("git commit -m 'fix: x' -m 'Focused runs passed 42 tests.'", rows), "42 tests")

    def test_count_found_only_in_branch_tip_subjects_is_blocked(self) -> None:
        rows = bash_rows([("git show-branch master origin/master",
                           "* [master] Focused runs passed 42 tests.\n ! [origin/master] OK (42 tests, 1 assertion)\n")])
        self.assertBlocked(self.run_hook("git commit -m 'fix: x' -m 'Focused runs passed 42 tests.'", rows), "42 tests")

    def test_claim_backed_only_by_a_failed_run_is_blocked(self) -> None:
        rows = bash_rows([
            ("vendor/bin/phpunit tests/Unit/Foo", "FAILURES!\nTests: 42, Assertions: 99, Failures: 1.\n", True),
            ("vendor/bin/phpstan analyse src", " [ERROR] Found 2 errors\n", True),
        ])
        result = self.run_hook("git commit -m 'fix: x' -m 'PHPStan passed and the suite passed 42 tests.'", rows)
        self.assertBlocked(result, "last PHPStan run in this session failed", "reported failures")

    def test_later_failure_overrides_earlier_success(self) -> None:
        rows = bash_rows([("vendor/bin/phpstan analyse src", " [OK] No errors\n"),
                          ("make phpstan", " [ERROR] Found 1 error\n", True)])
        self.assertBlocked(self.run_hook("git commit -m 'fix: x' -m 'PHPStan passed.'", rows), "failed")

    def test_check_read_back_from_a_log_counts(self) -> None:
        rows = bash_rows([("tail -5 var/logs/static.log", " [OK] No errors\n  Violations           0\n")])
        self.assertAllowed(self.run_hook("git commit -m 'fix: x' -m 'PHPStan and Deptrac passed.'", rows))


BACKEND_PASSED = (
    "Backend exit 0; elapsed 41.2s; artifacts var/test-runs/2026-12-15-backend\n"
    "scripts/test.php run backend: passed (exit 0) in 43.1 s\n"
)
SUITE_CLAIM = "git commit -m 'fix: x' -m 'The backend suite passed.'"
BROWSER_CLAIM = "git commit -m 'fix: x' -m 'The two-command browser check passed in Chromium.'"


class SuiteSummaries(GuardTestCase):
    def test_passing_summary_line_backs_a_suite_claim(self) -> None:
        rows = bash_rows([("php scripts/test.php run backend tests/Unit/Foo", BACKEND_PASSED)])
        self.assertAllowed(self.run_hook(SUITE_CLAIM, rows))

    def test_summary_line_read_back_from_a_log_counts(self) -> None:
        rows = bash_rows([("tail -2 var/logs/backend.log", BACKEND_PASSED)])
        self.assertAllowed(self.run_hook(SUITE_CLAIM, rows))

    def test_failing_summary_line_refuses_the_claim(self) -> None:
        rows = bash_rows([("php scripts/test.php run backend", "scripts/test.php run backend: failed (exit 1) in 3.0 s\n", True)])
        self.assertBlocked(self.run_hook(SUITE_CLAIM, rows), "the last tests run in this session failed")

    def test_run_without_a_summary_line_counts_as_not_run(self) -> None:
        rows = bash_rows([("timeout 60 php scripts/test.php run backend tests/Unit", "OK (12 tests, 30 assertions)\nTerminated\n", True)])
        self.assertBlocked(self.run_hook(SUITE_CLAIM, rows), "no Bash command in this session ran tests")

    def test_browser_check_needs_a_suite_whose_catalog_entry_drives_a_browser(self) -> None:
        browser = bash_rows([("php scripts/test.php run two-command-deployment",
                              "scripts/test.php run two-command-deployment: passed (exit 0) in 412.3 s\n")])
        self.assertAllowed(self.run_hook(BROWSER_CLAIM, browser))
        backend = bash_rows([("php scripts/test.php run backend", BACKEND_PASSED)])
        self.assertBlocked(self.run_hook(BROWSER_CLAIM, backend), "browser check")

    def test_an_old_backend_script_name_is_no_test_command(self) -> None:
        rows = bash_rows([("bash test-backend-container.sh tests/Unit/Foo",
                           "bash: test-backend-container.sh: No such file or directory\n", True)])
        self.assertBlocked(self.run_hook(SUITE_CLAIM, rows), "no Bash command in this session ran tests")


class CommandHandling(GuardTestCase):
    def test_non_commit_commands_are_ignored(self) -> None:
        missing = str(self.root / "missing.jsonl")
        for command in ("ls -la", "echo \"git commit -m 'PHPStan passed'\"",
                        "cat > brief.md <<'EOF'\nCommit with git commit -m 'PHPStan passed.'\nEOF",
                        "git log --grep commit"):
            with self.subTest(command=command):
                self.assertAllowed(self.run_hook(command, transcript=missing))
        self.assertAllowed(self.run_hook("git commit -m 'PHPStan passed.'", transcript=missing, tool_name="Read"))

    def test_unresolvable_file_variable_blocks_with_instruction(self) -> None:
        result = self.run_hook("git commit -F $UNKNOWN_MESSAGE_FILE", [])
        self.assertBlocked(result, "cannot determine this commit message", "-F <literal path>")

    def test_command_substitution_message_blocks_with_instruction(self) -> None:
        self.assertBlocked(self.run_hook('git commit -m "$(generate-message)"', []), "cannot determine")

    def test_m_messages_are_checked(self) -> None:
        result = self.run_hook("cd sub && git commit -q -m 'fix: x' -m 'Deptrac passed.'", [])
        self.assertBlocked(result, "Deptrac")
        self.assertAllowed(self.run_hook("git commit -m 'fix: rename the session store'", []))

    def test_heredoc_written_in_the_same_command_replaces_the_stale_file(self) -> None:
        path = self.message_file("fix: an older message\n")
        command = f"M={path}; cat > $M <<'EOF'\nfix: x\n\nPHPStan passed.\nEOF\ngit add -A && git commit -F $M"
        self.assertBlocked(self.run_hook(command, []), "PHPStan")

    def test_heredoc_command_substitution_and_nested_shells(self) -> None:
        commands = [
            "git commit -m \"$(cat <<'EOF'\nfix: x\n\nPHPStan passed.\nEOF\n)\"",
            f"M={self.message_file('fix: x\n\nPHPStan passed.\n')}; bash -c \"git add -A && git commit -q -F $M -- src\"",
            f"M={self.message_file('fix: x\n\nPHPStan passed.\n')} && xargs git commit -q -F $M -- < files.txt",
            "git -C sub commit --amend -F - <<'EOF'\nfix: x\n\nPHPStan passed.\nEOF",
        ]
        for command in commands:
            with self.subTest(command=command):
                self.assertBlocked(self.run_hook(command, []), "PHPStan")

    def test_home_relative_path_is_read(self) -> None:
        home = self.root / "home"
        home.mkdir()
        (home / "msg.txt").write_text("fix: x\n\nPHPStan passed.\n", encoding="utf-8")
        payload = {"session_id": SESSION, "transcript_path": self.transcript([]), "cwd": str(self.root),
                   "tool_name": "Bash", "tool_input": {"command": "git commit -F ~/msg.txt"}}
        result = subprocess.run([sys.executable, str(HOOK)], input=json.dumps(payload), capture_output=True, text=True,
                                env={**os.environ, "HOME": str(home)}, check=False)
        self.assertBlocked(result, "PHPStan")

    def test_missing_transcript_fails_open_with_warning(self) -> None:
        result = self.run_hook("git commit -m 'fix: x' -m 'PHPStan passed.'", transcript=str(self.root / "gone.jsonl"))
        self.assertEqual(0, result.returncode)
        self.assertIn("transcript unreadable", result.stderr)
        self.assertEqual(1, len(result.stderr.strip().splitlines()))


if __name__ == "__main__":
    unittest.main()
