#!/usr/bin/env python3
"""Hapus aturan CSS mati dari partial Lampung Care.

Aturan dihapus bila ADA class/id di rantai selektornya yang tidak pernah
muncul di DOM (token persis di resources/views + public/js): aturan
keturunan hanya berlaku bila ancestor DAN target-nya sama-sama ada.
Aturan tanpa class/id (elemen, :root) SELALU dipertahankan. Class runtime
Leaflet dan prefix dinamis (track-stage-- / chip--urgency- / badge--)
dianggap hidup. @media diproses rekursif; blok @media yang kosong
sesudah bersih-bersih dihapus. @keyframes yang tak lagi dirujuk di
SELURUH partial ikut dihapus (pass 2, lintas file).

Chunk yang dipertahankan ditulis VERBATIM (format asli utuh); komentar
penanda seksi dari chunk yang dihapus diwariskan ke chunk hidup
berikutnya.

Jalankan: python3 public/css/prune-css.py --report   (daftar saja)
          python3 public/css/prune-css.py --apply    (tulis ulang partial)
Lalu:     python3 public/css/build-css.py            (regenerasi app/home.css)
"""
import glob
import re
import sys

# Class yang TIDAK PERNAH muncul sebagai token di resources/views + public/js
# (diperiksa 2026-12-05 dengan pencocokan token persis, bukan substring).
DEAD = {
    "btn-cta-ghost", "btn-hero-secondary", "card", "cta-actions", "cta-band",
    "cta-section", "cta-text", "demo-note", "demo-note--center", "demo-pill",
    "hero", "hero-actions", "hero-badge", "hero-badge-dot", "hero-content",
    "hero-copy", "hero-dot", "hero-dots", "hero-final", "hero-final-bg",
    "hero-final-inner", "hero-final-overlay", "hero-lead", "hero-lead-full",
    "hero-lead-short", "hero-leaf", "hero-leaf--bl", "hero-leaf--tl",
    "hero-overlay", "hero-photo", "hero-script", "hero-swoosh",
    "hero-swoosh--corner", "hero-swoosh--left", "hero-swoosh--top-right",
    "home-duo", "home-duo-section", "home-marker", "home-marker-wrap",
    "home-panel--map", "home-panel-bar", "home-panel-bar--gold",
    "home-panel-head", "home-panel-link", "home-panel-title", "home-popup",
    "home-popup-body", "home-popup-chip", "home-popup-demo", "home-popup-desc",
    "home-popup-loc", "home-popup-photo", "how-icon", "how-list",
    "how-list--steps", "how-page", "how-strip", "intro", "is-current",
    "is-done", "latest-arrow", "latest-body", "latest-item", "latest-list",
    "latest-meta", "latest-photo", "latest-thumb", "latest-thumb--empty",
    "latest-title", "map-card", "map-legend--inline", "map-legend--overlay",
    "map-link-full", "map-link-short", "map-panel-head", "map-panel-link",
    "map-panel-title", "map-wrap--home", "mapping-table", "section-head",
    "section-lead", "section-title", "stat-card", "stat-desc", "stat-grid",
    "stat-icon", "stat-label", "stat-number", "stats-bar", "stats-bar-icon",
    "stats-bar-icon--ok", "stats-bar-icon--warn", "stats-bar-item",
    "stats-bar-label", "stats-bar-number", "stats-bar-text", "stats-bar-trend",
    "stats-bar-wrap", "stats-final-section", "stats-section", "timeline",
    "timeline-step", "youth-band", "youth-copy", "youth-desc", "youth-kicker",
    "youth-leaf", "youth-photo", "youth-section", "youth-step",
    "youth-step-icon", "youth-step-label", "youth-step-sep", "youth-steps",
    "youth-wave",
}
# Class runtime Leaflet (diterapkan JS Leaflet, bukan Blade) — dianggap hidup.
# Prefix dinamis (dibangun dari data) — dianggap hidup.
LIVE_PREFIXES = ("track-stage--", "chip--urgency-", "badge--")
KEEP = {"leaflet-container", "leaflet-popup-content",
        "leaflet-popup-content-wrapper"}
# id yang tidak ada lagi elemennya di view mana pun (beranda kini #lc-map).
DEAD_IDS = {"home-map"}


def _live_token(cls):
    return cls in KEEP or cls.startswith(LIVE_PREFIXES) or cls not in DEAD


