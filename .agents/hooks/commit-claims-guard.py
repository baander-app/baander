#!/usr/bin/env python3
"""PreToolUse hook for the Bash tool: block a `git commit` whose message claims
checks that this session's own Bash commands did not run or did not pass.

Input is the hook payload on stdin. Exit 0 allows the command; exit 2 blocks it
and shows stderr to the model. Internal errors (an unreadable transcript, a
parser bug) fail open with a one-line warning so the hook cannot wedge work.
"""

from __future__ import annotations

import json
import os
import re
import shlex
import subprocess
import sys
from dataclasses import dataclass, field
from pathlib import Path

HEREDOC_OPERATOR = re.compile(
    r"(?<!<)<<(?!<)(-?)[ \t]*(?:'([^'\n]+)'|\"([^\"\n]+)\"|\\?([A-Za-z_][\w-]*))"
)
HEREDOC_PLACEHOLDER = re.compile(r"__HEREDOC_(\d+)__")
COMMAND_SUBSTITUTION_HEREDOC = re.compile(r"^\$\(\s*cat\s*<<\s*__HEREDOC_(\d+)__\s*\)\s*$")
ANSI = re.compile(r"\x1b\[[0-9;?]*[A-Za-z]")
VARIABLE = re.compile(r"\$\{([A-Za-z_]\w*)\}|\$([A-Za-z_]\w*)")
ASSIGNMENT = re.compile(r"^([A-Za-z_]\w*)=(.*)$", re.S)
SEPARATOR_CHARS = set(";&|()\n")
REDIRECT_CHARS = set("<>&")
WRAPPERS = {"xargs", "env", "command", "time", "nice", "nohup", "exec", "sudo"}
XARGS_VALUE_OPTIONS = {"-I", "-i", "-n", "-P", "-L", "-l", "-d", "-a", "-s", "-E", "-e"}
GIT_VALUE_OPTIONS = {"-c", "--git-dir", "--work-tree", "--namespace", "--exec-path", "--config-env"}
COMMIT_VALUE_OPTIONS = {
    "--author", "--date", "--cleanup", "--trailer", "--pathspec-from-file", "--template",
}
MESSAGE_DISPLAY = re.compile(
    r"\bgit\b[^\n;&|]*(?<![-\w])(commit|log|show|filter-branch|filter-repo|rebase|notes|cat-file|format-patch|rev-list|shortlog)(?![-\w])"
)

UNRESOLVED_HELP = (
    "commit-claims-guard: cannot determine this commit message before the command runs, "
    "so its claims cannot be checked.\n"
    "Pass the message as literal `-m` text, or write it to a file in an earlier, separate "
    "Bash call (or with `cat > FILE <<'EOF'` in this same command) and commit with "
    "`git commit -F <literal path>`."
)


class Unresolvable(Exception):
    """The commit message cannot be known before the command runs."""


class TranscriptUnavailable(Exception):
    """The session transcript cannot be read."""


# --- shell parsing ----------------------------------------------------------


def strip_heredocs(command: str) -> tuple[str, list[str]]:
    """Replace each here-document operator with a placeholder and remove its body."""
    lines = command.split("\n")
    skeleton: list[str] = []
    bodies: list[str] = []
    index = 0
    while index < len(lines):
        pending: list[tuple[bool, str]] = []

        def placeholder(match: re.Match[str]) -> str:
            pending.append((match.group(1) == "-", match.group(2) or match.group(3) or match.group(4)))
            return f"<< __HEREDOC_{len(bodies) + len(pending) - 1}__"

        skeleton.append(HEREDOC_OPERATOR.sub(placeholder, lines[index]))
        index += 1
        for strip_tabs, delimiter in pending:
            body: list[str] = []
            while index < len(lines):
                line = lines[index].lstrip("\t") if strip_tabs else lines[index]
                index += 1
                if line == delimiter:
                    break
                body.append(line)
            bodies.append("\n".join(body))
    return "\n".join(skeleton), bodies


@dataclass
class Segment:
    words: list[str] = field(default_factory=list)
    redirects: list[tuple[str, str]] = field(default_factory=list)
    opens: int = 0
    closes: int = 0


