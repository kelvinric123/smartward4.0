<?php

namespace App\Support;

use App\Models\Hospital;

/**
 * Which discharge summary sections this installation can show, read from
 * the module registry (Modules).
 *
 * A section that belongs to a module is left out of the summary - its tab,
 * its "at a glance" tile, its print option and the queries behind it - unless
 * Modules::usable() says the module is switched on (the hospital shows its
 * sidebar item) and installed (every table it needs exists). The summary
 * carries on without it rather than failing on a missing table or printing
 * an empty box nobody can explain. Sections not listed here (patient,
 * admission, discharge, timeline, sign-off) are always shown.
 *
 * One instance answers for one request: each module is checked once.
 */
final class DischargeSummaryModules
{
    /**
     * Summary section key => the Modules key(s) it belongs to. With several
     * keys the section shows while any one of them is usable.
     */
    public const SECTIONS = [
        'nursing' => ['schedule'],
        // Vitals arrive from the Record page or straight from the monitors.
        'vitals' => ['vital-signs', 'vital-sign-integration'],
        'fluid' => ['fluid-balance'],
        'medications' => ['medications'],
        'infusions' => ['infusions'],
        'transfusions' => ['transfusions'],
        'orders' => ['orders'],
        'assessments' => ['clinical-indicators'],
        'ecg' => ['ecg'],
        'movements' => ['movements'],
    ];

    /**
     * Sections that read fewer tables than their whole module needs: shown
     * while one of the SECTIONS modules is switched on and these tables exist.
     * The nursing roster reads only the ward schedule (nurse per bed per
     * shift) and the ward's shift times, not the roster planner's tables
     * (leave, requests, roster entries), so an install without the planner
     * still shows who nursed the patient.
     */
    public const SECTION_TABLES = [
        'nursing' => ['ward_schedule_assignments', 'nurses', 'shift_settings', 'beds'],
    ];

    /**
     * Parts of a section that stays: the part is left empty when its table
     * is missing. 'ward-alerts' is the calls & alerts half of Clinical alerts,
     * 'care-providers' the provider list under Doctor & care team.
     */
    public const PARTS = [
        'ward-alerts' => 'ward_notifications',
        'care-providers' => 'patient_care_providers',
    ];

    /** @var array<string, bool> */
    private array $checked = [];

    public function __construct(private ?Hospital $hospital = null)
    {
    }

    /** Whether a summary section (or a PARTS key) is shown. */
    public function shows(string $section): bool
    {
        if (array_key_exists($section, $this->checked)) {
            return $this->checked[$section];
        }

        if (isset(self::PARTS[$section])) {
            $shows = Modules::hasTable(self::PARTS[$section]);
        } elseif (isset(self::SECTION_TABLES[$section])) {
            $shows = false;
            foreach (self::SECTIONS[$section] ?? [] as $module) {
                if (Modules::enabled($module, $this->hospital)) {
                    $shows = true;
                    break;
                }
            }
            foreach (self::SECTION_TABLES[$section] as $table) {
                $shows = $shows && Modules::hasTable($table);
            }
        } elseif (isset(self::SECTIONS[$section])) {
            $shows = false;
            foreach (self::SECTIONS[$section] as $module) {
                if (Modules::usable($module, $this->hospital)) {
                    $shows = true;
                    break;
                }
            }
        } else {
            $shows = true;
        }

        return $this->checked[$section] = $shows;
    }

    /**
     * The sections to show, in the order given.
     *
     * @param  array<string, string>  $sections  key => label
     * @return array<string, string>
     */
    public function filter(array $sections): array
    {
        return array_filter($sections, fn($key) => $this->shows($key), ARRAY_FILTER_USE_KEY);
    }
}
