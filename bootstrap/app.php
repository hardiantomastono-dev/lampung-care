<?php

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /* Trusted proxies (B2, ZIP #34): '*' DICABUT — dengan '*',
           siapa pun bisa memalsukan header X-Forwarded-For dan
           mereset semua pembatas berbasis IP (throttle /lapor,
           /masuk, /admin/login, /dukung, SupportService::hashIp()).
           Daftar ini hanya mempercayai proxy LOKAL / jaringan
           privat — deployment saat ini langsung (laptop user, tanpa
           proxy publik di depan), jadi XFF dari IP publik diabaikan
           dan IP klien yang dipakai adalah REMOTE_ADDR.
           PERHATIAN: IP proxy produksi yang sebenarnya masih belum
           diketahui — bila nanti aplikasi duduk di balik proxy
           PUBLIK (mis. load balancer hosting), IP proxy itu HARUS
           ditambahkan ke daftar ini, kalau tidak HSTS/cookie Secure
           bisa terganggu (isSecure() salah baca). */
        $middleware->trustProxies(at: [
            '127.0.0.1',
            '::1',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ]);
        /* Guard admin terpisah: tamu yang belum login sama sekali ke
           /admin/login; warga yang login (guard web) tapi membuka /admin
           adalah "tamu" bagi guard admin — arahkan ke beranda (perilaku
           lama EnsureAdmin), bukan ke login admin. */
        $middleware->redirectGuestsTo(function (Request $request): string {
            /* Halaman verifikasi email (OWASP #3, ZIP #34; ZIP #84:
               halaman kode /email/verifikasi bisa dibuka tamu, jadi
               tidak lagi butuh auth — pola ini dipertahankan untuk
               POST kirim-ulang yang butuh auth). */
            if ($request->is('email/verifikasi*', 'email/verification-notification')) {
                return '/masuk';
            }

            // ZIP #129: dashboard dan website beda tegas — belum
            // login admin (termasuk yang baru login warga/demo)
            // selalu diarahkan ke Masuk Admin, bukan halaman 403
            // gaya website. Sesi warga tidak memberi hak dashboard.
            if ($request->is('admin', 'admin/*') && ! $request->is('admin/login')) {
                return '/admin/login';
            }

            if (Auth::guard('web')->check()) {
                return '/';
            }

            return '/admin/login';
        });
        /* ForceHttps (OWASP #18, ZIP #34): alihkan HTTP ke HTTPS di
           produksi — middleware sendiri yang memeriksa env supaya
           local/testing tidak dialihkan (dev laptop + test tetap
           jalan di HTTP). Didaftarkan global supaya /up dan 404
           ikut dialihkan. */
        $middleware->append(\App\Http\Middleware\ForceHttps::class);
        /* CSP sebagai middleware GLOBAL (OWASP #28, ZIP #34): tadinya
           hanya grup web, sehingga halaman 404 (sebelum route ketemu)
           dan route health /up tidak membawa header CSP. Sebagai
           global, keduanya ikut membawa CSP + header keamanan lain. */
        $middleware->append(\App\Http\Middleware\ContentSecurityPolicy::class);
        /* AuthenticateSession: wajib supaya Auth::logoutOtherDevices()
           (dipanggil sesudah ganti/reset kata sandi) benar-benar mencabut
           sesi lain — tanpa middleware ini pemanggilan itu no-op dan sesi
           penyerang yang sudah login tetap aktif. */
        $middleware->web(append: [
            \Illuminate\Session\Middleware\AuthenticateSession::class,
        ]);
        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureAdmin::class,
            // ZIP #89: Kelola Admin khusus Admin Utama.
            'super-admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            // ZIP #94: gerbang kemampuan per peran staf
            // ('peran:<kemampuan>', peta di User::KEMAMPUAN_PERAN).
            'peran' => \App\Http\Middleware\EnsurePeran::class,
            // ZIP #104: gerbang wajib masuk/daftar untuk seluruh
            // halaman publik (keputusan user opsi 1).
            'wajib-masuk' => \App\Http\Middleware\WajibMasuk::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // R-13 (Hunt 17): halaman error (404/419/429/500) lolos dari
        // middleware CSP — exception dilempar di dalam $next(), jadi
        // baris sesudah $next() di ContentSecurityPolicy::handle()
        // tidak pernah tercapai dan halaman error tidak membawa header
        // keamanan apa pun. Callback `respond` ini dipanggil exception
        // handler untuk SETIAP respons error yang dirender (sebelum
        // dikirim), jadi pasang header yang sama di sini lewat
        // pasangHeaderKeamanan() — satu sumber kebenaran dengan
        // handle(). terminate() SENGAJA tidak dipakai: terminate()
        // berjalan SESUDAH respons dikirim, jadi header di sana tidak
        // pernah sampai ke browser.
        $exceptions->respond(function ($response, $e, $request) {
            \App\Http\Middleware\ContentSecurityPolicy::pasangHeaderKeamanan($response, $request);

            return $response;
        });

        // Hunt 24 C-r05: handler 419 — tombol halaman sesi kedaluwarsa
        // dihitung App\Support\Tombol419 (satu peta di app/, termasuk
        // form kode masuk, tombol Dukung, dan label Dashboard yang jujur
        // soal sesi admin habis) lalu diteruskan ke view errors.419
        // sebagai $tombol419. TokenMismatchException sudah diubah
        // handler menjadi HttpException 419 sebelum callback render,
        // jadi yang ditangkap di sini status 419-nya. Request JSON
        // dibiarkan ke respons JSON bawaan.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() !== 419 || $request->expectsJson()) {
                return null;
            }

            return response()->view('errors.419', [
                'exception' => $e,
                'tombol419' => \App\Support\Tombol419::tombol($request->path()),
            ], 419);
        });

        // H13-M3: LockTimeoutException (session block) — request
        // kedua dari sesi yang sama menunggu kunci sesi sampai
        // block_wait_seconds (15 detik) lalu menyerah. Tanpa
        // handler ini user melihat halaman 500 generik. Dengan
        // handler: 429 + pesan ramah (halaman errors/429 sudah
        // ada), JSON 429 untuk request yang mengharapkan JSON.
        $exceptions->render(function (LockTimeoutException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Permintaan lain dari sesi ini masih berjalan — coba lagi sebentar lagi.',
                ], 429);
            }

            return abort(429, 'Permintaan lain dari sesi ini masih berjalan — coba lagi sebentar lagi.');
        });
    })->create();
