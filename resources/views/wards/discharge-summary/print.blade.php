@php
    $hospital = $admission->ward?->hospital ?? \App\Models\Hospital::where('is_active', true)->first();

    // Only the hospital's own logo goes on the printed sheet. The app-wide
    // fallback is the white navbar mark, which is invisible on white paper -
    // better to print the hospital name alone than an empty box.
    // The login page logo sits on white like the paper does, so it is the one
    // in full colour; the general logo can be a light mark made for the navbar.
    $logoPath = $hospital?->login_logo_path ?: $hospital?->logo_path;
    $logoUrl = $logoPath ? \Illuminate\Support\Facades\Storage::url($logoPath) : null;
    // Both can still be a white mark for the navbar: draw that one dark so it shows on paper
    $logoDark = $logoPath && \App\Support\PrintLogo::isLight(\Illuminate\Support\Facades\Storage::disk('public')->path($logoPath));
    $patientName = $patient?->name ?? $admission->patient_name;

    // How much each section would add to the printout, so a ward deciding what
    // to print can see which ones are the long ones.
    $sectionSizes = [
        'care-team' => $careTeam['careProviders']->count(),
        'nursing' => $nursingRoster['nurses']->count(),
        'timeline' => $timeline['total'],
        'vitals' => $vitalSigns->count(),
        'fluid' => $fluidBalance['entries']->count(),
        'medications' => $medications->count(),
        'ecg' => $ecgFiles->count(),
        'infusions' => $infusions->count(),
        'transfusions' => $transfusions->count(),
        'orders' => $consultantOrders->count() + $consultantNotes->count(),
        'assessments' => $assessmentScores->count() + $glucoseReadings->count(),
        'movements' => $movements->count(),
    ];

    // The ward's EWS chart, which is gone from the ward once the patient
    // leaves: offered as an extra printout, its readings picked one by one.
    $ewsChart = \App\Support\EwsChart::payload($vitalSigns);
    $ewsPreselected = request()->boolean('ews');
    $printPatientLine = $patientName . ' | MRN: ' . ($patient?->mrn ?? $admission->mrn ?? '-') . ' | ' . $episode->reference();

    // The stay's ECGs, likewise an extra printout: each one is a PDF in the
    // ECG store, drawn into the page when ticked.
    $ecgPrintable = $ecgFiles->filter(fn($ecg) => !empty($ecg['pdf_file']))->values()->map(fn($ecg) => [
        'file' => $ecg['pdf_file'],
        'at' => \Carbon\Carbon::parse($ecg['recorded_at'])->format('d M Y H:i'),
        'source' => ($ecg['source'] ?? null) === 'manual' ? 'Uploaded PDF' : 'ECG machine',
        'url' => route('discharge-summaries.ecg', ['admission' => $admission, 'file' => $ecg['pdf_file']]),
    ])->all();
    $ecgWithoutPdf = $ecgFiles->count() - count($ecgPrintable);
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Discharge Summary - {{ $patientName }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <style>
        @media print {
            @page {
                size: A4 portrait;
                margin: 12mm 10mm;
            }

            body {
                background: white !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            .no-print {
                display: none !important;
            }

            /* Keep a section's heading with at least some of its rows. */
            section,
            tr {
                break-inside: avoid;
            }

            thead {
                display: table-header-group;
            }
        }

        /* Stamped across every printed page of a summary whose admission is
           still open, so a provisional copy can never be mistaken for the
           final record once it leaves the printer. */
        .provisional-watermark {
            position: fixed;
            inset: 0;
            z-index: 50;
            display: flex;
            align-items: center;
            justify-content: center;
            pointer-events: none;
        }

        .provisional-watermark span {
            transform: rotate(-35deg);
            font-size: 68px;
            font-weight: 800;
            letter-spacing: 0.15em;
            color: rgba(217, 119, 6, 0.13);
            white-space: nowrap;
            text-transform: uppercase;
        }
    </style>
    @include('components.autofill-guard')
</head>

<body class="bg-gray-100 text-gray-900">
    @unless ($episode->isDischarged())
        <div class="provisional-watermark" aria-hidden="true">
            <span>Provisional</span>
        </div>
    @endunless

    {{-- Print controls. The page below is the preview: ticking a section off
         removes it here and from the printout, so what is on screen is what
         comes out of the printer. --}}
    <div class="no-print sticky top-0 z-[60] border-b border-gray-200 bg-white shadow-sm">
        <div class="mx-auto max-w-5xl px-6 py-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="text-sm text-gray-600">
                    <span class="font-semibold text-gray-800">Discharge summary</span>
                    &middot; {{ $patientName }}
                    @unless ($episode->isDischarged())
                        <span class="ml-2 rounded bg-amber-100 px-2 py-0.5 text-xs font-bold uppercase text-amber-800">
                            Provisional
                        </span>
                    @endunless
                </div>
                <div class="flex gap-2">
                    <button onclick="printSummary()"
                        class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700">
                        Print / Save PDF
                    </button>
                    <button onclick="window.close()"
                        class="rounded-lg bg-gray-200 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-300">
                        Close
                    </button>
                </div>
            </div>

            <div class="mt-3 border-t border-gray-100 pt-3">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <span class="text-xs font-semibold uppercase tracking-wide text-gray-500">Sections to print</span>

                    @foreach ($sections as $key => $label)
                        <label
                            class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-gray-200 bg-gray-50 px-2.5 py-1 text-sm text-gray-700 hover:bg-gray-100">
                            <input type="checkbox" data-print-section="{{ $key }}" checked
                                class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                            {{ $label }}
                            @isset($sectionSizes[$key])
                                <span class="text-xs text-gray-400">({{ $sectionSizes[$key] }})</span>
                            @endisset
                        </label>
                    @endforeach

                    <span class="ml-auto flex gap-2">
                        <button type="button" onclick="setAllSections(true)"
                            class="text-xs font-semibold text-blue-600 hover:text-blue-800">Select all</button>
                        <span class="text-xs text-gray-300">|</span>
                        <button type="button" onclick="setAllSections(false)"
                            class="text-xs font-semibold text-gray-500 hover:text-gray-700">Clear all</button>
                    </span>
                </div>

                <p data-no-sections hidden class="mt-2 text-xs font-semibold text-red-600">
                    Every section is switched off &mdash; the printout would be the header and footer only.
                </p>
            </div>

            @if ($ewsChart['readings'] !== [])
                @include('wards.discharge-summary.partials.ews-chart-controls')
            @endif

            @if ($ecgPrintable !== [])
                @include('wards.discharge-summary.partials.ecg-print-controls')
            @endif
        </div>
    </div>

    <div class="mx-auto max-w-5xl bg-white p-8 print:max-w-none print:p-0">
        {{-- Document header --}}
        <header class="mb-6 flex items-start justify-between gap-6 border-b-2 border-gray-800 pb-4">
            <div class="flex items-center gap-4">
                @if ($logoUrl)
                    <img src="{{ $logoUrl }}" alt="" class="h-14 w-auto object-contain" @if ($logoDark) style="filter: brightness(0);" @endif>
                @endif
                <div>
                    <p class="text-lg font-bold text-gray-900">{{ $hospital?->name ?? 'Hospital' }}</p>
                    <p class="text-sm text-gray-600">{{ $admission->ward?->ward_name ?? 'Ward' }}</p>
                </div>
            </div>
            <div class="text-right">
                <h1 class="text-xl font-bold uppercase tracking-wide text-gray-900">Discharge Summary</h1>
                <p class="mt-1 text-xs text-gray-600">Ref {{ $episode->reference() }}</p>
                <p class="text-xs text-gray-600">
                    Printed {{ now()->format('d M Y, H:i') }}
                    @auth
                        by {{ auth()->user()->name }}
                    @endauth
                </p>
            </div>
        </header>

        @include('wards.discharge-summary.partials.summary')

        @if ($ewsChart['readings'] !== [])
            @include('wards.discharge-summary.partials.ews-chart')
        @endif

        @if ($ecgPrintable !== [])
            @include('wards.discharge-summary.partials.ecg-print')
        @endif

        {{-- Document footer --}}
        <footer class="mt-6 border-t border-gray-300 pt-3 text-[11px] text-gray-500">
            <div class="flex items-start justify-between gap-6">
                <p>
                    Generated by PHKL Smart Ward from records held at the time of printing.
                    <span data-partial-note hidden class="font-semibold text-gray-700">
                        Partial copy: not every section of this summary was printed.
                    </span>
                    @unless ($episode->isDischarged())
                        <span class="font-semibold text-amber-700">
                            This is a provisional copy: the patient had not been discharged when it was printed.
                        </span>
                    @endunless
                </p>
                <p class="whitespace-nowrap">{{ $patientName }} &middot; {{ $episode->reference() }}</p>
            </div>
        </footer>
    </div>

    @include('wards.discharge-summary.partials.section-toggle')

    <script>
        const admissionIsOpen = @json(!$episode->isDischarged());
        const sectionChoiceKey = 'discharge-summary.print-sections';
        const checkboxes = Array.from(document.querySelectorAll('[data-print-section]'));

        function applySectionChoice() {
            const chosen = checkboxes.filter(function (box) { return box.checked; })
                .map(function (box) { return box.dataset.printSection; });

            window.showSummarySections(chosen);

            // A printout missing sections says so, so nobody reads a partial
            // copy as the whole record.
            document.querySelector('[data-partial-note]').hidden = chosen.length === checkboxes.length;
            document.querySelector('[data-no-sections]').hidden = chosen.length > 0 || ewsReadings() > 0 || ecgCount() > 0;
            if (window.ewsChart) {
                window.ewsChart.setAlone(chosen.length === 0);
            }
            if (window.ecgPrint) {
                window.ecgPrint.setAlone(chosen.length === 0 && ewsReadings() === 0);
            }

            try {
                // Saved with the sections that existed, so one added later
                // starts out ticked instead of silently missing from print.
                localStorage.setItem(sectionChoiceKey, JSON.stringify({
                    chosen: chosen,
                    known: checkboxes.map(function (box) { return box.dataset.printSection; }),
                }));
            } catch (e) {
                // Private browsing or blocked storage: the choice just will not
                // be remembered for next time.
            }
        }

        function setAllSections(checked) {
            checkboxes.forEach(function (box) { box.checked = checked; });
            applySectionChoice();
        }

        function restoreSectionChoice() {
            try {
                const stored = JSON.parse(localStorage.getItem(sectionChoiceKey) || 'null');
                // Older copies saved a bare list, from when only these existed.
                const legacyKnown = ['patient', 'admission', 'discharge', 'care-team', 'nursing', 'vitals', 'ecg', 'infusions'];
                const chosen = Array.isArray(stored) ? stored : (stored && Array.isArray(stored.chosen) ? stored.chosen : null);
                const known = Array.isArray(stored) ? legacyKnown : (stored && Array.isArray(stored.known) ? stored.known : []);
                if (chosen && chosen.length) {
                    checkboxes.forEach(function (box) {
                        const key = box.dataset.printSection;
                        box.checked = chosen.includes(key) || !known.includes(key);
                    });
                }
            } catch (e) {
                // Fall through to every section checked.
            }
        }

        /** Readings ticked for the EWS chart printout (0 when it is not being printed). */
        function ewsReadings() {
            return window.ewsChart && window.ewsChart.isOn() ? window.ewsChart.count() : 0;
        }

        /** ECGs ticked for the printout (0 when they are not being printed). */
        function ecgCount() {
            return window.ecgPrint && window.ecgPrint.isOn() ? window.ecgPrint.count() : 0;
        }

        async function printSummary() {
            if (window.ewsChart && window.ewsChart.isOn() && ewsReadings() === 0) {
                window.alert('Tick at least one reading for the EWS chart, or untick Print EWS chart.');
                return;
            }

            if (window.ecgPrint && window.ecgPrint.isOn() && ecgCount() === 0) {
                window.alert('Tick at least one ECG, or untick Print ECG.');
                return;
            }

            if (!checkboxes.some(function (box) { return box.checked; }) && ewsReadings() === 0 && ecgCount() === 0) {
                window.alert('Choose at least one section to print.');
                return;
            }

            if (admissionIsOpen && !window.confirm(
                'This patient has NOT been discharged yet.\n\n' +
                'The discharge summary may not be correct or complete: anything recorded ' +
                'between now and the actual discharge will be missing.\n\n' +
                'Print it anyway as a provisional copy?')) {
                return;
            }

            // ECGs are drawn in the page after it loads: print once they are there.
            if (window.ecgPrint && window.ecgPrint.isOn()) {
                await window.ecgPrint.ready();
            }

            window.print();
        }

        checkboxes.forEach(function (box) {
            box.addEventListener('change', applySectionChoice);
        });
        document.addEventListener('ews-chart:change', applySectionChoice);
        document.addEventListener('ecg-print:change', applySectionChoice);

        restoreSectionChoice();
        applySectionChoice();
    </script>
</body>

</html>
