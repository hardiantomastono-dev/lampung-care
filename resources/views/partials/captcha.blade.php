{{-- Verifikasi Keamanan (permintaan user 10 Des 21:38): soal hitungan
     puluhan sebagai GAMBAR (latar gelap, angka berwarna, garis
     pengganggu), tombol Ganti Soal, kotak "Hasil = ?" di samping.
     Jawaban hanya hash di session, sekali pakai, 10 menit.
     $captchaKey membedakan form; $captchaId id input. --}}
@php($captchaId = $captchaId ?? 'captchaAnswer')
@php($captchaKey = $captchaKey ?? 'masuk')
@php($captchaShowError = $captchaShowError ?? true)
<div class="captcha-field">
    <div class="captcha-head">
        <span class="captcha-title">🛡 Verifikasi Keamanan</span>
        <button type="button" class="captcha-ganti" data-captcha-ganti="{{ $captchaKey }}">↻ Ganti Soal</button>
    </div>
    <div class="captcha-row">
        <img class="captcha-img" src="{{ \App\Services\SimpleCaptcha::gambar($captchaQuestion) }}" alt="Soal hitungan verifikasi" width="300" height="88">
        <input type="text" id="{{ $captchaId }}" name="captcha" required inputmode="numeric" pattern="[0-9]+" autocomplete="off" placeholder="Hasil = ?" aria-label="Hasil hitungan">
    </div>
    <span class="hint">Bukti manusia — jawab hitungan di gambar.</span>
    @if ($captchaShowError)
    @error('captcha')
        <span class="field-error">{{ $message }}</span>
    @enderror
    @endif
</div>
<script src="{{ asset('js/captcha.js') }}?v={{ filemtime(public_path('js/captcha.js')) }}" defer></script>
