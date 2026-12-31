<?php

declare(strict_types=1);

eval('declare(strict_types=1);namespace MediaMTXIO {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXIO {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace MediaMTXIO {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/ReplicationHelper.php') . '}');

require_once dirname(__DIR__) . '/libs/MediaMTXLib.php';
require_once dirname(__DIR__) . '/libs/MediaMTXApi.php';
require_once dirname(__DIR__) . '/libs/MediaMTXTimeline.php';
require_once dirname(__DIR__) . '/libs/MediaMTXClip.php';

use MediaMTX\Api\AuthException;
use MediaMTX\Api\Client;
use MediaMTX\Api\ConnectionException;
use MediaMTX\Clip\Cache;
use MediaMTX\Clip\Clip;
use MediaMTX\Flow;
use MediaMTX\GUID;
use MediaMTX\IO\Property;
use MediaMTX\IO\Timer;

/**
 * IO-Instanz: Verbindung zu MediaMTX, zyklische Abfrage aller Kameras und Anfragen der Kind-Instanzen.
 *
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 *
 * @property string $Revision Kennung der übernommenen Einstellungen, leer solange die Verbindung geschlossen ist
 * @property array  $Info     Version und Startzeit von MediaMTX, leer wenn nicht verbunden
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.11
 */
class MediaMTXIO extends IPSModuleStrict
{
    use \MediaMTXIO\BufferHelper;
    use \MediaMTXIO\DebugHelper;
    use \MediaMTXIO\ReplicationStandby;

    /** StandBy einer Replikation. */
    public const IS_Standby = 106;
    public const IS_NotReachable = IS_EBASE + 1;
    public const IS_Unauthorized = IS_EBASE + 2;
    public const IS_HostMissing = IS_EBASE + 3;

    /** Abstand zum Aufräumen der Ausschnitte in Millisekunden, solange welche vorhanden sind. */
    private const CleanupInterval = 60000;

    /** So lange wartet eine Anfrage, wenn derselbe Ausschnitt gerade geladen wird (Millisekunden). */
    private const ClipWait = 60000;

    /** Maximale Länge einer Antwort im Debug. */
    private const DebugLength = 4000;

