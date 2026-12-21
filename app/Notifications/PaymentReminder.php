<?php

namespace App\Notifications;

use App\Models\Student;
use App\Models\User;
use App\Notifications\Concerns\RemindsStudents;
use Illuminate\Support\Collection;

/**
 * Pengingat terjadwal: pendaftaran disetujui tetapi masih ada biaya tanpa bukti / bukti ditolak.
 * VA statis tanpa batas waktu; pengingat berjeda harian (SIPMA_PAYMENT_REMINDER_EVERY).
 */
class PaymentReminder extends SipmaNotification
{
    use RemindsStudents;

    /**
     * @param  Collection<int, Student>  $students
     * @param  string  $total  total tagihan program yang belum dibayar (pengingat satu mahasiswa)
     */
    public function __construct(
        public readonly Collection $students,
        public readonly string $total = '',
    ) {}

    protected function title(): string
    {
        return __('workflow.notifications.payment_reminder.title');
    }

    protected function body(): string
    {
        return $this->students->count() > 1
            ? __('workflow.notifications.payment_reminder.body_many', ['count' => $this->students->count(), 'names' => $this->names()])
            : __('workflow.notifications.payment_reminder.body_one', [
                'name' => $this->students->first()->full_name,
                'fees' => $this->total,
            ]);
    }

    protected function icon(): string
    {
        return 'lucide-wallet';
    }

    protected function tone(): string
    {
        return 'warning';
    }

    protected function url(User $notifiable): string
    {
        return $this->reminderUrl($notifiable, 'approved');
    }
}
