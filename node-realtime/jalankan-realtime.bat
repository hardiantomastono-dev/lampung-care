@echo off
rem Lampung Care - jalankan layanan real-time Node.js (ZIP #124).
rem Klik dua kali file ini. Token dibaca otomatis dari ..\.env
rem (baris REALTIME_TOKEN=...) supaya sama persis dengan Laravel.
rem Matikan: tutup jendela ini atau tekan Ctrl+C.
setlocal
cd /d "%~dp0"

where node >nul 2>nul
if errorlevel 1 (
  echo Node.js belum terpasang / belum terbaca.
  echo Pasang Node.js LTS dari https://nodejs.org lalu coba lagi.
  echo Website tetap bisa jalan tanpa Node ^(polling 30 detik^).
  pause
  exit /b 1
)

for /f "tokens=1,* delims==" %%a in ('findstr /b "REALTIME_TOKEN=" "..\.env" 2^>nul') do set "REALTIME_TOKEN=%%b"

if not defined REALTIME_TOKEN (
  echo REALTIME_TOKEN belum diisi di file .env ^(folder laravel^).
  echo Isi token acak panjang minimal 16 karakter, tanpa spasi/kutip.
  echo Lihat CATATAN-NODEJS.md. Website tetap jalan tanpa ini.
  pause
  exit /b 1
)

echo Menjalankan real-time Lampung Care di http://127.0.0.1:3001
echo Biarkan jendela ini terbuka selama dashboard admin dipakai.
node server.js
pause