def split_segments(skeleton: str) -> list[Segment]:
    lexer = shlex.shlex(skeleton, posix=True, punctuation_chars=";&|()<>\n")
    lexer.whitespace = " \t\r"
    lexer.whitespace_split = True
    segments = [Segment()]
    pending_redirect: str | None = None
    for token in lexer:
        if token and set(token) <= SEPARATOR_CHARS | REDIRECT_CHARS and set(token) & SEPARATOR_CHARS and not set(token) & {"<", ">"}:
            segments[-1].closes += token.count(")")
            segments.append(Segment(opens=token.count("(")))
            pending_redirect = None
            continue
        if token and set(token) <= REDIRECT_CHARS and set(token) & {"<", ">"}:
            pending_redirect = token
            continue
        if pending_redirect is not None:
            segments[-1].redirects.append((pending_redirect, token))
            pending_redirect = None
            continue
        segments[-1].words.append(token)
    return [segment for segment in segments if segment.words or segment.redirects or segment.opens or segment.closes]


@dataclass
class ShellState:
    cwd: str
    variables: dict[str, str | None] = field(default_factory=dict)
    written: dict[str, str] = field(default_factory=dict)
    clobbered: set[str] = field(default_factory=set)
    cwd_stack: list[str] = field(default_factory=list)

    def expand(self, word: str) -> str | None:
        unresolved = False

        def value(match: re.Match[str]) -> str:
            nonlocal unresolved
            name = match.group(1) or match.group(2)
            if name == "PWD":
                return self.cwd
            if name in self.variables:
                resolved = self.variables[name]
            else:
                resolved = os.environ.get(name)
            if resolved is None:
                unresolved = True
                return ""
            return resolved

        expanded = VARIABLE.sub(value, word)
        if unresolved or "$(" in expanded or "`" in expanded:
            return None
        if expanded == "~" or expanded.startswith("~/"):
            expanded = os.path.expanduser(expanded)
        return expanded

    def path(self, word: str, base: str | None = None) -> str | None:
        expanded = self.expand(word)
        if expanded is None:
            return None
        return os.path.normpath(os.path.join(base or self.cwd, expanded))


def strip_wrappers(words: list[str]) -> list[str]:
    while words and os.path.basename(words[0]) in WRAPPERS:
        wrapper = os.path.basename(words[0])
        words = words[1:]
        while words and (words[0].startswith("-") or (wrapper == "env" and ASSIGNMENT.match(words[0]))):
            option = words[0]
            words = words[1:]
            if wrapper == "xargs" and option in XARGS_VALUE_OPTIONS and words:
                words = words[1:]
    return words


@dataclass
class CommitCall:
    messages: list[str] = field(default_factory=list)
    message_file: str | None = None
    reuse: str | None = None
    amend: bool = False
    no_edit: bool = False
    fixup: bool = False
    git_cwd: str | None = None
    stdin_heredoc: int | None = None
    stdin_file: str | None = None


def parse_git_commit(words: list[str], segment: Segment, state: ShellState) -> CommitCall | None:
    if not words or os.path.basename(words[0]) != "git":
        return None
    index = 1
    git_cwd = state.cwd
    while index < len(words) and words[index].startswith("-"):
        option = words[index]
        if option == "-C" and index + 1 < len(words):
            resolved = state.path(words[index + 1], git_cwd)
            if resolved is None:
                raise Unresolvable
            git_cwd = resolved
            index += 2
            continue
        index += 2 if option in GIT_VALUE_OPTIONS else 1
    if index >= len(words) or words[index] != "commit":
        return None
    call = CommitCall(git_cwd=git_cwd)
    arguments = words[index + 1:]
    position = 0

    def take_value() -> str:
        nonlocal position
        position += 1
        if position >= len(arguments):
            raise Unresolvable
        return arguments[position]

    while position < len(arguments):
        argument = arguments[position]
        if argument == "--":
            break
        if argument.startswith("--"):
            name, has_value, inline = argument.partition("=")
            if name == "--message":
                call.messages.append(inline if has_value else take_value())
            elif name == "--file":
                call.message_file = inline if has_value else take_value()
            elif name in ("--reuse-message", "--reedit-message"):
                call.reuse = inline if has_value else take_value()
            elif name == "--amend":
                call.amend = True
            elif name == "--no-edit":
                call.no_edit = True
            elif name in ("--fixup", "--squash"):
                call.fixup = True
                if not has_value:
                    take_value()
            elif name in COMMIT_VALUE_OPTIONS and not has_value:
                take_value()
        elif argument.startswith("-") and len(argument) > 1:
            cluster = argument[1:]
            for offset, flag in enumerate(cluster):
                if flag in "mFCct":
                    rest = cluster[offset + 1:]
                    value = rest if rest else take_value()
                    if flag == "m":
                        call.messages.append(value)
                    elif flag == "F":
                        call.message_file = value
                    elif flag in "Cc":
                        call.reuse = value
                    break
                if flag in "Su":
                    break
        position += 1
    for operator, target in segment.redirects:
        if operator == "<<":
            match = HEREDOC_PLACEHOLDER.fullmatch(target)
            if match:
                call.stdin_heredoc = int(match.group(1))
        elif operator == "<":
            call.stdin_file = target
    return call


