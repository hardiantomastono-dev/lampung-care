'use strict';
/* Tes server real-time: node --test test.js (tanpa dependensi). */
const { test, before, after } = require('node:test');
const assert = require('node:assert');
const { spawn } = require('node:child_process');
const crypto = require('node:crypto');
const http = require('node:http');

const TOKEN = 'token-tes-realtime-1234567890';
const PORT = 3217;
let anak;

function tiket(exp, kemampuan) {
  const muatan = Buffer.from(JSON.stringify({ kemampuan, exp }))
    .toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  const tanda = crypto.createHmac('sha256', TOKEN).update(muatan).digest('base64')
    .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  return muatan + '.' + tanda;
}

function minta(method, path, headers, body) {
  return new Promise((resolve, reject) => {
    const req = http.request(
      { host: '127.0.0.1', port: PORT, path, method, headers: headers || {} },
      (res) => {
        let data = '';
        res.on('data', (c) => { data += c; });
        res.on('end', () => resolve({ status: res.statusCode, data, headers: res.headers }));
      },
    );
    req.on('error', reject);
    if (body) req.write(body);
    req.end();
  });
}

before(async () => {
  anak = spawn(process.execPath, ['server.js'], {
    cwd: __dirname,
    env: { ...process.env, REALTIME_TOKEN: TOKEN, REALTIME_PORT: String(PORT) },
    stdio: 'ignore',
  });
  for (let i = 0; i < 50; i++) {
    try {
      const r = await minta('GET', '/health');
      if (r.status === 200) return;
    } catch { /* belum jalan */ }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('server tidak kunjung jalan');
});

after(() => { if (anak) anak.kill(); });

test('health ok', async () => {
  const r = await minta('GET', '/health');
  assert.strictEqual(r.status, 200);
  assert.strictEqual(JSON.parse(r.data).ok, true);
});

test('publish tanpa token ditolak 401', async () => {
  const r = await minta('POST', '/publish', { 'Content-Type': 'application/json' },
    JSON.stringify({ jenis: 'laporan_baru' }));
  assert.strictEqual(r.status, 401);
});

test('events tanpa tiket / tiket kedaluwarsa ditolak 401', async () => {
  assert.strictEqual((await minta('GET', '/events')).status, 401);
  const lama = tiket(Math.floor(Date.now() / 1000) - 10, 'laporan.antrean');
  assert.strictEqual((await minta('GET', '/events?ticket=' + lama)).status, 401);
  const salahPeran = tiket(Math.floor(Date.now() / 1000) + 300, 'lainnya');
  assert.strictEqual((await minta('GET', '/events?ticket=' + salahPeran)).status, 401);
});

test('peristiwa sah disiarkan ke pelanggan, kolom pribadi dibuang', async () => {
  const t = tiket(Math.floor(Date.now() / 1000) + 300, 'laporan.antrean');
  const diterima = new Promise((resolve, reject) => {
    const req = http.get(
      { host: '127.0.0.1', port: PORT, path: '/events?ticket=' + t, headers: { Origin: 'http://localhost:8000' } },
      (res) => {
        assert.strictEqual(res.statusCode, 200);
        assert.strictEqual(res.headers['access-control-allow-origin'], 'http://localhost:8000');
        let data = '';
        res.on('data', (c) => {
          data += c;
          if (data.includes('laporan_baru')) { req.destroy(); resolve(data); }
        });
      },
    );
    req.on('error', reject);
    setTimeout(() => reject(new Error('peristiwa tidak diterima')), 5000);
  });
  await new Promise((r) => setTimeout(r, 200));
  const r = await minta('POST', '/publish',
    { 'Content-Type': 'application/json', 'X-Realtime-Token': TOKEN },
    JSON.stringify({
      jenis: 'laporan_baru', public_id: 'abc123', judul: 'Jalan rusak',
      status: 'menunggu_admin', antrean: 3,
      reporter_name: 'Nama Rahasia', reporter_wa: '081234567890',
    }));
  assert.strictEqual(r.status, 200);
  const data = await diterima;
  assert.ok(data.includes('"judul":"Jalan rusak"'));
  assert.ok(!data.includes('Nama Rahasia'), 'nama pelapor tidak boleh disiarkan');
  assert.ok(!data.includes('081234567890'), 'WA pelapor tidak boleh disiarkan');
});

test('jenis peristiwa tak dikenal ditolak 422', async () => {
  const r = await minta('POST', '/publish',
    { 'Content-Type': 'application/json', 'X-Realtime-Token': TOKEN },
    JSON.stringify({ jenis: 'sembarang' }));
  assert.strictEqual(r.status, 422);
});
