<?php

namespace App\Services;

use App\Http\Controllers\WardDashboardController;
use App\Models\AdmissionLog;
use App\Models\Bed;
use App\Models\Infusion;
use App\Models\Patient;
use App\Models\PatientCareProvider;
use App\Models\ShiftSetting;
use App\Models\VitalSign;
use App\Models\Ward;
use App\Models\WardDashboardSetting;
use App\Models\WardNotification;
use App\Models\WardScheduleAssignment;
use App\Services\NurseScheduling\RosterSlot;
use App\Support\AdmissionEpisode;
use App\Support\AdmissionTimeline;
use App\Support\DischargeSummaryModules;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Assembles the discharge summary for one admission.
 *
 * An admission is not a row anywhere - it is the span between an admit /
 * check-in log and the discharge log that closes it (see AdmissionEpisode).
 * Everything the summary prints (vitals, ECGs, infusions) is therefore pulled
 * by time window rather than by a foreign key.
 */
class DischargeSummaryService
{
    /** Log actions that OPEN an admission. */
    public const ADMISSION_ACTIONS = ['admit', 'check-in'];

    /** Log action that CLOSES one. */
    public const DISCHARGE_ACTION = 'discharge';

    /** Roster shift codes, in the order the ward schedule runs them. */
    public const SHIFTS = ['AM', 'PM', 'ON'];

    /**
     * The summary's sections, in print order. The on-screen tabs and the
     * print-section chooser are both built from this, so a section added here
     * appears in both without either page being edited.
     */
    public const SECTIONS = [
        'patient' => 'Patient',
        'admission' => 'Admission',
        'discharge' => 'Discharge',
        'highlights' => 'Stay at a glance',
        'alerts' => 'Clinical alerts',
        'care-team' => 'Doctor & care team',
        'nursing' => 'Nursing roster',
        'timeline' => 'Clinical timeline',
        'vitals' => 'Vital signs',
        'fluid' => 'Intake / output',
        'medications' => 'Medications',
        'infusions' => 'Infusions',
        'transfusions' => 'Blood transfusion',
        'orders' => 'Orders & notes',
        'assessments' => 'Assessments & HGT',
        'ecg' => 'ECG recordings',
        'movements' => 'Transfers & movements',
        'signoff' => 'Sign-off',
    ];

    /** Early warning systems the ward dashboard can score with (clinical_settings.ews_system). */
    public const EWS_LABELS = [
        'ews_ihh' => 'EWS',
        'news2' => 'NEWS2',
        'news' => 'NEWS',
        'mews' => 'MEWS',
        'pews' => 'PEWS',
    ];

    public function __construct(
        private EcgArchive $ecgArchive,
        private DischargeSummaryRecords $records,
    ) {
    }

    // ------------------------------------------------------------------ list

    /** Sort orders the list offers, keyed by the value of ?sort=. */
    public const SORTS = [
        'recent_discharge' => 'Recently discharged',
        'recent_admission' => 'Recently admitted',
        'oldest_admission' => 'Oldest admission',
        'name' => 'Patient name (A-Z)',
    ];

    /** Words people type in front of a value ("bed 12", "MRN 123") that are not part of it. */
    protected const SEARCH_NOISE_WORDS = ['bed', 'mrn', 'ic', 'ward', 'dr', 'dr.'];

    /**
     * Admissions for the list page, each with its episode resolved so the row
     * can show discharge state without an N+1.
     *
     * Filters: ward_id, bed_number, consultant, search, status
     * ('discharged'|'admitted'; anything else lists both), from_date, to_date
     * (against the admission date), sort (a key of SORTS; recently discharged
     * when missing).
     */
    public function admissions(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->filteredAdmissions($filters)
            ->with(['patient.consultant', 'ward', 'user']);

        $this->applySort($query, $filters['sort'] ?? 'recent_discharge', $filters['status'] ?? '');

        $admissions = $query->paginate($perPage)->withQueryString();

        $this->attachEpisodes(collect($admissions->items()));

        return $admissions;
    }

