<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/MediaMTXLib.php';
require_once __DIR__ . '/../libs/MediaMTXApi.php';
require_once __DIR__ . '/../libs/MediaMTXTimeline.php';
require_once __DIR__ . '/PresentationSchema.php';

use MediaMTX\Api\ApiException;
use MediaMTX\Api\AuthException;
use MediaMTX\Api\Client;
use MediaMTX\Api\ConnectionException;
use MediaMTX\Api\NotFoundException;
use MediaMTX\Api\PlaybackException;
use MediaMTX\Camera\DataRate;
use MediaMTX\Camera\Outage;
use MediaMTX\Camera\Variable;
use MediaMTX\Timeline;
use PHPUnit\Framework\TestCase;

/**
 * Protokoll und Zeiträume, geprüft mit echten Antworten von MediaMTX 1.23.0 (tests/fixtures).
 */
class MediaMTXLibTest extends TestCase
{
    private array $Requests = [];
    private string $Debug = '';

    public function testInfoAndCameras(): void
    {
        $Client = $this->client([200, $this->fixture('info')], [200, $this->fixture('paths_online')]);
        $this->assertSame(['Version' => 'v1.23.0', 'Started' => '2026-12-28T20:35:09.0259956+01:00'], $Client->Info());
        $Cameras = $Client->Cameras();
        $this->assertSame(['cam1', 'cam2'], array_keys($Cameras));
        $this->assertSame([
            'Online'     => true,
            'Recording'  => true,
            'Shared'     => false,
            'OnlineTime' => '2026-12-28T20:39:51.3445042+01:00',
            'Bytes'      => 3395753,
            'Codec'      => 'H264',
            'Width'      => 1280,
            'Height'     => 720
        ], $Cameras['cam1']);
        $this->assertSame('H265', $Cameras['cam2']['Codec']);
        $this->assertSame('http://nas:9997/v3/info', $this->Requests[0][1]);
    }

    public function testCameraOffline(): void
    {
        $Cameras = $this->client([200, $this->fixture('paths_cam1_offline')])->Cameras();
        $this->assertFalse($Cameras['cam1']['Online']);
        $this->assertFalse($Cameras['cam1']['Recording']);
        $this->assertTrue($Cameras['cam2']['Online']);
    }

    public function testAllPagesAreReadAndSharedConfigurationIsDetected(): void
    {
        $Cameras = $this->client(
            [200, '{"itemCount":2,"pageCount":2,"items":[{"name":"a","confName":"all_others"}]}'],
            [200, '{"itemCount":2,"pageCount":2,"items":[{"name":"b","confName":"b"}]}']
        )->Cameras();
        $this->assertTrue($Cameras['a']['Shared']);
        $this->assertFalse($Cameras['b']['Shared']);
        $this->assertStringEndsWith('page=1', $this->Requests[1][1]);
    }

    public function testSetRecord(): void
    {
        $this->client([200, '{"status":"ok"}'])->SetRecord('garden/cam 1', false);
        $this->assertSame(['PATCH', 'http://nas:9997/v3/config/paths/patch/garden/cam%201', '{"record":false}'], $this->Requests[0]);
    }

    public function testRecordings(): void
    {
        $Ranges = $this->client([200, $this->fixture('list_gap')])->Recordings('cam1', 1798486561.25, 1798486861.0);
        $this->assertCount(2, $Ranges);
        parse_str((string) parse_url($this->Requests[0][1], PHP_URL_QUERY), $Query);
        $this->assertSame(['path' => 'cam1', 'start' => Timeline::FormatTime(1798486561.25), 'end' => Timeline::FormatTime(1798486861.0)], $Query);
        $this->assertSame([], $this->client([404, '{"status":"error","error":"no recording segments found"}'])->Recordings('cam1', 0, 1));
    }

    public function testErrors(): void
    {
        foreach ([
            [401, '{"status":"error","error":"authentication error"}', AuthException::class],
            [404, '{"status":"error","error":"path not found"}', NotFoundException::class],
            [500, 'broken', ApiException::class],
            [200, '<html>', ApiException::class]
        ] as [$Code, $Body, $Class]) {
            try {
                $this->client([$Code, $Body])->Info();
                $this->fail('Exception expected for ' . $Code);
            } catch (\Exception $e) {
                $this->assertSame($Class, $e::class);
            }
        }
        $this->assertSame('MediaMTX not reachable.', $this->connectionError());
    }

