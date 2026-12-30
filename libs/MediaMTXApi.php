<?php

declare(strict_types=1);

namespace MediaMTX\Api;

/**
 * MediaMTX hat die Anfrage abgelehnt.
 */
class ApiException extends \Exception
{
}

/**
 * Pfad oder Aufnahme nicht vorhanden (HTTP 404).
 */
class NotFoundException extends ApiException
{
}

/**
 * Anmeldung abgelehnt oder Berechtigung fehlt (HTTP 401/403).
 */
class AuthException extends ApiException
{
}

/**
 * MediaMTX ist nicht erreichbar.
 */
class ConnectionException extends \Exception
{
}

/**
 * Der Playback-Server antwortet nicht, in MediaMTX ist er standardmäßig ausgeschaltet.
 */
class PlaybackException extends ConnectionException
{
}

/**
 * Ausschnitt überschreitet die erlaubte Größe.
 */
class TooLargeException extends ApiException
{
}

/**
 * Zugriff auf die Steuerung (API) und die Wiedergabe (Playback) von MediaMTX. Ohne Abhängigkeit von Symcon.
 */
class Client
{
    /** Einträge je Seite der Kameraliste. */
    private const PageSize = 1000;

    /** Zeitlimit einer Anfrage in Sekunden. */
    private const Timeout = 10;

    /** Zeitlimit für das Laden eines Ausschnitts in Sekunden. */
    private const DownloadTimeout = 120;

    /** Zeitlimit für den Verbindungsaufbau in Sekunden. */
    private const ConnectTimeout = 5;

    private string $ApiUrl;
    private string $PlaybackUrl;
    private \Closure $Transport;
    private \Closure $Loader;

    /**
     * @param string        $Host      Name, IPv4 oder IPv6
     * @param \Closure|null $Debug     erhält (string Titel, string Text), Zugangsdaten sind maskiert
     * @param \Closure|null $Transport Ersatz für curl in Tests: (Methode, Url, ?Body) => [HTTP-Code, Body]
     * @param \Closure|null $Loader    Ersatz für das Laden in eine Datei: (Url, Datei, Höchstgröße) => HTTP-Code
     */
    public function __construct(
        string $Host,
        int $ApiPort,
        int $PlaybackPort,
        bool $UseTLS,
        private bool $VerifySSL,
        private string $Username,
        private string $Password,
        private ?\Closure $Debug = null,
        ?\Closure $Transport = null,
        ?\Closure $Loader = null
    ) {
        $Base = ($UseTLS ? 'https://' : 'http://') . self::NormalizeHost($Host) . ':';
        $this->ApiUrl = $Base . $ApiPort;
        $this->PlaybackUrl = $Base . $PlaybackPort;
        $this->Transport = $Transport ?? $this->Curl(...);
        $this->Loader = $Loader ?? $this->CurlFile(...);
    }

