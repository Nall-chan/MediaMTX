<?php

declare(strict_types=1);

namespace MediaMTX\Events;

/**
 * Eigenschaften der Instanz.
 */
class Property
{
    public const Triggers = 'Triggers';
    public const Days = 'Days';
    public const MaxEvents = 'MaxEvents';
}

/**
 * Spalten der Auslöserliste.
 */
class Column
{
    public const VariableID = 'VariableID';
    public const Name = 'Name';
    public const Camera = 'Camera';
    public const Lead = 'Lead';
    public const Trail = 'Trail';
    /** Wann ein Ereignis beginnt, siehe TriggerMode. */
    public const Mode = 'Mode';
    /** Vergleichswert als JSON-Text (SelectValue), nur bei TriggerMode::Value. */
    public const Match = 'Match';
    /** Unterliste der Zusatzwerte mit VariableID, Name und Mode, siehe ValueMode. */
    public const Values = 'Values';

    /** Vorgabe für Match. SelectValue verlangt gültiges JSON, mit einem leeren Text öffnet die Konsole den Dialog nicht. */
    public const NoMatch = 'true';

    /** Felder, die in älteren Zeilen und Ereignissen fehlen. */
    public const Defaults = [self::Mode => TriggerMode::Automatic, self::Match => self::NoMatch, self::Values => []];
}

/**
 * Wann ein Ereignis beginnt.
 */
class TriggerMode
{
    /** Wechsel auf „ausgelöst“, bei Text jeder neue Wert. */
    public const Automatic = 0;
    /** Jede Änderung, das Ereignis hat keine Dauer. */
    public const Change = 1;
    /** Jede Aktualisierung, das Ereignis hat keine Dauer. */
    public const Update = 2;
    /** Wechsel auf einen bestimmten Wert. */
    public const Value = 3;
}

/**
 * Wann ein Zusatzwert gilt.
 */
class ValueMode
{
    /** Neuer Wert zwischen Vorlauf und Nachlauf, der letzte zählt. */
    public const During = 0;
    /** Wert bei Beginn des Ereignisses. */
    public const Begin = 1;
}

/**
 * Bedienaktionen des Konfigurationsformulars.
 */
class FormAction
{
    /** Im Dialog eines Auslösers wurde eine andere Variable gewählt. */
    public const Variable = 'FormTriggerVariable';
    /** Im Dialog eines Auslösers wurde „Auslösen bei“ geändert. */
    public const Mode = 'FormTriggerMode';
}

class Attribute
{
    /** Gespeicherte Ereignisse als JSON, siehe Store. */
    public const Events = 'Events';
    /** Schlüssel für die Signatur der Adressen. */
    public const HookSecret = 'HookSecret';
}

/**
 * Bedienaktionen der Kachel.
 */
class TileAction
{
    /** Grunddaten neu senden. */
    public const Reload = 'TileReload';
    /** Aufnahmen und Ereignisse eines Tages. */
    public const Day = 'TileDay';
    /** Ausschnitt zu einem Ereignis oder einem freien Zeitpunkt. */
    public const Clip = 'TileClip';
}

/**
 * Bewertet die Werte der Auslöser.
 */
class Trigger
{
    /**
     * Beginnt mit dieser Aktualisierung ein Ereignis? Boolean und Zahlen beim Wechsel auf „ausgelöst“, Text bei
     * jedem neuen, nicht leeren Wert.
     *
     * @param string $Profile Profil der Variable, leer bei allen anderen Darstellungen
     */
    public static function Begins(mixed $Value, mixed $Old, string $Profile): bool
    {
        if (is_string($Value)) {
            return ($Value !== '') && ($Value !== $Old);
        }
        return self::IsTriggered($Value, $Profile) && !self::IsTriggered($Old, $Profile);
    }

    /**
     * Bedeutet der Wert „ausgelöst“? Profile auf „.Reversed“ kehren Boolean um.
     */
    public static function IsTriggered(mixed $Value, string $Profile): bool
    {
        if (is_bool($Value)) {
            return $Value !== str_ends_with($Profile, '.Reversed');
        }
        return is_string($Value) ? $Value !== '' : $Value > 0;
    }

