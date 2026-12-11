#!/usr/bin/env python3
"""Gabung partial CSS Lampung Care menjadi bundle yang dipakai layout.

Sumber kebenaran: public/css/app/*.css dan public/css/public/*.css
(penamaan 01-, 02-, ... menentukan urutan gabung — SAMA dengan urutan
di file raksasa lama, jadi cascade tidak berubah). Keluaran:
  public/css/app.css    <- public/css/app/*.css
  public/css/public.css <- public/css/public/*.css (halaman PUBLIK, dari
                           preview Lampung_Care-contoh-final.html;
                           layout publik memuat bundle ini, BUKAN app.css)

Bundle home.css DIHAPUS (R11-03, hunt putaran 11): tidak ada view yang
memuatnya — partial public/css/home/*.css tetap ada sebagai arsip,
tapi tidak lagi digabung.

JANGAN edit app.css / home.css langsung: edit partial-nya lalu jalankan
script ini. Header penanda di atas bundle mengingatkan hal itu.

Jalankan: python3 public/css/build-css.py
"""
import glob
import os

HEADER = """/* ==========================================================================
   BUNDLE — DIBANGKITKAN OTOMATIS, JANGAN DIEDIT LANGSUNG.
   Sumber: partial di {srcdir}/ (diurutkan menurut nama file 01-, 02-, ...).
   Ubah partial-nya lalu jalankan skrip build-css di public/css.
   ========================================================================== */
"""


def build(srcdir, outfile):
    parts = sorted(glob.glob(os.path.join(srcdir, "*.css")))
    body = "".join(open(p).read() for p in parts)
    if not body.endswith("\n"):
        body += "\n"
    open(outfile, "w").write(HEADER.format(srcdir=srcdir) + body)
    print(f"{outfile}: {len(parts)} partial, {body.count(chr(10))} baris isi")


if __name__ == "__main__":
    build("public/css/app", "public/css/app.css")
    build("public/css/public", "public/css/public.css")