    /**
     * Entfernt Protokoll, Port und Pfad und setzt IPv6-Adressen in eckige Klammern.
     */
    public static function NormalizeHost(string $Host): string
    {
        $Host = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim($Host));
        $Host = explode('/', $Host, 2)[0];
        if (preg_match('/^(\[[^\]]+\])/', $Host, $Match) === 1) {
            return $Match[1];
        }
        if (substr_count($Host, ':') > 1) {
            return '[' . $Host . ']';
        }
        return explode(':', $Host, 2)[0];
    }

    /**
     * RTSP-Adresse einer Kamera für das Livebild, mit Zugangsdaten.
     */
    public static function StreamUrl(string $Host, int $Port, string $Username, string $Password, string $Camera): string
    {
        $Login = $Username === '' ? '' : rawurlencode($Username) . ':' . rawurlencode($Password) . '@';
        return 'rtsp://' . $Login . self::NormalizeHost($Host) . ':' . $Port . '/' . self::EncodePath($Camera);
    }

    /**
     * Version und Startzeit.
     *
     * @return array ['Version' => string, 'Started' => string]
     */
    public function Info(): array
    {
        $Info = $this->Json('GET', $this->ApiUrl . '/v3/info');
        return ['Version' => (string) ($Info['version'] ?? ''), 'Started' => (string) ($Info['started'] ?? '')];
    }

    /**
     * Alle Kameras mit ihrem Zustand.
     *
     * @return array Name => ['Online', 'Recording', 'Shared', 'OnlineTime', 'Bytes', 'Codec', 'Width', 'Height']
     */
    public function Cameras(): array
    {
        $Result = [];
        $Page = 0;
        do {
            $List = $this->Json('GET', $this->ApiUrl . '/v3/paths/list?itemsPerPage=' . self::PageSize . '&page=' . $Page);
            if (!is_array($List['items'] ?? null)) {
                throw new ApiException('Invalid answer from MediaMTX.');
            }
            foreach ($List['items'] as $Item) {
                $Result[(string) $Item['name']] = self::State($Item);
            }
            $Page++;
        } while ($Page < (int) ($List['pageCount'] ?? 0));
        return $Result;
    }

    /**
     * Schaltet die Aufnahme einer Kamera. Gilt in MediaMTX nur bis zu dessen Neustart.
     */
    public function SetRecord(string $Camera, bool $Record): void
    {
        $this->Json('PATCH', $this->ApiUrl . '/v3/config/paths/patch/' . self::EncodePath($Camera), ['record' => $Record]);
    }

    /**
     * Zusammenhängende Aufnahmen einer Kamera, siehe Timeline::FromList. Leer, wenn es keine gibt.
     *
     * @param float $From Unix-Zeit
     * @param float $To   Unix-Zeit
     */
    public function Recordings(string $Camera, float $From, float $To): array
    {
        $Query = http_build_query([
            'path'  => $Camera,
            'start' => \MediaMTX\Timeline::FormatTime($From),
            'end'   => \MediaMTX\Timeline::FormatTime($To)
        ], '', '&', PHP_QUERY_RFC3986);
        try {
            return \MediaMTX\Timeline::FromList($this->Json('GET', $this->PlaybackUrl . '/list?' . $Query));
        } catch (NotFoundException) {
            return [];
        } catch (ConnectionException $e) {
            throw new PlaybackException('Playback server not reachable. Check that playback is enabled in MediaMTX.', 0, $e->getPrevious());
        }
    }

    /**
     * Lädt einen Ausschnitt als MP4 in eine Datei. Beginn und Dauer müssen innerhalb einer Aufnahme liegen,
     * siehe Timeline::Clip.
     *
     * @param int $MaxSize Höchstgröße in Byte
     */
    public function Download(string $Camera, float $Start, float $Duration, string $File, int $MaxSize): void
    {
        $Url = $this->PlaybackUrl . '/get?' . http_build_query([
            'path'     => $Camera,
            'start'    => \MediaMTX\Timeline::FormatTime($Start),
            'duration' => sprintf('%.3F', $Duration),
            'format'   => 'mp4'
        ], '', '&', PHP_QUERY_RFC3986);
        $this->SendDebug('Download', $Url);
        try {
            $Code = ($this->Loader)($Url, $File, $MaxSize);
        } catch (ConnectionException $e) {
            throw new PlaybackException('Playback server not reachable. Check that playback is enabled in MediaMTX.', 0, $e->getPrevious());
        }
        $this->SendDebug('Download ' . $Code, (int) @filesize($File) . ' bytes');
        if ($Code !== 200) {
            $this->Reject($Code, (string) file_get_contents($File, false, null, 0, 2000));
        }
    }

    /**
     * Entfernt Zugangsdaten aus einem Text (Adressen mit Anmeldung, Passwortfelder in JSON).
     */
    public static function Mask(string $Text): string
    {
        $Text = (string) preg_replace('#(://)[^/@\s"]+@#', '$1***@', $Text);
        return (string) preg_replace('/("[^"]*(?:pass|passphrase|password|token|secret)[^"]*"\s*:\s*)"(?:[^"\\\\]|\\\\.)+"/i', '$1"***"', $Text);
    }

    /**
     * Zustand einer Kamera aus einem Eintrag der Kameraliste.
     */
    private static function State(array $Item): array
    {
        $Result = [
            'Online'     => (bool) ($Item['online'] ?? $Item['ready'] ?? false),
            'Recording'  => (bool) ($Item['recording'] ?? false),
            // Die Einstellungen gelten für mehrere Kameras (Muster oder all_others).
            'Shared'     => ($Item['confName'] ?? $Item['name']) !== $Item['name'],
            'OnlineTime' => (string) ($Item['onlineTime'] ?? $Item['readyTime'] ?? ''),
            'Bytes'      => (int) ($Item['inboundBytes'] ?? $Item['bytesReceived'] ?? 0),
            'Codec'      => '',
            'Width'      => 0,
            'Height'     => 0
        ];
        foreach ($Item['tracks2'] ?? [] as $Track) {
            if (isset($Track['codecProps']['width'])) {
                $Result['Codec'] = (string) $Track['codec'];
                $Result['Width'] = (int) $Track['codecProps']['width'];
                $Result['Height'] = (int) $Track['codecProps']['height'];
                break;
            }
        }
        return $Result;
    }

    /**
     * Kodiert einen Kameranamen für eine Adresse, Schrägstriche gehören zum Namen.
     */
    private static function EncodePath(string $Camera): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $Camera)));
    }

    /**
     * Sendet eine Anfrage und liefert die Antwort als Array.
     */
    private function Json(string $Method, string $Url, ?array $Body = null): array
    {
        $Body = is_null($Body) ? null : json_encode($Body);
        $this->SendDebug('Request', $Method . ' ' . $Url . (is_null($Body) ? '' : ' ' . $Body));
        [$Code, $Response] = ($this->Transport)($Method, $Url, $Body);
        $this->SendDebug('Response ' . $Code, $Response);
        $Data = json_decode($Response, true);
        if ($Code >= 400) {
            $this->Reject($Code, $Response);
        }
        if (!is_array($Data)) {
            throw new ApiException('Invalid answer from MediaMTX.', $Code);
        }
        return $Data;
    }

    /**
     * Meldet eine abgelehnte Anfrage.
     */
    private function Reject(int $Code, string $Response): never
    {
        $Data = json_decode($Response, true);
        $Detail = is_array($Data) ? trim((string) ($Data['error'] ?? '')) : '';
        $Previous = $Detail === '' ? null : new \Exception($Detail);
        throw match ($Code) {
            401, 403 => new AuthException('Access denied by MediaMTX.', $Code, $Previous),
            404      => new NotFoundException('Not found in MediaMTX.', $Code, $Previous),
            default  => new ApiException('Request rejected by MediaMTX.', $Code, $Previous)
        };
    }

    private function SendDebug(string $Title, string $Text): void
    {
        if (!is_null($this->Debug)) {
            ($this->Debug)($Title, self::Mask($Text));
        }
    }

    /**
     * Überträgt eine Anfrage mit curl.
     *
     * @return array [HTTP-Code, Body]
     */
    private function Curl(string $Method, string $Url, ?string $Body): array
    {
        $Curl = $this->Handle($Url, self::Timeout);
        curl_setopt($Curl, CURLOPT_CUSTOMREQUEST, $Method);
        curl_setopt($Curl, CURLOPT_RETURNTRANSFER, true);
        if (!is_null($Body)) {
            curl_setopt($Curl, CURLOPT_POSTFIELDS, $Body);
            curl_setopt($Curl, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $Response = curl_exec($Curl);
        if ($Response === false) {
            $Error = curl_error($Curl);
            $this->SendDebug('Connection error', $Error);
            throw new ConnectionException('MediaMTX not reachable.', 0, new \Exception($Error));
        }
        return [(int) curl_getinfo($Curl, CURLINFO_RESPONSE_CODE), (string) $Response];
    }

    /**
     * Lädt eine Antwort mit curl direkt in eine Datei, ohne sie im Speicher zu halten.
     *
     * @return int HTTP-Code
     */
    private function CurlFile(string $Url, string $File, int $MaxSize): int
    {
        $Stream = @fopen($File, 'wb');
        if ($Stream === false) {
            throw new \RuntimeException('Temporary file cannot be written.');
        }
        $Size = 0;
        $Failed = false;
        $Curl = $this->Handle($Url, self::DownloadTimeout);
        curl_setopt($Curl, CURLOPT_WRITEFUNCTION, function (\CurlHandle $Curl, string $Data) use ($Stream, $MaxSize, &$Size, &$Failed): int
        {
            $Size += strlen($Data);
            if ($Size > $MaxSize) {
                return 0;
            }
            $Written = (int) @fwrite($Stream, $Data);
            $Failed = $Written !== strlen($Data);
            return $Written;
        });
        $Result = curl_exec($Curl);
        fclose($Stream);
        if ($Size > $MaxSize) {
            throw new TooLargeException('The clip is too large.');
        }
        if ($Failed) {
            throw new \RuntimeException('Temporary file cannot be written.');
        }
        if ($Result === false) {
            $Error = curl_error($Curl);
            $this->SendDebug('Connection error', $Error);
            throw new ConnectionException('MediaMTX not reachable.', 0, new \Exception($Error));
        }
        return (int) curl_getinfo($Curl, CURLINFO_RESPONSE_CODE);
    }

    /**
     * Bereitet eine Übertragung mit Anmeldung und Zertifikatsprüfung vor.
     */
    private function Handle(string $Url, int $Timeout): \CurlHandle
    {
        $Curl = curl_init($Url);
        curl_setopt_array($Curl, [
            CURLOPT_TIMEOUT        => $Timeout,
            CURLOPT_CONNECTTIMEOUT => self::ConnectTimeout,
            CURLOPT_SSL_VERIFYPEER => $this->VerifySSL,
            CURLOPT_SSL_VERIFYHOST => $this->VerifySSL ? 2 : 0
        ]);
        if ($this->Username !== '') {
            curl_setopt($Curl, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($Curl, CURLOPT_USERNAME, $this->Username);
            curl_setopt($Curl, CURLOPT_PASSWORD, $this->Password);
        }
        return $Curl;
    }
}
