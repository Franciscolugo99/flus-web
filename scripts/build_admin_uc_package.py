#!/usr/bin/env python3
"""Build deterministic incremental FLUS Admin Update Center v2.1 package."""
import hashlib
import json
import pathlib
import zipfile

ROOT = pathlib.Path(__file__).resolve().parents[1]
DIST = ROOT / "dist"
DIST.mkdir(parents=True, exist_ok=True)

FILES = [
    ("admin/database/update_center.sql", "0600"),
    ("admin/includes/update-center.php", "0600"),
    ("admin/api/update-checkin.php", "0600"),
    ("admin/api/update-report.php", "0600"),
    ("admin/updates.php", "0600"),
    ("admin/assets/css/update-center.css", "0644"),
    ("admin/assets/js/update-center.js", "0644"),
]

ZIP_NAME = "FLUS-Admin-UpdateCenter-2.1.0-incremental.zip"
ZIP_PATH = DIST / ZIP_NAME

entries_meta = []
with zipfile.ZipFile(ZIP_PATH, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
    for rel, mode in FILES:
        fp = ROOT / rel
        if not fp.is_file():
            raise SystemExit(f"Missing required file: {fp}")
        raw = fp.read_bytes().replace(b"\r\n", b"\n")
        info = zipfile.ZipInfo(rel, date_time=(2026, 12, 31, 0, 0, 0))
        info.compress_type = zipfile.ZIP_DEFLATED
        info.external_attr = (0o100000 | int(mode, 8)) << 16
        zf.writestr(info, raw)
        entries_meta.append({
            "path": rel,
            "bytes": len(raw),
            "sha256_lf": hashlib.sha256(raw).hexdigest(),
            "recommended_perms": mode,
        })

zip_sha = hashlib.sha256(ZIP_PATH.read_bytes()).hexdigest()
manifest = {
    "package": ZIP_NAME,
    "version": "2.1.0-lab",
    "base_ref": "6a9fd67881bb02397fe32c9f7fb7a94591049eb7",
    "zip_sha256": zip_sha,
    "zip_bytes": ZIP_PATH.stat().st_size,
    "files_count": len(entries_meta),
    "preserved_live_files": [
        "admin/config/config.local.php",
        "admin/includes/layout-header.php",
        "admin/cloud-settings.php",
        "admin/assets/css/cloud-settings.css",
    ],
    "db_migration_idempotent": True,
    "files": entries_meta,
}
(DIST / "MANIFEST.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
(DIST / "SHA256SUMS").write_text(f"{zip_sha}  {ZIP_NAME}\n", encoding="utf-8")
print(f"BUILT {ZIP_PATH} ({manifest['zip_bytes']} B) sha256={zip_sha}")
