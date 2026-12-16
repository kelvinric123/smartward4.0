{{-- The stay's ECGs as printed pages, for the recordings ticked in
     partials/ecg-print-controls. Each ECG is a PDF in the ECG store; the
     browser draws its pages (PDF.js, served from public/vendor) into images
     so they print with the rest of the summary. A landscape ECG is turned a
     quarter turn on paper to fill the whole portrait page, as close to its
     recorded scale as the page allows; on screen it stays upright.
     Expects $ecgPrintable and $printPatientLine. --}}
<style>
    .ecg-output .ecg-sheet {
        margin-top: 2rem;
        break-inside: avoid;
        page-break-inside: avoid;
    }

    .ecg-sheet-head {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        gap: 1rem;
        margin-bottom: 4px;
        border-bottom: 2px solid #1e3a8a;
        padding-bottom: 4px;
    }

    .ecg-sheet-title {
        font-size: 12px;
        font-weight: 700;
        color: #1e3a8a;
    }

    .ecg-sheet-sub {
        font-size: 10px;
        color: #4b5563;
    }

    .ecg-screen-img {
        display: block;
        width: 100%;
        height: auto;
        border: 1px solid #e5e7eb;
    }

    .ecg-print-img {
        display: none;
    }

    @media print {
        .ecg-output .ecg-sheet {
            margin-top: 0;
            break-before: page;
            page-break-before: always;
        }

        /* Printed on its own, the first ECG starts under the document header. */
        .ecg-output.ecg-alone .ecg-sheet:first-child {
            break-before: auto;
            page-break-before: auto;
        }

        .ecg-screen-img {
            display: none;
        }

        .ecg-print-img {
            display: block;
            width: 100%;
            height: 240mm;
            object-fit: contain;
        }

        .ecg-output.ecg-alone .ecg-sheet:first-child .ecg-print-img {
            height: 215mm;
        }
    }
</style>

<div data-ecg-output class="ecg-output" hidden></div>

