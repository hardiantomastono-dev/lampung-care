<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Bahasa aplikasi (item 22): locale + fallback di-hardcode 'id' di
 * config/app.php — tidak lagi dibaca dari env, supaya tidak bisa
 * jatuh ke 'en' lewat .env (APP_FALLBACK_LOCALE=en).
 *
 * Catatan ZIP #58: hardcode locale SAJA tidak cukup — tanpa file
 * lang/id/*.php, translator mengembalikan kunci mentah
 * ("validation.min.string") karena framework hanya membawa lang/en.
 * Tes di bawah mengunci hasil terjemahan NYATA, bukan hanya nilai
 * config.
 */
class LocaleTest extends TestCase
{
    public function test_locale_aplikasi_indonesia(): void
    {
        $this->assertSame('id', config('app.locale'));
        $this->assertSame('id', config('app.fallback_locale'));
        $this->assertSame('id', $this->app->getLocale());
    }

    public function test_pesan_validasi_bahasa_indonesia(): void
    {
        $this->assertStringContainsString(
            'karakter',
            __('validation.min.string', ['attribute' => 'kata sandi', 'min' => 12])
        );
        $this->assertStringContainsString(
            'huruf besar',
            __('validation.password.mixed', ['attribute' => 'kata sandi'])
        );
        $this->assertStringContainsString(
            'wajib diisi',
            __('validation.required', ['attribute' => 'email'])
        );
        $this->assertStringContainsString('tidak cocok', __('auth.failed'));
    }

    public function test_pesan_inggris_tetap_jalan_bila_locale_en(): void
    {
        $this->app->setLocale('en');

        $this->assertStringContainsString(
            'characters',
            __('validation.min.string', ['attribute' => 'password', 'min' => 12])
        );
        $this->assertStringContainsString(
            'uppercase and one lowercase',
            __('validation.password.mixed', ['attribute' => 'password'])
        );
    }
}
