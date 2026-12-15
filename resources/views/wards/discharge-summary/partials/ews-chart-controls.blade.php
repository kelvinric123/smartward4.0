{{-- The print page's EWS chart chooser: tick "Print EWS chart", then the
     readings to put on it. Expects $ewsChart (EwsChart::payload) and
     $ewsPreselected. partials/ews-chart draws what is ticked here. --}}
@php
    $ewsDays = collect($ewsChart['readings'])->groupBy('day');
    $ewsBadge = [
        'ews-total-trigger' => 'bg-red-100 text-red-700',
        'ews-total-warning' => 'bg-orange-100 text-orange-700',
        'ews-total-normal' => 'bg-green-100 text-green-700',
    ];
@endphp

<div class="mt-3 border-t border-gray-100 pt-3">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <label
            class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50 px-2.5 py-1 text-sm font-semibold text-blue-800 hover:bg-blue-100">
            <input type="checkbox" data-ews-toggle @checked($ewsPreselected)
                class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
            Print EWS chart
            <span class="text-xs font-normal text-blue-500">({{ count($ewsChart['readings']) }} readings)</span>
        </label>

        <span data-ews-status class="text-xs text-gray-500"></span>

        <span data-ews-bulk hidden class="ml-auto flex gap-2">
            <button type="button" data-ews-all
                class="text-xs font-semibold text-blue-600 hover:text-blue-800">All readings</button>
            <span class="text-xs text-gray-300">|</span>
            <button type="button" data-ews-none
                class="text-xs font-semibold text-gray-500 hover:text-gray-700">None</button>
        </span>
    </div>

    <div data-ews-picker hidden class="mt-2 max-h-32 space-y-1.5 overflow-y-auto rounded-lg border border-gray-200 bg-gray-50 p-2">
        @foreach ($ewsDays as $day => $readings)
            <div class="flex flex-wrap items-start gap-x-3 gap-y-1">
                <label class="inline-flex w-44 shrink-0 cursor-pointer items-center gap-1.5 text-sm font-semibold text-gray-700">
                    <input type="checkbox" data-ews-day="{{ $day }}" checked
                        class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                    {{ \Carbon\Carbon::parse($day)->format('D d M Y') }}
                    <span class="text-xs font-normal text-gray-400">({{ $readings->count() }})</span>
                </label>
                <div class="flex flex-1 flex-wrap gap-1.5">
                    @foreach ($readings as $reading)
                        <label
                            class="inline-flex cursor-pointer items-center gap-1 rounded border border-gray-200 bg-white px-1.5 py-0.5 text-xs text-gray-700 hover:border-blue-300">
                            <input type="checkbox" data-ews-reading="{{ $reading['id'] }}" data-ews-reading-day="{{ $day }}" checked
                                class="h-3.5 w-3.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                            {{ $reading['time'] }}
                            <span class="rounded px-1 font-semibold {{ $ewsBadge[$reading['scoreClass']] }}">EWS {{ $reading['score'] }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>
</div>