def git_output(cwd: str, *arguments: str) -> str:
    try:
        result = subprocess.run(
            ["git", "-C", cwd, *arguments], capture_output=True, text=True, timeout=5, check=False
        )
    except (OSError, subprocess.SubprocessError) as error:
        raise Unresolvable from error
    if result.returncode != 0:
        raise Unresolvable
    return result.stdout


def resolve_message(call: CommitCall, state: ShellState, bodies: list[str]) -> str | None:
    """Return the commit message, None when it carries nothing to check, or raise Unresolvable."""
    parts: list[str] = []
    for raw in call.messages:
        substitution = COMMAND_SUBSTITUTION_HEREDOC.match(raw)
        if substitution:
            parts.append(bodies[int(substitution.group(1))])
            continue
        if "$(" in raw:
            raise Unresolvable
        parts.append(VARIABLE.sub(lambda m: state.variables.get(m.group(1) or m.group(2)) or m.group(0), raw))
    if call.message_file is not None:
        parts.append(read_message_file(call, state, bodies))
    if call.reuse is not None:
        parts.append(git_output(call.git_cwd or state.cwd, "log", "-1", "--format=%B", call.reuse))
    if parts:
        return "\n\n".join(parts)
    if call.fixup:
        return None
    if call.amend and call.no_edit:
        return git_output(call.git_cwd or state.cwd, "log", "-1", "--format=%B", "HEAD")
    if call.no_edit:
        merge_message = git_output(call.git_cwd or state.cwd, "rev-parse", "--git-path", "MERGE_MSG").strip()
        merge_path = os.path.join(call.git_cwd or state.cwd, merge_message)
        if os.path.isfile(merge_path):
            with open(merge_path, encoding="utf-8", errors="replace") as handle:
                return handle.read()
        return None
    raise Unresolvable


def read_message_file(call: CommitCall, state: ShellState, bodies: list[str]) -> str:
    raw = call.message_file or ""
    if raw in ("-", "/dev/stdin"):
        if call.stdin_heredoc is not None:
            return bodies[call.stdin_heredoc]
        if call.stdin_file is not None:
            raw = call.stdin_file
        else:
            raise Unresolvable
    path = state.path(raw, call.git_cwd)
    if path is None:
        raise Unresolvable
    if path in state.written:
        return state.written[path]
    if path in state.clobbered:
        raise Unresolvable
    try:
        with open(path, encoding="utf-8", errors="replace") as handle:
            return handle.read()
    except OSError as error:
        raise Unresolvable from error


SHELLS = {"bash", "sh", "zsh", "dash"}


def commit_messages(command: str, cwd: str) -> list[str]:
    """Return the messages of every `git commit` in the command, in order."""
    messages: list[str] = []
    collect_messages(command, ShellState(cwd=cwd), messages)
    return messages


def collect_messages(command: str, state: ShellState, messages: list[str]) -> None:
    skeleton, bodies = strip_heredocs(command)
    if "commit" not in skeleton:
        return
    for segment in split_segments(skeleton):
        for _ in range(segment.opens):
            state.cwd_stack.append(state.cwd)
        words = list(segment.words)
        while words and ASSIGNMENT.match(words[0]):
            name, value = ASSIGNMENT.match(words[0]).groups()
            state.variables[name] = state.expand(value)
            words = words[1:]
        if words and words[0] in ("export", "local", "declare", "readonly"):
            for word in words[1:]:
                assignment = ASSIGNMENT.match(word)
                if assignment:
                    state.variables[assignment.group(1)] = state.expand(assignment.group(2))
            words = []
        words = strip_wrappers(words)
        if words and os.path.basename(words[0]) in SHELLS:
            script = next((words[i + 1] for i, w in enumerate(words[:-1]) if re.fullmatch(r"-[a-z]*c[a-z]*", w)), None)
            if script is not None:
                collect_messages(script, state, messages)
                continue
        record_writes(words, segment, state, bodies)
        if words and words[0] == "cd" and len(words) > 1:
            target = state.path(words[1])
            if target is not None:
                state.cwd = target
        call = parse_git_commit(words, segment, state)
        if call is not None:
            message = resolve_message(call, state, bodies)
            if message is not None:
                messages.append(message)
        for _ in range(segment.closes):
            if state.cwd_stack:
                state.cwd = state.cwd_stack.pop()


