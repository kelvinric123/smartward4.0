<?php

namespace App\Support;

use App\Models\Hospital;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * SmartWard's feature modules: which sidebar items switch each one on, and
 * which models (tables) it reads and writes.
 *
 * There is no separate on/off switch. A module is on while the hospital shows
 * at least one of its sidebar items (Theme & Menu tab, NavigationMenu); a
 * module with no sidebar item of its own is part of the core and always on.
 * A module is usable once it is on and every one of its tables exists, so a
 * page can hide a section with Modules::usable('x') and never query a table
 * whose migration has not run.
 *
 * The admin Modules page (ModuleController) lists them with the data checks
 * from ModuleHealth.
 */
final class Modules
{
    /**
     * key => label, description, nav (sidebar item keys that switch it on;
     * empty = core, always on), tab (the per-user Patient Details tab it
     * shows as on the ward dashboard, if any), models (Eloquent classes whose
     * tables and fillable columns it needs).
     */
    public const MODULES = [
        'core' => [
            'label' => 'Core (patients, wards & beds)',
            'description' => 'Patients, wards, beds, admissions and users. Everything else builds on it.',
            'nav' => [],
            'models' => [
                \App\Models\Hospital::class, \App\Models\User::class, \App\Models\Patient::class,
                \App\Models\Ward::class, \App\Models\WardType::class, \App\Models\Bed::class,
                \App\Models\AdmissionLog::class, \App\Models\PatientCareProvider::class,
                \App\Models\Specialty::class, \App\Models\Consultant::class, \App\Models\Anaesthetist::class,
                \App\Models\DietType::class, \App\Models\IsolationType::class,
            ],
        ],
        'ward-dashboard' => [
            'label' => 'Ward Dashboard',
            'description' => 'The ward board, bed boxes and the Patient Details panel.',
            'nav' => ['ward-dashboard', 'critical-care-dashboard'],
            'models' => [\App\Models\WardDashboardSetting::class, \App\Models\WardNotification::class, \App\Models\ShiftSetting::class],
        ],
        'command-center' => [
            'label' => 'Command Center',
            'description' => 'Hospital-wide bed and patient flow boards, including V2 and the ED board.',
            'nav' => ['command-center', 'command-center-v2', 'command-center-ed'],
            'models' => [\App\Models\AmbulanceCall::class, \App\Models\PatientFlowCommandCentre::class],
        ],
        'nurses' => [
            'label' => 'Nurses & credentialing',
            'description' => 'Nurse records, credentials and privileges.',
            'nav' => ['nurses'],
            'models' => [\App\Models\Nurse::class, \App\Models\NurseCredential::class, \App\Models\NursePrivilege::class],
        ],
        'schedule' => [
            'label' => 'Nurse schedule & roster',
            'description' => 'Ward schedule, AI nurse schedule, leave and roster requests. Feeds the discharge summary nursing roster.',
            'nav' => ['ward-schedule', 'ai-schedule'],
            'models' => [
                \App\Models\WardScheduleAssignment::class, \App\Models\WardRosterSetting::class,
                \App\Models\NurseRosterEntry::class, \App\Models\NurseRosterRequest::class,
                \App\Models\NurseLeave::class, \App\Models\WardSpecialDuty::class, \App\Models\PublicHoliday::class,
            ],
        ],
        'vital-signs' => [
            'label' => 'Vital signs',
            'description' => 'Recorded vital signs and early warning scores.',
            'nav' => ['vital-signs'],
            'tab' => 'vitals',
            'models' => [\App\Models\VitalSign::class],
        ],
        'oxygen' => [
            'label' => 'Oxygen therapy',
            'description' => 'Oxygen therapy chart, read with the oxygen on vital signs.',
            'nav' => [],
            'tab' => 'oxygen',
            'models' => [\App\Models\OxygenTherapyChange::class],
        ],
        'fluid-balance' => [
            'label' => 'Intake / output (fluid balance)',
            'description' => 'I/O chart entries, fluid plans and fluid overload assessments.',
            'nav' => [],
            'tab' => 'io',
            'models' => [\App\Models\FluidBalanceEntry::class, \App\Models\FluidBalancePlan::class, \App\Models\FluidOverloadAssessment::class],
        ],
        'medications' => [
            'label' => 'Medication monitoring',
            'description' => 'Medication orders and administrations.',
            'nav' => [],
            'tab' => 'medications',
            'models' => [\App\Models\Medication::class, \App\Models\PatientMedication::class, \App\Models\MedicationAdministration::class],
        ],
        'infusions' => [
            'label' => 'Infusion integration',
            'description' => 'Infusion pumps and infusions from the infusion engine.',
            'nav' => ['infusion-integration'],
            'tab' => 'infusion',
            'models' => [\App\Models\Infusion::class, \App\Models\InfusionPump::class, \App\Models\InfusionApiUser::class, \App\Models\InfusionApiLog::class],
        ],
        'transfusions' => [
            'label' => 'Blood transfusion',
            'description' => 'Blood transfusion records.',
            'nav' => [],
            'models' => [\App\Models\BloodTransfusion::class],
        ],
        'orders' => [
            'label' => 'Consultant orders & notes',
            'description' => 'Consultant orders, handovers, notes, referrals and lab investigations.',
            'nav' => [],
            'models' => [
                \App\Models\ConsultantOrder::class, \App\Models\ConsultantOrderHandover::class,
                \App\Models\ConsultantNote::class, \App\Models\PatientReferral::class, \App\Models\LabInvestigation::class,
            ],
        ],
        'clinical-indicators' => [
            'label' => 'Assessments & HGT',
            'description' => 'Clinical indicator scores (assessments) and glucose (HGT) readings.',
            'nav' => [],
            'models' => [\App\Models\ClinicalIndicator::class, \App\Models\ClinicalIndicatorScore::class, \App\Models\SugarReading::class],
        ],
        'nursing-plan' => [
            'label' => 'Nursing care plan',
            'description' => 'Care plan items, evaluations, handovers and acuity ratings.',
            'nav' => [],
            'tab' => 'nursing_plan',
            'models' => [
                \App\Models\NursingCarePlanItem::class, \App\Models\NursingCarePlanEvaluation::class,
                \App\Models\NurseHandover::class, \App\Models\PatientAcuityRating::class,
            ],
        ],
        'movements' => [
            'label' => 'Transfers & movements',
            'description' => 'Patient movements out of the ward and back.',
            'nav' => [],
            'tab' => 'movement',
            'models' => [\App\Models\PatientMovement::class],
        ],
        'discharge-summary' => [
            'label' => 'Discharge summary',
            'description' => 'Discharge summaries built from the other modules\' records.',
            'nav' => ['discharge-summaries'],
            'tab' => 'discharge_summary',
            'models' => [\App\Models\AdmissionLog::class],
        ],
        'vital-sign-integration' => [
            'label' => 'Vital sign integration',
            'description' => 'Monitors and gateways that push vital signs.',
            'nav' => ['vital-sign-integration'],
            'models' => [
                \App\Models\VitalSignMonitorDevice::class, \App\Models\VitalSignApiLog::class,
                \App\Models\QmedGateway::class, \App\Models\GatewayNurseBinding::class, \App\Models\ApiUser::class,
            ],
        ],
        'ecg' => [
            'label' => 'ECG',
            'description' => 'ECG uploads from the monitors.',
            'nav' => ['ecg'],
            'models' => [\App\Models\EcgUpload::class],
        ],
        'adt' => [
            'label' => 'ADT (HL7)',
            'description' => 'Admission, discharge and transfer messages from the HIS.',
            'nav' => ['adt-config', 'adt-test'],
            'models' => [
                \App\Models\AdtConfiguration::class, \App\Models\AdtMessageLog::class, \App\Models\AdtWardMapping::class,
                \App\Models\AdtBedMapping::class, \App\Models\AdtDoctorMapping::class, \App\Models\AdtDietMapping::class,
                \App\Models\AdtIsolationMapping::class, \App\Models\AdtHospitalMapping::class, \App\Models\BbraunHl7Log::class,
            ],
        ],
        'ldap' => [
            'label' => 'LDAP',
            'description' => 'Sign-in through the hospital directory.',
            'nav' => ['ldap'],
            'models' => [\App\Models\LdapConfiguration::class, \App\Models\LdapRoleMapping::class],
        ],
        'ekad' => [
            'label' => 'EKad (E-Ink)',
            'description' => 'E-ink bedside displays.',
            'nav' => ['ekad'],
            'models' => [\App\Models\EkadConfiguration::class, \App\Models\EkadBedMapping::class, \App\Models\EkadTemplate::class, \App\Models\EkadResponseLog::class],
        ],
        'terminal' => [
            'label' => 'Patient information terminal',
            'description' => 'Bedside terminals paired per bed.',
            'nav' => [],
            'models' => [\App\Models\TerminalDevice::class],
        ],
        'user-activities' => [
            'label' => 'User activity log',
            'description' => 'Who did what, for Application Logs.',
            'nav' => ['user-activities'],
            'models' => [\App\Models\UserActivity::class],
        ],
    ];

