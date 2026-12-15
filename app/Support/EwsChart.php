<?php

namespace App\Support;

use App\Models\VitalSign;
use Illuminate\Support\Collection;

/**
 * The Modified Clinical Chart / Early Warning Score (EWS) grid the ward sees on
 * the patient's vital signs (the "IHH chart"), for printing with a discharge
 * summary once the patient has left the ward dashboard.
 *
 * The bands and the scoring are the ward chart's own
 * (resources/views/vital-signs/patient-vitals.blade.php), so the printed
 * chart reads the same as the one the nurses charted against.
 */
final class EwsChart
{
    /** Readings per printed chart: more than this and a day is split across pages. */
    public const READINGS_PER_PAGE = 12;

    /** Band colours: score 2 red, score 1 orange, score 0 white. */
    public const SCORE_CLASSES = [2 => 'ews-score-2', 1 => 'ews-score-1', 0 => 'ews-score-0'];

    /**
     * Parameter => heading, marker and its bands (top to bottom). A reading is
     * plotted in the band whose min..max holds it.
     */
    public const PARAMETERS = [
        'temperature' => [
            'label' => 'Temperature °C',
            'marker' => 'dot',
            'bands' => [
                ['min' => 40, 'max' => 42, 'label' => '40+', 'score' => 2],
                ['min' => 39, 'max' => 39.9, 'label' => '39', 'score' => 2],
                ['min' => 38, 'max' => 38.9, 'label' => '38', 'score' => 1],
                ['min' => 37, 'max' => 37.9, 'label' => '37', 'score' => 0],
                ['min' => 36, 'max' => 36.9, 'label' => '36', 'score' => 0],
                ['min' => 35.1, 'max' => 35.9, 'label' => '35.1', 'score' => 1],
                ['min' => 34, 'max' => 35, 'label' => '≤35', 'score' => 2],
            ],
        ],
        'blood_pressure' => [
            'label' => 'Blood Pressure (mmHg)',
            'hint' => '▲ Systolic | ▼ Diastolic',
            'marker' => 'bp',
            'bands' => [
                ['min' => 220, 'max' => 300, 'label' => '220+', 'score' => 2],
                ['min' => 200, 'max' => 219, 'label' => '200', 'score' => 2],
                ['min' => 180, 'max' => 199, 'label' => '180', 'score' => 1],
                ['min' => 160, 'max' => 179, 'label' => '160', 'score' => 1],
                ['min' => 140, 'max' => 159, 'label' => '140', 'score' => 0],
                ['min' => 120, 'max' => 139, 'label' => '120', 'score' => 0],
                ['min' => 101, 'max' => 119, 'label' => '101', 'score' => 0],
                ['min' => 91, 'max' => 100, 'label' => '91', 'score' => 1],
                ['min' => 80, 'max' => 90, 'label' => '≤90', 'score' => 2],
                ['min' => 70, 'max' => 79, 'label' => '70', 'score' => 2],
                ['min' => 60, 'max' => 69, 'label' => '60', 'score' => 2],
                ['min' => 0, 'max' => 59, 'label' => '<60', 'score' => 2],
            ],
        ],
        'pulse_rate' => [
            'label' => 'Pulse Rate (bpm)',
            'marker' => 'dot',
            'bands' => [
                ['min' => 140, 'max' => 250, 'label' => '140+', 'score' => 2],
                ['min' => 121, 'max' => 139, 'label' => '>120', 'score' => 2],
                ['min' => 100, 'max' => 120, 'label' => '100-120', 'score' => 1],
                ['min' => 90, 'max' => 99, 'label' => '90', 'score' => 0],
                ['min' => 80, 'max' => 89, 'label' => '80', 'score' => 0],
                ['min' => 70, 'max' => 79, 'label' => '70', 'score' => 0],
                ['min' => 60, 'max' => 69, 'label' => '60', 'score' => 0],
                ['min' => 41, 'max' => 59, 'label' => '41-59', 'score' => 1],
                ['min' => 0, 'max' => 40, 'label' => '≤40', 'score' => 2],
            ],
        ],
        'respiratory_rate' => [
            'label' => 'Respiration Rate (breaths/min)',
            'marker' => 'x',
            'bands' => [
                ['min' => 30, 'max' => 60, 'label' => '30+', 'score' => 2],
                ['min' => 26, 'max' => 29, 'label' => '>25', 'score' => 2],
                ['min' => 21, 'max' => 25, 'label' => '21-24', 'score' => 1],
                ['min' => 18, 'max' => 20, 'label' => '18-20', 'score' => 0],
                ['min' => 15, 'max' => 17, 'label' => '15-17', 'score' => 0],
                ['min' => 12, 'max' => 14, 'label' => '12-14', 'score' => 0],
                ['min' => 9, 'max' => 11, 'label' => '9-11', 'score' => 1],
                ['min' => 0, 'max' => 8, 'label' => '≤8', 'score' => 2],
            ],
        ],
        'spo2' => [
            'label' => 'SpO2 (%)',
            'marker' => 'dot',
            'bands' => [
                ['min' => 96, 'max' => 100, 'label' => '≥96', 'score' => 0],
                ['min' => 92, 'max' => 95, 'label' => '92-95', 'score' => 1],
                ['min' => 0, 'max' => 91, 'label' => '≤91', 'score' => 2],
            ],
        ],
    ];

