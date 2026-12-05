<?php

namespace App\Notifications;

use App\Models\FamilyInvitation as Invitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class FamilyInvitation extends Notification
{
    use Queueable;

    public function __construct(
        private readonly Invitation $invitation,
        private readonly string $token,
        private readonly bool $requiresRegistration = false,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute('family.invitations.show', $this->invitation->expires_at->copy()->addDays(Invitation::SIGNATURE_GRACE_DAYS), [
            'invitation' => $this->invitation,
            'token' => $this->token,
        ]);

        $name = $notifiable instanceof User ? $notifiable->name : null;
        $familyName = $this->invitation->family->name;

        $message = (new MailMessage)
            ->subject('Undangan Bergabung Keluarga - '.config('app.name'));

        $message = $name
            ? $message->greeting('Halo '.$name.'!')
            : $message->greeting('Halo!');

        if ($this->requiresRegistration) {
            return $message
                ->line("Anda diundang bergabung dengan {$familyName}.")
                ->line('Email ini belum memiliki akun. Klik tombol di bawah untuk mendaftar dengan email ini; Anda otomatis bergabung ke keluarga.')
                ->action('Daftar & Bergabung', $url)
                ->line('Tautan ini berlaku hingga '.$this->invitation->expires_at->translatedFormat('d F Y H:i').'.')
                ->line('Jika Anda tidak merasa diundang, abaikan email ini.');
        }

        return $message
            ->line("Anda diundang bergabung dengan {$familyName}.")
            ->line('Data pribadi Anda yang lama tidak digabung atau dipindahkan.')
            ->action('Lihat Undangan', $url)
            ->line('Tautan ini berlaku hingga '.$this->invitation->expires_at->translatedFormat('d F Y H:i').'.')
            ->line('Jika Anda tidak merasa diundang, abaikan email ini.');
    }
}
