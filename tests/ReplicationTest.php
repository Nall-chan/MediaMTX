<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/MediaMTXLib.php';

use MediaMTX\Flow;
use PHPUnit\Framework\TestCase;

/**
 * Zustand der Replikation. Die Test-Stubs kennen diese Funktionen nicht.
 */
class ReplicationState
{
    public static bool $Active = false;
    public static int $Mode = 1;
    public static bool $Failover = false;
}

if (!function_exists('IPS_IsReplicationActive')) {
    function IPS_IsReplicationActive(): bool
    {
        return ReplicationState::$Active;
    }
    function IPS_GetReplicationMode(): int
    {
        return ReplicationState::$Mode;
    }
    function IPS_IsReplicationFailoverActive(): bool
    {
        return ReplicationState::$Failover;
    }
}

/**
 * Verhalten auf dem Slave einer Replikation: StandBy, Befördern zum Master und Zurückstufen.
 */
class ReplicationTest extends TestCase
{
    /** @var resource Server, der Verbindungsversuche annimmt, aber nie antwortet */
    private $Server;
    private int $IO = 0;

    public function setUp(): void
    {
        $this->setState(false);
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        $this->Server = stream_socket_server('tcp://127.0.0.1:0');
        $Port = (int) substr(strrchr(stream_socket_get_name($this->Server, false), ':'), 1);
        $this->IO = IPS_CreateInstance(\MediaMTX\GUID::IO);
        IPS_SetConfiguration($this->IO, json_encode(['Open' => true, 'Host' => '127.0.0.1', 'ApiPort' => $Port, 'PlaybackPort' => $Port]));
        parent::setUp();
    }

    public function tearDown(): void
    {
        $this->setState(false);
        fclose($this->Server);
        parent::tearDown();
    }

    public function testIO(): void
    {
        $this->setState(true);
        $this->assertSame('', $this->apply($this->IO));
        $this->assertSame(106, IPS_GetInstance($this->IO)['InstanceStatus']);
        $this->assertSame('The instance is in standby of a replication.', $this->request());
        $this->assertFalse($this->isContacted());

        // Bewusst geschlossen bleibt geschlossen.
        IPS_SetProperty($this->IO, 'Open', false);
        $this->apply($this->IO);
        $this->assertSame(IS_INACTIVE, IPS_GetInstance($this->IO)['InstanceStatus']);
    }

    public function testPromoteAndDemote(): void
    {
        // Niemand antwortet: Ein Verbindungsversuch endet sofort mit Status 201.
        fclose($this->Server);
        $this->setState(true);
        $this->apply($this->IO);
        $this->setState(true, true);
        $this->assertNotSame('', $this->apply($this->IO));
        $this->assertSame(IS_EBASE + 1, IPS_GetInstance($this->IO)['InstanceStatus']);
        $this->server();

        // Zurückgestuft im Fehlerstatus, also ohne ApplyChanges: Es wird trotzdem nichts gesendet.
        $this->setState(true);
        $this->assertSame('The instance is in standby of a replication.', $this->request());
        $this->apply($this->IO);
        $this->assertSame(106, IPS_GetInstance($this->IO)['InstanceStatus']);
        $this->assertFalse($this->isContacted());
    }

    public function testParallelModeConnects(): void
    {
        fclose($this->Server);
        $this->setState(true);
        ReplicationState::$Mode = 0;
        $this->apply($this->IO);
        $this->assertSame(IS_EBASE + 1, IPS_GetInstance($this->IO)['InstanceStatus']);
        $this->server();
    }

    public function testEvents(): void
    {
        $Variable = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        $Id = IPS_CreateInstance(\MediaMTX\GUID::Events);
        IPS_SetConfiguration($Id, json_encode(['Triggers' => json_encode([['VariableID' => $Variable, 'Name' => 'Motion', 'Camera' => 'cam1', 'Lead' => 5, 'Trail' => 5]])]));
        IPS_ApplyChanges($Id);
        $Instance = IPS\InstanceManager::getInstanceInterface($Id);
        $Now = time();
        $Day = date('Y-m-d', $Now);

        // StandBy: Die Aktualisierung kommt aus dem Abgleich mit dem Master.
        $this->setState(true);
        $Instance->MessageSink(1, $Variable, VM_UPDATE, [true, true, false, $Now]);
        $this->assertSame([], $Instance->GetEvents($Day));

        // Ein übertragenes, noch laufendes Ereignis bleibt im StandBy unverändert.
        $this->setState(false);
        SetValue($Variable, true);
        $Instance->MessageSink(2, $Variable, VM_UPDATE, [true, true, false, $Now]);
        SetValue($Variable, false);
        $this->setState(true);
        IPS_ApplyChanges($Id);
        $this->assertSame(0, $Instance->GetEvents($Day)[0]['End']);

        // Befördert: Der Statuswechsel der IO schließt es ab.
        $this->setState(true, true);
        $Instance->RequestAction('IOChangeState', IS_ACTIVE);
        $this->assertGreaterThanOrEqual($Now, $Instance->GetEvents($Day)[0]['End']);
    }

    private function setState(bool $Active, bool $Failover = false): void
    {
        ReplicationState::$Active = $Active;
        ReplicationState::$Mode = 1;
        ReplicationState::$Failover = $Failover;
    }

    private function server(): void
    {
        $this->Server = stream_socket_server('tcp://127.0.0.1:' . IPS_GetProperty($this->IO, 'ApiPort'));
    }

    private function isContacted(): bool
    {
        $Read = [$this->Server];
        $Write = $Except = null;
        return stream_select($Read, $Write, $Except, 0, 100000) > 0;
    }

    /** Übernimmt die Einstellungen und liefert die Meldung. */
    private function apply(int $Id): string
    {
        ob_start();
        try {
            IPS_ApplyChanges($Id);
        } finally {
            $Text = ob_get_clean();
        }
        return $Text;
    }

    /** Anfrage eines Kindes, liefert die Fehlermeldung. */
    private function request(): string
    {
        $Instance = IPS\InstanceManager::getInstanceInterface($this->IO);
        return json_decode($Instance->ForwardData(json_encode([Flow::Function => Flow::GetCameras])), true)[Flow::Error] ?? '';
    }
}