    /** @return list<string> every module key */
    public static function keys(): array
    {
        return array_keys(self::MODULES);
    }

    /** @return array{label: string, description: string, nav: list<string>, tab?: string, models: list<class-string<Model>>}|null */
    public static function definition(string $key): ?array
    {
        return self::MODULES[$key] ?? null;
    }

    /**
     * Whether the hospital has the module switched on: it shows at least one
     * of the module's sidebar items. Core modules (no sidebar item) and
     * unknown keys count as on, so a typo never hides a section.
     */
    public static function enabled(string $key, ?Hospital $hospital = null): bool
    {
        $nav = self::MODULES[$key]['nav'] ?? [];
        if ($nav === []) {
            return true;
        }

        $hospital ??= self::hospital();

        return NavigationMenu::for($hospital)->showsAny(...$nav);
    }

    /** Every table the module needs exists. */
    public static function tablesReady(string $key): bool
    {
        foreach (self::tables($key) as $table) {
            if (!self::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /** On, and safe to query: what a page should check before showing a module's section. */
    public static function usable(string $key, ?Hospital $hospital = null): bool
    {
        return self::enabled($key, $hospital) && self::tablesReady($key);
    }

    /** @return list<string> the module's table names */
    public static function tables(string $key): array
    {
        return array_values(array_unique(array_map(
            // A model this install does not ship counts as a missing table, so its module stays off
            fn (string $class) => class_exists($class) ? (new $class)->getTable() : 'missing:' . $class,
            self::MODULES[$key]['models'] ?? [],
        )));
    }

    public static function hasTable(string $table): bool
    {
        // Not cached: under Octane a static cache would outlive a migration
        try {
            return Schema::hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }

    private static function hospital(): ?Hospital
    {
        try {
            return Hospital::first();
        } catch (Throwable) {
            return null;
        }
    }
}
