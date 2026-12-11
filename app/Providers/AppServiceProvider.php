<?php

namespace App\Providers;

use App\Models\Report;
use App\Observers\ReportRealtimeObserver;
use App\Models\Setting;
use App\Services\EmailOtpSender;
use App\Services\OtpSender;
use App\Services\PhotoStorage;
use App\Services\WaGatewayOtpSender;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Sender OTP reset kata sandi: dipilih dari config/otp.php. Driver default
        // 'email'. Driver 'log' (LogOtpSender) DIHAPUS: OTP polos di log adalah
        // temuan KRITIS — tidak ada lagi fallback ke log.
        $this->app->bind(OtpSender::class, function () {
            if (config('otp.driver') === 'wa-gateway') {
                return new WaGatewayOtpSender;
            }

            return new EmailOtpSender;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ZIP #124: kabar real-time ke dashboard admin lewat Node.js
        // (laporan baru / status berubah). Token kosong = diam saja.
        Report::observe(ReportRealtimeObserver::class);

        // Migrasi foto laporan lama (disk public → privat) jalan otomatis pada
        // request web pertama sesudah ZIP dipasang, supaya URL lama /storage/...
        // mati tanpa langkah manual.
        if (! $this->app->runningInConsole()) {
            app(PhotoStorage::class)->migrasiOtomatisKePrivat();
        }

        // Aturan kata sandi bawaan: dipakai reset kata sandi — minimal 12 karakter
        // + huruf besar-kecil, angka, dan simbol.
        Password::defaults(function () {
            // max(72) (temuan hunt #33): bcrypt memotong kata sandi
            // di 72 byte — tanpa batas, dua kata sandi yang hanya
            // berbeda sesudah byte ke-72 dianggap sama.
            return Password::min(12)->max(72)->letters()->mixedCase()->numbers()->symbols();
        });

        // Warna aksen + glass frost tersimpan dibagikan ke layout admin
        // supaya SELURUH dashboard admin memakai tampilan yang sama.
        // Situs publik TIDAK memakai layout ini, jadi tidak berubah.
        View::composer('layouts.admin', function ($view) {
            $view->with('accentColor', Setting::accentColor());
            $view->with('accentColorBright', Setting::accentColorBright());
            $view->with('accentColorSurface', Setting::accentColorSurface());
            $view->with('accentColorDeep', Setting::accentColorDeep());
            $view->with('accentColorLight', Setting::accentColorLight());
            $view->with('accentColorOn', Setting::accentColorOn());
            $view->with('glassFrost', Setting::glassFrost());
            $view->with('glassBlurPx', Setting::glassBlurPx());

            // Badge antrean menu Laporan harus ada di SEMUA halaman admin — tidak
            // semua controller melempar badgeBaru.
            if (! array_key_exists('badgeBaru', $view->getData())) {
                $staf = auth('admin')->user();
                $view->with('badgeBaru', ($staf !== null && $staf->boleh('laporan.antrean'))
                    ? Report::hitungBadgeAntrean()
                    : 0);
            }
        });
    }
}