    /**
     * Readings with at least one charted value, by day (Y-m-d => readings in
     * time order).
     *
     * @return Collection<string, Collection<int, VitalSign>>
     */
    public static function days(Collection $vitalSigns): Collection
    {
        return $vitalSigns
            ->filter(fn(VitalSign $vital) => $vital->recorded_at !== null && self::hasValues($vital))
            ->sortBy('recorded_at')
            ->groupBy(fn(VitalSign $vital) => $vital->recorded_at->toDateString());
    }

    public static function hasValues(VitalSign $vital): bool
    {
        foreach (['temperature', 'systolic_bp', 'diastolic_bp', 'pulse_rate', 'respiratory_rate', 'spo2'] as $field) {
            if (is_numeric($vital->{$field})) {
                return true;
            }
        }

        return false;
    }

    /**
     * Everything the print page needs to draw the chart for any choice of
     * readings: the bands, and per reading which band each value falls in.
     * Drawn in the browser, so a long stay with monitor readings every few
     * minutes is not a chart of thousands of columns in the page.
     */
    public static function payload(Collection $vitalSigns): array
    {
        $readings = [];

        foreach (self::days($vitalSigns) as $day => $dayReadings) {
            foreach ($dayReadings as $vital) {
                $score = self::score($vital);

                $readings[] = [
                    'id' => $vital->id,
                    'day' => $day,
                    'date' => $vital->recorded_at->format('d/m'),
                    'time' => $vital->recorded_at->format('H:i'),
                    'at' => $vital->recorded_at->format('d M Y H:i'),
                    'score' => $score,
                    'scoreClass' => self::totalClass($score),
                    'marks' => self::marks($vital),
                ];
            }
        }

        $parameters = [];
        foreach (self::PARAMETERS as $key => $parameter) {
            $parameters[] = [
                'key' => $key,
                'label' => $parameter['label'],
                'hint' => $parameter['hint'] ?? null,
                'bands' => array_map(fn(array $band) => [
                    'label' => $band['label'],
                    'score' => $band['score'],
                    'class' => self::SCORE_CLASSES[$band['score']],
                ], $parameter['bands']),
            ];
        }

        return [
            'perSheet' => self::READINGS_PER_PAGE,
            'parameters' => $parameters,
            'readings' => $readings,
        ];
    }

