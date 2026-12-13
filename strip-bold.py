#!/usr/bin/env python3
"""Deterministically reduce Tailwind font weights in Laravel Pages views."""

from __future__ import annotations

import re
from collections import Counter
from pathlib import Path
import sys


PAGES_DIR = Path("resources/js/Pages")
WEIGHT_RE = re.compile(r"\bfont-(black|extrabold|bold|semibold)\b")
STATIC_CLASS_RE = re.compile(r"""(?<!:)class="([^"]*)\"""")


def is_exception_file(path: Path) -> bool:
    return any("Dashboard" in part or "Reports" in part for part in path.parts)


def protect_exception_tags(text: str, path: Path) -> tuple[str, int]:
    """Mask weights on tabular-nums lines in Dashboard/Reports files."""
    if not is_exception_file(path):
        return text, 0

    protected = 0
    lines = text.splitlines(keepends=True)
    output: list[str] = []

    for line in lines:
        if "tabular-nums" in line:
            def replace_weight(weight_match: re.Match[str]) -> str:
                nonlocal protected
                protected += 1
                return f"__KEEP_BOLD__{weight_match.group(0)}__KEEP_BOLD__"

            line = WEIGHT_RE.sub(replace_weight, line)
        output.append(line)

    return "".join(output), protected


def restore_exception_tags(text: str) -> str:
    return re.sub(r"__KEEP_BOLD__(font-[a-z]+)__KEEP_BOLD__", r"\1", text)


def dedupe_static_classes(text: str) -> str:
    def replace_class(match: re.Match[str]) -> str:
        tokens = match.group(1).split()
        unique: list[str] = []
        medium_seen = False
        for token in tokens:
            if token == "font-medium":
                if medium_seen:
                    continue
                medium_seen = True
            unique.append(token)
        return f'class="{" ".join(unique)}"'

    return STATIC_CLASS_RE.sub(replace_class, text)


def transform_file(path: Path, counts: Counter[str]) -> None:
    original = path.read_text(encoding="utf-8")
    text, protected = protect_exception_tags(original, path)

    def replace_weight(match: re.Match[str]) -> str:
        counts[f"font-{match.group(1)}"] += 1
        return "font-medium"

    transformed = WEIGHT_RE.sub(replace_weight, text)
    transformed = restore_exception_tags(transformed)
    transformed = dedupe_static_classes(transformed)

    if transformed != original:
        path.write_text(transformed, encoding="utf-8", newline="")


def main() -> int:
    if not PAGES_DIR.exists():
        print(f"Missing directory: {PAGES_DIR}", file=sys.stderr)
        return 1

    counts: Counter[str] = Counter()
    files = sorted(PAGES_DIR.rglob("*.vue"))
    for path in files:
        transform_file(path, counts)

    total = sum(counts.values())
    print(f"Processed files: {len(files)}")
    for rule in ("font-black", "font-extrabold", "font-bold", "font-semibold"):
        print(f"{rule}: {counts[rule]}")
    print(f"Total replacements: {total}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
