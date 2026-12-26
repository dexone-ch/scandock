#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 ScanDock contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Builds app/l10n/*.js from the .json files and reports missing or unused texts."""
import json, re, sys
from pathlib import Path

app = Path(__file__).resolve().parent.parent / "app"
used = set()
for f in [*app.glob("src/*"), *app.glob("lib/**/*.php")]:
    text = f.read_text()
    used |= {m.replace("\\'", "'") for m in re.findall(r"\bt\('scandock',\s*'((?:[^'\\]|\\.)*)'", text)}
    used |= set(re.findall(r"->t\('((?:[^'\\]|\\.)*)'", text))
    if f.name == "ScanService.php":  # reasons are translated when they are shown
        used |= set(re.findall(r"ScanException\('(?:type|folder|write|id_reused)', '([^']*)'", text))
        used |= set(re.findall(r"->fail\(\$scan, '([^']*)'", text))
bad = False
for f in sorted((app / "l10n").glob("*.json")):
    data = json.loads(f.read_text())
    have = set(data["translations"])
    for label, texts in (("fehlt", used - have), ("unbenutzt", have - used)):
        for x in sorted(texts):
            bad = True
            print(f"{f.name}: {label}: {x}")
    f.with_suffix(".js").write_text('OC.L10N.register(\n    "scandock",\n    ' + json.dumps(data["translations"], ensure_ascii=False, indent=4) + ',\n"' + data["pluralForm"] + '");\n')
print(len(used), "Texte")
sys.exit(bad)
