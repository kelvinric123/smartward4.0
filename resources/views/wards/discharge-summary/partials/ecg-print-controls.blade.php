{{-- The print page's ECG chooser: tick "Print ECG", then the recordings to
     add to the printout. Expects $ecgPrintable and $ecgWithoutPdf (print
     page); partials/ecg-print draws what is ticked here. --}}
<div class="mt-3 border-t border-gray-100 pt-3">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <label
            class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50 px-2.5 py-1 text-sm font-semibold text-blue-800 hover:bg-blue-100">
            <input type="checkbox" data-ecg-toggle
                class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
            Print ECG
            <span class="text-xs font-normal text-blue-500">({{ count($ecgPrintable) }} {{ count($ecgPrintable) === 1 ? 'recording' : 'recordings' }})</span>
        </label>

        <span data-ecg-status class="text-xs text-gray-500"></span>

        <span data-ecg-bulk hidden class="ml-auto flex gap-2">
            <button type="button" data-ecg-all
                class="text-xs font-semibold text-blue-600 hover:text-blue-800">All ECGs</button>
            <span class="text-xs text-gray-300">|</span>
            <button type="button" data-ecg-none
                class="text-xs font-semibold text-gray-500 hover:text-gray-700">None</button>
        </span>
    </div>

    <div data-ecg-picker hidden class="mt-2 flex max-h-24 flex-wrap gap-1.5 overflow-y-auto rounded-lg border border-gray-200 bg-gray-50 p-2">
        @foreach ($ecgPrintable as $ecg)
            <label
                class="inline-flex cursor-pointer items-center gap-1 rounded border border-gray-200 bg-white px-1.5 py-0.5 text-xs text-gray-700 hover:border-blue-300">
                <input type="checkbox" data-ecg-file="{{ $ecg['file'] }}" checked
                    class="h-3.5 w-3.5 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                {{ $ecg['at'] }}
                <span class="text-gray-400">&middot; {{ $ecg['source'] }}</span>
            </label>
        @endforeach
        @if ($ecgWithoutPdf > 0)
            <span class="self-center text-xs text-gray-400">
                {{ $ecgWithoutPdf }} more {{ $ecgWithoutPdf === 1 ? 'ECG has' : 'ECGs have' }} no PDF in the ECG store, so
                {{ $ecgWithoutPdf === 1 ? 'it' : 'they' }} can't be printed.
            </span>
        @endif
    </div>
</div>
