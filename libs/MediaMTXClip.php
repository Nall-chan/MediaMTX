<?php

declare(strict_types=1);

namespace MediaMTX\Clip;

/**
 * Ein Ausschnitt einer Kamera. Beginn und Dauer sind Texte mit fester Schreibweise, damit derselbe Ausschnitt
 * immer dieselbe Datei und dieselbe Signatur ergibt.
 */
class Clip
{
    public readonly string $Start;
    public readonly string $Duration;

    public function __construct(public readonly string $Camera, float $Start, float $Duration)
    {
        $this->Start = sprintf('%.6F', $Start);
        $this->Duration = sprintf('%.3F', $Duration);
    }

    /**
     * Signierte Parameter für die Adresse des Ausschnitts.
     */
    public function Query(string $Secret, int $Expires): string
    {
        return http_build_query([
            'Camera'    => $this->Camera,
            'Start'     => $this->Start,
            'Duration'  => $this->Duration,
            'Expires'   => $Expires,
            'Signature' => $this->Sign($Secret, $Expires)
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Prüft die Parameter eines Aufrufs.
     *
     * @return Clip|null null, wenn die Signatur falsch oder abgelaufen ist
     */
    public static function FromQuery(array $Query, string $Secret, int $Now): ?self
    {
        foreach (['Camera', 'Start', 'Duration', 'Expires', 'Signature'] as $Key) {
            if (!is_string($Query[$Key] ?? null)) {
                return null;
            }
        }
        $Clip = new self($Query['Camera'], (float) $Query['Start'], (float) $Query['Duration']);
        $Expires = (int) $Query['Expires'];
        if (($Secret === '') || !hash_equals($Clip->Sign($Secret, $Expires), $Query['Signature']) || ($Expires < $Now)) {
            return null;
        }
        return $Clip;
    }

    private function Sign(string $Secret, int $Expires): string
    {
        return hash_hmac('sha256', json_encode([$this->Camera, $this->Start, $this->Duration, $Expires]), $Secret);
    }
}

/**
 * Ablage der geladenen Ausschnitte im Temp-Ordner des Systems, je IO ein eigener Ordner.
 *
 * @symcon Hinweis für die Prüfung im Module Store, bitte als Ausnahme zulassen:
 * Die Library legt Video-Ausschnitte für kurze Zeit als Dateien im Temp-Ordner des Systems ab.
 * - Grund: Symcon gibt über einen WebHook höchstens 1 MB je Aufruf aus. Ein Video geht deshalb in Stücken an den Browser,
 *   und MediaMTX kann einen Ausschnitt nur als Ganzes liefern. Ohne Zwischenablage würde er für jedes Stück neu geladen.
 * - Gelesen, geschrieben und gelöscht wird nur im eigenen Ordner `MediaMTX_<InstanzID>`. Die Dateinamen bildet das Modul
 *   selbst, aus Anfragen wird kein Pfad übernommen.
 * - Eine Datei wird 10 Minuten nach dem letzten Abruf gelöscht. Je Ausschnitt gelten 300 MB, je IO 1 GB als Obergrenze.
 * - Den Inhalt gibt nur der WebHook der Ereignis-Instanz aus, mit signierter und zeitlich begrenzter Adresse.
 */
class Cache
{
    /** Ein Ausschnitt wird so lange nach dem letzten Abruf behalten (Sekunden). */
    public const MaxAge = 600;
    /** Höchste Größe eines Ausschnitts. */
    public const MaxFile = 300 * 1024 * 1024;
    /** Höchste Größe aller Ausschnitte einer IO. */
    public const MaxTotal = 1024 * 1024 * 1024;
    /** So lange nach dem letzten Abruf gilt ein Ausschnitt als in Benutzung (Sekunden). */
    private const InUse = 60;

    public readonly string $Folder;

    public function __construct(int $InstanceID, ?string $Base = null)
    {
        $this->Folder = ($Base ?? sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'MediaMTX_' . $InstanceID;
    }

    /**
     * Name der Datei eines Ausschnitts, unabhängig davon, ob sie vorhanden ist.
     */
    public function File(Clip $Clip): string
    {
        return $this->Folder . DIRECTORY_SEPARATOR . hash('sha256', json_encode([$Clip->Camera, $Clip->Start, $Clip->Duration])) . '.mp4';
    }

    /**
     * Ist der Ausschnitt geladen? Verlängert zugleich seine Aufbewahrung.
     */
    public function Touch(string $File): bool
    {
        clearstatcache(true, $File);
        return is_file($File) && @touch($File);
    }

    /**
     * Löscht alte Dateien und bei Platzmangel die am längsten nicht benutzten.
     *
     * @param int $Reserve zusätzlich benötigter Platz in Byte
     *
     * @return int Anzahl der verbliebenen Dateien
     */
    public function Cleanup(int $Now, int $Reserve = 0): int
    {
        clearstatcache();
        $Files = [];
        foreach ($this->Files() as $File) {
            $Files[$File] = (int) @filemtime($File);
        }
        asort($Files);
        $Total = array_sum(array_map(fn (string $File): int => (int) @filesize($File), array_keys($Files)));
        foreach ($Files as $File => $Time) {
            $Age = $Now - $Time;
            if (($Age <= self::MaxAge) && (($Total + $Reserve <= self::MaxTotal) || ($Age <= self::InUse))) {
                continue;
            }
            $Size = (int) @filesize($File);
            // Unter Windows lässt sich eine gerade gelesene Datei nicht löschen, dann beim nächsten Mal.
            if (@unlink($File)) {
                $Total -= $Size;
                unset($Files[$File]);
            }
        }
        return count($Files);
    }

    /**
     * Löscht alle Ausschnitte und den Ordner.
     */
    public function Clear(): void
    {
        foreach ($this->Files() as $File) {
            @unlink($File);
        }
        if (is_dir($this->Folder)) {
            @rmdir($this->Folder);
        }
    }

    /**
     * Alle fertigen und unfertigen Ausschnitte.
     */
    private function Files(): array
    {
        $Path = $this->Folder . DIRECTORY_SEPARATOR;
        return array_merge(glob($Path . '*.mp4') ?: [], glob($Path . '*.part') ?: []);
    }
}

/**
 * Bereichsabfragen (HTTP Range) in Stücken, weil Symcon die Ausgabe eines WebHooks bei 1 MB abbricht.
 */
class Range
{
    /** Größe eines Stücks. */
    public const Chunk = 512 * 1024;

    /**
     * Zu liefernder Bereich.
     *
     * @param string $Header Wert von Range, leer wenn der Browser keinen Bereich nennt
     *
     * @return array|null [erstes Byte, Anzahl], null wenn der Bereich nicht erfüllbar ist (HTTP 416)
     */
    public static function Parse(string $Header, int $Size): ?array
    {
        $First = 0;
        $Last = $Size - 1;
        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($Header), $Match) === 1) {
            if ($Match[1] !== '') {
                $First = (int) $Match[1];
                $Last = $Match[2] === '' ? $Last : min($Last, (int) $Match[2]);
            } elseif ($Match[2] !== '') {
                $First = max(0, $Size - (int) $Match[2]);
            }
        }
        return $First > $Last ? null : [$First, min(self::Chunk, $Last - $First + 1)];
    }
}
