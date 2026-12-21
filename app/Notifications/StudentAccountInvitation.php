<?php

namespace App\Notifications;

use App\Models\Student;
use App\Models\User;
use App\Support\StudentAccounts;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Undangan membuat password portal. Selalu lewat email (seperti reset password), tidak mengikuti
 * saklar notifikasi email. Dua alasan:
 * - ENROLLED: mahasiswa dari agen ditandai Aktif (KTM & rubrik);
 * - REGISTERED: pendaftar didaftarkan KUI dan pendaftarannya diajukan (30 November 2026).
 */
class StudentAccountInvitation extends SipmaNotification
{
    public const ENROLLED = 'enrolled';

    public const REGISTERED = 'registered';

    public function __construct(public readonly Student $student, public readonly string $reason = self::ENROLLED) {}

    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    protected function title(): string
    {
        return $this->reason === self::REGISTERED
            ? __('workflow.notifications.student_invitation.registered_title')
            : __('workflow.notifications.student_invitation.title');
    }

    protected function body(): string
    {
        return __($this->reason === self::REGISTERED
            ? 'workflow.notifications.student_invitation.registered_body'
            : 'workflow.notifications.student_invitation.body', [
                'name' => $this->student->full_name,
                'program' => $this->student->program?->name,
                'number' => $this->student->registration_number,
            ]);
    }

    protected function icon(): string
    {
        return 'lucide-key-round';
    }

    protected function tone(): string
    {
        return 'success';
    }

    protected function url(User $notifiable): string
    {
        return StudentAccounts::invitationUrl($notifiable);
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title().' · SIPMA')
            ->greeting(__('workflow.notifications.greeting', ['name' => $notifiable->name]))
            ->line($this->body())
            ->action(__('workflow.notifications.student_invitation.action'), $this->url($notifiable))
            ->line(__('workflow.notifications.student_invitation.expiry', [
                'days' => config('sipma.invitation_days'),
                'email' => $notifiable->email,
            ]))
            ->salutation(__('workflow.notifications.salutation'));
    }
}
