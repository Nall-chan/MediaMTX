<?php

declare(strict_types=1);

eval('declare(strict_types=1);namespace MediaMTXCamera {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXCamera {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXCamera {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/ParentIOHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXCamera {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/VariableHelper.php') . '}');

require_once dirname(__DIR__) . '/libs/MediaMTXLib.php';
require_once dirname(__DIR__) . '/libs/MediaMTXTimeline.php';

use MediaMTX\Camera\Attribute;
use MediaMTX\Camera\DataRate;
use MediaMTX\Camera\Outage;
use MediaMTX\Camera\Property;
use MediaMTX\Camera\Variable;
use MediaMTX\Camera\Wanted;
use MediaMTX\Flow;
use MediaMTX\GUID;
use MediaMTX\Timeline;

/**
 * Kamera: Zustand, Aufnahme und Livebild eines Pfads in MediaMTX.
 *
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 * @method int FindIDForIdent(string $Ident)
 *
 * @property int    $ParentID        verbundene IO
 * @property array  $LastSample      letzte Messung der Datenrate, leer wenn keine
 * @property bool   $Shared          Einstellungen gelten in MediaMTX für mehrere Kameras
 * @property string $ServerStarted   zuletzt gemeldete Startzeit von MediaMTX
 * @property string $Revision        zuletzt gemeldete Kennung der IO-Einstellungen
 * @property string $StreamRevision  Kennung, für die das Livebild eingerichtet ist
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.10
 */
class MediaMTXCamera extends IPSModuleStrict
{
    use \MediaMTXCamera\BufferHelper;
    use \MediaMTXCamera\DebugHelper;
    use \MediaMTXCamera\VariableHelper;
    use \MediaMTXCamera\InstanceStatus {
        \MediaMTXCamera\InstanceStatus::MessageSink as IOMessageSink;
        \MediaMTXCamera\InstanceStatus::RegisterParent as IORegisterParent;
        \MediaMTXCamera\InstanceStatus::RequestAction as IORequestAction;
    }
    use \MediaMTX\RequestToIO;

    public const IS_CameraMissing = IS_EBASE + 1;

    /**
     * Einmal-Timer und Ident für den Abgleich mit der IO (Livebild und Aufnahme nach einem Neustart).
     */
    private const SyncTimer = 'Sync';