    /**
     * Vergleichswert im Typ der Variable.
     *
     * @param string $Json Inhalt der Spalte Match. Ohne Auswahl zeigt das Formular bei Boolean „false“ an.
     *
     * @return bool|int|float|string|null null, wenn kein passender Wert eingestellt ist
     */
    public static function Condition(int $VariableType, string $Json): bool|int|float|string|null
    {
        $Value = json_decode($Json, true);
        if ($VariableType === VARIABLETYPE_BOOLEAN) {
            return is_null($Value) ? false : filter_var($Value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }
        if (!is_scalar($Value)) {
            return null;
        }
        if ($VariableType === VARIABLETYPE_STRING) {
            return is_string($Value) ? $Value : $Json;
        }
        // Die Vorgabe „true“ zeigt das Formular bei Zahlen als 1 an.
        if (is_bool($Value)) {
            $Value = (int) $Value;
        }
        if (!is_numeric($Value)) {
            return null;
        }
        return $VariableType === VARIABLETYPE_INTEGER ? (int) $Value : (float) $Value;
    }

    /**
     * Entspricht der Wert dem Vergleichswert? Kommazahlen mit Toleranz.
     */
    public static function Equals(mixed $Value, bool|int|float|string $Condition): bool
    {
        if (is_float($Condition)) {
            return abs($Value - $Condition) <= 1e-9 * max(1.0, abs($Value), abs($Condition));
        }
        return $Value === $Condition;
    }
}

/**
 * Ereignisse in zeitlicher Reihenfolge. Jedes Ereignis: ID, VariableID, Name, Camera, Start, End (0 = dauert an),
 * Lead, Trail, Mode, Match, Values. Vor- und Nachlauf gelten so, wie sie beim Ereignis eingestellt waren.
 * Values enthält je Zusatzwert VariableID, Name, Mode, Text (wie angezeigt), Value und Time (0 = noch kein Wert).
 */
class Store
{
    /** Höchste Länge eines Ausschnitts in Sekunden, einschließlich Vor- und Nachlauf. */
    public const MaxClip = 300;

    /** Höchste Länge eines Zusatzwerts in Zeichen. */
    public const MaxText = 200;

    /** Rückgaben von Instanz-Funktionen sind auf 1 MB begrenzt, alle Ereignisse zusammen bleiben darunter. */
    public const MaxBytes = 1000000;

    /**
     * Ergänzt ein Ereignis je Auslöser und beendet ein noch laufendes Ereignis desselben Auslösers.
     *
     * @param array $Triggers Zeilen der Auslöserliste; Values enthält die fertigen Zusatzwerte (siehe Value)
     */
    public static function Begin(array $Events, array $Triggers, int $Time): array
    {
        $Events = self::Finish($Events, $Triggers, $Time);
        foreach ($Triggers as $Trigger) {
            $Trigger += Column::Defaults;
            // Ein Wert, der schon zum vorigen Ereignis gehört, gilt nicht noch einmal.
            $Used = [];
            foreach (array_reverse($Events) as $Event) {
                if (self::IsFrom($Event, $Trigger)) {
                    $Used = array_column(array_filter($Event['Values'] ?? [], fn (array $Value): bool => $Value['Mode'] === ValueMode::During), 'Time', 'VariableID');
                    break;
                }
            }
            $Values = [];
            foreach ($Trigger[Column::Values] as $Value) {
                $IsUsed = ($Value['Mode'] === ValueMode::During) && ($Value['Time'] !== 0) && ($Value['Time'] === ($Used[$Value['VariableID']] ?? 0));
                $Values[] = $IsUsed ? ['Text' => '', 'Value' => null, 'Time' => 0] + $Value : $Value;
            }
            $Events[] = [
                'ID'         => bin2hex(random_bytes(6)),
                'VariableID' => $Trigger[Column::VariableID],
                'Name'       => $Trigger[Column::Name],
                'Camera'     => $Trigger[Column::Camera],
                'Start'      => $Time,
                'End'        => in_array($Trigger[Column::Mode], [TriggerMode::Change, TriggerMode::Update], true) ? $Time : 0,
                'Lead'       => $Trigger[Column::Lead],
                'Trail'      => $Trigger[Column::Trail],
                'Mode'       => $Trigger[Column::Mode],
                'Match'      => $Trigger[Column::Match],
                'Values'     => $Values
            ];
        }
        return $Events;
    }

    /**
     * Gehört das Ereignis zu dieser Zeile der Auslöserliste?
     */
    public static function IsFrom(array $Event, array $Trigger): bool
    {
        $Event += Column::Defaults;
        $Trigger += Column::Defaults;
        foreach ([Column::VariableID, Column::Camera, Column::Mode, Column::Match] as $Key) {
            if ($Event[$Key] !== $Trigger[$Key]) {
                return false;
            }
        }
        return true;
    }

    /**
     * Beendet die laufenden Ereignisse der Auslöser.
     */
    public static function Finish(array $Events, array $Triggers, int $Time): array
    {
        foreach ($Events as &$Event) {
            if ($Event['End'] !== 0) {
                continue;
            }
            foreach ($Triggers as $Trigger) {
                if (self::IsFrom($Event, $Trigger)) {
                    $Event['End'] = $Time;
                    break;
                }
            }
        }
        unset($Event);
        return $Events;
    }

    /**
     * Zusatzwert eines Ereignisses, lange Texte gekürzt.
     *
     * @param array $Row Zeile der Unterliste mit VariableID, Name und Mode
     */
    public static function Value(array $Row, string $Text, mixed $Value, int $Time): array
    {
        return [
            'VariableID' => $Row[Column::VariableID],
            'Name'       => $Row[Column::Name],
            'Mode'       => $Row[Column::Mode],
            'Text'       => mb_substr($Text, 0, self::MaxText),
            'Value'      => is_string($Value) ? mb_substr($Value, 0, self::MaxText) : $Value,
            'Time'       => $Time
        ];
    }

