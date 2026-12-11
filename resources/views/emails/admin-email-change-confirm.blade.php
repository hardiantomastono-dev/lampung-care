<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Konfirmasi Email Admin Baru — Lampung Care</title>
</head>
<body style="font-family: sans-serif; color: #1c2a21; line-height: 1.6;">
    <p>Halo,</p>
    <p>Alamat email admin Lampung Care diminta diganti dari <strong>{{ $emailLama }}</strong> ke alamat ini (<strong>{{ $emailBaru }}</strong>).</p>
    <p>Klik tautan berikut untuk mengonfirmasi bahwa alamat ini milik Anda dan mengaktifkan email admin baru. Tautan hanya bekerja di browser yang sedang masuk sebagai admin yang sama — bila belum masuk, masuk dulu sebagai admin itu, lalu klik tautannya lagi dari email ini:</p>
    <p><a href="{{ $tautan }}">{{ $tautan }}</a></p>
    <p>Tautan berlaku {{ $berlakuMenit }} menit sejak tautan dibuat (sebelum email ini terkirim) dan hanya bisa dipakai satu kali — bila email ini terlambat sampai, sisa waktunya bisa kurang dari {{ $berlakuMenit }} menit — sesudah email berubah atau tautan dipakai, tautan tidak berlaku lagi.</p>
    <p>Bila Anda tidak meminta ganti email, abaikan email ini — email admin tetap yang lama.</p>
    <p>— Lampung Care</p>
</body>
</html>