def selector_part_is_dead(part):
    """Satu anggota grup selektor mati bila ada class/id mati di rantainya."""
    for cls in re.findall(r"\.([A-Za-z][\w\-]*)", part):
        if not _live_token(cls):
            return True
    for ident in re.findall(r"#([A-Za-z][\w\-]*)", part):
        if ident in DEAD_IDS:
            return True
    return False


def selector_is_dead(selector):
    """Grup selektor mati bila SEMUA anggotanya mati."""
    parts = [p for p in selector.split(",") if p.strip()]
    return bool(parts) and all(selector_part_is_dead(p) for p in parts)


def parse_chunks(text):
    """Pecah jadi chunk verbatim: (leading, kind, header, body, raw).

    leading = whitespace + komentar sebelum node. kind: 'block' / 'raw'.
    """
    chunks, i, n = [], 0, len(text)
    while i < n:
        start = i
        while i < n:
            if text.startswith("/*", i):
                i = text.index("*/", i) + 2
            elif text[i].isspace():
                i += 1
            else:
                break
        leading = text[start:i]
        if i >= n:
            if leading:
                chunks.append((leading, "raw", "", "", ""))
            break
        j = text.find("{", i)
        if j == -1:
            chunks.append((leading, "raw", "", "", text[i:]))
            break
        header = text[i:j]
        depth, k = 1, j + 1
        while k < n and depth:
            if text[k] == "{":
                depth += 1
            elif text[k] == "}":
                depth -= 1
            k += 1
        chunks.append((leading, "block", header, text[j + 1:k - 1], text[i:k]))
        i = k
    return chunks


def is_banner(comment):
    return "====" in comment or comment.count("\n") >= 2


def split_leading(leading):
    """Pisah leading jadi (komentar banner, sisa). Sisa dibuang bila chunk mati."""
    comments = re.findall(r"/\*.*?\*/", leading, flags=re.S)
    banners = [c for c in comments if is_banner(c)]
    return banners


def prune(text, deleted, path):
    out, stashed_banners = [], []
    for leading, kind, header, body, raw in parse_chunks(text):
        banners = split_leading(leading)
        if kind == "raw":
            out.append("".join(stashed_banners))
            stashed_banners = []
            out.append(leading + raw)
            continue
        head = header.strip()
        if head.startswith("@media"):
            inner = prune(body, deleted, path)
            if inner.strip():
                out.append("".join(stashed_banners))
                stashed_banners = []
                out.append(leading + header + "{" + inner + "}")
            else:
                stashed_banners.extend(banners)
        elif head.startswith("@"):
            out.append("".join(stashed_banners))
            stashed_banners = []
            out.append(leading + raw)
        elif selector_is_dead(head):
            deleted.append((path, head.strip().replace("\n", " ")[:110]))
            stashed_banners.extend(banners)
        else:
            out.append("".join(stashed_banners))
            stashed_banners = []
            out.append(leading + raw)
    return "".join(out)


def drop_dead_keyframes(text, live_names, deleted, path):
    out = []
    for leading, kind, header, body, raw in parse_chunks(text):
        if kind == "block" and header.strip().startswith("@keyframes"):
            name = header.strip().split()[1]
            if name in live_names:
                out.append(leading + raw)
            else:
                deleted.append((path, f"@keyframes {name} (tak terujuk)"))
        else:
            out.append(leading + raw if kind == "block" else leading + raw)
    return "".join(out)


def main():
    apply = "--apply" in sys.argv
    deleted = []
    files = sorted(glob.glob("public/css/app/*.css") +
                   glob.glob("public/css/home/*.css"))
    texts = {}
    for path in files:
        texts[path] = prune(open(path).read(), deleted, path)
    all_text = "\n".join(texts.values())
    live_names = set()
    for ref in re.findall(r"animation\s*:[^;]*", all_text):
        for tok in re.findall(r"[\w\-]+", ref):
            if tok not in {"ease", "linear", "infinite", "alternate",
                           "backwards", "both", "forwards", "normal",
                           "ease-in", "ease-out", "ease-in-out"}:
                live_names.add(tok)
    for path in files:
        texts[path] = drop_dead_keyframes(texts[path], live_names, deleted, path)
    for path, sel in deleted:
        print(f"DEL {path}: {sel}")
    print(f"Total dihapus: {len(deleted)}")
    if apply:
        for path in files:
            open(path, "w").write(texts[path])
        print("Partial ditulis ulang — jalankan python3 public/css/build-css.py")
    else:
        print("Mode laporan — tidak ada file diubah. Jalankan --apply untuk menerapkan.")


if __name__ == "__main__":
    main()