    public function testDebugContainsNoCredentials(): void
    {
        $this->client([200, '{"items":[],"source":"rtsp://admin:geheim@10.0.0.5/x","srtReadPassphrase":"geheim2","whepBearerToken":"geheim3"}'])->Cameras();
        $this->assertStringNotContainsString('geheim', $this->Debug);
        $this->assertStringContainsString('10.0.0.5/x', $this->Debug);
    }

    public function testHostAndStreamUrl(): void
    {
        foreach ([
            ['nas.local', 'nas.local'],
            ['http://nas:9997/v3', 'nas'],
            ['192.168.1.5', '192.168.1.5'],
            ['fd00::5', '[fd00::5]'],
            ['[fd00::5]:9997', '[fd00::5]']
        ] as [$Host, $Expected]) {
            $this->assertSame($Expected, Client::NormalizeHost($Host));
        }
        $this->assertSame('rtsp://sym%40con:p%3Aw@nas:8554/garden/cam1', Client::StreamUrl('nas', 8554, 'sym@con', 'p:w', 'garden/cam1'));
        $this->assertSame('rtsp://nas:8554/cam1', Client::StreamUrl('nas', 8554, '', '', 'cam1'));
    }

    public function testTimes(): void
    {
        $this->assertEqualsWithDelta(1798486509.0259956, Timeline::ParseTime('2026-12-28T20:35:09.0259956+01:00'), 0.00001);
        $this->assertSame(1798486509.0, Timeline::ParseTime('2026-12-28T19:35:09Z'));
        $this->assertSame('2026-12-28T19:35:09.250000Z', Timeline::FormatTime(1798486509.25));
        $this->expectException(\InvalidArgumentException::class);
        Timeline::ParseTime('gestern');
    }

    public function testGaps(): void
    {
        $Ranges = Timeline::FromList(json_decode($this->fixture('list_gap'), true));
        $Gaps = Timeline::Gaps($Ranges, $Ranges[0]['Start'] - 60, $Ranges[1]['End'] + 0.5);
        $this->assertCount(2, $Gaps);
        $this->assertSame(['Start' => $Ranges[0]['End'], 'End' => $Ranges[1]['Start']], $Gaps[1]);
        $this->assertSame([['Start' => 0.0, 'End' => 10.0]], Timeline::Gaps([], 0.0, 10.0));
        $this->assertSame([], Timeline::Gaps([['Start' => 0.0, 'End' => 20.0]], 5.0, 10.0));
    }

    public function testShortInterruptionIsNoGap(): void
    {
        $Ranges = Timeline::FromList([
            ['start' => '2026-12-28T10:00:10.5Z', 'duration' => 10],
            ['start' => '2026-12-28T10:00:00Z', 'duration' => 10]
        ]);
        $this->assertCount(1, $Ranges);
        $this->assertSame(20.5, $Ranges[0]['End'] - $Ranges[0]['Start']);
    }

    public function testClip(): void
    {
        $Ranges = [['Start' => 100.0, 'End' => 200.0], ['Start' => 230.0, 'End' => 300.0]];
        $this->assertSame(['Start' => 140.0, 'End' => 170.0, 'Complete' => true], Timeline::Clip($Ranges, 140.0, 170.0, 150.0));
        // Über den Datenaustausch werden ganze Zahlen zu int.
        $this->assertTrue(Timeline::Clip([['Start' => 140, 'End' => 170]], 140.0, 170.0, 150.0)['Complete']);
        // Vorlauf liegt in der Lücke: Beginn auf den Anfang der Aufnahme verschieben.
        $this->assertSame(['Start' => 230.0, 'End' => 260.0, 'Complete' => false], Timeline::Clip($Ranges, 220.0, 260.0, 235.0));
        // Der Teil mit dem Ereignis gilt, auch wenn der andere länger ist.
        $this->assertSame(['Start' => 230.0, 'End' => 235.0, 'Complete' => false], Timeline::Clip($Ranges, 150.0, 235.0, 231.0));
        // Ereignis in der Lücke: längerer Teil.
        $this->assertSame(['Start' => 180.0, 'End' => 200.0, 'Complete' => false], Timeline::Clip($Ranges, 180.0, 240.0, 215.0));
        $this->assertNull(Timeline::Clip($Ranges, 205.0, 225.0, 210.0));
    }