def record_writes(words: list[str], segment: Segment, state: ShellState, bodies: list[str]) -> None:
    heredoc = next(
        (int(m.group(1)) for op, target in segment.redirects if op == "<<" and (m := HEREDOC_PLACEHOLDER.fullmatch(target))),
        None,
    )
    command = os.path.basename(words[0]) if words else ""
    targets = [(op, target) for op, target in segment.redirects if op in (">", ">>", ">|", "&>")]
    if command == "tee":
        targets += [(">>" if "-a" in words else ">", word) for word in words[1:] if not word.startswith("-")]
    for operator, target in targets:
        path = state.path(target)
        if path is None:
            continue
        if heredoc is not None and command in ("cat", "tee", ""):
            previous = state.written.get(path, "") if operator == ">>" else ""
            state.written[path] = previous + bodies[heredoc] + "\n"
            state.clobbered.discard(path)
        else:
            state.written.pop(path, None)
            state.clobbered.add(path)
    if command in ("cp", "mv", "install", "ln") and len(words) > 2:
        path = state.path(words[-1])
        if path is not None:
            state.written.pop(path, None)
            state.clobbered.add(path)
    if command == "sed" and any(word.startswith("-i") for word in words):
        for word in words[1:]:
            path = state.path(word)
            if path is not None:
                state.written.pop(path, None)
                state.clobbered.add(path)


# --- claims -----------------------------------------------------------------

SENTENCE_ATTRIBUTION = re.compile(
    r"\b(?:worker|agent|subagent|reviewer|teammate)s?\b[^.;]{0,80}?\b(?:reported|reports|stated|states|claimed|said)\b"
    r"|\breported by\b|\baccording to\b|\bper the (?:worker|agent|subagent)\b"
    r"|\b(?:worker|agent|subagent)'s (?:report|run|results?)\b"
    r"|\bnot (?:been )?re-?run\b|\b(?:was|were)n't re-?run\b",
    re.I,
)
CLAUSE_NEGATION = re.compile(
    r"\b(?:has|have|had|was|were|is|are|did|does|do)(?:n't|\s+not)\b"
    r"|\bnot\s+(?:yet\s+)?(?:been\s+)?(?:run|rerun|re-run|verified|tested|built|checked|exercised|confirmed|gated)\b"
    r"|\bno\s+(?:[\w-]+\s+){0,3}(?:has|have|had|was|were)\s+(?:yet\s+)?(?:been\s+)?(?:run|built|verified|tested|gated)\b"
    r"|\bnever\b|\bunverified\b|\buntested\b|\bunable to\b|\bcould(?:n't|\s+not)\b"
    r"|\bwithout\s+(?:running|verifying|testing|building|rerunning)\b|\bfailed\b|\bfails\b",
    re.I,
)
SUCCESS = re.compile(
    r"\b(?:passed|passes|pass(?!\s+(?:a|an|the|its|their|it|them|through|to|into|over|along|back)\b)"
    r"|passing|succeeded|succeeds|green|clean(?!\s+(?:up|out|the|a|an|its)\b)|cleanly|ok|no errors|no violations|ran|verified|built(?!-))\b",
    re.I,
)
SELF_ASSERTING = re.compile(r"(?<!\ba )(?<!\ban )(?<!\bthe )(?<!\bits )\b(?:verified|drove)\b", re.I)
GATE_CONTEXT = re.compile(r"capabilit|demuxer|muxer|codec|protocol|encoder|decoder|filter|ffmpeg|hwaccel", re.I)
COUNT = re.compile(
    r"\b(\d[\d,]*(?:(?:,\s*|,?\s+and\s+)\d[\d,]*)*)\s+(?:[a-z-]+\s+){0,2}?(tests?|assertions|files)\b",
    re.I,
)


@dataclass(frozen=True)
class Check:
    name: str
    claim: re.Pattern[str]
    command: re.Pattern[str]
    signature: re.Pattern[str] | None
    ok: re.Pattern[str] | None
    fail: re.Pattern[str]
    implicit_ok: bool = False
    needs_success: bool = True


def rx(pattern: str, flags: int = re.I | re.M) -> re.Pattern[str]:
    return re.compile(pattern, flags)