    /**
     * The options each dependent filter can offer, given the other filters.
     *
     * Every list is narrowed by every filter except its own (and the search
     * box, so a dropdown does not empty itself while someone is still
     * typing): picking a ward leaves only that ward's beds and consultants,
     * picking a consultant leaves only the wards and beds they had patients
     * in, and so on. Beds are only offered once a ward is picked, because bed
     * numbers repeat from ward to ward.
     *
     * @return array{wards: Collection, beds: Collection, consultants: Collection}
     */
    public function filterOptions(array $filters): array
    {
        $facet = fn(string ...$without) => $this->filteredAdmissions(
            array_diff_key($filters, array_flip(array_merge(['search'], $without)))
        );

        $wardCounts = $facet('ward_id', 'bed_number')
            ->selectRaw('ward_id, COUNT(*) AS total')
            ->groupBy('ward_id')
            ->pluck('total', 'ward_id');

        $wards = Ward::where('is_active', true)
            ->orderBy('ward_name')
            ->get(['id', 'ward_name'])
            ->map(fn(Ward $ward) => [
                'id' => (string) $ward->id,
                'name' => $ward->ward_name,
                'count' => (int) ($wardCounts[$ward->id] ?? 0),
            ]);

        $beds = collect();
        if (!empty($filters['ward_id'])) {
            $beds = $facet('bed_number')
                ->whereNotNull('bed_number')
                ->where('bed_number', '!=', '')
                ->selectRaw('bed_number, COUNT(*) AS total')
                ->groupBy('bed_number')
                ->get()
                ->map(fn($row) => ['value' => (string) $row->bed_number, 'count' => (int) $row->total])
                ->sortBy('value', SORT_NATURAL | SORT_FLAG_CASE)
                ->values();
        }

        $consultants = $facet('consultant')
            ->whereNotNull('consultant_name')
            ->where('consultant_name', '!=', '')
            ->selectRaw('consultant_name, COUNT(*) AS total')
            ->groupBy('consultant_name')
            ->get()
            ->map(fn($row) => ['value' => (string) $row->consultant_name, 'count' => (int) $row->total])
            ->sortBy('value', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return compact('wards', 'beds', 'consultants');
    }

    /**
     * Admission rows matching the filters, unsorted and without eager loads,
     * so the list and the filter options are always counted the same way.
     */
    protected function filteredAdmissions(array $filters): Builder
    {
        $query = AdmissionLog::query()->whereIn('action', self::ADMISSION_ACTIONS);

        if (!empty($filters['ward_id'])) {
            $query->where('ward_id', $filters['ward_id']);
        }

        if (!empty($filters['bed_number'])) {
            $query->where('bed_number', $filters['bed_number']);
        }

        if (!empty($filters['consultant'])) {
            $query->where('consultant_name', $filters['consultant']);
        }

        $this->applySearch($query, (string) ($filters['search'] ?? ''));

        if (!empty($filters['from_date'])) {
            $query->whereRaw('DATE(COALESCE(admitted_at, created_at)) >= ?', [$filters['from_date']]);
        }

        if (!empty($filters['to_date'])) {
            $query->whereRaw('DATE(COALESCE(admitted_at, created_at)) <= ?', [$filters['to_date']]);
        }

        if (($filters['status'] ?? '') === 'discharged') {
            $query->whereRaw($this->hasClosingDischargeSql());
        } elseif (($filters['status'] ?? '') === 'admitted') {
            $query->whereRaw('NOT ' . $this->hasClosingDischargeSql());
        }

        return $query;
    }

    /**
     * Free-text search. The text is split into words and every word has to
     * match somewhere - patient name (as logged or as on the patient record),
     * MRN, IC / passport (with or without its dashes), bed, ward or
     * consultant - so "ali 12" finds Ali in bed 12 and "icu tan" finds Tan in
     * the ICU. Matching is partial and ignores case.
     */
    protected function applySearch(Builder $query, string $search): void
    {
        $words = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // "Bed 12" or "MRN 0042": the label is not part of the value. Kept
        // when it is the only word, in case someone really is called Ward.
        $meaningful = array_values(array_filter(
            $words,
            fn(string $word) => !in_array(mb_strtolower($word), self::SEARCH_NOISE_WORDS, true)
        ));
        if ($meaningful) {
            $words = $meaningful;
        }

        foreach (array_slice($words, 0, 8) as $word) {
            $like = '%' . $this->escapeLike(mb_strtolower($word)) . '%';
            $digits = str_replace(['-', ' '], '', $word);
            $digitsLike = '%' . $this->escapeLike(mb_strtolower($digits)) . '%';

            $query->where(function (Builder $q) use ($like, $digitsLike) {
                $q->whereRaw('LOWER(admission_logs.patient_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(admission_logs.mrn) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(admission_logs.bed_number) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(admission_logs.consultant_name) LIKE ?', [$like])
                    ->orWhereExists(fn($sub) => $sub->selectRaw('1')
                        ->from('wards')
                        ->whereColumn('wards.id', 'admission_logs.ward_id')
                        ->whereRaw('LOWER(wards.ward_name) LIKE ?', [$like]))
                    ->orWhereExists(fn($sub) => $sub->selectRaw('1')
                        ->from('patients')
                        ->whereColumn('patients.id', 'admission_logs.patient_id')
                        ->where(fn($p) => $p->whereRaw('LOWER(patients.name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(patients.mrn) LIKE ?', [$like])
                            ->orWhereRaw("LOWER(REPLACE(patients.ic_passport, '-', '')) LIKE ?", [$digitsLike])));
            });
        }
    }

    protected function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    /**
     * Order the list. "Recently discharged" puts the newest discharge first
     * and any admission still open after the discharged ones; when only open
     * admissions are listed there is no discharge to sort by, so it falls
     * back to the newest admission.
     */
    protected function applySort(Builder $query, string $sort, string $status): void
    {
        $admittedAt = 'COALESCE(admission_logs.admitted_at, admission_logs.created_at)';

        if ($sort === 'recent_discharge' && $status !== 'admitted') {
            $dischargedAt = $this->closingDischargeAtSql();
            $query->orderByRaw("({$dischargedAt}) IS NULL")
                ->orderByRaw("({$dischargedAt}) DESC");
        } elseif ($sort === 'oldest_admission') {
            $query->orderByRaw("{$admittedAt} ASC")->orderBy('admission_logs.id');

            return;
        } elseif ($sort === 'name') {
            $query->orderBy('admission_logs.patient_name');
        }

        $query->orderByRaw("{$admittedAt} DESC")->orderByDesc('admission_logs.id');
    }

    /**
     * When the discharge that closed an admission row happened (its recorded
     * time, or when it was filed for logs older than discharged_at), or NULL
     * while the admission is open. Same pairing rule as hasClosingDischargeSql().
     */
    protected function closingDischargeAtSql(): string
    {
        return <<<'SQL'
        SELECT COALESCE(d.discharged_at, d.created_at)
        FROM admission_logs d
        WHERE d.patient_id = admission_logs.patient_id
          AND d.action = 'discharge'
          AND d.created_at >= admission_logs.created_at
          AND d.created_at <= COALESCE((
                SELECT MIN(n.created_at)
                FROM admission_logs n
                WHERE n.patient_id = admission_logs.patient_id
                  AND n.action IN ('admit', 'check-in')
                  AND n.created_at > admission_logs.created_at
          ), d.created_at)
        ORDER BY d.created_at
        LIMIT 1
        SQL;
    }

    /**
     * Whether an admission row was closed by a discharge - the SQL twin of
     * resolveEpisode(), so the list's "Discharged" badge can never disagree
     * with the summary that row opens.
     *
     * The inner COALESCE is the "bounded by the next admission" rule: a
     * discharge only closes this admission if it was filed before the patient
     * was admitted again. With no later admission the bound collapses to the
     * discharge's own timestamp and the comparison is trivially true.
     */
    protected function hasClosingDischargeSql(): string
    {
        return <<<'SQL'
        EXISTS (
            SELECT 1
            FROM admission_logs d
            WHERE d.patient_id = admission_logs.patient_id
              AND d.action = 'discharge'
              AND d.created_at >= admission_logs.created_at
              AND d.created_at <= COALESCE((
                    SELECT MIN(n.created_at)
                    FROM admission_logs n
                    WHERE n.patient_id = admission_logs.patient_id
                      AND n.action IN ('admit', 'check-in')
                      AND n.created_at > admission_logs.created_at
              ), d.created_at)
        )
        SQL;
    }

    // -------------------------------------------------------------- episodes

    /**
     * Resolve and attach the episode for each admission row, loading every
     * relevant log for those patients in one query.
     */
    public function attachEpisodes(Collection $admissions): void
    {
        if ($admissions->isEmpty()) {
            return;
        }

        $logsByPatient = AdmissionLog::with('user')
            ->whereIn('patient_id', $admissions->pluck('patient_id')->unique()->all())
            ->whereIn('action', array_merge(self::ADMISSION_ACTIONS, [self::DISCHARGE_ACTION]))
            ->orderBy('created_at')
            ->get()
            ->groupBy('patient_id');

        foreach ($admissions as $admission) {
            $admission->setAttribute('episode', $this->resolveEpisode(
                $admission,
                $logsByPatient->get($admission->patient_id) ?? collect()
            ));
        }
    }

    /**
     * The episode for a single admission row.
     */
    public function episodeFor(AdmissionLog $admission): AdmissionEpisode
    {
        $logs = AdmissionLog::with('user')
            ->where('patient_id', $admission->patient_id)
            ->whereIn('action', array_merge(self::ADMISSION_ACTIONS, [self::DISCHARGE_ACTION]))
            ->orderBy('created_at')
            ->get();

        return $this->resolveEpisode($admission, $logs);
    }

    /**
     * Pair an admission with the discharge that closed it.
     *
     * Sequencing uses created_at (when the event was filed) rather than
     * admitted_at / discharged_at, because staff may back-date those and a
     * back-dated stay would otherwise reorder itself into the wrong episode.
     * The recorded times are still what gets displayed.
     */
    protected function resolveEpisode(AdmissionLog $admission, Collection $patientLogs): AdmissionEpisode
    {
        $admittedAt = $admission->admitted_at ?? $admission->created_at;

        $nextAdmission = $patientLogs
            ->first(fn(AdmissionLog $log) => in_array($log->action, self::ADMISSION_ACTIONS, true)
                && $log->created_at->gt($admission->created_at));

        $dischargeLog = $patientLogs
            ->first(fn(AdmissionLog $log) => $log->action === self::DISCHARGE_ACTION
                && $log->created_at->gte($admission->created_at)
                && (!$nextAdmission || $log->created_at->lte($nextAdmission->created_at)));

        $dischargedAt = null;
        if ($dischargeLog) {
            // discharged_at is only stamped on logs written since the column
            // was added; older rows fall back to when the log was filed.
            $dischargedAt = $dischargeLog->discharged_at ?? $dischargeLog->created_at;
        } elseif (!$nextAdmission && $admission->patient?->status === 'discharged') {
            // Discharged without a closing log (legacy data / direct edit).
            $dischargedAt = $admission->patient->discharged_at;
        }

        // Displayed times can be back-dated into nonsense; the window used to
        // collect readings widens to the filing times instead, so nothing
        // recorded during the stay is silently dropped from the summary.
        $windowStart = $admittedAt->lt($admission->created_at) ? $admittedAt : $admission->created_at;
        $windowEnd = now();

        if ($dischargeLog) {
            $recorded = $dischargedAt ?? $dischargeLog->created_at;
            $windowEnd = $recorded->gt($dischargeLog->created_at) ? $recorded : $dischargeLog->created_at;
        } elseif ($dischargedAt) {
            $windowEnd = $dischargedAt->gt($windowStart) ? $dischargedAt : $windowStart;
        }

        return new AdmissionEpisode(
            admissionLog: $admission,
            dischargeLog: $dischargeLog,
            admittedAt: $admittedAt,
            dischargedAt: $dischargedAt,
            windowStart: $windowStart,
            windowEnd: $windowEnd,
        );
    }

    // --------------------------------------------------------------- summary

    /**
     * Everything the discharge summary prints for one admission.
     */
    public function summary(AdmissionLog $admission): array
    {
        return $this->summaryForEpisode($this->episodeFor($admission));
    }

    /**
     * Everything the discharge summary prints for one episode: the sections
     * read here, the records DischargeSummaryRecords collects, and the
     * timeline built from all of them.
     */
    public function summaryForEpisode(AdmissionEpisode $episode): array
    {
        $admission = $episode->admissionLog;
        $modules = new DischargeSummaryModules($admission->ward?->hospital);
        $ewsSystem = $this->ewsSystem();

        // A section whose module is off or not installed is not queried at
        // all; it gets the empty value its section would show with no data,
        // so the highlights and timeline built from it below still add up.
        $on = fn(string $section, callable $load, $empty) => $modules->shows($section) ? $load() : $empty;

        $vitalSigns = $on('vitals', fn() => $this->vitalSigns($episode), collect());

        $summary = [
            'episode' => $episode,
            'admission' => $admission,
            'patient' => $admission->patient,
            'sections' => $modules->filter(self::SECTIONS),
            'careTeam' => $this->careTeam($episode, $modules->shows('care-providers')),
            'nursingRoster' => $on('nursing', fn() => $this->nursingRoster($episode), [
                'beds' => collect(),
                'nurses' => collect(),
                'assignments' => collect(),
                'assignmentCount' => 0,
                'shiftLabels' => array_combine(self::SHIFTS, self::SHIFTS),
            ]),
            'vitalSigns' => $vitalSigns,
            'vitalRanges' => $this->vitalRanges($vitalSigns),
            'vitalEws' => $this->ewsScores($vitalSigns, $ewsSystem),
            'ews' => ['system' => $ewsSystem, 'label' => self::EWS_LABELS[$ewsSystem] ?? 'EWS'],
            'ecgFiles' => $on('ecg', fn() => $this->ecgFiles($episode), collect()),
            'infusions' => $on('infusions', fn() => $this->infusions($episode), collect()),
            'admissionEvents' => $this->records->admissionEvents($episode),
            'fluidBalance' => $on('fluid', fn() => $this->records->fluidBalance($episode), [
                'entries' => collect(),
                'voidedCount' => 0,
                'days' => [],
                'totals' => $this->records->fluidTotals(collect()),
                'plans' => collect(),
                'assessments' => collect(),
                'weights' => collect(),
            ]),
            'medications' => $on('medications', fn() => $this->records->medications($episode), collect()),
            'consultantOrders' => $on('orders', fn() => $this->records->consultantOrders($episode), collect()),
            'consultantNotes' => $on('orders', fn() => $this->records->consultantNotes($episode), collect()),
            'referrals' => $on('orders', fn() => $this->records->referrals($episode), collect()),
            'transfusions' => $on('transfusions', fn() => $this->records->transfusions($episode), collect()),
            'assessmentScores' => $on('assessments', fn() => $this->records->assessmentScores($episode), collect()),
            'glucoseReadings' => $on('assessments', fn() => $this->records->glucoseReadings($episode), collect()),
            'movements' => $on('movements', fn() => $this->records->movements($episode), collect()),
            'wardAlerts' => $on('ward-alerts', fn() => $this->records->wardAlerts($episode), collect()),
            'clinicalAlerts' => $this->records->clinicalAlerts($admission->patient),
            'generatedAt' => now(),
        ];

        $summary['timeline'] = AdmissionTimeline::build($episode, $summary);
        $summary['highlights'] = $this->highlights($episode, $summary);

        return $summary;
    }

    /**
     * Every admission of one patient, newest first, each with its episode.
     */
    public function admissionsFor(Patient $patient): Collection
    {
        $admissions = AdmissionLog::with(['ward', 'user'])
            ->where('patient_id', $patient->id)
            ->whereIn('action', self::ADMISSION_ACTIONS)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $admissions->each(fn(AdmissionLog $admission) => $admission->setRelation('patient', $patient));
        $this->attachEpisodes($admissions);

        return $admissions;
    }

    /**
     * An episode for a patient who is (or was) admitted but has no admission
     * log - admitted before logs were kept, or by a route that never wrote
     * one. It is built from the patient record's own admission time and is
     * never saved. Null for a patient who was never admitted (a pre-booking).
     */
    public function unloggedEpisodeFor(Patient $patient): ?AdmissionEpisode
    {
        if (!in_array($patient->status, ['admitted', 'pending_discharge', 'discharged'], true)) {
            return null;
        }

        $admittedAt = $patient->admitted_at ?? $patient->created_at;

        if (!$admittedAt) {
            return null;
        }

        $admission = new AdmissionLog();
        $admission->forceFill([
            'patient_id' => $patient->id,
            'ward_id' => $patient->ward_id,
            'bed_number' => $patient->bed_number,
            'action' => 'admit',
            'patient_name' => $patient->name,
            'mrn' => $patient->mrn,
            'consultant_name' => $patient->consultant?->name,
            'nurse_name' => $patient->nurse?->name,
            'gender' => $patient->gender,
            'age' => $patient->age,
            'admitted_at' => $admittedAt,
            'source' => 'manual',
        ]);
        $admission->created_at = $admittedAt;
        $admission->setRelation('patient', $patient);
        $admission->setRelation('user', null);

        return $this->resolveEpisode($admission, collect());
    }

    /**
     * The numbers the "Stay at a glance" block leads with.
     */
    protected function highlights(AdmissionEpisode $episode, array $summary): array
    {
        $vitalSigns = $summary['vitalSigns'];
        $scores = array_filter($summary['vitalEws'], fn($score) => $score !== null);
        $latestVital = $vitalSigns->last();
        $medications = $summary['medications'];
        $orders = $summary['consultantOrders'];
        $alerts = $summary['wardAlerts'];
        $patientCalls = $alerts->where('type', WardNotification::TYPE_PATIENT_REQUEST);

        return [
            'lengthOfStay' => $episode->lengthOfStay(),
            'transfers' => $summary['admissionEvents']->where('action', 'transfer')->count(),
            'vitals' => $vitalSigns->count(),
            'latestVitalAt' => $latestVital?->recorded_at,
            'latestEws' => $latestVital ? ($summary['vitalEws'][$latestVital->id] ?? null) : null,
            'highestEws' => $scores ? max($scores) : null,
            'fluid' => $summary['fluidBalance']['entries']->isNotEmpty() ? $summary['fluidBalance']['totals'] : null,
            'medicationOrders' => $medications->count(),
            'activeMedications' => $medications->where('state', 'active')->count(),
            'dosesGiven' => $medications->sum('given'),
            'dosesNotGiven' => $medications->sum('held') + $medications->sum('refused'),
            'infusions' => $summary['infusions']->count(),
            'transfusions' => $summary['transfusions']->count(),
            'orders' => $orders->count(),
            'openOrders' => $orders->where('status', 'open')->count(),
            'assessments' => $summary['assessmentScores']->count(),
            'glucose' => $summary['glucoseReadings']->count(),
            'ecg' => $summary['ecgFiles']->count(),
            'patientCalls' => $patientCalls->count(),
            'alerts' => $alerts->count(),
            'events' => $summary['timeline']['total'],
        ];
    }

    /**
     * The early warning system this user's ward dashboard scores with, so the
     * summary shows the same numbers as the bed boxes.
     */
    protected function ewsSystem(): string
    {
        $settings = auth()->check()
            ? WardDashboardSetting::where('user_id', auth()->id())->first()
            : null;

        $system = is_array($settings?->clinical_settings)
            ? ($settings->clinical_settings['ews_system'] ?? 'ews_ihh')
            : 'ews_ihh';

        return array_key_exists($system, self::EWS_LABELS) ? $system : 'ews_ihh';
    }

    /**
     * Early warning score of each reading, keyed by vital sign id. Scored by
     * the ward dashboard's own calculator so the two can never disagree.
     */
    protected function ewsScores(Collection $vitalSigns, string $system): array
    {
        if ($vitalSigns->isEmpty()) {
            return [];
        }

        $dashboard = app(WardDashboardController::class);
        $scores = [];

        foreach ($vitalSigns as $vital) {
            $scores[$vital->id] = $dashboard->calculateEWS($vital, $system)['score'] ?? null;
        }

        return $scores;
    }

    /**
     * The nursing team as the ward roster actually staffed it: every nurse
     * rostered to a bed this patient occupied, on any shift falling inside the
     * admission.
     *
     * The patient's nurse_id is only ever the one nurse currently attached to
     * the record, which for a stay of any length is not the team that looked
     * after them - the ward schedule is.
     *
     * A stay that began in the small hours began in the night dated the day
     * before (ON on a date is the night that starts that evening, RosterSlot):
     * that night counts, the rest of that day does not.
     */
    protected function nursingRoster(AdmissionEpisode $episode): array
    {
        $beds = $this->bedsOccupied($episode);

        $empty = [
            'beds' => $beds,
            'nurses' => collect(),
            'assignments' => collect(),
            'assignmentCount' => 0,
            'shiftLabels' => $this->shiftLabels($episode->admissionLog->ward_id),
        ];

        if ($beds->isEmpty()) {
            return $empty;
        }

        $admittedIn = RosterSlot::current($episode->admissionLog->ward_id, $episode->windowStart);
        $firstDay = $episode->windowStart->toDateString();

        $assignments = WardScheduleAssignment::with(['nurse.taggingNurses', 'bed'])
            ->whereIn('bed_id', $beds->pluck('id')->all())
            ->whereBetween('scheduled_date', [
                $admittedIn['date'] ?? $firstDay,
                $episode->windowEnd->toDateString(),
            ])
            ->orderBy('scheduled_date')
            ->get()
            ->filter(fn(WardScheduleAssignment $a) => $a->nurse !== null
                && ($a->scheduled_date->toDateString() >= $firstDay || $a->shift === ($admittedIn['code'] ?? null)));

        if ($assignments->isEmpty()) {
            return $empty;
        }

        $nurses = $assignments
            ->groupBy('nurse_id')
            ->map(function (Collection $rows) {
                $shifts = [];
                foreach (self::SHIFTS as $shift) {
                    $shifts[$shift] = $rows->where('shift', $shift)->count();
                }

                return [
                    'nurse' => $rows->first()->nurse,
                    'shifts' => $shifts,
                    'total' => $rows->count(),
                    'firstDate' => $rows->min('scheduled_date'),
                    'lastDate' => $rows->max('scheduled_date'),
                    'beds' => $rows->pluck('bed')->filter()
                        // The bed number ("D604") is what the ward reads; the display name is often just "Bed 4"
                        ->map(fn(Bed $bed) => $bed->bed_number ?: $bed->bed_display_name)
                        ->unique()->sort()->values(),
                ];
            })
            ->sortBy([
                fn($a, $b) => $b['total'] <=> $a['total'],
                fn($a, $b) => strcmp((string) $a['nurse']->name, (string) $b['nurse']->name),
            ])
            ->values();

        return [
            'beds' => $beds,
            'nurses' => $nurses,
            // Each shift as rostered, for the timeline's "on duty" line per day
            'assignments' => $assignments->values(),
            'assignmentCount' => $assignments->count(),
            'shiftLabels' => $this->shiftLabels($episode->admissionLog->ward_id),
        ];
    }

    /**
     * Every bed the patient occupied during the stay: the one they were
     * admitted to, plus each bed a transfer moved them to.
     */
    protected function bedsOccupied(AdmissionEpisode $episode): Collection
    {
        $admission = $episode->admissionLog;

        $places = collect([[$admission->ward_id, $admission->bed_number]]);

        AdmissionLog::where('patient_id', $admission->patient_id)
            ->where('action', 'transfer')
            ->whereBetween('created_at', [$episode->windowStart, $episode->windowEnd])
            ->get(['ward_id', 'bed_number'])
            ->each(fn(AdmissionLog $transfer) => $places->push([$transfer->ward_id, $transfer->bed_number]));

        $places = $places
            ->filter(fn(array $place) => $place[0] && $place[1])
            ->unique(fn(array $place) => $place[0] . '|' . $place[1]);

        if ($places->isEmpty()) {
            return collect();
        }

        return Bed::with('ward')
            ->where(function (Builder $query) use ($places) {
                foreach ($places as [$wardId, $bedNumber]) {
                    $query->orWhere(fn(Builder $q) => $q
                        ->where('ward_id', $wardId)
                        ->where('bed_number', $bedNumber));
                }
            })
            ->get();
    }

    /**
     * Shift code -> the ward's own name for it ("AM" => "Morning"), falling
     * back to the bare code when the ward has no shift settings.
     */
    protected function shiftLabels(?int $wardId): array
    {
        $labels = array_combine(self::SHIFTS, self::SHIFTS);

        if (!$wardId) {
            return $labels;
        }

        foreach (ShiftSetting::where('ward_id', $wardId)->get() as $setting) {
            if (isset($labels[$setting->shift_code]) && $setting->shift_name) {
                $labels[$setting->shift_code] = $setting->shift_name;
            }
        }

        return $labels;
    }

    /**
     * Doctors, anaesthetists and nurses attached to this stay.
     *
     * The admission log keeps the consultant / nurse names as they were at
     * admission; the patient record holds who is on the case now. Both are
     * reported, because on an older admission they are frequently not the
     * same people.
     */
    protected function careTeam(AdmissionEpisode $episode, bool $withProviders = true): array
    {
        $patient = $episode->admissionLog->patient;

        $roleOrder = [
            PatientCareProvider::ROLE_ATTENDING => 0,
            PatientCareProvider::ROLE_REFERRING => 1,
            PatientCareProvider::ROLE_CONSULTING => 2,
        ];

        $providers = $patient && $withProviders
            ? PatientCareProvider::with(['consultant.specialty', 'anaesthetist'])
                ->where('patient_id', $patient->id)
                ->where(fn(Builder $q) => $q->where('is_active', true)
                    ->orWhereBetween('assigned_at', [$episode->windowStart, $episode->windowEnd]))
                ->get()
                ->sortBy(fn(PatientCareProvider $p) => [$roleOrder[$p->role] ?? 9, (string) $p->doctor_name])
                ->values()
            : collect();

        return [
            'consultant' => $patient?->consultant?->loadMissing('specialty'),
            'consultantAtAdmission' => $episode->admissionLog->consultant_name,
            'anaesthetist' => $patient?->anaesthetist,
            'nurse' => $patient?->nurse,
            'nurseAtAdmission' => $episode->admissionLog->nurse_name,
            'careProviders' => $providers,
            'anaesthetistProviders' => $providers->filter(fn($p) => $p->anaesthetist_id !== null)->values(),
            'admittedBy' => $episode->admissionLog->user,
            'dischargedBy' => $episode->dischargeLog?->user,
        ];
    }

    protected function vitalSigns(AdmissionEpisode $episode): Collection
    {
        return VitalSign::with(['operator', 'recordedBy'])
            ->where('patient_id', $episode->admissionLog->patient_id)
            ->whereBetween('recorded_at', [$episode->windowStart, $episode->windowEnd])
            ->orderBy('recorded_at')
            ->get();
    }

    /**
     * Min / max / average per parameter over the stay - the part of a vitals
     * chart a discharge summary is actually read for.
     */
    protected function vitalRanges(Collection $vitalSigns): array
    {
        $parameters = [
            'systolic_bp' => ['label' => 'Systolic BP', 'unit' => 'mmHg', 'decimals' => 0],
            'diastolic_bp' => ['label' => 'Diastolic BP', 'unit' => 'mmHg', 'decimals' => 0],
            'pulse_rate' => ['label' => 'Pulse', 'unit' => 'bpm', 'decimals' => 0],
            'temperature' => ['label' => 'Temperature', 'unit' => '&deg;C', 'decimals' => 1],
            'spo2' => ['label' => 'SpO2', 'unit' => '%', 'decimals' => 0],
            'respiratory_rate' => ['label' => 'Resp. rate', 'unit' => '/min', 'decimals' => 0],
        ];

        $ranges = [];

        foreach ($parameters as $field => $meta) {
            $values = $vitalSigns
                ->pluck($field)
                ->filter(fn($value) => $value !== null && $value !== '')
                ->map(fn($value) => (float) $value);

            if ($values->isEmpty()) {
                continue;
            }

            $ranges[] = $meta + [
                'field' => $field,
                'min' => $values->min(),
                'max' => $values->max(),
                'avg' => $values->avg(),
                'count' => $values->count(),
            ];
        }

        return $ranges;
    }

    /**
     * The PDF of one of this stay's ECGs, for printing with the summary.
     * Only a file the summary itself lists can be fetched this way (by its
     * name in the ECG store), and only while the ECG section is shown.
     */
    public function ecgPdfPath(AdmissionLog $admission, string $file): ?string
    {
        if ($file === '' || !(new DischargeSummaryModules($admission->ward?->hospital))->shows('ecg')) {
            return null;
        }

        $ecg = $this->ecgFiles($this->episodeFor($admission))
            ->first(fn(array $ecg) => ($ecg['pdf_file'] ?? null) === $file);

        if (!$ecg) {
            return null;
        }

        $path = rtrim($this->ecgArchive->storePath(), '/') . '/' . basename($ecg['pdf_file']);

        return is_file($path) ? $path : null;
    }

    /**
     * ECGs recorded during the stay. The store is matched on MRN / RN, so a
     * patient whose MRN changed mid-stay can only be matched on the current
     * one - the same limitation the ECG viewer has.
     */
    protected function ecgFiles(AdmissionEpisode $episode): Collection
    {
        $patient = $episode->admissionLog->patient;

        if (!$patient) {
            return collect();
        }

        try {
            $files = $this->ecgArchive->filesForPatient($patient->mrn, $patient->rn, $patient->id);
        } catch (\Throwable $e) {
            Log::warning('Discharge summary: ECG store unreadable: ' . $e->getMessage());

            return collect();
        }

        return collect($files)
            ->filter(function (array $file) use ($episode) {
                $recordedAt = $this->parseTimestamp($file['recorded_at'] ?? null);

                return $recordedAt && $recordedAt->betweenIncluded($episode->windowStart, $episode->windowEnd);
            })
            ->sortBy('recorded_at')
            ->values();
    }

    /**
     * Infusions that ran during the stay.
     *
     * Completed infusions are snapshotted into the infusions table when a pump
     * is unbound, so history lives there. Live state does not - in engine mode
     * the table's open rows are stale - so for a patient who is still admitted
     * the running infusions are read from the engine and the stale local rows
     * for those same pumps are dropped.
     */
    protected function infusions(AdmissionEpisode $episode): Collection
    {
        $stored = Infusion::with('infusionPump')
            ->where('patient_id', $episode->admissionLog->patient_id)
            ->get()
            ->filter(fn(Infusion $infusion) => $this->infusionOverlapsWindow($infusion, $episode));

        $live = collect();

        if (!$episode->isDischarged() && InfusionEngineClient::engineModeActive()) {
            try {
                $live = EngineInfusionService::make()
                    ->infusionsForPatient((int) $episode->admissionLog->patient_id);
            } catch (\Throwable $e) {
                Log::warning('Discharge summary: infusion engine unreachable: ' . $e->getMessage());
            }
        }

        if ($live->isNotEmpty()) {
            $livePumpIds = $live->pluck('infusion_pump_id')->filter()->all();
            $stored = $stored->reject(fn(Infusion $infusion) => $infusion->status !== Infusion::STATUS_COMPLETED
                && in_array($infusion->infusion_pump_id, $livePumpIds));
        }

        return $stored->concat($live)
            ->sortBy(fn(Infusion $infusion) => $this->infusionStartedAt($infusion)?->timestamp ?? 0)
            ->values();
    }

    protected function infusionOverlapsWindow(Infusion $infusion, AdmissionEpisode $episode): bool
    {
        $from = $this->infusionStartedAt($infusion);
        $to = $infusion->completed_at ?? $infusion->last_updated_at ?? $from;

        if (!$from || !$to) {
            return false;
        }

        return $from->lte($episode->windowEnd) && $to->gte($episode->windowStart);
    }

    protected function infusionStartedAt(Infusion $infusion): ?Carbon
    {
        $started = $infusion->started_at ?? $infusion->last_updated_at ?? $infusion->created_at;

        return $started ? Carbon::parse($started) : null;
    }

    protected function parseTimestamp(?string $value): ?Carbon
    {
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