    /**
     * Interne Funktion des SDK.
     */
    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        $this->RegisterPropertyString(Property::Camera, '');
        $this->RegisterAttributeInteger(Attribute::Wanted, Wanted::Untouched);
        $this->RegisterAttributeString(Attribute::Started, '');
        $this->RegisterAttributeBoolean(Attribute::Online, false);
        $this->InitBuffers();
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ApplyChanges(): void
    {
        $this->InitBuffers();
        $this->SetReceiveDataFilter('.*"Type":"' . Flow::TypeState . '".*');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        //Never delete this line!
        parent::ApplyChanges();
        $Camera = $this->ReadPropertyString(Property::Camera);
        $this->SetSummary($Camera);
        foreach (Variable::Definitions($this->Translate(...)) as $Ident => [$Name, $Type, $Position, $Presentation]) {
            $this->MaintainVariable($Ident, $this->Translate($Name), $Type, $Presentation, $Position, true);
        }
        $this->EnableAction(Variable::Recording);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->IORegisterParent();
        if ($Camera === '') {
            $this->SetStatus(self::IS_CameraMissing);
            return;
        }
        if (!$this->HasActiveParent()) {
            $this->SetStatus(IS_INACTIVE);
            return;
        }
        $this->SetStatus(IS_ACTIVE);
        $this->UpdateStream();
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
            case Variable::Recording:
                $this->SetRecording((bool) $Value);
                return;
            case self::SyncTimer:
                $this->Sync();
                return;
        }
        echo $this->Translate('Invalid Ident') . PHP_EOL;
    }

    /**
     * Interne Funktion des SDK.
     * Übernimmt den zyklischen Zustand der IO. Fehlt die Kamera in der Liste, ist sie nicht erreichbar.
     */
    public function ReceiveData(string $JSONString): string
    {
        if ($this->GetStatus() !== IS_ACTIVE) {
            return '';
        }
        $Data = json_decode($JSONString, true);
        $State = $Data[Flow::Cameras][$this->ReadPropertyString(Property::Camera)] ?? null;
        $Online = $State['Online'] ?? false;
        if (!is_null($State)) {
            $this->Shared = $State['Shared'];
        }
        if ($this->ReadAttributeBoolean(Attribute::Online) !== $Online) {
            if (!$Online) {
                $this->SetValueInteger(Variable::LastOutage, (int) $Data[Flow::Time]);
            }
            $this->WriteAttributeBoolean(Attribute::Online, $Online);
        }
        $this->SetValueBoolean(Variable::Reachable, $Online);
        $this->SetValueBoolean(Variable::Recording, $State['Recording'] ?? false);
        $Sample = $Online ? ['Time' => $Data[Flow::Time], 'Bytes' => $State['Bytes'], 'OnlineTime' => $State['OnlineTime']] : [];
        // Neu verbunden zwischen zwei Abfragen. Nach einem Neustart von MediaMTX ist das kein Ausfall der Kamera.
        if (($this->ServerStarted === $Data[Flow::Started]) && Outage::IsShort($this->LastSample, $Sample)) {
            $this->SetValueInteger(Variable::LastOutage, (int) Timeline::ParseTime($State['OnlineTime']));
        }
        $this->UpdateDataRate($Sample);

        $this->ServerStarted = $Data[Flow::Started];
        $this->Revision = $Data[Flow::Revision];
        if (($this->Revision !== $this->StreamRevision) || ($this->ServerStarted !== $this->ReadAttributeString(Attribute::Started))) {
            // Entkoppelt, weil die IO gerade noch sendet.
            $this->RegisterOnceTimer(self::SyncTimer, 'IPS_RequestAction($_IPS["TARGET"], "' . self::SyncTimer . '", true);');
        }
        return '';
    }

    /**
     * Schaltet die Aufnahme der Kamera. Der Zustand wird nach einem Neustart von MediaMTX erneut gesetzt.
     *
     * @return bool true bei Erfolg
     */
    public function SetRecording(bool $Record): bool
    {
        if ($this->Shared) {
            echo $this->Translate('The recording setting of this camera applies to several cameras in MediaMTX and cannot be switched here. Create a separate path for the camera.') . PHP_EOL;
            return false;
        }
        if (is_null($this->RequestToIO(Flow::SetRecord, [Flow::Camera => $this->ReadPropertyString(Property::Camera), Flow::Value => $Record]))) {
            return false;
        }
        $this->WriteAttributeInteger(Attribute::Wanted, $Record ? Wanted::On : Wanted::Off);
        // Eine nicht erreichbare Kamera zeichnet trotz Einstellung nichts auf.
        $this->SetValueBoolean(Variable::Recording, $Record && $this->ReadAttributeBoolean(Attribute::Online));
        return true;
    }

    /**
     * Reagiert auf den Zustand der IO.
     */
    protected function IOChangeState(int $State): void
    {
        if ($State === IS_ACTIVE) {
            $this->ApplyChanges();
            return;
        }
        // Zwischenzustände (z. B. beim Neuladen des Moduls) ändern nichts.
        if (($State !== IS_INACTIVE) && ($State < IS_EBASE)) {
            return;
        }
        if ($this->GetStatus() === IS_ACTIVE) {
            $this->SetStatus(IS_INACTIVE);
        }
        $this->SetValueBoolean(Variable::Reachable, false);
        $this->SetValueBoolean(Variable::Recording, false);
        $this->UpdateDataRate([]);
    }

    /**
     * Setzt alle Puffer zurück.
     */
    private function InitBuffers(): void
    {
        $this->ParentID = 0;
        $this->LastSample = [];
        $this->Shared = false;
        $this->ServerStarted = '';
        $this->Revision = '';
        $this->StreamRevision = '';
    }

    /**
     * Gleicht nach geänderter IO das Livebild und nach einem Neustart von MediaMTX die Aufnahme ab.
     */
    private function Sync(): void
    {
        if ($this->Revision !== $this->StreamRevision) {
            $this->UpdateStream();
        }
        $Started = $this->ServerStarted;
        if (($Started === '') || ($Started === $this->ReadAttributeString(Attribute::Started))) {
            return;
        }
        $Wanted = $this->ReadAttributeInteger(Attribute::Wanted);
        if (($Wanted !== Wanted::Untouched) && !$this->Shared && !$this->SetRecording($Wanted === Wanted::On)) {
            // Nächster Versuch mit der nächsten Abfrage.
            return;
        }
        $this->WriteAttributeString(Attribute::Started, $Started);
    }

    /**
     * Berechnet die Datenrate.
     *
     * @param array $Sample aktuelle Messung, leer wenn die Kamera nicht erreichbar ist
     */
    private function UpdateDataRate(array $Sample): void
    {
        $Rate = $Sample === [] ? 0.0 : DataRate::Calculate($this->LastSample, $Sample);
        $this->LastSample = $Sample;
        if (!is_null($Rate)) {
            $this->SetValueFloat(Variable::DataRate, $Rate);
        }
    }

    /**
     * Legt das Medienobjekt für das Livebild an und trägt die Adresse des Streams ein.
     */
    private function UpdateStream(): void
    {
        $Url = $this->RequestToIO(Flow::GetStreamUrl, [Flow::Camera => $this->ReadPropertyString(Property::Camera)]);
        if (is_null($Url)) {
            return;
        }
        $MediaId = $this->FindIDForIdent(Variable::Stream);
        if ($MediaId === 0) {
            $MediaId = IPS_CreateMedia(MEDIATYPE_STREAM);
            IPS_SetParent($MediaId, $this->InstanceID);
            IPS_SetName($MediaId, $this->Translate('Live picture'));
            IPS_SetIdent($MediaId, Variable::Stream);
        }
        if (IPS_GetMedia($MediaId)['MediaFile'] !== $Url) {
            IPS_SetMediaFile($MediaId, $Url, false);
        }
        $this->StreamRevision = $this->Revision;
    }
}