CHECKS: tuple[Check, ...] = (
    Check(
        "PHPStan", rx(r"\bphpstan\b"), rx(r"\bphpstan\b"), rx(r"\[OK\] No errors|\[ERROR\] Found \d+ error"),
        rx(r"\[OK\] No errors"), rx(r"\[ERROR\] Found \d+ error|\bFound \d+ errors?\b"),
    ),
    Check(
        "Deptrac", rx(r"\bdeptrac\b"), rx(r"\bdeptrac\b"), rx(r"^\s*Violations\s+\d+"),
        rx(r"^\s*Violations\s+0\b"), rx(r"^\s*Violations\s+[1-9]"),
    ),
    Check(
        "typecheck", rx(r"\b(?:typecheck|type-check|type check|tsc|vue-tsc)\b"),
        rx(r"\b(?:yarn|npm|pnpm|npx|bun)\s+(?:run\s+)?(?:typecheck|tsc|vue-tsc)\b|(?:^|[\s;&|(])(?:tsc|vue-tsc)\b|\bmake\s+typecheck\b"),
        None, rx(r"\b(?:typecheck|tsc)\b\D{0,12}\b0\b"),
        rx(r"\berror TS\d+|\b(?:typecheck|tsc)\b\D{0,12}\b[1-9]\d*\b"), implicit_ok=True,
    ),
    Check(
        "ESLint", rx(r"\b(?:eslint|lint|linting|linter)\b"),
        rx(r"\b(?:yarn|npm|pnpm|npx|bun)\s+(?:run\s+)?(?:lint|eslint)\b|(?:^|[\s;&|(])eslint\b|\bmake\s+lint\b"),
        None, rx(r"\b(?:lint|eslint)\b\D{0,12}\b0\b|\b0 problems\b"),
        rx(r"\b\d+ problems?\b|\b(?:lint|eslint)\b\D{0,12}\b[1-9]\d*\b|^\s*\d+:\d+\s+error\b"), implicit_ok=True,
    ),
    Check(
        "make ci", rx(r"\bmake ci\b"), rx(r"\bmake\b[^;&|\n]{0,80}?\bci\b"), None, None,
        rx(r"make(?:\[\d+\])?: \*\*\*"), implicit_ok=True,
    ),
    Check(
        "make check", rx(r"\bmake check\b"), rx(r"\bmake\b[^;&|\n]{0,120}?\bcheck\b"),
        rx(r"\bmake\b[^\n]{0,40}\bcheck\b"), None, rx(r"make(?:\[\d+\])?: \*\*\*"), implicit_ok=True,
    ),
    Check(
        "capability gate", rx(r"\bgat(?:e|es|ed|ing)\b"), rx(r"\bgate\b"), rx(r"\bgate: (?:OK|FAIL)"),
        rx(r"\bgate: OK\b"), rx(r"\bgate: (?:FAIL|ERROR)|\bgate failed\b|\bmissing capabilit"),
    ),
    Check(
        "build", rx(r"\b(?:built\b(?!-)[^.;]{0,60}\b(?:image|bundle|binary|container|assets?)|(?:image|bundle|binary|container|assets?)\b[^.;]{0,40}\bbuilt|build (?:passed|succeeded))"),
        rx(r"\bdocker\s+(?:buildx\s+)?(?:build|bake)\b|\bbuildx\b|\bbuild-[\w-]+\.(?:php|sh)\b|[\w.-]*build[\w.-]*\.log\b|\bdocker\s+compose\s+build\b|\bmake\s+(?:\S+\s+)*(?:build|image|images)\b|\b(?:yarn|npm|pnpm|bun)\s+(?:run\s+)?build\b|\bvite\s+build\b"),
        rx(r"naming to |writing image sha256|Successfully built|exporting to image|\bbuilt in \d"),
        rx(r"naming to |writing image sha256|Successfully built|exporting to image|\bbuilt in \d|^sha256:[0-9a-f]{64}$|(?-i:^EXIT 0$)"),
        rx(r"^ERROR:|failed to solve|\bBuild failed\b|exit code: [1-9]|(?-i:^EXIT [1-9])"), needs_success=False,
    ),
    Check(
        "browser check", rx(r"\b(?:playwright|browser (?:check|drill|test)s?|e2e|end-to-end)\b"),
        rx(r"\b(?:playwright|e2e)\b"), None, rx(r"\b\d+ passed\b"), rx(r"\b[1-9]\d* failed\b"),
    ),
    Check(
        "tests", rx(r"\b(?:phpunit|tests?|suites?|vitest|pytest)\b"),
        rx(r"\b(?:phpunit|paratest|pest|vitest|jest|pytest|unittest|test-backend|test:unit)\b|\b(?:yarn|npm|pnpm|bun)\s+(?:run\s+)?test\b|\bmake\s+(?:\S+\s+)*(?:test|tests|unit)\b"),
        rx(r"^OK \(\d+ tests?|^Tests:\s*\d+|^\s*Tests\s+\d+\s+(?:passed|failed)|^Ran \d+ tests?"),
        rx(r"^OK \(\d+ tests?|^Tests:\s*\d+|^\s*Tests\s+\d+\s+passed|^OK$"),
        rx(r"^FAILURES!|^ERRORS!|^\s*Tests\s+[1-9]\d* failed|\bFailures:\s*[1-9]|\bErrors:\s*[1-9]|^FAILED\b"),
    ),
)


