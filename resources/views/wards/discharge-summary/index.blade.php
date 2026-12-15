<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <div>
                <h2 class="text-2xl font-bold leading-tight text-gray-800">
                    {{ __('Discharge Summary') }}
                </h2>
                <p class="mt-1 text-sm text-gray-500">
                    View and print the summary of any admission, discharged or ongoing
                </p>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
            <div class="overflow-hidden rounded-2xl border border-blue-100 bg-white/90 shadow-lg backdrop-blur-sm">
                <div class="p-6">
                    {{-- Filters. Everything is a GET parameter so a filtered
                         list stays shareable and survives paging. They apply
                         as soon as they change (the search box after a short
                         pause in typing); the script at the bottom swaps the
                         results in without reloading the page, and the form
                         still submits normally if it fails to load. --}}
                    @php
                        $labelClass = 'mb-1 block text-xs font-semibold uppercase tracking-wide text-gray-500';
                        $selectClass = 'rounded-lg border border-gray-300 py-2.5 pl-3 pr-8 focus:border-blue-500 focus:ring-2 focus:ring-blue-500 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-400';
                    @endphp
                    <form method="GET" action="{{ route('discharge-summaries.index') }}" class="mb-6"
                        id="ds-filters">
                        <div class="flex flex-wrap items-end gap-3">
                            <div class="w-80 max-w-full">
                                <label for="search" class="{{ $labelClass }}">Search</label>
                                {{-- The icon is positioned against the input alone, not the
                                     label + input pair, so it stays vertically centred. --}}
                                <div class="relative">
                                    <input type="search" id="search" name="search" value="{{ $filters['search'] }}"
                                        placeholder="Name, MRN, IC, ward, bed or doctor..." autocomplete="off"
                                        data-lpignore="true" data-form-type="other" data-1p-ignore
                                        class="w-full rounded-lg border border-gray-300 py-2.5 pl-10 pr-4 transition-all focus:border-blue-500 focus:ring-2 focus:ring-blue-500">
                                    <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400"
                                        fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
                                    </svg>
                                </div>
                            </div>

                            <div>
                                <label for="status" class="{{ $labelClass }}">Status</label>
                                <select name="status" id="status" class="{{ $selectClass }}">
                                    <option value="discharged" @selected($filters['status'] === 'discharged')>Discharged</option>
                                    <option value="admitted" @selected($filters['status'] === 'admitted')>Not discharged</option>
                                    <option value="all" @selected($filters['status'] === 'all')>All admissions</option>
                                </select>
                            </div>

                            {{-- The dependent dropdowns are re-rendered by the server
                                 on every change, so each only offers what the other
                                 filters leave (with how many admissions each has). --}}
                            <div data-ds-swap id="ds-ward-field">
                                <label for="ward_id" class="{{ $labelClass }}">Ward</label>
                                <select name="ward_id" id="ward_id" class="{{ $selectClass }}">
                                    <option value="">All wards</option>
                                    @foreach ($options['wards'] as $ward)
                                        <option value="{{ $ward['id'] }}" @selected($filters['ward_id'] === $ward['id'])>
                                            {{ $ward['name'] }} ({{ $ward['count'] }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>

                            <div data-ds-swap id="ds-bed-field">
                                <label for="bed_number" class="{{ $labelClass }}">Bed</label>
                                <select name="bed_number" id="bed_number" class="{{ $selectClass }}"
                                    @disabled($filters['ward_id'] === '')
                                    title="{{ $filters['ward_id'] === '' ? 'Pick a ward first' : '' }}">
                                    <option value="">{{ $filters['ward_id'] === '' ? 'Pick a ward first' : 'All beds' }}</option>
                                    @foreach ($options['beds'] as $bed)
                                        <option value="{{ $bed['value'] }}" @selected($filters['bed_number'] === $bed['value'])>
                                            Bed {{ $bed['value'] }} ({{ $bed['count'] }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>

                            {{-- Hidden (but kept, so it can come back) while no
                                 admission under these filters names a consultant. --}}
                            <div data-ds-swap id="ds-consultant-field"
                                @if ($options['consultants']->isEmpty() && $filters['consultant'] === '') hidden @endif>
                                <label for="consultant" class="{{ $labelClass }}">Consultant</label>
                                <select name="consultant" id="consultant" class="{{ $selectClass }} max-w-[16rem]">
                                    <option value="">All consultants</option>
                                    @foreach ($options['consultants'] as $consultant)
                                        <option value="{{ $consultant['value'] }}" @selected($filters['consultant'] === $consultant['value'])>
                                            {{ $consultant['value'] }} ({{ $consultant['count'] }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>

                            <div>
                                <label for="from_date" class="{{ $labelClass }}">Admitted from</label>
                                <input type="date" id="from_date" name="from_date" value="{{ $filters['from_date'] }}"
                                    class="rounded-lg border border-gray-300 py-2.5 px-3 focus:border-blue-500 focus:ring-2 focus:ring-blue-500">
                            </div>

                            <div>
                                <label for="to_date" class="{{ $labelClass }}">Admitted to</label>
                                <input type="date" id="to_date" name="to_date" value="{{ $filters['to_date'] }}"
                                    class="rounded-lg border border-gray-300 py-2.5 px-3 focus:border-blue-500 focus:ring-2 focus:ring-blue-500">
                            </div>

                            <div>
                                <label for="sort" class="{{ $labelClass }}">Sort by</label>
                                <select name="sort" id="sort" class="{{ $selectClass }}">
                                    @foreach ($sorts as $value => $label)
                                        <option value="{{ $value }}" @selected($filters['sort'] === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>

                            {{-- Only shown when the script did not load. --}}
                            <noscript>
                                <button type="submit"
                                    class="inline-flex items-center rounded-lg border border-gray-300 bg-gray-100 px-4 py-2.5 text-sm font-medium text-gray-700 shadow-sm hover:bg-gray-200">
                                    Apply
                                </button>
                            </noscript>

                            <div data-ds-swap id="ds-clear">
                                @if ($isFiltered)
                                    <a href="{{ route('discharge-summaries.index') }}" data-ds-link
                                        class="inline-flex items-center gap-1 px-3 py-2.5 text-sm text-gray-500 transition-colors hover:text-gray-700">
                                        <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                        Clear
                                    </a>
                                @endif
                            </div>
                        </div>

                        <p class="mt-2 flex items-center gap-2 text-sm text-gray-500" data-ds-swap id="ds-count">
                            <span>
                                <span class="font-semibold text-gray-700">{{ $admissions->total() }}</span>
                                {{ Str::plural('admission', $admissions->total()) }} found
                                @if ($filters['sort'] === 'recent_discharge' && $filters['status'] !== 'admitted')
                                    &middot; most recently discharged first
                                @endif
                            </span>
                            <svg id="ds-spinner" class="hidden h-4 w-4 animate-spin text-blue-500" fill="none"
                                viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor"
                                    stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z">
                                </path>
                            </svg>
                        </p>
                    </form>

                    <div data-ds-swap id="ds-results">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-blue-100">
                            <thead>
                                <tr class="bg-gradient-to-r from-brand-50 to-accent-50">
                                    <th scope="col"
                                        class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-gray-700">
                                        Patient</th>
                                    <th scope="col"
                                        class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-gray-700">
                                        Ward / Bed</th>
                                    <th scope="col"
                                        class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-gray-700">
                                        Admitted</th>
                                    <th scope="col"
                                        class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-gray-700">
                                        Discharged</th>
                                    <th scope="col"
                                        class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-gray-700">
                                        Stay</th>
                                    <th scope="col"
                                        class="px-4 py-3.5 text-left text-xs font-bold uppercase tracking-wider text-gray-700">
                                        Consultant</th>
                                    <th scope="col"
                                        class="px-4 py-3.5 text-right text-xs font-bold uppercase tracking-wider text-gray-700">
                                        Summary</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-blue-50 bg-white">
                                @forelse ($admissions as $admission)
                                    @php $episode = $admission->episode; @endphp
                                    <tr class="transition-colors hover:bg-blue-50">
                                        <td class="px-4 py-3">
                                            <div class="font-semibold text-gray-800">
                                                {{ $admission->patient?->name ?? $admission->patient_name }}
                                            </div>
                                            <div class="text-xs text-gray-500">
                                                MRN {{ $admission->mrn ?? '—' }}
                                                @if ($admission->gender || $admission->age)
                                                    &middot; {{ $admission->gender }}
                                                    @if ($admission->age)
                                                        {{ $admission->age }}y
                                                    @endif
                                                @endif
                                            </div>
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-600">
                                            <div>{{ $admission->ward?->ward_name ?? '—' }}</div>
                                            <div class="text-xs text-gray-500">Bed {{ $admission->bed_number ?? '—' }}
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-sm text-gray-600">
                                            {{ $episode->admittedAt->format('d M Y') }}
                                            <div class="text-xs text-gray-500">
                                                {{ $episode->admittedAt->format('H:i') }}
                                                &middot; {{ $admission->source === 'adt' ? 'ADT' : 'Manual' }}
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-sm">
                                            @if ($episode->isDischarged())
                                                <span class="text-gray-600">
                                                    {{ $episode->dischargedAt->format('d M Y') }}
                                                </span>
                                                <div class="text-xs text-gray-500">
                                                    {{ $episode->dischargedAt->format('H:i') }}</div>
                                            @else
                                                <span
                                                    class="inline-flex rounded-full border border-amber-200 bg-gradient-to-r from-amber-100 to-orange-100 px-3 py-1 text-xs font-semibold leading-5 text-amber-800">
                                                    Not discharged
                                                </span>
                                            @endif
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-sm text-gray-600">
                                            {{ $episode->lengthOfStay() }}
                                        </td>
                                        <td class="px-4 py-3 text-sm text-gray-600">
                                            {{ $admission->consultant_name ?? $admission->patient?->consultant?->name ?? '—' }}
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-right text-sm font-medium">
                                            <a href="{{ route('discharge-summaries.show', $admission) }}"
                                                class="mr-2 inline-flex items-center rounded-lg bg-blue-100 px-3 py-1.5 text-blue-700 transition-colors hover:bg-blue-200">
                                                <svg class="mr-1 h-4 w-4" fill="none" stroke="currentColor"
                                                    viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                                </svg>
                                                View
                                            </a>
                                            <a href="{{ route('discharge-summaries.print', $admission) }}"
                                                target="_blank"
                                                class="inline-flex items-center rounded-lg bg-green-100 px-3 py-1.5 text-green-700 transition-colors hover:bg-green-200">
                                                <svg class="mr-1 h-4 w-4" fill="none" stroke="currentColor"
                                                    viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round"
                                                        stroke-width="2"
                                                        d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                                                </svg>
                                                Print
                                            </a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="px-4 py-10 text-center text-sm text-gray-500">
                                            No admissions match these filters.
                                            @if ($isFiltered)
                                                <a href="{{ route('discharge-summaries.index') }}" data-ds-link class="ml-1 text-blue-600 hover:underline">Clear filters</a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($admissions->hasPages())
                        <div class="mt-6">
                            {{ $admissions->links() }}
                        </div>
                    @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
        // Live filters: every change re-fetches this same page with the new
        // query string and swaps in the results, the count, the Clear link
        // and the dependent dropdowns. The search box itself is never
        // replaced, so typing and the caret are not disturbed.
        (function () {
            const form = document.getElementById('ds-filters');
            if (!form) return;

            let controller = null;
            let debounce = null;

            const spinner = () => document.getElementById('ds-spinner');

            function queryFromForm() {
                const params = new URLSearchParams();
                new FormData(form).forEach((value, key) => {
                    value = String(value).trim();
                    // Leave defaults out so the address stays short.
                    if (value === '') return;
                    if (key === 'status' && value === 'discharged') return;
                    if (key === 'sort' && value === 'recent_discharge') return;
                    params.set(key, value);
                });
                return params.toString();
            }

            async function load(url) {
                if (controller) controller.abort();
                controller = new AbortController();
                spinner()?.classList.remove('hidden');

                try {
                    const response = await fetch(url, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' },
                        signal: controller.signal,
                    });
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    const doc = new DOMParser().parseFromString(await response.text(), 'text/html');

                    document.querySelectorAll('[data-ds-swap]').forEach((el) => {
                        const fresh = doc.getElementById(el.id);
                        if (fresh) el.replaceWith(fresh);
                    });
                    history.replaceState(null, '', url);
                } catch (error) {
                    if (error.name === 'AbortError') return;
                    window.location.href = url; // fall back to a normal page load
                } finally {
                    spinner()?.classList.add('hidden');
                }
            }

            const apply = () => {
                const query = queryFromForm();
                load(form.action + (query ? '?' + query : ''));
            };

            form.addEventListener('submit', (event) => {
                event.preventDefault();
                clearTimeout(debounce);
                apply();
            });

            // Selects and dates apply at once; the search waits for a pause.
            form.addEventListener('change', (event) => {
                if (event.target.id === 'search') return;
                if (event.target.id === 'ward_id') {
                    const bed = document.getElementById('bed_number');
                    if (bed) bed.value = ''; // a bed number means nothing in another ward
                }
                apply();
            });

            form.addEventListener('input', (event) => {
                if (event.target.id !== 'search') return;
                clearTimeout(debounce);
                debounce = setTimeout(apply, 300);
            });

            form.addEventListener('keydown', (event) => {
                if (event.target.id === 'search' && event.key === 'Escape' && event.target.value !== '') {
                    event.target.value = '';
                    clearTimeout(debounce);
                    apply();
                }
            });

            // Paging links and Clear load in place too.
            document.addEventListener('click', (event) => {
                const link = event.target.closest('#ds-results nav a[href], a[data-ds-link]');
                if (!link || event.metaKey || event.ctrlKey || event.shiftKey) return;
                event.preventDefault();
                if (link.hasAttribute('data-ds-link')) {
                    form.reset();
                    form.querySelectorAll('input').forEach((input) => (input.value = ''));
                    document.getElementById('status').value = 'discharged';
                    document.getElementById('sort').value = 'recent_discharge';
                }
                load(link.href).then(() => {
                    document.getElementById('ds-results')?.scrollIntoView({ block: 'nearest' });
                });
            });
        })();
    </script>
</x-app-layout>
