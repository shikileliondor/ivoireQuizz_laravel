<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class VerifyEmailNotification extends Notification
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $expiresInMinutes = (int) config('auth_links.verification_expire', 60);
        $homeUrl = rtrim((string) config('app.url'), '/');
        $path = URL::temporarySignedRoute(
            'site.email.verify',
            now()->addMinutes($expiresInMinutes),
            ['id' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())],
            false,
        );
        $url = rtrim((string) config('auth_links.url'), '/').$path;

        return (new MailMessage)
            ->subject('Vérifiez votre adresse email IvoirQuizz')
            ->greeting('Bienvenue sur IvoirQuizz !')
            ->line('Votre compte est déjà accessible. Confirmez simplement votre adresse email pour la sécuriser.')
            ->action('Vérifier mon adresse', $url)
            ->line("Ce lien expirera dans {$expiresInMinutes} minutes.")
            ->line('Ignorez ce message si vous n’êtes pas à l’origine de cette inscription.')
            ->view([
                'html' => 'mail.verify-email',
                'text' => 'mail.verify-email-text',
            ], [
                'verificationUrl' => $url,
                'expiresInMinutes' => $expiresInMinutes,
                'logoUrl' => $homeUrl.'/images/app_icon.png',
                'homeUrl' => $homeUrl,
            ]);
    }
}