@dataclass(frozen=True)
class Claim:
    kind: str  # "count", "check" or "generic"
    text: str
    check: Check | None = None
    numbers: tuple[int, ...] = ()
    noun: str = ""


def clauses(message: str) -> list[list[str]]:
    """Split a message into sentences, each a list of clauses."""
    lines = message.strip("\n").split("\n")
    blocks: list[str] = [lines[0]] if lines else []
    paragraph: list[str] = []
    for line in lines[1:] + [""]:
        stripped = line.strip()
        if not stripped or re.match(r"^[-*•]\s|^\d+\.\s", stripped):
            if paragraph:
                blocks.append(" ".join(paragraph))
            paragraph = [stripped] if stripped else []
            continue
        paragraph.append(stripped)
    sentences: list[list[str]] = []
    for block in blocks:
        if block.lstrip().startswith("#"):
            continue
        for sentence in re.split(r"(?<=[.!?])\s+(?=[A-Z0-9\"'(`])", block):
            parts = re.split(r";\s+|,?\s+but\s+|,\s+while\s+|,\s+whereas\s+", sentence)
            sentences.append([part for part in parts if part.strip()])
    return sentences


def extract_claims(message: str) -> list[Claim]:
    claims: list[Claim] = []
    for sentence in clauses(message):
        if SENTENCE_ATTRIBUTION.search(" ".join(sentence)):
            continue
        for clause in sentence:
            if CLAUSE_NEGATION.search(clause):
                continue
            claims.extend(clause_claims(clause))
    return claims


QUOTED = re.compile(r"\"[^\"]*\"|`[^`]*`|\u201c[^\u201d]*\u201d")


def clause_claims(clause: str) -> list[Claim]:
    """Claims in one clause; quoted words are mentions, not results."""
    text = clause.strip()
    clause = QUOTED.sub(" ", clause)
    found: list[Claim] = []
    counted = False
    success = SUCCESS.search(clause) is not None or SELF_ASSERTING.search(clause) is not None
    for match in COUNT.finditer(clause if success else ""):
        numbers = tuple(int(n.replace(",", "")) for n in re.findall(r"\d[\d,]*", match.group(1)))
        noun = match.group(2).lower().rstrip("s")
        found.append(Claim("count", text, numbers=numbers, noun=noun))
        counted = counted or noun == "test"
    named = False
    for check in CHECKS:
        if not check.claim.search(clause):
            continue
        if check.name == "capability gate":
            if not GATE_CONTEXT.search(clause):
                continue
            verb_form = re.search(r"\bgat(?:ed|ing)\b|\bgates?\s+(?:the|a|an|its|their|every|each|all)\b", clause, re.I)
            if not (verb_form or success):
                continue
        elif check.name == "tests" and (counted or named):
            continue
        elif check.needs_success and not success:
            continue
        found.append(Claim("check", text, check=check))
        named = True
    if not named and SELF_ASSERTING.search(clause):
        found.append(Claim("generic", text))
    return found


# --- evidence ---------------------------------------------------------------


@dataclass(frozen=True)
class Run:
    command: str
    output: str
    failed: bool

    @property
    def shows_messages(self) -> bool:
        return MESSAGE_DISPLAY.search(self.command) is not None


def transcript_for(payload: dict) -> tuple[str, bool]:
    """Return the transcript holding this agent's own tool calls, and whether rows are sidechain rows."""
    if payload.get("agent_transcript_path"):
        return payload["agent_transcript_path"], True
    path = payload.get("transcript_path") or ""
    agent_id = payload.get("agent_id")
    if agent_id and path:
        candidate = os.path.join(path[: -len(".jsonl")] if path.endswith(".jsonl") else path, "subagents", f"agent-{agent_id}.jsonl")
        if os.path.isfile(candidate):
            return candidate, True
    return path, False