<script>
    (function () {
        const ecgs = @json($ecgPrintable);
        const patientLine = @json($printPatientLine);
        const pdfjsUrl = @json(asset('vendor/pdfjs-6.5.438/pdf.min.js'));
        const workerUrl = @json(asset('vendor/pdfjs-6.5.438/pdf.worker.min.js'));

        const toggle = document.querySelector('[data-ecg-toggle]');
        const output = document.querySelector('[data-ecg-output]');
        if (!toggle || !output) {
            return;
        }

        const picker = document.querySelector('[data-ecg-picker]');
        const bulk = document.querySelector('[data-ecg-bulk]');
        const status = document.querySelector('[data-ecg-status]');
        const boxes = Array.from(document.querySelectorAll('[data-ecg-file]'));
        const byFile = new Map(ecgs.map(function (ecg) { return [ecg.file, ecg]; }));

        /** Longest side of a drawn page in pixels: about 230 dpi across an A4 page. */
        const RENDER_PIXELS = 2400;

        let pdfjs = null;
        const drawn = new Map();
        let generation = 0;
        let ready = Promise.resolve();

        function esc(value) {
            return String(value ?? '').replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }

        function chosen() {
            if (!toggle.checked) {
                return [];
            }

            return boxes.filter(function (box) { return box.checked; })
                .map(function (box) { return byFile.get(box.dataset.ecgFile); })
                .filter(Boolean);
        }

        /** PDF.js and one worker for every ECG, loaded the first time an ECG is ticked. */
        function loadPdfjs() {
            pdfjs = pdfjs || import(pdfjsUrl).then(function (lib) {
                lib.GlobalWorkerOptions.workerSrc = workerUrl;
                return { lib: lib, worker: new lib.PDFWorker() };
            });

            return pdfjs;
        }

        function toUrl(canvas) {
            return new Promise(function (resolve, reject) {
                canvas.toBlob(function (blob) {
                    blob ? resolve(URL.createObjectURL(blob)) : reject(new Error('Could not draw the ECG'));
                }, 'image/png');
            });
        }

        /** Every page of one ECG PDF as images: upright for the screen, turned for paper when landscape. */
        async function draw(ecg) {
            const { lib, worker } = await loadPdfjs();
            const response = await fetch(ecg.url, { credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            const task = lib.getDocument({ data: await response.arrayBuffer(), worker: worker, isEvalSupported: false });
            const pages = [];

            try {
                const pdf = await task.promise;
                for (let number = 1; number <= pdf.numPages; number++) {
                    const page = await pdf.getPage(number);
                    const base = page.getViewport({ scale: 1 });
                    const viewport = page.getViewport({ scale: RENDER_PIXELS / Math.max(base.width, base.height) });

                    const canvas = document.createElement('canvas');
                    canvas.width = Math.round(viewport.width);
                    canvas.height = Math.round(viewport.height);
                    await page.render({ canvas: canvas, viewport: viewport, background: '#ffffff' }).promise;

                    const screen = await toUrl(canvas);
                    let paper = screen;

                    // A quarter turn anticlockwise: the ECG's top edge runs up the page's left side.
                    if (canvas.width > canvas.height) {
                        const turned = document.createElement('canvas');
                        turned.width = canvas.height;
                        turned.height = canvas.width;
                        const context = turned.getContext('2d');
                        context.translate(0, turned.height);
                        context.rotate(-Math.PI / 2);
                        context.drawImage(canvas, 0, 0);
                        paper = await toUrl(turned);
                    }

                    pages.push({ screen: screen, paper: paper });
                    page.cleanup();
                }
            } finally {
                task.destroy();
            }

            return pages;
        }

        function sheetHtml(ecg, page, number, total) {
            return '<section class="ecg-sheet">'
                + '<div class="ecg-sheet-head"><div>'
                + '<p class="ecg-sheet-title">ECG &middot; ' + esc(ecg.at) + '</p>'
                + '<p class="ecg-sheet-sub">' + esc(patientLine) + ' | ' + esc(ecg.source) + '</p>'
                + '</div><p class="ecg-sheet-sub">' + (total > 1 ? 'Page ' + number + ' of ' + total : '') + '</p></div>'
                + '<img class="ecg-screen-img" alt="ECG ' + esc(ecg.at) + '" src="' + page.screen + '">'
                + '<img class="ecg-print-img" alt="" src="' + page.paper + '">'
                + '</section>';
        }

        function render() {
            const run = ++generation;
            const ecgList = chosen();

            picker.hidden = !toggle.checked;
            bulk.hidden = !toggle.checked;
            status.classList.remove('text-red-600');

            if (ecgList.length === 0) {
                output.innerHTML = '';
                output.hidden = true;
                status.textContent = toggle.checked ? 'No ECG ticked' : '';
                status.classList.toggle('text-red-600', toggle.checked);
                ready = Promise.resolve();
                document.dispatchEvent(new CustomEvent('ecg-print:change'));
                return;
            }

            status.textContent = 'Preparing ' + ecgList.length + (ecgList.length === 1 ? ' ECG' : ' ECGs') + '...';

            ready = Promise.all(ecgList.map(function (ecg) {
                if (!drawn.has(ecg.file)) {
                    drawn.set(ecg.file, draw(ecg).catch(function (error) {
                        drawn.delete(ecg.file);
                        return { error: error };
                    }));
                }
                return drawn.get(ecg.file);
            })).then(async function (results) {
                if (run !== generation) {
                    return;
                }

                let html = '';
                let pages = 0;
                const failed = [];

                results.forEach(function (result, index) {
                    const ecg = ecgList[index];
                    if (!Array.isArray(result)) {
                        failed.push(ecg.at);
                        console.error('ECG ' + ecg.file + ' could not be drawn', result.error);
                        return;
                    }
                    result.forEach(function (page, i) {
                        html += sheetHtml(ecg, page, i + 1, result.length);
                        pages++;
                    });
                });

                output.innerHTML = html;
                output.hidden = pages === 0;

                await Promise.all(Array.from(output.querySelectorAll('img')).map(function (img) {
                    return img.decode().catch(function () {});
                }));

                status.textContent = ecgList.length + ' of ' + boxes.length + ' ECGs ticked, '
                    + pages + (pages === 1 ? ' page' : ' pages')
                    + (failed.length ? '. Could not load (left out): ' + failed.join(', ') : '');
                status.classList.toggle('text-red-600', failed.length > 0);

                document.dispatchEvent(new CustomEvent('ecg-print:change'));
            });

            document.dispatchEvent(new CustomEvent('ecg-print:change'));
        }

        toggle.addEventListener('change', render);
        boxes.forEach(function (box) { box.addEventListener('change', render); });
        document.querySelector('[data-ecg-all]').addEventListener('click', function () {
            boxes.forEach(function (box) { box.checked = true; });
            render();
        });
        document.querySelector('[data-ecg-none]').addEventListener('click', function () {
            boxes.forEach(function (box) { box.checked = false; });
            render();
        });

        window.ecgPrint = {
            isOn: function () { return toggle.checked; },
            count: function () { return chosen().length; },
            // Resolves once every ticked ECG is drawn (or has failed), so printing waits for it.
            ready: function () { return ready; },
            setAlone: function (alone) { output.classList.toggle('ecg-alone', alone); },
        };

        render();
    })();
</script>
