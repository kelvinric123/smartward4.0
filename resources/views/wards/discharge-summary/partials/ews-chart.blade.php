{{-- The Modified Clinical Chart (EWS) as the ward charted it, for the
     readings ticked in partials/ews-chart-controls: a sheet per page of up to
     EwsChart::READINGS_PER_PAGE readings, in time order. Once the patient is
     discharged the ward chart no longer shows them, so this is how the chart
     is reviewed and filed afterwards. Expects $ewsChart and $patientName. --}}
<style>
    .ews-output .ews-sheet {
        margin-top: 2rem;
        break-inside: avoid;
        page-break-inside: avoid;
    }

    @media print {
        .ews-output .ews-sheet {
            margin-top: 0;
            break-before: page;
            page-break-before: always;
        }

        /* Printed on its own, the chart starts under the document header. */
        .ews-output.ews-alone .ews-sheet:first-child {
            break-before: auto;
            page-break-before: auto;
        }
    }

    .ews-sheet-head {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        gap: 1rem;
        margin-bottom: 4px;
        border-bottom: 2px solid #1e3a8a;
        padding-bottom: 4px;
    }

    .ews-sheet-title {
        font-size: 12px;
        font-weight: 700;
        color: #1e3a8a;
    }

    .ews-sheet-sub {
        font-size: 10px;
        color: #4b5563;
    }

    .ews-chart {
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
        font-size: 10px;
    }

    .ews-chart th,
    .ews-chart td {
        height: 16px;
        border: 1px solid #999;
        padding: 0 1px;
        line-height: 14px;
        text-align: center;
        white-space: nowrap;
        overflow: hidden;
    }

    .ews-chart thead th {
        background: #f3f4f6;
        font-size: 9px;
    }

    .ews-chart .ews-label {
        padding-right: 4px;
        text-align: right;
        font-weight: 700;
    }

    .ews-chart .ews-score {
        font-weight: 700;
    }

    .ews-chart .ews-section {
        background: #f0f0f0;
        padding: 1px 4px;
        text-align: left;
        font-weight: 700;
        color: #1d4ed8;
    }

    .ews-chart .ews-hint {
        margin-left: 8px;
        font-weight: 400;
        color: #6b7280;
    }

    .ews-score-2 { background: #f4cccc; }
    .ews-score-1 { background: #fce5cd; }
    .ews-score-0 { background: #ffffff; }

    .ews-chart .ews-total-row td {
        font-weight: 700;
        background: #d1d5db;
    }

    .ews-chart .ews-total-row td.ews-total-normal { background: #22c55e; color: #fff; }
    .ews-chart .ews-total-row td.ews-total-warning { background: #fb923c; color: #fff; }
    .ews-chart .ews-total-row td.ews-total-trigger { background: #ef4444; color: #fff; }

    .ews-dot {
        display: inline-block;
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #000;
        vertical-align: middle;
    }

    .ews-x,
    .ews-sys,
    .ews-dia {
        font-weight: 700;
        font-size: 11px;
        line-height: 1;
    }

    .ews-line {
        display: inline-block;
        width: 2px;
        height: 16px;
        background: #000;
        vertical-align: middle;
    }

    .ews-val {
        margin-left: 1px;
        font-size: 8px;
    }

    .ews-legend {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        gap: 4px 16px;
        margin-top: 4px;
        font-size: 9px;
        color: #4b5563;
    }

    .ews-legend .ews-key {
        display: inline-block;
        margin-left: 4px;
        border: 1px solid #d1d5db;
        padding: 0 4px;
    }
</style>

<div data-ews-output class="ews-output" style="scroll-margin-top: 12rem;"></div>

<script>
    (function () {
        const chart = @json($ewsChart);
        const patientLine = @json($printPatientLine);
        const toggle = document.querySelector('[data-ews-toggle]');
        const output = document.querySelector('[data-ews-output]');
        if (!toggle || !output) {
            return;
        }

        const picker = document.querySelector('[data-ews-picker]');
        const bulk = document.querySelector('[data-ews-bulk]');
        const status = document.querySelector('[data-ews-status]');
        const readingBoxes = Array.from(document.querySelectorAll('[data-ews-reading]'));
        const dayBoxes = Array.from(document.querySelectorAll('[data-ews-day]'));
        const byId = new Map(chart.readings.map(function (reading) { return [String(reading.id), reading]; }));

        function esc(value) {
            return String(value ?? '').replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }

        function chosen() {
            if (!toggle.checked) {
                return [];
            }

            return readingBoxes.filter(function (box) { return box.checked; })
                .map(function (box) { return byId.get(box.dataset.ewsReading); })
                .filter(Boolean);
        }

        function markHtml(mark) {
            const marker = {
                dot: '<span class="ews-dot"></span>',
                x: '<span class="ews-x">&times;</span>',
                sys: '<span class="ews-sys">&#9650;</span>',
                dia: '<span class="ews-dia">&#9660;</span>',
                line: '<span class="ews-line"></span>',
            }[mark[0]] || '';

            return marker + (mark[1] ? '<span class="ews-val">' + esc(mark[1]) + '</span>' : '');
        }

        function sheetHtml(readings, number, total) {
            // A short last sheet keeps the full grid, as a paper chart would.
            const columns = readings.concat(new Array(chart.perSheet - readings.length).fill(null));
            const span = columns.length + 2;
            const first = readings[0];
            const last = readings[readings.length - 1];

            let html = '<section class="ews-sheet">'
                + '<div class="ews-sheet-head"><div>'
                + '<p class="ews-sheet-title">MODIFIED CLINICAL CHART - EARLY WARNING SCORE (EWS)</p>'
                + '<p class="ews-sheet-sub">' + esc(patientLine) + ' | ' + esc(first.at)
                + (last !== first ? ' &ndash; ' + esc(last.at) : '') + '</p>'
                + '</div><p class="ews-sheet-sub">Sheet ' + number + ' of ' + total + '</p></div>'
                + '<table class="ews-chart"><colgroup><col style="width: 52px"><col style="width: 34px">'
                + columns.map(function () { return '<col>'; }).join('') + '</colgroup>';

            // Date row: a day's readings under one date.
            html += '<thead><tr><th class="ews-label" rowspan="2">DATE/TIME</th><th class="ews-score" rowspan="2">Score</th>';
            for (let i = 0; i < columns.length;) {
                let j = i;
                while (j + 1 < columns.length && columns[i] && columns[j + 1] && columns[j + 1].date === columns[i].date) {
                    j++;
                }
                html += '<th colspan="' + (j - i + 1) + '">' + (columns[i] ? esc(columns[i].date) : '') + '</th>';
                i = j + 1;
            }
            html += '</tr><tr>' + columns.map(function (reading) {
                return '<th>' + (reading ? esc(reading.time) : '') + '</th>';
            }).join('') + '</tr></thead><tbody>';

            chart.parameters.forEach(function (parameter) {
                html += '<tr><td class="ews-section" colspan="' + span + '">' + esc(parameter.label)
                    + (parameter.hint ? '<span class="ews-hint">' + esc(parameter.hint) + '</span>' : '') + '</td></tr>';

                parameter.bands.forEach(function (band, index) {
                    html += '<tr><td class="ews-label ' + band.class + '">' + esc(band.label) + '</td>'
                        + '<td class="ews-score ' + band.class + '">' + band.score + '</td>';
                    columns.forEach(function (reading) {
                        const marks = reading && reading.marks[parameter.key] ? (reading.marks[parameter.key][index] || []) : [];
                        html += '<td class="' + band.class + '">' + marks.map(markHtml).join(' ') + '</td>';
                    });
                    html += '</tr>';
                });
            });

            html += '<tr class="ews-total-row"><td class="ews-label">TOTAL</td><td class="ews-score">EWS</td>'
                + columns.map(function (reading) {
                    return reading ? '<td class="' + reading.scoreClass + '">' + reading.score + '</td>' : '<td></td>';
                }).join('') + '</tr></tbody></table>';

            html += '<div class="ews-legend"><span><strong>Legend:</strong>'
                + ' <span class="ews-dot"></span> Temp / PR / SpO2'
                + ' &nbsp;<span class="ews-sys">&#9650;</span> BP systolic'
                + ' &nbsp;<span class="ews-dia">&#9660;</span> BP diastolic'
                + ' &nbsp;<span class="ews-x">&times;</span> Respiration</span>'
                + '<span><strong>Score:</strong><span class="ews-key ews-score-0">0 Normal</span>'
                + '<span class="ews-key ews-score-1">1 Warning</span><span class="ews-key ews-score-2">2 Trigger</span>'
                + ' &nbsp;<strong>Total:</strong> 0-1 normal, 2-3 warning, 4+ trigger</span></div>'
                + '</section>';

            return html;
        }

        function syncDayBoxes() {
            dayBoxes.forEach(function (dayBox) {
                const boxes = readingBoxes.filter(function (box) { return box.dataset.ewsReadingDay === dayBox.dataset.ewsDay; });
                const ticked = boxes.filter(function (box) { return box.checked; }).length;
                dayBox.checked = ticked === boxes.length;
                dayBox.indeterminate = ticked > 0 && ticked < boxes.length;
            });
        }

        function render() {
            const readings = chosen();
            const sheets = Math.ceil(readings.length / chart.perSheet);

            picker.hidden = !toggle.checked;
            bulk.hidden = !toggle.checked;
            status.textContent = toggle.checked
                ? readings.length + ' of ' + readingBoxes.length + ' readings ticked, '
                    + sheets + (sheets === 1 ? ' page' : ' pages') + ' (' + chart.perSheet + ' readings a page)'
                : '';
            status.classList.toggle('text-red-600', toggle.checked && readings.length === 0);

            let html = '';
            for (let i = 0; i < sheets; i++) {
                html += sheetHtml(readings.slice(i * chart.perSheet, (i + 1) * chart.perSheet), i + 1, sheets);
            }
            output.innerHTML = html;
            output.hidden = readings.length === 0;

            document.dispatchEvent(new CustomEvent('ews-chart:change'));
        }

        toggle.addEventListener('change', render);
        readingBoxes.forEach(function (box) {
            box.addEventListener('change', function () { syncDayBoxes(); render(); });
        });
        dayBoxes.forEach(function (dayBox) {
            dayBox.addEventListener('change', function () {
                readingBoxes.forEach(function (box) {
                    if (box.dataset.ewsReadingDay === dayBox.dataset.ewsDay) {
                        box.checked = dayBox.checked;
                    }
                });
                syncDayBoxes();
                render();
            });
        });
        document.querySelector('[data-ews-all]').addEventListener('click', function () {
            readingBoxes.forEach(function (box) { box.checked = true; });
            syncDayBoxes();
            render();
        });
        document.querySelector('[data-ews-none]').addEventListener('click', function () {
            readingBoxes.forEach(function (box) { box.checked = false; });
            syncDayBoxes();
            render();
        });

        window.ewsChart = {
            isOn: function () { return toggle.checked; },
            count: function () { return chosen().length; },
            // Printed with no summary section before it, the chart needs no page break first.
            setAlone: function (alone) { output.classList.toggle('ews-alone', alone); },
        };

        render();

        if (toggle.checked) {
            output.scrollIntoView();
        }
    })();
</script>