def load_runs(path: str, session_id: str | None, sidechain: bool) -> list[Run]:
    if not path:
        raise TranscriptUnavailable("no transcript_path in the hook input")
    commands: dict[str, str] = {}
    runs: list[Run] = []
    try:
        handle = open(path, encoding="utf-8", errors="replace")
    except OSError as error:
        raise TranscriptUnavailable(str(error)) from error
    with handle:
        for line in handle:
            if '"tool_use"' not in line and '"tool_result"' not in line:
                continue
            try:
                row = json.loads(line)
            except ValueError:
                continue
            if row.get("type") not in ("assistant", "user") or bool(row.get("isSidechain")) != sidechain:
                continue
            if session_id and row.get("sessionId") not in (None, session_id):
                continue
            content = (row.get("message") or {}).get("content")
            if not isinstance(content, list):
                continue
            for block in content:
                if not isinstance(block, dict):
                    continue
                if row["type"] == "assistant" and block.get("type") == "tool_use" and block.get("name") == "Bash":
                    commands[block.get("id", "")] = str((block.get("input") or {}).get("command", ""))
                elif row["type"] == "user" and block.get("type") == "tool_result" and block.get("tool_use_id") in commands:
                    command = commands.pop(block["tool_use_id"])
                    runs.append(Run(strip_heredocs(command)[0], ANSI.sub("", result_text(block.get("content"))), bool(block.get("is_error"))))
    return runs


def result_text(content: object) -> str:
    if isinstance(content, str):
        return content
    if isinstance(content, list):
        return "\n".join(str(part.get("text", "")) for part in content if isinstance(part, dict))
    return ""


def count_patterns(noun: str, number: int) -> list[re.Pattern[str]]:
    n = str(number)
    if noun == "test":
        sources = [rf"\bOK \({n} tests?\b", rf"\bTests:\s*{n}\b", rf"\bTests\s+{n}\s+passed\b",
                   rf"\b{n}\s+passed\b", rf"\bRan {n} tests?\b", rf"\({n} tests?,"]
    elif noun == "assertion":
        sources = [rf"\b{n} assertions\b", rf"\bAssertions:\s*{n}\b"]
    else:
        sources = [rf"\b{n} files?\b", rf"\bTest Files\s+{n}\s+passed\b", rf"\bFiles:\s*{n}\b", rf"\b{n}/{n}\b"]
    return [re.compile(source, re.I) for source in sources]


LINE_FAILURE = re.compile(r"\bfailed\b|\bFailures:\s*[1-9]|\bErrors:\s*[1-9]|\bFAILURES!|\bERRORS!", re.I)


def judge_count(claim: Claim, runs: list[Run]) -> str | None:
    problems: list[str] = []
    for number in claim.numbers:
        patterns = count_patterns(claim.noun, number)
        seen_failed = False
        backed = False
        for run in runs:
            if run.shows_messages:
                continue
            for output_line in run.output.splitlines():
                if any(pattern.search(output_line) for pattern in patterns):
                    if LINE_FAILURE.search(output_line):
                        seen_failed = True
                    else:
                        backed = True
                        break
            if backed:
                break
        if not backed:
            reason = "the run that printed it reported failures" if seen_failed else "no test, lint or analysis output in this session shows it"
            problems.append(f"{number} {claim.noun}s: {reason}")
    return "; ".join(problems) or None


# The line `php scripts/test.php run` prints on stderr once a suite returns; see
# Baander\DevCi\Suites\Command::summary().
SUITE_SUMMARY = re.compile(r"(?:^|\s)scripts/test\.php run ([a-z][a-z0-9-]*): (passed|failed) \(exit (\d+)\) in \d+(?:\.\d+)? s\b", re.M)
SUITE_RUN = re.compile(r"\bscripts/test\.php\s+run\b")
SUITE_CATALOG = Path(__file__).resolve().parents[2] / "packages" / "baander-configuration" / "resources" / "test-suites.json"
SUITE_CHECKS = ("tests", "browser check")


def browser_suites(path: Path = SUITE_CATALOG) -> frozenset[str]:
    """Ids of the catalog entries that drive a browser; a preset without its own list takes its base's."""
    try:
        with open(path, encoding="utf-8") as handle:
            entries = json.load(handle)["suites"]
        by_id = {entry["id"]: entry for entry in entries if isinstance(entry, dict) and isinstance(entry.get("id"), str)}
    except (OSError, ValueError, KeyError, TypeError):
        return frozenset()

    def drives(entry: dict, depth: int = 0) -> bool:
        if "browsers" in entry:
            return bool(entry["browsers"])
        base = by_id.get(entry.get("base"))
        return base is not None and depth < len(by_id) and drives(base, depth + 1)

    return frozenset(suite for suite, entry in by_id.items() if drives(entry))


def suite_verdicts(check: Check, run: Run, browsers: frozenset[str]) -> list[bool] | None:
    """Pass or fail per suite summary line that bears on the check; [] when a suite run printed none
    and so counts as not run; None when the run is to be judged by the check's own patterns."""
    summaries = [(m.group(1), m.group(2) == "passed" and m.group(3) == "0") for m in SUITE_SUMMARY.finditer(run.output)]
    verdicts = [passed for suite, passed in summaries if check.name == "tests" or suite in browsers]
    if verdicts or (not summaries and SUITE_RUN.search(run.command)):
        return verdicts
    return None


