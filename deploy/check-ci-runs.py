#!/usr/bin/env python3
"""Evaluasi deterministik status workflow CI wajib sebelum deploy SakuStok.

Dipakai oleh .github/workflows/deploy.yml untuk `workflow_run` dan
`workflow_dispatch` (fail-closed).

  - satu objek respons GitHub API: {"total_count": N, "workflow_runs": [...]}
  - output `gh api --paginate --slurp`: [{"total_count": N, "workflow_runs": [...]}, ...]

Exit code:
  0  Kedua workflow wajib lulus (status=completed, conclusion=success) untuk SHA/branch/event tepat.
  2  Belum selesai / belum terdaftar (hanya boleh di-retry pada mode workflow_run).
  1  Ditolak (gagal, dibatalkan, terpotong, pagination tidak lengkap, event/branch/SHA salah, ambigu, atau JSON tidak valid).
"""
from __future__ import annotations

import json
import re
import sys

REQUIRED_WORKFLOWS = ("Tes SakuStok", "Audit saldo")
SHA_RE = re.compile(r"^[0-9a-f]{40}$")


def fail(msg: str) -> int:
    print(f"Ditolak: {msg}", file=sys.stderr)
    return 1


def extract_runs(payload: object) -> tuple[list[dict] | None, str | None]:
    if isinstance(payload, dict):
        pages = [payload]
    elif isinstance(payload, list):
        if not payload:
            return None, "Daftar halaman API GitHub kosong"
        pages = payload
    else:
        return None, "Respons API GitHub bukan objek JSON atau daftar halaman"

    expected_total = None
    all_runs: list[dict] = []

    for idx, page in enumerate(pages, start=1):
        if not isinstance(page, dict):
            return None, f"Halaman API ke-{idx} tidak valid"
        page_total = page.get("total_count")
        if not isinstance(page_total, int) or isinstance(page_total, bool) or page_total < 0:
            return None, f"Halaman API ke-{idx} tidak memuat total_count yang valid"
        page_runs = page.get("workflow_runs")
        if not isinstance(page_runs, list):
            return None, f"Halaman API ke-{idx} tidak memuat daftar workflow_runs yang valid"
        if expected_total is None:
            expected_total = page_total
        elif page_total != expected_total:
            return None, (
                f"total_count berubah saat pagination "
                f"(halaman 1={expected_total}, halaman {idx}={page_total})"
            )
        for item in page_runs:
            if not isinstance(item, dict):
                return None, f"Halaman API ke-{idx} memuat entri workflow_runs tidak valid"
            all_runs.append(item)

    if expected_total is None:
        return None, "total_count tidak ditemukan"

    if len(all_runs) != expected_total:
        return None, (
            f"Jumlah workflow_runs ({len(all_runs)}) tidak cocok dengan total_count "
            f"({expected_total}); data pagination tidak lengkap"
        )

    return all_runs, None


def evaluate(payload: object, expected_sha: str, expected_ref: str, event_name: str) -> int:
    if not SHA_RE.match(expected_sha):
        return fail(f"SHA tidak valid: {expected_sha!r}")

    if expected_ref != "refs/heads/main":
        return fail(f"Deploy production hanya diizinkan dari refs/heads/main (diterima: {expected_ref!r})")

    if event_name not in ("workflow_run", "workflow_dispatch"):
        return fail(f"Event deploy tidak diizinkan: {event_name!r}")

    runs, err = extract_runs(payload)
    if err is not None or runs is None:
        return fail(err or "Respons API GitHub tidak valid")

    waiting = False

    for name in REQUIRED_WORKFLOWS:
        matched = []
        for run in runs:
            if run.get("name") != name:
                continue
            if run.get("head_sha") != expected_sha:
                continue
            if run.get("head_branch") != "main":
                continue
            if run.get("event") != "push":
                continue
            run_id = run.get("id")
            attempt = run.get("run_attempt")
            if not isinstance(run_id, int) or isinstance(run_id, bool) or run_id <= 0:
                return fail(f"Workflow {name} memiliki id tidak valid")
            if not isinstance(attempt, int) or isinstance(attempt, bool) or attempt <= 0:
                return fail(f"Workflow {name} memiliki run_attempt tidak valid")
            matched.append(run)

        if not matched:
            if event_name == "workflow_dispatch":
                return fail(f"Workflow wajib '{name}' belum ditemukan untuk push main {expected_sha}")
            print(f"Menunggu workflow wajib '{name}' untuk {expected_sha[:7]}")
            waiting = True
            continue

        # Deteksi ambiguitas: dua entri dengan (id, run_attempt) identik tetapi status/conclusion berbeda.
        by_key = {}
        for r in matched:
            key = (r["id"], r["run_attempt"])
            sig = (r.get("status"), r.get("conclusion"))
            if key in by_key and by_key[key] != sig:
                return fail(f"Status ambigu untuk workflow '{name}' id={key[0]} attempt={key[1]}")
            by_key[key] = sig

        # Pemilihan deterministik: urutkan berdasarkan (id, run_attempt) lalu ambil elemen terbaru.
        matched.sort(key=lambda r: (r["id"], r["run_attempt"]))
        latest = matched[-1]
        status = latest.get("status")
        conclusion = latest.get("conclusion")

        if status != "completed":
            if event_name == "workflow_dispatch":
                return fail(f"Workflow wajib '{name}' masih berstatus '{status}' (belum selesai)")
            print(f"Menunggu workflow wajib '{name}' (status={status}) untuk {expected_sha[:7]}")
            waiting = True
            continue

        if conclusion != "success":
            return fail(
                f"Workflow wajib '{name}' (id={latest['id']}, attempt={latest['run_attempt']}) "
                f"berakhir '{conclusion}' untuk {expected_sha[:7]}"
            )

        print(
            f"OK: {name} id={latest['id']} attempt={latest['run_attempt']} "
            f"status={status} conclusion={conclusion}"
        )

    if waiting:
        return 2

    print(f"Kedua workflow wajib hijau untuk push main {expected_sha}")
    return 0


def main(argv: list[str]) -> int:
    if len(argv) != 4:
        return fail("Pemakaian: check-ci-runs.py <expected-sha> <expected-ref> <event-name> < runs.json")
    expected_sha, expected_ref, event_name = argv[1], argv[2], argv[3]
    try:
        payload = json.load(sys.stdin)
    except Exception as exc:
        return fail(f"Gagal membaca JSON API GitHub: {exc}")
    return evaluate(payload, expected_sha, expected_ref, event_name)


if __name__ == "__main__":
    sys.exit(main(sys.argv))
