#!/usr/bin/env python3
"""Extract ppm__() strings into languages/pagequal-perf-monitor.pot."""

from __future__ import annotations

import re
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
FILES = list((ROOT / "includes").glob("*.php")) + [ROOT / "pagequal-perf-monitor.php"]
OUT = ROOT / "languages" / "pagequal-perf-monitor.pot"

SINGLE = re.compile(r"ppm__\(\s*'((?:\\'|[^'])*)'\s*\)")
DOUBLE = re.compile(r'ppm__\(\s*"((?:\\"|[^"])*)"\s*\)')


def unescape_single(value: str) -> str:
    return value.replace("\\'", "'").replace("\\\\", "\\")


def unescape_double(value: str) -> str:
    return value.replace('\\"', '"').replace("\\\\", "\\")


def pot_escape(value: str) -> str:
    return value.replace("\\", "\\\\").replace('"', '\\"')


def main() -> None:
    strings: set[str] = set()
    for path in FILES:
        text = path.read_text(encoding="utf-8")
        for match in SINGLE.finditer(text):
            strings.add(unescape_single(match.group(1)))
        for match in DOUBLE.finditer(text):
            strings.add(unescape_double(match.group(1)))

    date = datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M+0000")
    lines = [
        "# Copyright (C) 2026 PageQual",
        "# This file is distributed under the same license as the PageQual Performance Monitor plugin.",
        'msgid ""',
        'msgstr ""',
        '"Project-Id-Version: PageQual Performance Monitor 1.3.1\\n"',
        '"Report-Msgid-Bugs-To: https://wordpress.org/support/plugin/pagequal-perf-monitor\\n"',
        '"Last-Translator: \\n"',
        '"Language-Team: LANGUAGE <LL@li.org>\\n"',
        '"MIME-Version: 1.0\\n"',
        '"Content-Type: text/plain; charset=UTF-8\\n"',
        '"Content-Transfer-Encoding: 8bit\\n"',
        f'"POT-Creation-Date: {date}\\n"',
        '"PO-Revision-Date: YEAR-MO-DA HO:MI+ZONE\\n"',
        '"X-Domain: pagequal-perf-monitor\\n"',
        "",
    ]
    for value in sorted(strings):
        lines.append(f'msgid "{pot_escape(value)}"')
        lines.append('msgstr ""')
        lines.append("")

    OUT.write_text("\n".join(lines), encoding="utf-8")
    print(f"Wrote {len(strings)} strings to {OUT}")


if __name__ == "__main__":
    main()