    /**
     * Interne Funktion des SDK.
     */
    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        $this->RegisterPropertyBoolean(Property::Open, false);
        $this->RegisterPropertyString(Property::Host, '');
        $this->RegisterPropertyBoolean(Property::UseTLS, false);
        $this->RegisterPropertyBoolean(Property::VerifySSL, false);
        $this->RegisterPropertyString(Property::Username, '');
        $this->RegisterPropertyString(Property::Password, '');
        $this->RegisterPropertyInteger(Property::ApiPort, 9997);
        $this->RegisterPropertyInteger(Property::PlaybackPort, 9996);
        $this->RegisterPropertyInteger(Property::RtspPort, 8554);
        $this->RegisterPropertyInteger(Property::Interval, 10);
        $this->RegisterTimer(Timer::Poll, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . Timer::Poll . '", true);');
        $this->RegisterTimer(Timer::Cleanup, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . Timer::Cleanup . '", true);');
        $this->Revision = '';
        $this->Info = [];
    }

    /**
     * Interne Funktion des SDK.
     */
    public function Destroy(): void
    {
        if (!IPS_InstanceExists($this->InstanceID)) {
            (new Cache($this->InstanceID))->Clear();
        }
        //Never delete this line!
        parent::Destroy();
    }

    /**
     * Interne Funktion des SDK.
     */
    public function ApplyChanges(): void
    {
        //Never delete this line!
        parent::ApplyChanges();
        $this->SetTimerInterval(Timer::Poll, 0);
        $this->Revision = '';
        $this->Info = [];
        $Host = trim($this->ReadPropertyString(Property::Host));
        $this->SetSummary($Host === '' ? '' : Client::NormalizeHost($Host));
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->Cleanup();
        if (!$this->ReadPropertyBoolean(Property::Open)) {
            $this->SetStatus(IS_INACTIVE);
            return;
        }
        if ($this->IsReplicationStandby()) {
            // Nichts senden. Beim Befördern zum Master ruft Symcon ApplyChanges für Instanzen im Status 106 auf.
            $this->SetStatus(self::IS_Standby);
            return;
        }
        if ($Host === '') {
            $this->SetStatus(self::IS_HostMissing);
            return;
        }
        $this->Revision = uniqid();
        $this->Poll();
    }

    /**
     * Interne Funktion des SDK.
     */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    /**
     * Interne Funktion des SDK.
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === Timer::Poll) {
            $this->Poll();
            return;
        }
        if ($Ident === Timer::Cleanup) {
            $this->Cleanup();
            return;
        }
        echo $this->Translate('Invalid Ident') . PHP_EOL;
    }

    /**
     * Interne Funktion des SDK.
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $Info = $this->Info;
        if (($Info !== []) && ($this->GetStatus() === IS_ACTIVE)) {
            $Started = date('d.m.Y H:i:s', (int) \MediaMTX\Timeline::ParseTime($Info['Started']));
            $Form['actions'][0]['caption'] = sprintf($this->Translate('MediaMTX version: %s, running since %s'), $Info['Version'], $Started);
            $Form['actions'][0]['visible'] = true;
        }
        return json_encode($Form);
    }

    /**
     * Interne Funktion des SDK.
     * Nimmt die Anfragen der Kind-Instanzen entgegen.
     *
     * @return string JSON mit 'Result' oder 'Error' (übersetzte Fehlermeldung)
     */
    public function ForwardData(string $JSONString): string
    {
        $Data = json_decode($JSONString, true);
        // Beim Zurückstufen ruft Symcon ApplyChanges nicht für Instanzen mit Fehlerstatus auf, daher hier nicht den Status prüfen.
        if ($this->IsReplicationStandby()) {
            return json_encode([Flow::Error => $this->Translate('The instance is in standby of a replication.')]);
        }
        if ($this->Revision === '') {
            return json_encode([Flow::Error => $this->Translate('Connection is not open.')]);
        }
        $Camera = (string) ($Data[Flow::Camera] ?? '');
        try {
            switch ($Data[Flow::Function] ?? '') {
                case Flow::GetCameras:
                    return json_encode([Flow::Result => $this->Client()->Cameras()]);
                case Flow::GetStreamUrl:
                    return json_encode([Flow::Result => Client::StreamUrl(
                        $this->ReadPropertyString(Property::Host),
                        $this->ReadPropertyInteger(Property::RtspPort),
                        $this->ReadPropertyString(Property::Username),
                        $this->ReadPropertyString(Property::Password),
                        $Camera
                    )]);
                case Flow::SetRecord:
                    if ($Camera === '') {
                        break;
                    }
                    $this->Client()->SetRecord($Camera, (bool) $Data[Flow::Value]);
                    return json_encode([Flow::Result => true]);
                case Flow::GetRecordings:
                    return json_encode([Flow::Result => $this->Client()->Recordings($Camera, (float) $Data[Flow::Start], (float) $Data[Flow::End])]);
                case Flow::LoadClip:
                    $this->LoadClip(new Clip($Camera, (float) $Data[Flow::Start], (float) $Data[Flow::Duration]));
                    return json_encode([Flow::Result => true]);
            }
        } catch (\Exception $e) {
            return json_encode([Flow::Error => $this->ErrorMessage($e)]);
        }
        return json_encode([Flow::Error => $this->Translate('Invalid request.')]);
    }

    /**
     * Fragt MediaMTX ab und verteilt den Zustand aller Kameras an die Kind-Instanzen.
     * Bei Verbindungs- und Anmeldefehlern übernimmt Event Control das Neuverbinden.
     */
    private function Poll(): void
    {
        try {
            $Client = $this->Client();
            $Info = $Client->Info();
            $Cameras = $Client->Cameras();
        } catch (AuthException|ConnectionException $e) {
            $this->SetTimerInterval(Timer::Poll, 0);
            $this->SetStatus($e instanceof AuthException ? self::IS_Unauthorized : self::IS_NotReachable);
            echo $this->ErrorMessage($e) . PHP_EOL;
            return;
        } catch (\Exception $e) {
            // MediaMTX antwortet, die Abfrage läuft weiter.
            $this->SetTimerInterval(Timer::Poll, $this->ReadPropertyInteger(Property::Interval) * 1000);
            echo $this->ErrorMessage($e) . PHP_EOL;
            return;
        }
        $this->Info = $Info;
        if ($this->GetStatus() !== IS_ACTIVE) {
            $this->SetStatus(IS_ACTIVE);
        }
        $this->SetTimerInterval(Timer::Poll, $this->ReadPropertyInteger(Property::Interval) * 1000);
        $this->SendDataToChildren(json_encode([
            Flow::DataID   => GUID::SendToChildren,
            Flow::Type     => Flow::TypeState,
            Flow::Time     => microtime(true),
            Flow::Started  => $Info['Started'],
            Flow::Revision => $this->Revision,
            Flow::Cameras  => $Cameras
        ]));
    }

    /**
     * Lädt einen Ausschnitt in den Temp-Ordner, wenn er dort noch nicht liegt.
     */
    private function LoadClip(Clip $Clip): void
    {
        $Cache = new Cache($this->InstanceID);
        $File = $Cache->File($Clip);
        $Lock = 'MediaMTX_' . basename($File, '.mp4');
        if (!IPS_SemaphoreEnter($Lock, self::ClipWait)) {
            throw new \RuntimeException('The clip is still being loaded.');
        }
        try {
            if ($Cache->Touch($File)) {
                return;
            }
            if (!is_dir($Cache->Folder) && !@mkdir($Cache->Folder, 0700, true) && !is_dir($Cache->Folder)) {
                throw new \RuntimeException('Temporary file cannot be written.');
            }
            $Cache->Cleanup(time(), Cache::MaxFile);
            $this->SetTimerInterval(Timer::Cleanup, self::CleanupInterval);
            // Erst die fertige Datei erhält den endgültigen Namen.
            $Part = substr($File, 0, -3) . 'part';
            try {
                $this->Client()->Download($Clip->Camera, (float) $Clip->Start, (float) $Clip->Duration, $Part, Cache::MaxFile);
                if (!@rename($Part, $File)) {
                    throw new \RuntimeException('Temporary file cannot be written.');
                }
            } finally {
                @unlink($Part);
            }
        } finally {
            IPS_SemaphoreLeave($Lock);
        }
    }

    /**
     * Löscht nicht mehr benutzte Ausschnitte. Der Timer läuft nur, solange welche vorhanden sind.
     */
    private function Cleanup(): void
    {
        $Files = (new Cache($this->InstanceID))->Cleanup(time());
        $this->SetTimerInterval(Timer::Cleanup, $Files > 0 ? self::CleanupInterval : 0);
    }

    /**
     * Zugriff auf MediaMTX mit den eingestellten Daten.
     */
    private function Client(): Client
    {
        return new Client(
            $this->ReadPropertyString(Property::Host),
            $this->ReadPropertyInteger(Property::ApiPort),
            $this->ReadPropertyInteger(Property::PlaybackPort),
            $this->ReadPropertyBoolean(Property::UseTLS),
            $this->ReadPropertyBoolean(Property::VerifySSL),
            $this->ReadPropertyString(Property::Username),
            $this->ReadPropertyString(Property::Password),
            function (string $Title, string $Text): void
            {
                if (strlen($Text) > self::DebugLength) {
                    $Text = mb_strcut($Text, 0, self::DebugLength) . ' … (' . strlen($Text) . ' bytes)';
                }
                $this->SendDebug($Title, $Text, 0);
            }
        );
    }

    /**
     * Übersetzte Fehlermeldung mit Einzelheiten und HTTP-Code.
     */
    private function ErrorMessage(\Exception $e): string
    {
        $Message = $this->Translate($e->getMessage());
        if (!is_null($e->getPrevious())) {
            $Message = rtrim($Message, '.') . ': ' . Client::Mask($e->getPrevious()->getMessage());
        }
        if ($e->getCode() !== 0) {
            $Message .= ' (' . $e->getCode() . ')';
        }
        return $Message;
    }
}
