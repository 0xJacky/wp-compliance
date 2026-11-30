#!/usr/bin/env python3
"""Write dist/compliance-<version>.zip and SHA256SUMS. Refuses inconsistent versions or stale assets."""
import hashlib
import re
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "plugin"
OUT = Path(sys.argv[1]) if len(sys.argv) > 1 else ROOT / "dist"

main = (PLUGIN / "compliance.php").read_text(encoding="utf-8")
readme = (PLUGIN / "readme.txt").read_text(encoding="utf-8")
versions = {
    "header": re.search(r"^ \* Version: *(\S+)", main, re.M).group(1),
    "constant": re.search(r"const VERSION = '([^']+)'", main).group(1),
    "stable tag": re.search(r"^Stable tag: *(\S+)", readme, re.M).group(1),
}
if len(set(versions.values())) != 1:
    sys.exit(f"Versions differ: {versions}")
version = versions["header"]

for source in sorted((PLUGIN / "assets").iterdir()):
    if source.name.count(".") != 1:
        continue
    digest = hashlib.sha256(source.read_bytes()).hexdigest()[:12]
    if not (PLUGIN / "assets" / f"{source.stem}.{digest}{source.suffix}").is_file():
        sys.exit(f"{source.name} changed: run python3 scripts/build-admin-assets.py")

OUT.mkdir(parents=True, exist_ok=True)
archive = OUT / f"compliance-{version}.zip"
members = [(p, "compliance/" + p.relative_to(PLUGIN).as_posix()) for p in sorted(PLUGIN.rglob("*"))
           if p.is_file() and "__pycache__" not in p.parts and not p.name.startswith(".")]
members += [(ROOT / name, "compliance/" + name) for name in ("LICENSE", "README.md")]
with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED) as out:
    for path, name in members:
        info = zipfile.ZipInfo(name, (2026, 1, 1, 0, 0, 0))
        info.compress_type = zipfile.ZIP_DEFLATED
        info.external_attr = 0o100644 << 16
        out.writestr(info, path.read_bytes())
digest = hashlib.sha256(archive.read_bytes()).hexdigest()
(OUT / "SHA256SUMS").write_text(f"{digest}  {archive.name}\n")
print(f"{archive} {digest}")
