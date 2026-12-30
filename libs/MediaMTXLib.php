<?php

declare(strict_types=1);

namespace MediaMTX
{
    /**
     * GUIDs der Module und des Datenflusses.
     */
    class GUID
    {
        public const IO = '{1AC14264-FAB9-02DB-AA31-B8715C3673C0}';
        public const Configurator = '{BD610D23-9673-3E28-939F-BB15490839DD}';
        public const Camera = '{20C8B82F-50A9-7E56-3F3C-75AC53451692}';
        public const Events = '{0DB93313-5FDB-C81A-AF48-5890AA4A742D}';
        /** Anfragen der Kinder an die IO. */
        public const SendToIO = '{310C0C14-06E5-E76F-610C-C2ABE2D5C715}';
        /** Zyklischer Zustand von der IO an die Kinder. */
        public const SendToChildren = '{498BC5D2-485C-16F7-0E89-FB456864DA69}';
    }

    /**
     * Felder und Funktionen im Datenaustausch zwischen IO und Kindern.
     */
    class Flow
    {
        public const DataID = 'DataID';
        public const Function = 'Function';
        public const Camera = 'Camera';
        public const Value = 'Value';
        public const Start = 'Start';
        public const End = 'End';
        public const Duration = 'Duration';
        public const Result = 'Result';
        public const Error = 'Error';
        public const Type = 'Type';
        public const Time = 'Time';
        /** Startzeit von MediaMTX, ändert sich bei jedem Neustart. */
        public const Started = 'Started';
        /** Kennung der IO-Einstellungen, ändert sich bei jeder Übernahme. */
        public const Revision = 'Revision';
        public const Cameras = 'Cameras';

        public const TypeState = 'State';

        public const GetCameras = 'GetCameras';
        public const GetStreamUrl = 'GetStreamUrl';
        public const SetRecord = 'SetRecord';
        /** Aufnahmen einer Kamera zwischen Start und End. */
        public const GetRecordings = 'GetRecordings';
        /** Lädt einen Ausschnitt in den Temp-Ordner, siehe Clip\Cache. */
        public const LoadClip = 'LoadClip';
    }

    /**
     * Anfragen an die IO, für alle Kind-Instanzen.
     */
    trait RequestToIO
    {
        /**
         * Sendet eine Anfrage an die IO und meldet Fehler.
         *
         * @return mixed Ergebnis, null bei Fehler
         */
        protected function RequestToIO(string $Function, array $Parameters = []): mixed
        {
            $Data = $this->RequestToIOSilent($Function, $Parameters);
            if (array_key_exists(Flow::Error, $Data)) {
                echo $Data[Flow::Error] . PHP_EOL;
                return null;
            }
            return $Data[Flow::Result];
        }

        /**
         * Wie RequestToIO, gibt aber nichts aus (z. B. für GetConfigurationForm).
         *
         * @return array ['Result' => mixed] oder ['Error' => string]
         */
        protected function RequestToIOSilent(string $Function, array $Parameters = []): array
        {
            if (!$this->HasActiveParent()) {
                return [Flow::Error => $this->Translate('Instance has no active parent.')];
            }
            $Response = $this->SendDataToParent(json_encode([
                Flow::DataID   => GUID::SendToIO,
                Flow::Function => $Function
            ] + $Parameters));
            $Data = json_decode($Response, true);
            if (!is_array($Data) || (!array_key_exists(Flow::Error, $Data) && !array_key_exists(Flow::Result, $Data))) {
                return [Flow::Error => $this->Translate('Invalid answer from IO.')];
            }
            return $Data;
        }
    }
}

namespace MediaMTX\IO
{
    class Property
    {
        public const Open = 'Open';
        public const Host = 'Host';
        public const UseTLS = 'UseTLS';
        public const VerifySSL = 'VerifySSL';
        public const Username = 'Username';
        public const Password = 'Password';
        public const ApiPort = 'ApiPort';
        public const PlaybackPort = 'PlaybackPort';
        public const RtspPort = 'RtspPort';
        public const Interval = 'Interval';
    }

    class Timer
    {
        public const Poll = 'Poll';
        /** Löscht nicht mehr benutzte Ausschnitte. */
        public const Cleanup = 'Cleanup';
    }
}

