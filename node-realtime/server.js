'use strict';
/*
 * Lampung Care — layanan real-time Node.js (ZIP #124).
 *
 * Tugasnya SATU: meneruskan "kabar perubahan" dari Laravel ke browser
 * admin yang sedang membuka dashboard, supaya antrean/status berubah
 * tanpa refresh. Laravel tetap backend utama (login, database,
 * dashboard, agen AI) — server ini TIDAK menyimpan data apa pun dan
 * TIDAK tahu data pribadi pelapor.
 *
 * Tanpa dependensi: hanya modul bawaan Node (http + crypto), jadi
 * tidak perlu `npm install` sama sekali.
 *
 * Alur:
 *   1. Laravel POST /publish  (header X-Realtime-Token = rahasia
 *      bersama dari .env REALTIME_TOKEN) setiap ada laporan baru /
 *      status berubah.
 *   2. Browser admin minta tiket singkat ke Laravel (route admin
 *      terproteksi sesi + peran), lalu GET /events?ticket=... ke sini.
 *      Tiket ditandatangani HMAC-SHA256 dengan rahasia yang sama dan
 *      kedaluwarsa 5 menit — token rahasia sendiri TIDAK pernah
 *      dikirim ke browser.
 *   3. Peristiwa diteruskan sebagai Server-Sent Events (SSE).
 *
 * Bila server ini mati, website tetap jalan normal: dashboard admin
 * kembali ke polling 30 detik yang sudah ada.
 */

const http = require('http');
const crypto = require('crypto');

const TOKEN = process.env.REALTIME_TOKEN || '';
const HOST = process.env.REALTIME_HOST || '127.0.0.1';
const PORT = parseInt(process.env.REALTIME_PORT || '3001', 10);
// Origin situs yang boleh berlangganan (untuk deploy). Di laptop,
// origin localhost/127.0.0.1 port berapa pun diterima otomatis.
const ALLOWED_ORIGIN = process.env.REALTIME_ALLOWED_ORIGIN || '';

if (TOKEN.length < 16) {
  console.error('REALTIME_TOKEN belum diisi / terlalu pendek (minimal 16 karakter).');
  console.error('Isi token yang SAMA di .env Laravel dan saat menjalankan server ini.');
  console.error('Lihat CATATAN-NODEJS.md. Server tidak dijalankan (fail-closed).');
  process.exit(1);
}

const JENIS_SAH = new Set(['laporan_baru', 'status_berubah', 'agen_selesai']);
const MAKS_KLIEN = 100;
const MAKS_BODY = 16 * 1024;

const klien = new Set();

function samaRahasia(a, b) {
  const ba = Buffer.from(String(a || ''));
  const bb = Buffer.from(String(b || ''));
  if (ba.length !== bb.length || ba.length === 0) return false;
  return crypto.timingSafeEqual(ba, bb);
}

function dariBase64Url(s) {
  return Buffer.from(s.replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8');
}

/** Tiket dari Laravel: base64url(JSON).base64url(HMAC-SHA256). */
function tiketSah(ticket) {
  if (typeof ticket !== 'string' || ticket.length > 1024) return false;
  const titik = ticket.lastIndexOf('.');
  if (titik <= 0) return false;
  const muatan = ticket.slice(0, titik);
  const tanda = ticket.slice(titik + 1);
  const harapan = crypto.createHmac('sha256', TOKEN).update(muatan).digest('base64')
    .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  if (!samaRahasia(tanda, harapan)) return false;
  try {
    const data = JSON.parse(dariBase64Url(muatan));
    return data.kemampuan === 'laporan.antrean'
      && typeof data.exp === 'number'
      && data.exp > Math.floor(Date.now() / 1000);
  } catch {
    return false;
  }
}

function originDiizinkan(origin) {
  if (!origin) return false;
  if (ALLOWED_ORIGIN && origin === ALLOWED_ORIGIN) return true;
  try {
    const u = new URL(origin);
    return (u.protocol === 'http:' || u.protocol === 'https:')
      && (u.hostname === 'localhost' || u.hostname === '127.0.0.1');
  } catch {
    return false;
  }
}

/** Hanya kolom aman yang diteruskan — apa pun selain ini dibuang. */
function saringPeristiwa(data) {
  if (!data || typeof data !== 'object' || !JENIS_SAH.has(data.jenis)) return null;
  const teks = (v, maks) => (typeof v === 'string' ? v.slice(0, maks) : null);
  return {
    jenis: data.jenis,
    public_id: teks(data.public_id, 64),
    judul: teks(data.judul, 120),
    status: teks(data.status, 32),
    antrean: Number.isInteger(data.antrean) && data.antrean >= 0 ? data.antrean : null,
    waktu: teks(data.waktu, 40),
  };
}

function siarkan(peristiwa) {
  const baris = 'data: ' + JSON.stringify(peristiwa) + '\n\n';
  for (const res of klien) {
    try { res.write(baris); } catch { klien.delete(res); }
  }
}

const server = http.createServer((req, res) => {
  const url = new URL(req.url, 'http://localhost');

  if (req.method === 'GET' && url.pathname === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ ok: true, klien: klien.size }));
    return;
  }

  if (req.method === 'POST' && url.pathname === '/publish') {
    if (!samaRahasia(req.headers['x-realtime-token'], TOKEN)) {
      res.writeHead(401, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ ok: false }));
      return;
    }
    let body = '';
    let kebesaran = false;
    req.on('data', (potong) => {
      body += potong;
      if (body.length > MAKS_BODY) { kebesaran = true; req.destroy(); }
    });
    req.on('end', () => {
      if (kebesaran) return;
      let peristiwa = null;
      try { peristiwa = saringPeristiwa(JSON.parse(body)); } catch { peristiwa = null; }
      if (!peristiwa) {
        res.writeHead(422, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ ok: false }));
        return;
      }
      siarkan(peristiwa);
      res.writeHead(200, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ ok: true, klien: klien.size }));
    });
    return;
  }

  if (req.method === 'GET' && url.pathname === '/events') {
    if (!tiketSah(url.searchParams.get('ticket'))) {
      res.writeHead(401, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ ok: false }));
      return;
    }
    if (klien.size >= MAKS_KLIEN) {
      res.writeHead(503, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ ok: false }));
      return;
    }
    const headers = {
      'Content-Type': 'text/event-stream',
      'Cache-Control': 'no-cache',
      Connection: 'keep-alive',
      'X-Accel-Buffering': 'no',
    };
    const origin = req.headers.origin;
    if (originDiizinkan(origin)) {
      headers['Access-Control-Allow-Origin'] = origin;
      headers.Vary = 'Origin';
    }
    res.writeHead(200, headers);
    res.write(': tersambung\n\n');
    klien.add(res);
    const detak = setInterval(() => {
      try { res.write(': detak\n\n'); } catch { /* ditutup di bawah */ }
    }, 25000);
    req.on('close', () => {
      clearInterval(detak);
      klien.delete(res);
    });
    return;
  }

  res.writeHead(404, { 'Content-Type': 'application/json' });
  res.end(JSON.stringify({ ok: false }));
});

server.listen(PORT, HOST, () => {
  console.log('Lampung Care real-time (Node) jalan di http://' + HOST + ':' + PORT);
  console.log('Biarkan jendela ini terbuka. Matikan dengan Ctrl+C.');
});
