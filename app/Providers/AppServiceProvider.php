<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        VerifyEmail::toMailUsing(function (object $notifiable, string $url): MailMessage {
            return (new MailMessage)
                ->subject('Aktivasi Akun — Sekretariat Rapat')
                ->greeting('Halo '.$notifiable->name.',')
                ->line('Akun Anda telah dibuat oleh administrator. Aktifkan akun dengan menekan tombol di bawah ini.')
                ->action('Aktifkan Akun Sekarang', $url)
                ->line('Tautan aktivasi ini khusus untuk email '.$notifiable->email.' dan hanya berlaku untuk akun ini.')
                ->line('Jika Anda tidak merasa membuat/menerima akun ini, abaikan email ini.')
                ->line('Setelah akun aktif, silakan login menggunakan email dan kata sandi yang diberikan administrator.');
        });
    }
}
