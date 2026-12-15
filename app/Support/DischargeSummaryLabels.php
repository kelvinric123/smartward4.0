<?php

namespace App\Support;

/**
 * Labels and codes the discharge summary needs that the newer Patient and
 * AdmissionLog models carry (Patient::NBM_DIET_CODES, FEEDING_ROUTES,
 * allergySeverity(), AdmissionLog::actionLabel()). Kept here so the summary
 * runs on an install whose models predate them, without changing those models.
 */
final class DischargeSummaryLabels
{
    /** Non-oral feeding routes (value => label) */
    public const FEEDING_ROUTES = [
        'ngt' => 'Nasogastric Tube (NGT)',
        'ogt' => 'Orogastric Tube (OGT)',
        'peg' => 'PEG / Gastrostomy',
        'nj' => 'Nasojejunal Tube (NJ)',
        'tpn' => 'Total Parenteral Nutrition (TPN)',
    ];

    /** Diet codes that mean Nil By Mouth */
    public const NBM_DIET_CODES = ['NBM', 'NPO'];

    /** Allergy severity codes, as sent in HL7 AL1-4 (table 0128) */
    public const ALLERGY_SEVERITIES = [
        'MI' => 'Mild',
        'MO' => 'Moderate',
        'SV' => 'Severe',
        'U' => 'Unknown',
    ];

    public const ACTION_LABELS = [
        'prebook' => 'Prebook',
        'prebook-pending' => 'Prebook (bed pending)',
        'prebook-activated' => 'Prebook activated',
        'cancel-prebook' => 'Prebook cancelled',
        'check-in' => 'Check-in',
        'admit' => 'Admit',
        'transfer' => 'Transfer',
        'discharge_scheduled' => 'Discharge scheduled',
        'pending_discharge' => 'Pending discharge',
        'discharge' => 'Discharge',
        'bed_release' => 'Bed release',
    ];

    /** Severity label of one stored allergy entry, or null when none was recorded. */
    public static function allergySeverity(mixed $allergy): ?string
    {
        if (!is_array($allergy)) {
            return null;
        }

        return ($allergy['severity'] ?? null)
            ?: (self::ALLERGY_SEVERITIES[strtoupper((string) ($allergy['severity_code'] ?? ''))] ?? null);
    }

    public static function actionLabel(?string $action): string
    {
        return self::ACTION_LABELS[$action] ?? ucfirst(str_replace(['_', '-'], ' ', (string) $action));
    }
}
