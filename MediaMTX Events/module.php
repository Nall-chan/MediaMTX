<?php

declare(strict_types=1);

eval('declare(strict_types=1);namespace MediaMTXEvents {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXEvents {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXEvents {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/ParentIOHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXEvents {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/ReplicationHelper.php') . '}');

require_once dirname(__DIR__) . '/libs/MediaMTXLib.php';
require_once dirname(__DIR__) . '/libs/MediaMTXTimeline.php';
require_once dirname(__DIR__) . '/libs/MediaMTXClip.php';
require_once dirname(__DIR__) . '/libs/MediaMTXEvents.php';

use MediaMTX\Clip\Cache;
use MediaMTX\Clip\Clip;
use MediaMTX\Clip\Range;
use MediaMTX\Events\Attribute;
use MediaMTX\Events\Column;
use MediaMTX\Events\Day;
use MediaMTX\Events\FormAction;
use MediaMTX\Events\Property;
use MediaMTX\Events\Store;
use MediaMTX\Events\TileAction;
use MediaMTX\Events\Trigger;
use MediaMTX\Events\TriggerMode;
use MediaMTX\Events\ValueMode;
use MediaMTX\Flow;
use MediaMTX\GUID;
use MediaMTX\Timeline;

/**
 * Ereignisse: verbindet beliebige Variablen mit den Aufzeichnungen der Kameras.
 *
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 *
 * @property int $ParentID verbundene IO
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.11
 */
class MediaMTXEvents extends IPSModuleStrict
{
    use \MediaMTXEvents\BufferHelper;
    use \MediaMTXEvents\DebugHelper;
    use \MediaMTXEvents\ReplicationStandby;
    use \MediaMTXEvents\InstanceStatus {
        \MediaMTXEvents\InstanceStatus::MessageSink as IOMessageSink;
        \MediaMTXEvents\InstanceStatus::RegisterParent as IORegisterParent;
        \MediaMTXEvents\InstanceStatus::RequestAction as IORequestAction;
    }
    use \MediaMTX\RequestToIO;

    /** INSTANCE_VISUALIZATION_TYPE_HTML und …_HTML_FULLSCREEN (ab 9.1), auch maximiert als HTML. */
    private const VisualizationTypeHTML = 1;
    private const VisualizationTypeHTMLFullscreen = 2;

    /** JSON, das in das Skript der Kachel eingebettet wird. */
    private const TileJsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** Texte der Kachel, Schlüssel für translate(). */
    private const TileTexts = [
        'Entries', 'All', 'Cancel', 'OK', 'Link copied', 'Events today', 'Events', 'Event', 'Recording', 'No recording', 'No camera available',
        'No events on this day', 'No matching events', 'Search', 'Loading …', 'ongoing', 'Partly recorded', 'Previous event', 'Next event', 'Continue after this clip',
        'Download', 'Download failed.', 'Close', 'Reachable', 'Not reachable', 'Day', 'Previous day', 'Next day',
        'Tap an event or a point in the timeline.', 'This point is in the future.', 'Nothing was recorded between %1 and %2.',
        'There is no recording at this point yet.', 'No further event on this day.',
        'The browser cannot play this video (H.265 is not supported everywhere). It can still be downloaded.'
    ];

    /** Name für RegisterHook (Symcon setzt /hook/ davor), ergänzt um die InstanzID. */
    private const Hook = 'MediaMTX/';

    /** Gültigkeit der Adresse eines Ausschnitts in Sekunden. */
    private const UrlLifetime = 3600;

    /** So lange wartet das Speichern eines Ereignisses auf ein anderes (Millisekunden). */
    private const LockWait = 5000;

