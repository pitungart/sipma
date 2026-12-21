<?php

namespace App\Workflow;

/**
 * Nomor surat resmi universitas yang dicatat SIPMA apa adanya (nomor MOU dari Rektor, nomor LOA
 * dari WR4). Diketik staf, tidak dibuat Sistem → Penomoran (keputusan 30 November 2026).
 */
final class OfficialNumber
{
    public const MAX_LENGTH = 100;

    /**
     * Rapikan spasi lalu pastikan terisi dan tidak melebihi panjang kolom.
     *
     * @param  string  $field  mou_number | loa_number (kunci pesan galat "{$field}_required")
     */
    public static function clean(?string $number, string $field): string
    {
        $number = trim(preg_replace('/\s+/u', ' ', (string) $number) ?? '');

        if ($number === '') {
            throw WorkflowException::because("{$field}_required");
        }

        if (mb_strlen($number) > self::MAX_LENGTH) {
            throw WorkflowException::because('number_too_long', ['max' => self::MAX_LENGTH]);
        }

        return $number;
    }
}