def judge_check(check: Check, runs: list[Run]) -> str | None:
    status: str | None = None
    browsers = browser_suites() if check.name == "browser check" else frozenset()
    for run in runs:
        if run.shows_messages:
            continue
        if check.name in SUITE_CHECKS:
            verdicts = suite_verdicts(check, run, browsers)
            if verdicts is not None:
                if verdicts:
                    status = "ok" if all(verdicts) else "fail"
                continue
        by_command = check.command.search(run.command) is not None
        by_signature = check.signature is not None and check.signature.search(run.output) is not None
        if not (by_command or by_signature):
            continue
        if check.fail.search(run.output):
            status = "fail"
        elif check.ok is not None and check.ok.search(run.output):
            status = "ok"
        elif run.failed and by_command:
            status = "fail"
        elif check.implicit_ok and by_command and not run.failed:
            status = "ok"
    if status == "ok":
        return None
    if status == "fail":
        return f"the last {check.name} run in this session failed"
    return f"no Bash command in this session ran {check.name} with a readable result"


PAIR = re.compile(r"\b([A-Za-z][A-Za-z-]+)\s+(\d+)\b")


def judge_generic(claim: Claim, runs: list[Run]) -> str | None:
    patterns = [re.compile(rf"\b{re.escape(word)}\W{{0,4}}{number}\b", re.I) for word, number in PAIR.findall(claim.text)]
    patterns += [re.compile(re.escape(token)) for token in re.findall(r"\b\d+-\d+\b|\b[A-Za-z]+\d[\w.-]*\b|\b[a-z]+[A-Z]\w+\b", claim.text)]
    if not patterns:
        return "it names no command or output that this session could show; name the check you ran"
    for run in runs:
        if run.shows_messages:
            continue
        if any(pattern.search(run.output) for pattern in patterns):
            return None
    return "no Bash output in this session shows what it describes"


def judge(claim: Claim, runs: list[Run]) -> str | None:
    if claim.kind == "count":
        return judge_count(claim, runs)
    if claim.kind == "check" and claim.check is not None:
        return judge_check(claim.check, runs)
    return judge_generic(claim, runs)


def label(claim: Claim) -> str:
    if claim.kind == "count":
        return "count of " + " and ".join(str(n) for n in claim.numbers) + f" {claim.noun}s"
    if claim.kind == "check" and claim.check is not None:
        return claim.check.name
    return "verification"


def report(problems: list[tuple[Claim, str]]) -> str:
    lines = ["commit-claims-guard: this commit message claims results that this session's own Bash runs do not show.", ""]
    for claim, reason in problems:
        lines.append(f"- {label(claim)}: \"{claim.text}\"")
        lines.append(f"  why: {reason}")
    lines += [
        "",
        "For each claim: remove it, attribute it (\"the worker reported ...; not rerun\"), "
        "or run the check yourself in this session and commit again. "
        "See .agents/skills/verified-commit-claims/SKILL.md.",
    ]
    return "\n".join(lines)


def evaluate(payload: dict) -> str | None:
    command = str((payload.get("tool_input") or {}).get("command") or "")
    cwd = str(payload.get("cwd") or os.getcwd())
    try:
        messages = commit_messages(command, cwd)
    except Unresolvable:
        return UNRESOLVED_HELP
    claims = [claim for message in messages for claim in extract_claims(message)]
    if not claims:
        return None
    path, sidechain = transcript_for(payload)
    runs = load_runs(path, payload.get("session_id"), sidechain)
    problems = [(claim, reason) for claim in claims if (reason := judge(claim, runs))]
    return report(problems) if problems else None


def main() -> int:
    try:
        payload = json.load(sys.stdin)
    except ValueError as error:
        print(f"commit-claims-guard: unreadable hook input, allowing: {error}", file=sys.stderr)
        return 0
    if payload.get("tool_name") != "Bash":
        return 0
    if "commit" not in str((payload.get("tool_input") or {}).get("command") or ""):
        return 0
    try:
        verdict = evaluate(payload)
    except TranscriptUnavailable as error:
        print(f"commit-claims-guard: transcript unreadable, claims not checked: {error}", file=sys.stderr)
        return 0
    except Exception as error:  # noqa: BLE001 - a hook bug must not block all work
        print(f"commit-claims-guard: internal error, claims not checked: {error!r}", file=sys.stderr)
        return 0
    if verdict:
        print(verdict, file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
