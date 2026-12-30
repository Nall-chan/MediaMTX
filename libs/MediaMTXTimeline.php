<?php

declare(strict_types=1);

namespace MediaMTX;

/**
 * Zeiträume der Aufzeichnung: Aufnahmen, Lücken und Ausschnitte. Alle Zeiten sind Unix-Zeiten mit Bruchteilen.
 */
class Timeline
{
    /** Unterbrechungen bis zu dieser Dauer (Sekunden) zählen nicht als Lücke. */
    public const Tolerance = 1.0;

    /**
     * Liest eine Zeit nach RFC3339 mit beliebig vielen Nachkommastellen (MediaMTX liefert bis zu neun).
     */
    public static function ParseTime(string $Time): float
    {
        if (preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(\.\d+)?(Z|[+-]\d\d:\d\d)$/', $Time, $Match) !== 1) {
            throw new \InvalidArgumentException('Invalid time: ' . $Time);
        }
        return (new \DateTimeImmutable($Match[1] . $Match[3]))->getTimestamp() + (float) ('0' . $Match[2]);
    }

    /**
     * Schreibt eine Zeit nach RFC3339 in UTC mit Mikrosekunden.
     */
    public static function FormatTime(float $Time): string
    {
        $Micros = (int) round($Time * 1000000);
        return gmdate('Y-m-d\TH:i:s', intdiv($Micros, 1000000)) . sprintf('.%06dZ', $Micros % 1000000);
    }

    /**
     * Wandelt die Antwort von /list in sortierte Zeiträume um, kurze Unterbrechungen werden verbunden.
     *
     * @return array Liste aus ['Start' => float, 'End' => float]
     */
    public static function FromList(array $List): array
    {
        $Ranges = [];
        foreach ($List as $Entry) {
            $Start = self::ParseTime((string) $Entry['start']);
            $Ranges[] = ['Start' => $Start, 'End' => $Start + (float) $Entry['duration']];
        }
        usort($Ranges, fn (array $A, array $B): int => $A['Start'] <=> $B['Start']);
        $Result = [];
        foreach ($Ranges as $Range) {
            $Last = array_key_last($Result);
            if (!is_null($Last) && ($Range['Start'] - $Result[$Last]['End'] <= self::Tolerance)) {
                $Result[$Last]['End'] = max($Result[$Last]['End'], $Range['End']);
                continue;
            }
            $Result[] = $Range;
        }
        return $Result;
    }

    /**
     * Lücken der Aufzeichnung innerhalb eines Fensters.
     *
     * @param array $Ranges Zeiträume aus FromList
     *
     * @return array Liste aus ['Start' => float, 'End' => float]
     */
    public static function Gaps(array $Ranges, float $From, float $To): array
    {
        $Gaps = [];
        $Position = $From;
        foreach ($Ranges as $Range) {
            if ($Range['End'] <= $Position) {
                continue;
            }
            if ($Range['Start'] >= $To) {
                break;
            }
            if ($Range['Start'] - $Position > self::Tolerance) {
                $Gaps[] = ['Start' => $Position, 'End' => $Range['Start']];
            }
            $Position = $Range['End'];
        }
        if ($To - $Position > self::Tolerance) {
            $Gaps[] = ['Start' => $Position, 'End' => $To];
        }
        return $Gaps;
    }

    /**
     * Passt einen gewünschten Ausschnitt an die Aufzeichnung an. MediaMTX liefert nichts, wenn der Start in einer
     * Lücke liegt, und endet ohne Hinweis an der nächsten Lücke.
     *
     * @param array $Ranges Zeiträume aus FromList
     * @param float $Event  Zeitpunkt des Ereignisses; der Ausschnitt mit diesem Zeitpunkt hat Vorrang
     *
     * @return array|null ['Start', 'End', 'Complete'], null wenn im Fenster nichts aufgezeichnet ist
     */
    public static function Clip(array $Ranges, float $From, float $To, float $Event): ?array
    {
        $Best = null;
        foreach ($Ranges as $Range) {
            $Start = max($From, $Range['Start']);
            $End = min($To, $Range['End']);
            if ($End <= $Start) {
                continue;
            }
            $Clip = ['Start' => $Start, 'End' => $End, 'Complete' => ($Start - $From <= self::Tolerance) && ($To - $End <= self::Tolerance)];
            if (($Start <= $Event) && ($Event <= $End)) {
                return $Clip;
            }
            if (is_null($Best) || ($End - $Start > $Best['End'] - $Best['Start'])) {
                $Best = $Clip;
            }
        }
        return $Best;
    }
}