    /**
     * Interne Funktion des SDK.
     */
    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        $this->RegisterPropertyString(Property::Triggers, '[]');
        $this->RegisterPropertyInteger(Property::Days, 7);
        $this->RegisterPropertyInteger(Property::MaxEvents, 2000);
        $this->RegisterAttributeString(Attribute::Events, '[]');
        $this->RegisterAttributeString(Attribute::HookSecret, '');
        $this->RegisterHook(self::Hook . $this->InstanceID);
        $this->SetVisualizationType(defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN') ? self::VisualizationTypeHTMLFullscreen : self::VisualizationTypeHTML);
        $this->ParentID = 0;
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ApplyChanges(): void
    {
        $this->ParentID = 0;
        // Der zyklische Zustand der IO wird nicht gebraucht.
        $this->SetReceiveDataFilter('.*"Type":"None".*');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        //Never delete this line!
        parent::ApplyChanges();
        if ($this->ReadAttributeString(Attribute::HookSecret) === '') {
            $this->WriteAttributeString(Attribute::HookSecret, bin2hex(random_bytes(32)));
        }
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->ObserveTriggers();
        $this->IORegisterParent();
        $this->SetStatus($this->HasActiveParent() ? IS_ACTIVE : IS_INACTIVE);
    }

    /**
     * Interne Funktion des SDK.
     */
    public function GetCompatibleParents(): string
    {
        return json_encode(['type' => 'connect', 'moduleIDs' => [GUID::IO]]);
    }

    /**
     * Interne Funktion des SDK.
     */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        if ($Message === VM_UPDATE) {
            if ($this->IsReplicationStandby()) {
                // Die Ereignisse speichert der Master, die Replikation überträgt sie.
                return;
            }
            // $TimeStamp ist nur ein laufender Zähler, der Zeitpunkt der Aktualisierung steht in den Daten.
            $this->TriggerUpdated($SenderID, $Data[0], (bool) $Data[1], $Data[2], $Data[3]);
            $this->ValueUpdated($SenderID, $Data[0], $Data[3]);
            return;
        }
        $this->IOMessageSink($TimeStamp, $SenderID, $Message, $Data);
    }

    /**
     * Interne Funktion des SDK.
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($this->IORequestAction($Ident, $Value)) {
            return;
        }
        switch ($Ident) {
            case TileAction::Reload:
                $this->PushTile();
                return;
            case TileAction::Day:
                $this->SendTile(['type' => 'day'] + $this->TileDay(json_decode((string) $Value, true) ?? []));
                return;
            case TileAction::Clip:
                $this->SendTile(['type' => 'clip'] + $this->TileClip(json_decode((string) $Value, true) ?? []));
                return;
            case FormAction::Variable:
                // Der bisherige Wert gehört zur alten Variable und passt womöglich nicht zum neuen Typ.
                $Type = IPS_VariableExists((int) $Value) ? IPS_GetVariable((int) $Value)['VariableType'] : VARIABLETYPE_BOOLEAN;
                $this->UpdateFormField(Column::Match, 'variableID', (int) $Value);
                $this->UpdateFormField(Column::Match, 'value', match ($Type) {
                    VARIABLETYPE_BOOLEAN => 'true',
                    VARIABLETYPE_STRING  => '""',
                    default              => '0'
                });
                return;
            case FormAction::Mode:
                $this->UpdateFormField(Column::Match, 'visible', (int) $Value === TriggerMode::Value);
                return;
        }
        echo $this->Translate('Invalid Ident') . PHP_EOL;
    }

    /**
     * Interne Funktion des SDK.
     * Liefert die Kachel mit den Grunddaten.
     */
    public function GetVisualizationTile(): string
    {
        $Texts = [];
        foreach (self::TileTexts as $Text) {
            $Texts[$Text] = $this->Translate($Text);
        }
        $Shared = dirname(__DIR__) . '/libs/tile/';
        return strtr(file_get_contents($Shared . 'tile.html'), [
            '/*CONFIG*/null'  => json_encode(['instance' => $this->InstanceID, 'texts' => $Texts, 'data' => $this->TileData()], self::TileJsonFlags),
            '/*STYLE*/'       => file_get_contents($Shared . 'tile.css'),
            '/*MODULESTYLE*/' => file_get_contents(__DIR__ . '/tile.css'),
            '/*CORE*/'        => file_get_contents($Shared . 'tile.js'),
            '/*MODULE*/'      => file_get_contents(__DIR__ . '/tile.js')
        ]);
    }

