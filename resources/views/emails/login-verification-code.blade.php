<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Kode Masuk — Lampung Care</title>
</head>
<body style="font-family: sans-serif; color: #1c2a21; line-height: 1.6;">
    <p>Halo,</p>
    <p>Anda sedang masuk ke akun Lampung Care. Berikut kode masuk Anda:</p>
    <p style="font-size: 28px; font-weight: bold; letter-spacing: 6px; color: #1f3d2b;">{{ $kode }}</p>
    <p>Kode berlaku {{ $expiresMinutes }} menit sejak kode dibuat (sebelum email ini terkirim) dan hanya bisa dipakai satu kali — bila email ini terlambat sampai, sisa waktunya bisa kurang dari {{ $expiresMinutes }} menit. Meminta kode baru membuat kode sebelumnya tidak berlaku, jadi pakai kode dari email paling baru. Kode hangus sesudah {{ $maxAttempts }} kali salah memasukkan; sesudah itu minta kode baru. Masukkan kode ini di halaman kode masuk untuk menyelesaikan proses masuk. Jangan berikan kode ini kepada siapa pun, termasuk pihak yang mengaku dari Lampung Care.</p>
    <p>Bila Anda tidak sedang masuk ke Lampung Care, abaikan email ini dan pertimbangkan mengganti kata sandi Anda.</p>
    <p>— Lampung Care</p>
</body>
</html>
