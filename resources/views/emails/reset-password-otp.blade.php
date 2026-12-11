<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Kode OTP Reset Kata Sandi — Lampung Care</title>
</head>
<body style="font-family: sans-serif; color: #1c2a21; line-height: 1.6;">
    <p>Halo,</p>
    <p>Anda meminta reset kata sandi akun Lampung Care. Berikut kode OTP Anda:</p>
    <p style="font-size: 28px; font-weight: bold; letter-spacing: 6px; color: #1f3d2b;">{{ $otp }}</p>
    <p>Kode berlaku {{ $expiresMinutes }} menit sejak kode dibuat (sebelum email ini terkirim) dan hanya bisa dipakai satu kali — bila email ini terlambat sampai, sisa waktunya bisa kurang dari {{ $expiresMinutes }} menit. Meminta kode baru membuat kode sebelumnya tidak berlaku, jadi pakai kode dari email paling baru. Kode hangus sesudah {{ $maxAttempts }} kali salah memasukkan; sesudah itu minta kode baru. Jangan berikan kode ini kepada siapa pun, termasuk pihak yang mengaku dari Lampung Care.</p>
    <p>Bila Anda tidak meminta reset kata sandi, abaikan email ini — kata sandi Anda tetap aman.</p>
    <p>— Lampung Care</p>
</body>
</html>