    /**
     * Interne Funktion des SDK.
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $Options = $this->CameraOptions();
        foreach ($Form['elements'][0]['columns'] as &$Column) {
            if ($Column['name'] === Column::Camera) {
                $Column['edit']['options'] = $Options;
            }
        }
        unset($Column);
        // Der Dialog richtet sich nach der Variable der Zeile und entsteht deshalb bei jedem Öffnen neu.
        $Form['elements'][0]['form'] = 'return json_decode(MTX_UITriggerForm($id, (int) ($Triggers["VariableID"] ?? 1), (int) ($Triggers["Mode"] ?? 0)), true);';
        // Unvollständige Zeilen werden rot dargestellt. Fehlende Felder älterer Zeilen ergänzen, sonst lässt sich ihr Dialog nicht öffnen.
        $Form['elements'][0]['values'] = array_map(
            function (array $Row, array $Trigger): array|object
            {
                $Values = array_diff_key(Column::Defaults, array_filter($Row, fn (mixed $Value): bool => $Value !== ''));
                if (!$this->IsComplete($Trigger)) {
                    $Values['rowColor'] = '#FFC0C0';
                }
                return $Values ?: new stdClass();
            },
            json_decode($this->ReadPropertyString(Property::Triggers), true) ?? [],
            $this->Triggers()
        );
        return json_encode($Form);
    }

    /**
     * Interne Funktion für das Konfigurationsformular.
     * Dialog für eine Zeile der Auslöserliste, Vorlage ist „form“ in der form.json.
     *
     * @return string Formularelemente als JSON
     */
    public function UITriggerForm(int $VariableID, int $Mode): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true)['elements'][0]['form'];
        foreach ($Form as &$Element) {
            switch ($Element['name']) {
                case Column::Camera:
                    $Element['options'] = $this->CameraOptions();
                    break;
                case Column::Match:
                    $Element['variableID'] = IPS_VariableExists($VariableID) ? $VariableID : 1;
                    $Element['visible'] = $Mode === TriggerMode::Value;
                    break;
            }
        }
        unset($Element);
        // Die Konsole übersetzt nur das Formular selbst, nicht den nachträglich erzeugten Dialog.
        array_walk_recursive($Form, function (mixed &$Value, int|string $Key): void
        {
            if ($Key === 'caption') {
                $Value = $this->Translate($Value);
            }
        });
        return json_encode($Form);
    }

    /**
     * Ereignisse eines Tages.
     *
     * @param string $Day Jahr-Monat-Tag, z. B. 2026-12-30
     *
     * @return array Liste aus ID, VariableID, Name, Camera, Start, End (0 = dauert an), Lead, Trail und Values (Liste aus
     *               VariableID, Name, Text, Value und Time)
     */
    public function GetEvents(string $Day): array
    {
        $Range = $this->DayRange($Day);
        return is_null($Range) ? [] : Store::Export(Store::Between($this->Events(), ...$Range));
    }

    /**
     * Zusammenhängende Aufnahmen einer Kamera an einem Tag. Was dazwischen fehlt, ist eine Lücke.
     *
     * @param string $Camera Name der Kamera in MediaMTX
     * @param string $Day    Jahr-Monat-Tag, z. B. 2026-12-30
     *
     * @return array Liste aus Start und End (Unix-Zeit mit Bruchteilen)
     */
    public function GetRecordings(string $Camera, string $Day): array
    {
        $Range = $this->DayRange($Day);
        if (is_null($Range)) {
            return [];
        }
        return $this->RequestToIO(Flow::GetRecordings, [Flow::Camera => $Camera, Flow::Start => $Range[0], Flow::End => $Range[1]]) ?? [];
    }

    /**
     * Lädt den Ausschnitt zu einem Ereignis.
     *
     * @return array siehe GetClip
     */
    public function GetEventClip(string $EventID): array
    {
        return $this->ReportError($this->PrepareEventClip($EventID));
    }

    /**
     * Lädt einen Ausschnitt einer Kamera.
     *
     * @param int $Start    Unix-Zeit
     * @param int $Duration Dauer in Sekunden, höchstens 300
     *
     * @return array Url (eine Stunde gültig), Start, End und Complete (false, wenn ein Teil nicht aufgezeichnet ist);
     *               leer bei Fehler
     */
    public function GetClip(string $Camera, int $Start, int $Duration): array
    {
        if (($Duration < 1) || ($Duration > Store::MaxClip)) {
            echo $this->Translate('Invalid period.') . PHP_EOL;
            return [];
        }
        return $this->ReportError($this->PrepareClip($Camera, $Start, $Start + $Duration, $Start));
    }

    /**
     * Interne Funktion des SDK.
     * Liefert einen Ausschnitt in Stücken an den Browser.
     */
    protected function ProcessHookData(): void
    {
        $Clip = Clip::FromQuery($_GET, $this->ReadAttributeString(Attribute::HookSecret), time());
        if (is_null($Clip)) {
            http_response_code(403);
            echo $this->Translate('Access denied');
            return;
        }
        $Cache = new Cache($this->ParentID);
        $File = $Cache->File($Clip);
        if (!$Cache->Touch($File)) {
            // Nach langer Pause ist die Datei schon gelöscht.
            $Data = $this->LoadClip($Clip);
            if (array_key_exists(Flow::Error, $Data)) {
                http_response_code(502);
                echo $Data[Flow::Error];
                return;
            }
        }
        $Stream = @fopen($File, 'rb');
        if ($Stream === false) {
            http_response_code(404);
            return;
        }
        $Size = fstat($Stream)['size'];
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, max-age=' . Cache::MaxAge);
        $Part = Range::Parse($_SERVER['HTTP_RANGE'] ?? '', $Size);
        if (is_null($Part)) {
            http_response_code(416);
            header('Content-Range: bytes */' . $Size);
            fclose($Stream);
            return;
        }
        [$First, $Length] = $Part;
        header('Content-Type: video/mp4');
        if ($Length < $Size) {
            http_response_code(206);
            header('Content-Range: bytes ' . $First . '-' . ($First + $Length - 1) . '/' . $Size);
        }
        fseek($Stream, $First);
        echo fread($Stream, $Length);
        fclose($Stream);
    }

    /**
     * Reagiert auf den Zustand der IO.
     */
    protected function IOChangeState(int $State): void
    {
        // Nach dem Befördern zum Master: Auslöser neu beobachten und Ereignisse abschließen, deren Ende nicht mehr übertragen wurde.
        $this->ObserveTriggers();
        if ($State === IS_ACTIVE) {
            $this->SetStatus(IS_ACTIVE);
        } elseif (($State === IS_INACTIVE) || ($State >= IS_EBASE)) {
            // Zwischenzustände (z. B. beim Neuladen des Moduls) ändern nichts.
            $this->SetStatus(IS_INACTIVE);
        }
    }

    /**
     * Auswahl der Kameras: alle aus MediaMTX und die schon eingestellten.
     */
    private function CameraOptions(): array
    {
        $Cameras = array_column($this->Triggers(), Column::Camera);
        $Data = $this->RequestToIOSilent(Flow::GetCameras);
        if (array_key_exists(Flow::Result, $Data)) {
            $Cameras = array_merge($Cameras, array_map(strval(...), array_keys($Data[Flow::Result])));
        }
        $Cameras = array_unique(array_filter($Cameras, fn (string $Camera): bool => $Camera !== ''));
        sort($Cameras, SORT_NATURAL | SORT_FLAG_CASE);
        $Options = [['caption' => $this->Translate('Please select'), 'value' => '']];
        foreach ($Cameras as $Camera) {
            $Options[] = ['caption' => $Camera, 'value' => $Camera];
        }
        return $Options;
    }

    /**
     * Beobachtet die Variablen aller vollständigen Auslöser mit ihren Zusatzwerten und löst die übrigen.
     */
    private function ObserveTriggers(): void
    {
        $Triggers = array_filter($this->Triggers(), $this->IsComplete(...));
        $Wanted = array_column($Triggers, Column::VariableID, Column::VariableID);
        $References = $Wanted;
        foreach ($Triggers as $Trigger) {
            foreach ($Trigger[Column::Values] as $Row) {
                $References[$Row[Column::VariableID]] = $Row[Column::VariableID];
                if ($Row[Column::Mode] === ValueMode::During) {
                    $Wanted[$Row[Column::VariableID]] = $Row[Column::VariableID];
                }
            }
        }
        foreach ($this->GetMessageList() as $SenderID => $Messages) {
            if (in_array(VM_UPDATE, $Messages) && !isset($Wanted[$SenderID])) {
                $this->UnregisterMessage($SenderID, VM_UPDATE);
            }
        }
        foreach ($this->GetReferenceList() as $VariableID) {
            if (!isset($References[$VariableID])) {
                $this->UnregisterReference($VariableID);
            }
        }
        foreach ($Wanted as $VariableID) {
            $this->RegisterMessage($VariableID, VM_UPDATE);
        }
        foreach ($References as $VariableID) {
            $this->RegisterReference($VariableID);
        }
        if ($this->IsReplicationStandby()) {
            return;
        }
        $this->ChangeEvents(fn (array $Events): array => Store::FinishLost($Events, function (array $Event) use ($Triggers): ?int
        {
            foreach ($Triggers as $Trigger) {
                if (Store::IsFrom($Event, $Trigger)) {
                    return $this->IsTriggered($Trigger, GetValue($Event['VariableID'])) ? null : IPS_GetVariable($Event['VariableID'])['VariableChanged'];
                }
            }
            return 0;
        }));
    }

    /**
     * Bedeutet der Wert für diesen Auslöser, dass das Ereignis andauert?
     */
    private function IsTriggered(array $Trigger, mixed $Value): bool
    {
        switch ($Trigger[Column::Mode]) {
            case TriggerMode::Automatic:
                return Trigger::IsTriggered($Value, $this->Profile($Trigger[Column::VariableID]));
            case TriggerMode::Value:
                return Trigger::Equals($Value, $this->Condition($Trigger));
        }
        return false;
    }

    /**
     * Beginnt mit dieser Aktualisierung ein Ereignis des Auslösers?
     */
    private function Begins(array $Trigger, mixed $Value, bool $Changed, mixed $Old): bool
    {
        switch ($Trigger[Column::Mode]) {
            case TriggerMode::Automatic:
                return $Changed && Trigger::Begins($Value, $Old, $this->Profile($Trigger[Column::VariableID]));
            case TriggerMode::Change:
                return $Changed;
            case TriggerMode::Update:
                return true;
            case TriggerMode::Value:
                return $Changed && $this->IsTriggered($Trigger, $Value) && !$this->IsTriggered($Trigger, $Old);
        }
        return false;
    }

    /**
     * Vergleichswert eines Auslösers, null wenn er nicht zur Variable passt.
     */
    private function Condition(array $Trigger): bool|int|float|string|null
    {
        return Trigger::Condition(IPS_GetVariable($Trigger[Column::VariableID])['VariableType'], (string) $Trigger[Column::Match]);
    }

    /**
     * Speichert Beginn oder Ende eines Ereignisses. Ereignisse werden auch ohne Verbindung zu MediaMTX gespeichert.
     */
    private function TriggerUpdated(int $VariableID, mixed $Value, bool $Changed, mixed $Old, int $Time): void
    {
        $Begin = [];
        $End = [];
        foreach ($this->Triggers() as $Trigger) {
            if (($Trigger[Column::VariableID] !== $VariableID) || !$this->IsComplete($Trigger)) {
                continue;
            }
            if ($this->Begins($Trigger, $Value, $Changed, $Old)) {
                $Trigger[Column::Name] = $Trigger[Column::Name] === '' ? IPS_GetName($VariableID) : $Trigger[Column::Name];
                $Trigger[Column::Values] = $this->ValuesAtBegin($Trigger, $Time);
                $Begin[] = $Trigger;
            } elseif ($Changed && !$this->IsTriggered($Trigger, $Value)) {
                $End[] = $Trigger;
            }
        }
        if (($Begin === []) && ($End === [])) {
            return;
        }
        $this->SendDebug($Begin !== [] ? 'Event begins' : 'Event ends', $VariableID, 0);
        $this->ChangeEvents(fn (array $Events): array => Store::Begin(Store::Finish($Events, $End, $Time), $Begin, $Time));
        $this->NotifyTile(array_column(array_merge($Begin, $End), Column::Camera));
    }

    /**
     * Zusatzwerte bei Beginn eines Ereignisses. Ein Wert, der erst während des Ereignisses gelten soll, zählt schon,
     * wenn er im Vorlauf eingetroffen ist.
     */
    private function ValuesAtBegin(array $Trigger, int $Time): array
    {
        $Values = [];
        foreach ($Trigger[Column::Values] as $Row) {
            $Variable = IPS_GetVariable($Row[Column::VariableID]);
            $Row[Column::Name] = $Row[Column::Name] === '' ? IPS_GetName($Row[Column::VariableID]) : $Row[Column::Name];
            $Value = GetValue($Row[Column::VariableID]);
            $IsValid = ($Row[Column::Mode] === ValueMode::Begin) || (($Variable['VariableUpdated'] >= $Time - $Trigger[Column::Lead]) && ($Value !== ''));
            $Values[] = $IsValid ? Store::Value($Row, GetValueFormatted($Row[Column::VariableID]), $Value, $Variable['VariableUpdated']) : Store::Value($Row, '', null, 0);
        }
        return $Values;
    }

    /**
     * Übernimmt einen Zusatzwert, der während eines Ereignisses eintrifft. Ein leerer Text ersetzt keinen Wert.
     */
    private function ValueUpdated(int $VariableID, mixed $Value, int $Time): void
    {
        if ($Value === '') {
            return;
        }
        $IsUsed = false;
        foreach ($this->Triggers() as $Trigger) {
            foreach ($Trigger[Column::Values] as $Row) {
                $IsUsed = $IsUsed || (($Row[Column::VariableID] === $VariableID) && ($Row[Column::Mode] === ValueMode::During));
            }
        }
        if (!$IsUsed) {
            return;
        }
        // GetValueFormattedEx kennt nicht alle Teile der Darstellung und dient nur, wenn schon ein neuerer Wert da ist.
        $Text = GetValue($VariableID) === $Value ? GetValueFormatted($VariableID) : GetValueFormattedEx($VariableID, $Value);
        $Cameras = [];
        // Erst ohne Sperre prüfen: Die meisten Aktualisierungen liegen außerhalb eines Ereignisses.
        Store::Capture($this->Events(), $VariableID, $Text, $Value, $Time, $Cameras);
        if ($Cameras === []) {
            return;
        }
        $this->SendDebug('Event value', $VariableID, 0);
        $this->ChangeEvents(function (array $Events) use ($VariableID, $Text, $Value, $Time, &$Cameras): array
        {
            return Store::Capture($Events, $VariableID, $Text, $Value, $Time, $Cameras);
        });
        $this->NotifyTile($Cameras);
    }

    /**
     * Ändert die gespeicherten Ereignisse, geschützt gegen gleichzeitige Änderungen.
     *
     * @param callable $Change (array Events) => array Events
     */
    private function ChangeEvents(callable $Change): void
    {
        $Lock = 'MediaMTXEvents_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($Lock, self::LockWait)) {
            $this->LogMessage($this->Translate('Event could not be saved.'), KL_ERROR);
            return;
        }
        try {
            $Events = Store::Fit(Store::Prune($Change($this->Events()), $this->Oldest(), $this->ReadPropertyInteger(Property::MaxEvents)));
            $this->WriteAttributeString(Attribute::Events, json_encode($Events));
        } finally {
            IPS_SemaphoreLeave($Lock);
        }
    }

    /**
     * Profil einer Variable, leer wenn sie eine andere Darstellung hat.
     */
    private function Profile(int $VariableID): string
    {
        $Presentation = IPS_GetVariablePresentation($VariableID);
        if (($Presentation['PRESENTATION'] ?? '') !== VARIABLE_PRESENTATION_LEGACY) {
            return '';
        }
        $Variable = IPS_GetVariable($VariableID);
        return (string) (($Presentation['PROFILE'] ?? '') ?: ($Variable['VariableCustomProfile'] ?: $Variable['VariableProfile']));
    }

    /**
     * Zeilen der Auslöserliste. Zusatzwerte ohne vorhandene Variable entfallen.
     */
    private function Triggers(): array
    {
        return array_map(function (array $Trigger): array
        {
            $Trigger += Column::Defaults;
            $Trigger[Column::Values] = array_values(array_filter($Trigger[Column::Values], fn (array $Row): bool => IPS_VariableExists($Row[Column::VariableID])));
            return $Trigger;
        }, json_decode($this->ReadPropertyString(Property::Triggers), true) ?? []);
    }

    private function IsComplete(array $Trigger): bool
    {
        return ($Trigger[Column::Camera] !== '') && IPS_VariableExists($Trigger[Column::VariableID]) &&
            (($Trigger[Column::Mode] !== TriggerMode::Value) || !is_null($this->Condition($Trigger)));
    }

    /**
     * Gespeicherte Ereignisse innerhalb der eingestellten Tage.
     */
    private function Events(): array
    {
        $Events = json_decode($this->ReadAttributeString(Attribute::Events), true) ?? [];
        return Store::Prune($Events, $this->Oldest(), $this->ReadPropertyInteger(Property::MaxEvents));
    }

    private function Oldest(): int
    {
        return time() - $this->ReadPropertyInteger(Property::Days) * 86400;
    }

    /**
     * Beginn und Ende eines Tages, meldet ein ungültiges Datum.
     */
    private function DayRange(string $Day): ?array
    {
        $Range = Day::Range($Day);
        if (is_null($Range)) {
            echo $this->Translate('Invalid date, expected format: YYYY-MM-DD.') . PHP_EOL;
        }
        return $Range;
    }

    /**
     * Gibt eine Fehlermeldung aus.
     *
     * @return array $Result, leer bei Fehler
     */
    private function ReportError(array $Result): array
    {
        if (!array_key_exists(Flow::Error, $Result)) {
            return $Result;
        }
        echo $Result[Flow::Error] . PHP_EOL;
        return [];
    }

    /**
     * Lädt den Ausschnitt eines Ereignisses.
     *
     * @return array siehe PrepareClip
     */
    private function PrepareEventClip(string $EventID): array
    {
        foreach ($this->Events() as $Event) {
            if ($Event['ID'] === $EventID) {
                [$From, $To] = Store::Window($Event);
                return $this->PrepareClip($Event['Camera'], $From, $To, $Event['Start']);
            }
        }
        return [Flow::Error => $this->Translate('Event not found.')];
    }

    /**
     * Passt einen Zeitraum an die Aufnahmen an, lädt den Ausschnitt und liefert seine Adresse.
     *
     * @return array siehe GetClip, bei Fehler ['Error' => string]
     */
    private function PrepareClip(string $Camera, float $From, float $To, float $Event): array
    {
        $Data = $this->RequestToIOSilent(Flow::GetRecordings, [Flow::Camera => $Camera, Flow::Start => $From, Flow::End => $To]);
        if (array_key_exists(Flow::Error, $Data)) {
            return $Data;
        }
        $Period = Timeline::Clip($Data[Flow::Result], $From, $To, $Event);
        if (is_null($Period)) {
            return [Flow::Error => $this->Translate('No recording available for this period.')];
        }
        $Clip = new Clip($Camera, $Period['Start'], $Period['End'] - $Period['Start']);
        $Data = $this->LoadClip($Clip);
        if (array_key_exists(Flow::Error, $Data)) {
            return $Data;
        }
        $Url = '/hook/' . self::Hook . $this->InstanceID . '?' . $Clip->Query($this->ReadAttributeString(Attribute::HookSecret), time() + self::UrlLifetime);
        return ['Url' => $Url] + $Period;
    }

    /**
     * Lässt die IO einen Ausschnitt laden.
     *
     * @return array ['Result' => true] oder ['Error' => string]
     */
    private function LoadClip(Clip $Clip): array
    {
        return $this->RequestToIOSilent(Flow::LoadClip, [
            Flow::Camera   => $Clip->Camera,
            Flow::Start    => $Clip->Start,
            Flow::Duration => $Clip->Duration
        ]);
    }

    /**
     * Grunddaten der Kachel: Kameras mit Zustand und Anzahl der Ereignisse heute. Ohne Verbindung bleiben die Kameras
     * aus der Auslöserliste.
     */
    private function TileData(): array
    {
        $Data = $this->RequestToIOSilent(Flow::GetCameras);
        $States = $Data[Flow::Result] ?? [];
        $Names = array_filter(array_column($this->Triggers(), Column::Camera), fn (string $Camera): bool => $Camera !== '');
        $Names = array_values(array_unique(array_merge($Names, array_map(strval(...), array_keys($States)))));
        sort($Names, SORT_NATURAL | SORT_FLAG_CASE);
        return [
            'cameras' => array_map(fn (string $Name): array => ['name' => $Name, 'online' => $States[$Name]['Online'] ?? false], $Names),
            'count'   => $this->CountToday(),
            'today'   => date('Y-m-d'),
            'zone'    => date_default_timezone_get(),
            'error'   => $Data[Flow::Error] ?? ''
        ];
    }

    private function CountToday(): int
    {
        return count(Store::Between($this->Events(), ...Day::Range(date('Y-m-d'))));
    }

    /**
     * Aufnahmen, Lücken und Ereignisse eines Tages für die Kachel. Fehler zeigt die Kachel selbst an, Meldungen der
     * Visualisierung lassen sich über einer HTML-Kachel nicht schließen.
     */
    private function TileDay(array $Request): array
    {
        $Range = Day::Range((string) ($Request['day'] ?? ''));
        $Camera = (string) ($Request['camera'] ?? '');
        $Answer = ['token' => (string) ($Request['token'] ?? ''), 'today' => date('Y-m-d'), 'error' => ''];
        if (is_null($Range)) {
            return ['error' => $this->Translate('Invalid date, expected format: YYYY-MM-DD.'), 'day' => null] + $Answer;
        }
        [$From, $To] = $Range;
        $Data = $this->RequestToIOSilent(Flow::GetRecordings, [Flow::Camera => $Camera, Flow::Start => $From, Flow::End => $To]);
        $Ranges = $Data[Flow::Result] ?? [];
        // Vor der ersten und nach der letzten Aufnahme ist keine Lücke, sondern nichts bekannt (Löschfrist, noch keine Daten).
        $Gaps = $Ranges === [] ? [] : Timeline::Gaps($Ranges, $Ranges[0]['Start'], end($Ranges)['End']);
        return ['error' => $Data[Flow::Error] ?? '', 'day' => [
            'from'       => $From,
            'to'         => $To,
            'recordings' => $Ranges,
            'gaps'       => $Gaps,
            'events'     => array_values(array_filter(Store::Export(Store::Between($this->Events(), $From, $To)), fn (array $Event): bool => $Event['Camera'] === $Camera))
        ]] + $Answer;
    }

    /**
     * Ausschnitt für die Kachel, zu einem Ereignis oder ab einem freien Zeitpunkt.
     */
    private function TileClip(array $Request): array
    {
        if (isset($Request['event'])) {
            $Clip = $this->PrepareEventClip((string) $Request['event']);
        } else {
            $Start = (int) ($Request['start'] ?? 0);
            $Duration = min(max((int) ($Request['duration'] ?? 0), 1), Store::MaxClip);
            $Clip = $this->PrepareClip((string) ($Request['camera'] ?? ''), $Start, $Start + $Duration, $Start);
        }
        $Answer = ['token' => (string) ($Request['token'] ?? '')];
        if (array_key_exists(Flow::Error, $Clip)) {
            return $Answer + ['error' => $Clip[Flow::Error]];
        }
        return $Answer + ['clip' => [
            'url'      => $Clip['Url'],
            'start'    => $Clip['Start'],
            'end'      => $Clip['End'],
            'complete' => $Clip['Complete'],
            'expires'  => time() + self::UrlLifetime
        ]];
    }

    /**
     * Meldet neue, beendete oder ergänzte Ereignisse an die Kachel.
     *
     * @param array $Cameras Kameras der Ereignisse
     */
    private function NotifyTile(array $Cameras): void
    {
        $Count = $this->CountToday();
        foreach (array_unique($Cameras) as $Camera) {
            $this->SendTile(['type' => 'event', 'camera' => $Camera, 'count' => $Count]);
        }
    }

    private function PushTile(): void
    {
        $this->SendTile(['type' => 'state', 'data' => $this->TileData()]);
    }

    private function SendTile(array $Message): void
    {
        $this->UpdateVisualizationValue(json_encode($Message, self::TileJsonFlags));
    }
}
