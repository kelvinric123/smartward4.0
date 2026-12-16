<?php

namespace App\Http\Controllers;

use App\Models\AdmissionLog;
use App\Models\User;
use App\Models\Ward;
use App\Services\DischargeSummaryService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Discharge summaries: the list of admissions, and the printable summary for
 * one of them.
 *
 * A summary can be opened for a patient who has not been discharged yet - the
 * ward often needs to review the stay before writing the discharge - but both
 * the screen and the printed copy say so in as many words, because a summary
 * printed mid-stay is not the final record of the admission.
 */
class DischargeSummaryController extends Controller
{
    /**
     * Roles that may open discharge summaries (list, summary and print). Anyone
     * else gets a 403, and the sidebar leaves the link out for them.
     */
    public const ALLOWED_ROLES = [
        User::ROLE_SUPERADMIN,
        User::ROLE_HOSPITAL_ADMIN,
        User::ROLE_IT_ADMIN,
        User::ROLE_NURSE_HEAD,
        User::ROLE_NURSE,
    ];

    public function __construct(private DischargeSummaryService $summaries)
    {
    }

    /** Whether the user may open discharge summaries. */
    public static function allows(?User $user): bool
    {
        return $user !== null && in_array($user->role, self::ALLOWED_ROLES, true);
    }

    /**
     * List of admissions to pick a summary from.
     */
    public function index(Request $request): View
    {
        $this->assertAllowed($request->user());

        // Discharged patients are what this page is mostly opened for, so
        // that is the default; ?status=all lists every admission.
        $status = (string) $request->input('status', 'discharged');
        $sort = (string) $request->input('sort', 'recent_discharge');

        $filters = [
            'search' => trim((string) $request->input('search', '')),
            'ward_id' => (string) $request->input('ward_id', ''),
            'bed_number' => (string) $request->input('bed_number', ''),
            'consultant' => (string) $request->input('consultant', ''),
            'status' => in_array($status, ['discharged', 'admitted', 'all'], true) ? $status : 'discharged',
            'from_date' => (string) $request->input('from_date', ''),
            'to_date' => (string) $request->input('to_date', ''),
            'sort' => array_key_exists($sort, DischargeSummaryService::SORTS) ? $sort : 'recent_discharge',
        ];

        $options = $this->summaries->filterOptions($filters);

        // A bed or consultant picked before the ward changed may not exist
        // under the new filters; drop it rather than show an empty list for a
        // choice the dropdown no longer offers.
        if ($filters['bed_number'] !== '' && !$options['beds']->contains('value', $filters['bed_number'])) {
            $filters['bed_number'] = '';
            $options = $this->summaries->filterOptions($filters);
        }
        if ($filters['consultant'] !== '' && !$options['consultants']->contains('value', $filters['consultant'])) {
            $filters['consultant'] = '';
            $options = $this->summaries->filterOptions($filters);
        }

        $defaults = ['status' => 'discharged', 'sort' => 'recent_discharge'];
        $isFiltered = collect($filters)->contains(
            fn($value, $key) => $value !== ($defaults[$key] ?? '')
        );

        return view('wards.discharge-summary.index', [
            'admissions' => $this->summaries->admissions($filters),
            'options' => $options,
            'sorts' => DischargeSummaryService::SORTS,
            'filters' => $filters,
            'isFiltered' => $isFiltered,
        ]);
    }

    /**
     * The summary on screen.
     */
    public function show(Request $request, AdmissionLog $admission): View
    {
        $this->assertAllowed($request->user());
        $this->assertIsAdmission($admission);

        return view('wards.discharge-summary.show', $this->summaries->summary($admission));
    }

    /**
     * The same summary as a standalone printable page.
     */
    public function print(Request $request, AdmissionLog $admission): View
    {
        $this->assertAllowed($request->user());
        $this->assertIsAdmission($admission);

        return view('wards.discharge-summary.print', $this->summaries->summary($admission));
    }

    /**
     * One of the stay's ECG PDFs, which the print page draws into the
     * printout when "Print ECG" is ticked.
     */
    public function ecg(Request $request, AdmissionLog $admission): BinaryFileResponse
    {
        $this->assertAllowed($request->user());
        $this->assertIsAdmission($admission);

        $path = $this->summaries->ecgPdfPath($admission, (string) $request->query('file', ''));
        abort_unless($path !== null, 404, 'No such ECG for this admission.');

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . basename($path) . '"',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    private function assertAllowed(?User $user): void
    {
        abort_unless(self::allows($user), 403, 'You do not have access to discharge summaries.');
    }

    /**
     * Only an admit / check-in log opens an admission; a discharge or transfer
     * log has no stay of its own to summarise.
     */
    private function assertIsAdmission(AdmissionLog $admission): void
    {
        abort_unless(
            in_array($admission->action, DischargeSummaryService::ADMISSION_ACTIONS, true),
            404,
            'That log entry is not an admission.'
        );
    }
}