    public function testDataRate(): void
    {
        $First = ['Time' => 100.0, 'Bytes' => 1000000, 'OnlineTime' => 'a'];
        $this->assertNull(DataRate::Calculate([], $First));
        $this->assertSame(1.6, DataRate::Calculate($First, ['Time' => 110.0, 'Bytes' => 3000000, 'OnlineTime' => 'a']));
        $this->assertNull(DataRate::Calculate($First, ['Time' => 110.0, 'Bytes' => 3000000, 'OnlineTime' => 'b']));
        $this->assertNull(DataRate::Calculate($First, ['Time' => 110.0, 'Bytes' => 5, 'OnlineTime' => 'a']));
        $this->assertNull(DataRate::Calculate($First, ['Time' => 100.0, 'Bytes' => 2000000, 'OnlineTime' => 'a']));
    }

    public function testShortOutage(): void
    {
        $this->assertTrue(Outage::IsShort(['OnlineTime' => 'a'], ['OnlineTime' => 'b']));
        $this->assertFalse(Outage::IsShort(['OnlineTime' => 'a'], ['OnlineTime' => 'a']));
        $this->assertFalse(Outage::IsShort([], ['OnlineTime' => 'b']));
        $this->assertFalse(Outage::IsShort(['OnlineTime' => 'a'], []));
        $this->assertFalse(Outage::IsShort(['OnlineTime' => 'a'], ['OnlineTime' => '']));
    }

    public function testVariables(): void
    {
        $Locale = json_decode(file_get_contents(__DIR__ . '/../MediaMTX Camera/locale.json'), true)['translations']['de'];
        $Texts = [];
        $Definitions = Variable::Definitions(function (string $Text) use (&$Texts): string
        {
            $Texts[] = $Text;
            return $Text;
        });
        foreach ($Definitions as $Ident => [$Name, $Type, , $Presentation]) {
            $Texts[] = $Name;
            PresentationSchema::Check($this, $Ident, $Type, $Presentation);
        }
        foreach ($Texts as $Text) {
            $this->assertArrayHasKey($Text, $Locale);
        }
    }

    public function testPlaybackServerNotReachable(): void
    {
        $File = tempnam(sys_get_temp_dir(), 'mtx');
        $Client = new Client('127.0.0.1', 1, 1, false, false, '', '');
        try {
            foreach ([fn () => $Client->Recordings('cam1', 0, 1), fn () => $Client->Download('cam1', 0, 1, $File, 1000)] as $Call) {
                try {
                    $Call();
                    $this->fail('No exception');
                } catch (PlaybackException $e) {
                    $this->assertStringContainsString('Playback server', $e->getMessage());
                }
            }
        } finally {
            unlink($File);
        }
    }

    public function testDownload(): void
    {
        $File = tempnam(sys_get_temp_dir(), 'mtx');
        $Url = '';
        $Code = 200;
        $Client = new Client('nas', 9997, 9996, false, false, 'user', 'pass', null, null, function (string $Request, string $File) use (&$Url, &$Code): int
        {
            $Url = $Request;
            file_put_contents($File, $Code === 200 ? 'video' : '{"error":"no recording segments found"}');
            return $Code;
        });
        try {
            $Client->Download('garten/tor', 1767087347.974203, 12.5, $File, 1000);
            $this->assertSame('http://nas:9996/get?path=garten%2Ftor&start=2025-12-30T09%3A35%3A47.974203Z&duration=12.500&format=mp4', $Url);
            $Code = 404;
            $this->expectException(NotFoundException::class);
            $Client->Download('garten/tor', 1, 1, $File, 1000);
        } finally {
            unlink($File);
        }
    }

    private function connectionError(): string
    {
        try {
            // Port 1 ist lokal nicht belegt, hier läuft der echte Weg über curl.
            (new Client('127.0.0.1', 1, 1, false, false, '', ''))->Info();
        } catch (ConnectionException $e) {
            return $e->getMessage();
        }
        return '';
    }

    private function client(array ...$Responses): Client
    {
        $this->Requests = [];
        return new Client('nas', 9997, 9996, false, false, 'user', 'pass', function (string $Title, string $Text): void
        {
            $this->Debug .= $Title . ' ' . $Text . "\n";
        }, function (string $Method, string $Url, ?string $Body) use (&$Responses): array
        {
            $this->Requests[] = [$Method, $Url, $Body];
            return array_shift($Responses);
        });
    }

    private function fixture(string $Name): string
    {
        return file_get_contents(__DIR__ . '/fixtures/' . $Name . '.json');
    }
}