namespace MediaMTX\Camera
{
    class Property
    {
        public const Camera = 'Camera';
    }

    class Attribute
    {
        /** Zuletzt in Symcon geschalteter Aufnahmezustand, siehe Wanted. */
        public const Wanted = 'WantedRecording';
        /** Startzeit von MediaMTX, für die der Aufnahmezustand gilt. */
        public const Started = 'Started';
        /** Letzter von MediaMTX gemeldeter Zustand der Kamera. */
        public const Online = 'Online';
    }

    class Wanted
    {
        public const Untouched = -1;
        public const Off = 0;
        public const On = 1;
    }

    /**
     * Statusvariablen der Kamera.
     */
    class Variable
    {
        public const Reachable = 'Reachable';
        public const Recording = 'Recording';
        public const DataRate = 'DataRate';
        public const LastOutage = 'LastOutage';
        /** Medienobjekt mit dem Livebild. */
        public const Stream = 'STREAM';

        /**
         * Alle Statusvariablen: Ident => [Name, Typ, Position, Darstellung].
         *
         * @param callable $Translate übersetzt die Texte der Darstellungen
         */
        public static function Definitions(callable $Translate): array
        {
            return [
                self::Reachable  => ['Reachable', VARIABLETYPE_BOOLEAN, 1, [
                    'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
                    'ICON'         => 'camera-cctv',
                    'OPTIONS'      => json_encode([
                        self::Option(false, $Translate('Not reachable'), 0xFF0000),
                        self::Option(true, $Translate('Reachable'), 0x00A000)
                    ])
                ]],
                self::Recording  => ['Recording', VARIABLETYPE_BOOLEAN, 2, [
                    'PRESENTATION'   => VARIABLE_PRESENTATION_SWITCH,
                    'USAGE_TYPE'     => 0,
                    'ICON_TRUE'      => 'circle-dot',
                    'USE_ICON_FALSE' => true,
                    'ICON_FALSE'     => 'circle-stop'
                ]],
                self::DataRate   => ['Data rate', VARIABLETYPE_FLOAT, 3, [
                    'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
                    'ICON'         => 'gauge',
                    'SUFFIX'       => ' Mbit/s',
                    'DIGITS'       => 2
                ]],
                self::LastOutage => ['Last outage', VARIABLETYPE_INTEGER, 4, [
                    'PRESENTATION' => VARIABLE_PRESENTATION_DATE_TIME
                ]]
            ];
        }

        private static function Option(bool $Value, string $Caption, int $Color): array
        {
            return [
                'Value'       => $Value,
                'Caption'     => $Caption,
                'IconActive'  => false,
                'IconValue'   => '',
                'ColorActive' => true,
                'ColorValue'  => $Color
            ];
        }
    }

    /**
     * Erkennt Ausfälle, die zwischen zwei Abfragen liegen.
     */
    class Outage
    {
        /**
         * @param array $Last    vorherige Messung (leer = keine oder nicht erreichbar)
         * @param array $Current aktuelle Messung mit OnlineTime
         *
         * @return bool true, wenn sich die Kamera seit der letzten Messung neu verbunden hat
         */
        public static function IsShort(array $Last, array $Current): bool
        {
            return ($Last !== []) && ($Current !== []) && ($Current['OnlineTime'] !== '') && ($Last['OnlineTime'] !== $Current['OnlineTime']);
        }
    }

    /**
     * Berechnet die Datenrate aus dem Bytezähler zweier Abfragen.
     */
    class DataRate
    {
        /**
         * @param array $Last    vorherige Messung (leer = keine)
         * @param array $Current Messung mit Time (float), Bytes und OnlineTime
         *
         * @return float|null Mbit/s, null wenn kein Vergleich möglich ist (erste Messung, Zähler neu begonnen)
         */
        public static function Calculate(array $Last, array $Current): ?float
        {
            if (($Last === []) || ($Last['OnlineTime'] !== $Current['OnlineTime']) || ($Current['Bytes'] < $Last['Bytes'])) {
                return null;
            }
            $Seconds = $Current['Time'] - $Last['Time'];
            if ($Seconds <= 0) {
                return null;
            }
            return round(($Current['Bytes'] - $Last['Bytes']) * 8 / $Seconds / 1000000, 2);
        }
    }
}