    /**
     * Übernimmt einen neuen Wert in das jeweils neueste Ereignis jedes Auslösers, solange dessen Nachlauf nicht
     * vorbei ist.
     *
     * @param array $Changed erhält die Kameras der geänderten Ereignisse
     */
    public static function Capture(array $Events, int $VariableID, string $Text, mixed $Value, int $Time, array &$Changed): array
    {
        $Changed = [];
        $Seen = [];
        for ($Index = count($Events) - 1; $Index >= 0; $Index--) {
            $Event = $Events[$Index];
            if (!in_array(true, array_map(fn (array $Row): bool => ($Row['VariableID'] === $VariableID) && ($Row['Mode'] === ValueMode::During), $Event['Values'] ?? []), true)) {
                continue;
            }
            $Key = json_encode([$Event['VariableID'], $Event['Camera'], $Event['Mode'], $Event['Match']]);
            if (isset($Seen[$Key])) {
                continue;
            }
            $Seen[$Key] = true;
            if (($Time < $Event['Start'] - $Event['Lead']) || (($Event['End'] !== 0) && ($Time > $Event['End'] + $Event['Trail']))) {
                continue;
            }
            foreach ($Event['Values'] as $Position => $Row) {
                if (($Row['VariableID'] === $VariableID) && ($Row['Mode'] === ValueMode::During)) {
                    $Events[$Index]['Values'][$Position] = self::Value($Row, $Text, $Value, $Time);
                }
            }
            $Changed[] = $Event['Camera'];
        }
        return $Events;
    }

    /**
     * Ereignisse ohne die Angaben, die nur das Modul braucht.
     */
    public static function Export(array $Events): array
    {
        return array_map(function (array $Event): array
        {
            $Values = array_map(fn (array $Value): array => array_diff_key($Value, ['Mode' => 0]), $Event['Values'] ?? []);
            return ['Values' => $Values] + array_diff_key($Event, ['Mode' => 0, 'Match' => 0]);
        }, $Events);
    }

    /**
     * Beendet Ereignisse, deren Ende nicht beobachtet wurde (Symcon war aus, Auslöser entfernt).
     *
     * @param callable $End (array Event) => ?int Zeitpunkt des Endes, null wenn das Ereignis noch andauert,
     *                      0 wenn der Zeitpunkt nicht bekannt ist
     */
    public static function FinishLost(array $Events, callable $End): array
    {
        foreach ($Events as &$Event) {
            if ($Event['End'] === 0) {
                $Time = $End($Event);
                $Event['End'] = is_null($Time) ? 0 : max($Event['Start'], $Time);
            }
        }
        unset($Event);
        return $Events;
    }

    /**
     * Entfernt die ältesten Ereignisse, bis alle zusammen in MaxBytes passen.
     */
    public static function Fit(array $Events, int $MaxBytes = self::MaxBytes): array
    {
        while (($Events !== []) && (strlen(json_encode($Events)) > $MaxBytes)) {
            $Events = array_slice($Events, max(1, intdiv(count($Events), 20)));
        }
        return $Events;
    }

    /**
     * Entfernt Ereignisse vor einem Zeitpunkt und behält höchstens die angegebene Anzahl der neuesten.
     */
    public static function Prune(array $Events, int $Oldest, int $Max): array
    {
        return array_slice(array_values(array_filter($Events, fn (array $Event): bool => $Event['Start'] >= $Oldest)), -$Max);
    }

    /**
     * Ereignisse mit Beginn in einem Zeitraum (Ende ausgeschlossen).
     */
    public static function Between(array $Events, int $From, int $To): array
    {
        return array_values(array_filter($Events, fn (array $Event): bool => ($Event['Start'] >= $From) && ($Event['Start'] < $To)));
    }

    /**
     * Gewünschter Ausschnitt eines Ereignisses. Der Nachlauf beginnt am Ende des Ereignisses, solange es andauert
     * an dessen Beginn.
     *
     * @return array [Beginn, Ende]
     */
    public static function Window(array $Event): array
    {
        $From = $Event['Start'] - $Event['Lead'];
        return [$From, min(max($Event['Start'], $Event['End']) + $Event['Trail'], $From + self::MaxClip)];
    }
}

/**
 * Beginn und Ende eines Tages in der Zeitzone von Symcon.
 */
class Day
{
    /**
     * @param string $Day Jahr-Monat-Tag
     *
     * @return array|null [Beginn, Beginn des Folgetags], null bei ungültigem Datum
     */
    public static function Range(string $Day): ?array
    {
        $Date = \DateTimeImmutable::createFromFormat('!Y-m-d', $Day);
        if (($Date === false) || ($Date->format('Y-m-d') !== $Day)) {
            return null;
        }
        return [$Date->getTimestamp(), $Date->modify('+1 day')->getTimestamp()];
    }
}
