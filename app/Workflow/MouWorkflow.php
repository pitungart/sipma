<?php

namespace App\Workflow;

use App\Enums\MouStatus;
use App\Enums\UserRole;
use App\Models\Agent;
use App\Models\Mou;
use App\Models\Program;
use App\Models\User;
use App\Notifications\MouReviewed;
use App\Notifications\MouSubmitted;
use App\Support\PrivateFiles;
use App\Support\UploadLimits;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;

/**
 * UC-13 / UC-25: agen mengunggah MOU, KUI menyetujui atau menolak (loop revisi A5 → A4).
 * Setiap unggahan disimpan sebagai baris baru agar riwayat MOU tetap ada.
 */
final class MouWorkflow
{
    public function submit(Agent $agent, UploadedFile $file): Mou
    {
        if (! $agent->isProfileComplete()) {
            throw WorkflowException::because('profile_incomplete');
        }

        if ($agent->hasApprovedMou()) {
            throw WorkflowException::because('mou_already_approved');
        }

        if ($agent->mous()->where('status', MouStatus::Pending)->exists()) {
            throw WorkflowException::because('mou_already_pending');
        }

        Validator::validate(['file' => $file], ['file' => ['file', 'mimes:pdf', 'max:'.UploadLimits::mou()]]);

        $mou = $agent->mous()->create([
            'file_path' => PrivateFiles::store($file, PrivateFiles::agentDirectory($agent->getKey(), 'mou'))['file_path'],
            'status' => MouStatus::Pending,
        ]);

        Notification::send(
            User::query()->where('role', UserRole::SuperAdmin)->where('is_active', true)->get(),
            new MouSubmitted($mou),
        );

        return $mou;
    }

    /**
     * Setujui MOU beserta program yang dicakupnya (minimal satu program aktif).
     *
     * Nomor MOU = nomor surat resmi universitas yang tertera di MOU bertanda tangan Rektor
     * (mis. 25/UN14/HK.07.01/2024), diketik staf. SIPMA tidak membuat nomor MOU (30 November 2026).
     *
     * @param  list<string>  $programIds
     */
    public function approve(Mou $mou, array $programIds, string $mouNumber): Mou
    {
        $programIds = Program::query()->where('is_active', true)->whereKey($programIds)->pluck('id')->all();

        if ($programIds === []) {
            throw WorkflowException::because('mou_programs_required');
        }

        $mouNumber = OfficialNumber::clean($mouNumber, 'mou_number');

        if (Mou::query()->where('mou_number', $mouNumber)->whereKeyNot($mou->getKey())->exists()) {
            throw WorkflowException::because('mou_number_taken', ['number' => $mouNumber]);
        }

        return DB::transaction(function () use ($mou, $programIds, $mouNumber): Mou {
            $this->decide($mou, MouStatus::Approved, mouNumber: $mouNumber);
            $mou->programs()->sync($programIds);

            return $mou;
        });
    }

    public function reject(Mou $mou, string $note): Mou
    {
        if (blank($note)) {
            throw WorkflowException::because('note_required');
        }

        return $this->decide($mou, MouStatus::Rejected, $note);
    }

    private function decide(Mou $mou, MouStatus $status, ?string $note = null, ?string $mouNumber = null): Mou
    {
        if ($mou->status !== MouStatus::Pending) {
            throw WorkflowException::because('mou_not_pending');
        }

        $mou->update([
            'status' => $status,
            'mou_number' => $mouNumber ?? $mou->mou_number,
            'revision_note' => $note,
            'verified_by' => auth()->id(),
            'verified_at' => now(),
        ]);

        $mou->agent->user?->notify(new MouReviewed($mou));

        return $mou;
    }
}
