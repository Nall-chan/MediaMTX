<?php

declare(strict_types=1);

eval('declare(strict_types=1);namespace MediaMTXConfigurator {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXConfigurator {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');

require_once dirname(__DIR__) . '/libs/MediaMTXLib.php';
require_once dirname(__DIR__) . '/libs/MediaMTXApi.php';

use MediaMTX\Api\Client;
use MediaMTX\Camera\Property;
use MediaMTX\Flow;
use MediaMTX\GUID;

/**
 * Konfigurator: listet die Kameras von MediaMTX und legt Instanzen an.
 *
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 *
 * @property int $SummaryParent IO, deren Einstellungen für die Zusammenfassung beobachtet werden
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.10
 */
class MediaMTXConfigurator extends IPSModuleStrict
{
    use \MediaMTXConfigurator\BufferHelper;
    use \MediaMTXConfigurator\DebugHelper;
    use \MediaMTX\RequestToIO;

    /**
     * Einmal-Timer und Ident für das erneute Lesen des Hosts der IO.
     */
    private const SummaryTimer = 'UpdateSummary';

    /**
     * Interne Funktion des SDK.
     */
    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        $this->SummaryParent = 0;
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ApplyChanges(): void
    {
        //Never delete this line!
        parent::ApplyChanges();
        // Zyklischen Zustand der IO nicht empfangen.
        $this->SetReceiveDataFilter('.*"Type":"__none__".*');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->UpdateSummary();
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
        if (($Message !== IPS_KERNELSTARTED) && (IPS_GetKernelRunlevel() !== KR_READY)) {
            return;
        }
        switch ($Message) {
            case IPS_KERNELSTARTED:
            case FM_CONNECT:
            case FM_DISCONNECT:
            case IM_CHANGESETTINGS:
            case IM_CHANGESTATUS:
                $this->UpdateSummary();
                break;
        }
    }

    /**
     * Interne Funktion des SDK.
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === self::SummaryTimer) {
            $this->UpdateSummary();
            return;
        }
        echo $this->Translate('Invalid Ident') . PHP_EOL;
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ReceiveData(string $JSONString): string
    {
        return '';
    }

    /**
     * Interne Funktion des SDK.
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        if ($this->GetStatus() === IS_CREATING) {
            return json_encode($Form);
        }
        $ParentId = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($ParentId === 0) {
            $this->ShowError($Form, $this->Translate('The configurator is not connected to a MediaMTX IO.'));
            return json_encode($Form);
        }
        if (!$this->HasActiveParent()) {
            $this->ShowError($Form, $this->Translate("The MediaMTX IO is not active.\r\nPlease enter the address and credentials there and open the connection."), $ParentId);
            return json_encode($Form);
        }
        $Response = $this->RequestToIOSilent(Flow::GetCameras);
        if (array_key_exists(Flow::Error, $Response)) {
            $this->ShowError($Form, $Response[Flow::Error]);
            return json_encode($Form);
        }
        $Form['actions'][0]['values'] = $this->Rows($Response[Flow::Result], $this->ExistingInstances($ParentId));
        return json_encode($Form);
    }

    /**
     * Zeilen des Konfigurators.
     *
     * @param array $Cameras  Name => Zustand
     * @param array $Existing InstanzID => Kameraname
     */
    private function Rows(array $Cameras, array $Existing): array
    {
        $Rows = [];
        foreach ($Cameras as $Camera => $State) {
            $Camera = (string) $Camera;
            $Row = [
                'name'       => $Camera,
                'camera'     => $Camera,
                'state'      => $this->Translate($State['Online'] ? ($State['Recording'] ? 'Reachable, recording' : 'Reachable') : 'Not reachable'),
                'video'      => $State['Width'] > 0 ? $State['Codec'] . ' ' . $State['Width'] . ' × ' . $State['Height'] : '',
                'instanceID' => 0,
                'create'     => [
                    'moduleID'      => GUID::Camera,
                    'configuration' => [Property::Camera => $Camera],
                    'name'          => $Camera
                ]
            ];
            $InstanceIds = array_keys($Existing, $Camera, true);
            foreach ($InstanceIds as $InstanceId) {
                unset($Existing[$InstanceId]);
                $Rows[] = ['name' => IPS_GetName($InstanceId), 'instanceID' => $InstanceId] + $Row;
            }
            if ($InstanceIds === []) {
                $Rows[] = $Row;
            }
        }
        foreach ($Existing as $InstanceId => $Camera) {
            $Rows[] = [
                'name'       => IPS_GetName($InstanceId),
                'camera'     => $Camera,
                'state'      => $this->Translate('Not found in MediaMTX'),
                'video'      => '',
                'instanceID' => $InstanceId
            ];
        }
        return $Rows;
    }

    /**
     * Kamera-Instanzen an derselben IO.
     *
     * @return array InstanzID => Kameraname
     */
    private function ExistingInstances(int $ParentId): array
    {
        $Result = [];
        foreach (IPS_GetInstanceListByModuleID(GUID::Camera) as $InstanceId) {
            if (IPS_GetInstance($InstanceId)['ConnectionID'] === $ParentId) {
                $Result[$InstanceId] = (string) IPS_GetProperty($InstanceId, Property::Camera);
            }
        }
        return $Result;
    }

    /**
     * Zeigt den Host der verbundenen IO in der Zusammenfassung und beobachtet deren Einstellungen und Status.
     */
    private function UpdateSummary(): void
    {
        $ParentId = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($this->SummaryParent !== $ParentId) {
            if ($this->SummaryParent > 0) {
                $this->UnregisterMessage($this->SummaryParent, IM_CHANGESETTINGS);
                $this->UnregisterMessage($this->SummaryParent, IM_CHANGESTATUS);
            }
            if ($ParentId > 0) {
                $this->RegisterMessage($ParentId, IM_CHANGESETTINGS);
                $this->RegisterMessage($ParentId, IM_CHANGESTATUS);
            }
            $this->SummaryParent = $ParentId;
        }
        if ($ParentId === 0) {
            $this->SetSummary('');
            return;
        }
        if (IPS_GetInstance($ParentId)['InstanceStatus'] === IS_CREATING) {
            return;
        }
        // Beim Neuladen des Moduls sind die IO und diese Instanz kurzzeitig nicht erreichbar, daher mehrere Versuche.
        $Host = @IPS_GetProperty($ParentId, \MediaMTX\IO\Property::Host);
        if (!is_string($Host)) {
            $this->RegisterOnceTimer(self::SummaryTimer, 'for ($i = 0; $i < 10; $i++) {IPS_Sleep(1000);if (@IPS_RequestAction($_IPS["TARGET"], "' . self::SummaryTimer . '", true)) {break;}}');
            return;
        }
        $this->SetSummary($Host === '' ? '' : Client::NormalizeHost($Host));
    }

    /**
     * Ergänzt einen Hinweis im Formular.
     *
     * @param int $OpenObjectId Instanz, die ein zusätzlicher Knopf öffnet (0 = kein Knopf)
     */
    private function ShowError(array &$Form, string $Message, int $OpenObjectId = 0): void
    {
        $Items = [['type' => 'Label', 'caption' => $Message]];
        if ($OpenObjectId > 0) {
            $Items[] = ['type' => 'OpenObjectButton', 'caption' => $this->Translate('Open MediaMTX IO'), 'objectID' => $OpenObjectId];
        }
        $Form['actions'][] = ['type' => 'PopupAlert', 'popup' => ['items' => $Items]];
    }
}