    /**
     * What one reading puts on the chart: parameter => band index => marks,
     * each mark [marker, text]. Markers: dot (temperature, pulse, SpO2),
     * x (respiration), sys / dia (blood pressure) and line (the bar joining
     * systolic to diastolic through the bands between them).
     */
    public static function marks(VitalSign $vital): array
    {
        $marks = [];
        $put = function (string $parameter, ?float $value, string $marker, string $text) use (&$marks) {
            if ($value !== null) {
                $marks[$parameter][self::bandIndex($parameter, $value)][] = [$marker, $text];
            }
        };

        $temperature = self::number($vital->temperature, 1);
        $put('temperature', $temperature, 'dot', $temperature === null ? '' : number_format($temperature, 1));

        $systolic = self::number($vital->systolic_bp);
        $diastolic = self::number($vital->diastolic_bp);
        $put('blood_pressure', $systolic, 'sys', self::text($systolic));
        $put('blood_pressure', $diastolic, 'dia', self::text($diastolic));
        if ($systolic !== null && $diastolic !== null) {
            $top = self::bandIndex('blood_pressure', $systolic);
            $bottom = self::bandIndex('blood_pressure', $diastolic);
            for ($band = $top + 1; $band < $bottom; $band++) {
                $marks['blood_pressure'][$band][] = ['line', ''];
            }
        }

        $pulse = self::number($vital->pulse_rate);
        $put('pulse_rate', $pulse, 'dot', self::text($pulse));

        $respiration = self::number($vital->respiratory_rate);
        $put('respiratory_rate', $respiration, 'x', self::text($respiration));

        $spo2 = self::number($vital->spo2);
        $put('spo2', $spo2, 'dot', $spo2 === null ? '' : self::text($spo2) . '%');

        return $marks;
    }

    /**
     * The band a value is plotted in. A value off the chart's scale goes in
     * the top or bottom band, so nothing recorded is left off the printout.
     */
    public static function bandIndex(string $parameter, float $value): int
    {
        $bands = self::PARAMETERS[$parameter]['bands'];
        $nearest = 0;
        $distance = INF;

        foreach ($bands as $index => $band) {
            if ($value >= $band['min'] && $value <= $band['max']) {
                return $index;
            }

            $gap = min(abs($value - $band['min']), abs($value - $band['max']));
            if ($gap < $distance) {
                $nearest = $index;
                $distance = $gap;
            }
        }

        return $nearest;
    }

    private static function number(mixed $value, int $decimals = 0): ?float
    {
        return is_numeric($value) ? round((float) $value, $decimals) : null;
    }

    private static function text(?float $value): string
    {
        return $value === null ? '' : (string) (int) $value;
    }

    /** The chart's total EWS for one reading, scored as the ward chart scores it. */
    public static function score(VitalSign $vital): int
    {
        $score = 0;

        $pulse = $vital->pulse_rate;
        if (is_numeric($pulse)) {
            $pulse = (int) $pulse;
            $score += ($pulse > 120 || $pulse <= 40) ? 2 : ((($pulse >= 100 && $pulse <= 120) || ($pulse >= 41 && $pulse <= 59)) ? 1 : 0);
        }

        $respiration = $vital->respiratory_rate;
        if (is_numeric($respiration)) {
            $respiration = (int) $respiration;
            $score += ($respiration > 25 || $respiration <= 8) ? 2 : ((($respiration >= 21 && $respiration <= 24) || ($respiration >= 9 && $respiration <= 11)) ? 1 : 0);
        }

        $systolic = $vital->systolic_bp;
        if (is_numeric($systolic)) {
            $systolic = (int) $systolic;
            $score += ($systolic > 200 || $systolic <= 90) ? 2 : ((($systolic >= 160 && $systolic <= 199) || ($systolic >= 91 && $systolic <= 100)) ? 1 : 0);
        }

        $spo2 = $vital->spo2;
        if (is_numeric($spo2)) {
            $spo2 = (int) $spo2;
            $score += $spo2 <= 91 ? 2 : (($spo2 >= 92 && $spo2 <= 95) ? 1 : 0);
        }

        $temperature = $vital->temperature;
        if (is_numeric($temperature)) {
            $temperature = (float) $temperature;
            $score += ($temperature >= 39 || $temperature <= 35) ? 2 : ((($temperature >= 38 && $temperature <= 38.9) || ($temperature >= 35.1 && $temperature <= 35.9)) ? 1 : 0);
        }

        return $score;
    }

    /** Colour of a total score: 0-1 normal, 2-3 warning, 4+ trigger. */
    public static function totalClass(int $score): string
    {
        return $score >= 4 ? 'ews-total-trigger' : ($score >= 2 ? 'ews-total-warning' : 'ews-total-normal');
    }
}
