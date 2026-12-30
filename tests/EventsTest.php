<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/MediaMTXLib.php';
require_once __DIR__ . '/../libs/MediaMTXClip.php';
require_once __DIR__ . '/../libs/MediaMTXEvents.php';

use MediaMTX\Clip\Cache;
use MediaMTX\Clip\Clip;
use MediaMTX\Clip\Range;
use MediaMTX\Events\Day;
use MediaMTX\Events\Store;
use MediaMTX\Events\Trigger;
use MediaMTX\Events\TriggerMode;
use MediaMTX\Events\ValueMode;
use PHPUnit\Framework\TestCase;

/**
 * Auslöser, Speicher der Ereignisse, Signatur, Temp-Dateien und Bereichsabfragen.
 */
class EventsTest extends TestCase
{
    private string $Base = '';

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        $this->Base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mtxtest' . bin2hex(random_bytes(4));
        mkdir($this->Base);
        parent::setUp();
    }

    public function tearDown(): void
    {
        (new Cache(1, $this->Base))->Clear();
        rmdir($this->Base);
        parent::tearDown();
    }

    public function testTrigger(): void
    {
        $this->assertTrue(Trigger::Begins(true, false, ''));
        $this->assertFalse(Trigger::Begins(true, true, ''));
        $this->assertFalse(Trigger::Begins(false, true, '~Motion'));
        $this->assertTrue(Trigger::Begins(false, true, '~Window.Reversed'));
        $this->assertFalse(Trigger::Begins(true, false, '~Alert.Reversed'));
        $this->assertTrue(Trigger::Begins(1, 0, '~Window.HM'));
        $this->assertFalse(Trigger::Begins(2, 1, '~Window.HM'));
        $this->assertTrue(Trigger::Begins(0.5, 0.0, ''));
        $this->assertTrue(Trigger::Begins('HH-AB 1', 'HH-AB 2', ''));
        $this->assertFalse(Trigger::Begins('', 'HH-AB 2', ''));
    }

    public function testStore(): void
    {
        $Rows = [$this->row(5, 'cam1'), $this->row(5, 'cam2')];
        $Events = Store::Begin([], $Rows, 1000);
        $this->assertCount(2, $Events);
        $this->assertNotSame($Events[0]['ID'], $Events[1]['ID']);
        $Events = Store::Begin($Events, [$this->row(6, 'cam1')], 1005);
        $Events = Store::Finish($Events, $Rows, 1010);
        $this->assertSame([1010, 1010, 0], array_column($Events, 'End'));
        $this->assertCount(1, Store::Prune($Events, 1001, 100));
        $this->assertSame([1005], array_column(Store::Prune($Events, 0, 1), 'Start'));
        $this->assertCount(2, Store::Between($Events, 1000, 1005));
        // Neuer Text, während das vorige Ereignis noch läuft.
        $Events = Store::Begin($Events, [$this->row(6, 'cam1')], 1020);
        $this->assertSame([1010, 1010, 1020, 0], array_column($Events, 'End'));
    }

    public function testCondition(): void
    {
        $this->assertTrue(Trigger::Condition(VARIABLETYPE_BOOLEAN, 'true'));
        $this->assertFalse(Trigger::Condition(VARIABLETYPE_BOOLEAN, ''));
        $this->assertSame(2, Trigger::Condition(VARIABLETYPE_INTEGER, '2'));
        $this->assertSame(2.0, Trigger::Condition(VARIABLETYPE_FLOAT, '2'));
        $this->assertSame('HH-AB 1', Trigger::Condition(VARIABLETYPE_STRING, '"HH-AB 1"'));
        $this->assertSame([1, 0.0], [Trigger::Condition(VARIABLETYPE_INTEGER, 'true'), Trigger::Condition(VARIABLETYPE_FLOAT, 'false')]);
        $this->assertNull(Trigger::Condition(VARIABLETYPE_INTEGER, ''));
        $this->assertNull(Trigger::Condition(VARIABLETYPE_FLOAT, '"x"'));
        $this->assertNull(Trigger::Condition(VARIABLETYPE_STRING, '[]'));
        $this->assertTrue(Trigger::Equals(0.1 + 0.2, 0.3));
        $this->assertFalse(Trigger::Equals(0.31, 0.3));
        $this->assertTrue(Trigger::Equals(2, 2));
        $this->assertFalse(Trigger::Equals('b', 'a'));
    }

    /**
     * Ein Zusatzwert gehört zum neuesten Ereignis des Auslösers und nur bis zum Ende des Nachlaufs.
     */
    public function testCapture(): void
    {
        $Meta = ['VariableID' => 9, 'Name' => 'Plate', 'Mode' => ValueMode::During];
        $Row = ['Values' => [Store::Value($Meta, '', null, 0)]] + $this->row(5, 'cam1');
        $Changed = [];
        $Events = Store::Begin([], [$Row], 1000);
        $Events = Store::Capture($Events, 9, 'A 1', 'A 1', 1003, $Changed);
        $this->assertSame(['cam1'], $Changed);
        $Events = Store::Finish($Events, [$Row], 1010);
        $Events = Store::Capture($Events, 9, 'A 2', 'A 2', 1030, $Changed);
        $this->assertSame('A 2', $Events[0]['Values'][0]['Text']);
        $this->assertSame($Events, Store::Capture($Events, 9, 'A 3', 'A 3', 1031, $Changed));
        $this->assertSame([], $Changed);
        $this->assertSame($Events, Store::Capture($Events, 8, 'x', 'x', 1005, $Changed));

        // Zweites Fahrzeug: Der alte Wert liegt noch im Vorlauf, gehört aber schon zum ersten Ereignis.
        $Row['Values'] = [Store::Value($Meta, 'A 2', 'A 2', 1030)];
        $Events = Store::Begin($Events, [$Row], 1032);
        $this->assertSame('', $Events[1]['Values'][0]['Text']);
        $Events = Store::Capture($Events, 9, 'B 1', 'B 1', 1034, $Changed);
        $this->assertSame(['A 2', 'B 1'], array_map(fn (array $Event): string => $Event['Values'][0]['Text'], $Events));
        $Export = Store::Export($Events);
        $this->assertArrayNotHasKey('Match', $Export[1]);
        $this->assertSame(['VariableID' => 9, 'Name' => 'Plate', 'Text' => 'B 1', 'Value' => 'B 1', 'Time' => 1034], $Export[1]['Values'][0]);
        // Ereignisse aus der Zeit vor den Zusatzwerten.
        $this->assertSame([], Store::Export([['ID' => 'a']])[0]['Values']);

        $this->assertSame(Store::MaxText, mb_strlen(Store::Value($Meta, str_repeat('ü', 500), 'x', 1)['Text']));
        $this->assertSame([$Events[1]], Store::Fit($Events, strlen(json_encode([$Events[1]]))));
    }

    public function testLostEnd(): void
    {
        $Events = Store::Begin([], [$this->row(5, 'cam1')], 1000);
        $this->assertSame(0, Store::FinishLost($Events, fn (): ?int => null)[0]['End']);
        $this->assertSame(1000, Store::FinishLost($Events, fn (): ?int => 0)[0]['End']);
        $this->assertSame(1030, Store::FinishLost($Events, fn (): ?int => 1030)[0]['End']);
    }

    public function testWindow(): void
    {
        $Event = Store::Begin([], [$this->row(5, 'cam1')], 1000)[0];
        $this->assertSame([990, 1020], Store::Window($Event));
        $Event['End'] = 1060;
        $this->assertSame([990, 1080], Store::Window($Event));
        $Event['End'] = 9000;
        $this->assertSame([990, 990 + Store::MaxClip], Store::Window($Event));
    }

    public function testDay(): void
    {
        $Zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        try {
            [$From, $To] = Day::Range('2026-12-30');
            $this->assertSame(86400, $To - $From);
            // Tag der Umstellung auf die Sommerzeit.
            [$From, $To] = Day::Range('2026-03-29');
            $this->assertSame(23 * 3600, $To - $From);
        } finally {
            date_default_timezone_set($Zone);
        }
        foreach (['', '30.12.2026', '2026-02-30', '2026-1-1'] as $Day) {
            $this->assertNull(Day::Range($Day));
        }
    }

    public function testSignature(): void
    {
        $Clip = new Clip('garten/tor & hof', 1767087347.974203, 30);
        parse_str($Clip->Query('key', 2000), $Query);
        $Read = Clip::FromQuery($Query, 'key', 1999);
        $this->assertEquals($Clip, $Read);
        $this->assertNull(Clip::FromQuery($Query, 'key', 2001));
        $this->assertNull(Clip::FromQuery($Query, 'other', 1999));
        $this->assertNull(Clip::FromQuery($Query, '', 1999));
        foreach (['Camera' => 'cam2', 'Start' => '1', 'Duration' => '99', 'Expires' => '9999'] as $Key => $Value) {
            $this->assertNull(Clip::FromQuery([$Key => $Value] + $Query, 'key', 1999), $Key);
        }
        $this->assertNull(Clip::FromQuery(['Camera' => ['x']] + $Query, 'key', 1999));
        $this->assertNull(Clip::FromQuery([], 'key', 1999));
    }

    public function testCache(): void
    {
        $Cache = new Cache(1, $this->Base);
        $Old = $Cache->File(new Clip('cam1', 1, 1));
        $New = $Cache->File(new Clip('cam1', 2, 1));
        $this->assertSame(0, $Cache->Cleanup(time()));
        $this->assertFalse($Cache->Touch($Old));
        mkdir($Cache->Folder);
        file_put_contents($Old, 'a');
        file_put_contents($New, 'b');
        touch($Old, time() - Cache::MaxAge - 5);
        $this->assertSame(1, $Cache->Cleanup(time()));
        $this->assertFileDoesNotExist($Old);
        $this->assertTrue($Cache->Touch($New));
        // Kein Platz: benutzte Dateien bleiben, die übrigen werden vorzeitig gelöscht.
        $this->assertSame(1, $Cache->Cleanup(time(), Cache::MaxTotal));
        touch($New, time() - 120);
        $this->assertSame(0, $Cache->Cleanup(time(), Cache::MaxTotal));
    }

    public function testRange(): void
    {
        $Size = 2000000;
        $this->assertSame([0, Range::Chunk], Range::Parse('', $Size));
        $this->assertSame([0, Range::Chunk], Range::Parse('bytes=0-', $Size));
        $this->assertSame([100, 100], Range::Parse('bytes=100-199', $Size));
        $this->assertSame([$Size - 10, 10], Range::Parse('bytes=' . ($Size - 10) . '-', $Size));
        $this->assertSame([$Size - 5, 5], Range::Parse('bytes=-5', $Size));
        $this->assertNull(Range::Parse('bytes=' . $Size . '-', $Size));
        $this->assertNull(Range::Parse('bytes=5-4', $Size));
        $this->assertNull(Range::Parse('', 0));
        $this->assertSame([0, 10], Range::Parse('', 10));
    }

    /**
     * Ganzer Ablauf in der Instanz: Auslöser, Speicher, Ausgabe je Tag und Wechsel der Auslöser.
     */
    public function testInstance(): void
    {
        $Variable = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        IPS_SetName($Variable, 'Motion');
        $Row = $this->row($Variable, 'cam1');
        $Row['Name'] = '';
        $Id = IPS_CreateInstance(\MediaMTX\GUID::Events);
        IPS_SetConfiguration($Id, json_encode(['Triggers' => json_encode([$Row, $this->row(1, 'cam1')])]));
        IPS_ApplyChanges($Id);
        $Instance = IPS\InstanceManager::getInstanceInterface($Id);
        $this->assertSame([$Variable], IPS_GetReferenceList($Id));

        $Now = time();
        SetValue($Variable, true);
        $Instance->MessageSink(1, $Variable, VM_UPDATE, [true, true, false, $Now]);
        $Instance->MessageSink(2, $Variable, VM_UPDATE, [true, false, true, $Now + 1]);
        $Events = $Instance->GetEvents(date('Y-m-d', $Now));
        $this->assertCount(1, $Events);
        $this->assertSame(['Motion', 'cam1', $Now, 0], [$Events[0]['Name'], $Events[0]['Camera'], $Events[0]['Start'], $Events[0]['End']]);
        // Übernehmen beendet ein laufendes Ereignis nicht.
        IPS_ApplyChanges($Id);
        $this->assertSame(0, $Instance->GetEvents(date('Y-m-d', $Now))[0]['End']);
        SetValue($Variable, false);
        $Instance->MessageSink(3, $Variable, VM_UPDATE, [false, true, true, $Now + 5]);
        $this->assertSame($Now + 5, $Instance->GetEvents(date('Y-m-d', $Now))[0]['End']);
        $this->assertSame([], $Instance->GetEvents(date('Y-m-d', $Now - 3 * 86400)));

        $Form = json_decode($Instance->GetConfigurationForm(), true);
        $this->assertSame(['', 'cam1'], array_column($Form['elements'][0]['columns'][2]['edit']['options'], 'value'));
        $this->assertSame(['Mode' => 0, 'Match' => 'true', 'Values' => []], $Form['elements'][0]['values'][0]);
        $this->assertArrayHasKey('rowColor', $Form['elements'][0]['values'][1]);

        IPS_SetConfiguration($Id, json_encode(['Triggers' => '[]']));
        IPS_ApplyChanges($Id);
        $this->assertSame([], IPS_GetReferenceList($Id));
    }

    /**
     * „Auslösen bei“ und Zusatzwerte in der Instanz, einschließlich Dialog der Zeile.
     */
    public function testModesAndValues(): void
    {
        $Trigger = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        $Plate = IPS_CreateVariable(VARIABLETYPE_STRING);
        $Temperature = IPS_CreateVariable(VARIABLETYPE_FLOAT);
        IPS_SetName($Plate, 'Plate');
        SetValue($Temperature, 21.5);
        $Values = [
            ['VariableID' => $Plate, 'Name' => '', 'Mode' => ValueMode::During],
            ['VariableID' => $Temperature, 'Name' => 'Outside', 'Mode' => ValueMode::Begin],
            ['VariableID' => 1, 'Name' => '', 'Mode' => ValueMode::During]
        ];
        $Rows = [];
        foreach ([TriggerMode::Change, TriggerMode::Update, TriggerMode::Value] as $Mode) {
            $Rows[] = ['Camera' => 'cam' . $Mode, 'Mode' => $Mode, 'Match' => '2', 'Values' => $Values] + $this->row($Trigger, '');
        }
        $Rows[] = ['Mode' => TriggerMode::Value, 'Match' => '', 'Values' => []] + $this->row($Trigger, 'cam9');
        $Id = IPS_CreateInstance(\MediaMTX\GUID::Events);
        IPS_SetConfiguration($Id, json_encode(['Triggers' => json_encode($Rows)]));
        IPS_ApplyChanges($Id);
        $Instance = IPS\InstanceManager::getInstanceInterface($Id);
        $this->assertEqualsCanonicalizing([$Trigger, $Plate, $Temperature], IPS_GetReferenceList($Id));

        $Now = time();
        $Day = date('Y-m-d', $Now);
        $Cameras = fn (): array => array_count_values(array_column($Instance->GetEvents($Day), 'Camera'));
        $Instance->MessageSink(1, $Trigger, VM_UPDATE, [1, false, 1, $Now]);
        $this->assertSame(['cam2' => 1], $Cameras());
        SetValue($Trigger, 2);
        $Instance->MessageSink(2, $Trigger, VM_UPDATE, [2, true, 1, $Now]);
        $this->assertEquals(['cam1' => 1, 'cam2' => 2, 'cam3' => 1], $Cameras());
        SetValue($Plate, 'HH-AB 1');
        $Instance->MessageSink(3, $Plate, VM_UPDATE, ['HH-AB 1', true, '', $Now + 2]);
        SetValue($Plate, '');
        $Instance->MessageSink(4, $Plate, VM_UPDATE, ['', true, 'HH-AB 1', $Now + 3]);
        $Events = array_column($Instance->GetEvents($Day), null, 'Camera');
        $this->assertSame([$Now, 0], [$Events['cam1']['End'], $Events['cam3']['End']]);
        foreach (['cam1', 'cam2', 'cam3'] as $Camera) {
            $this->assertSame(['Plate', 'HH-AB 1', $Now + 2], [$Events[$Camera]['Values'][0]['Name'], $Events[$Camera]['Values'][0]['Text'], $Events[$Camera]['Values'][0]['Time']]);
            $this->assertSame(['Outside', 21.5], [$Events[$Camera]['Values'][1]['Name'], $Events[$Camera]['Values'][1]['Value']]);
            $this->assertCount(2, $Events[$Camera]['Values']);
        }
        SetValue($Trigger, 3);
        $Instance->MessageSink(5, $Trigger, VM_UPDATE, [3, true, 2, $Now + 5]);
        $Events = $Instance->GetEvents($Day);
        $this->assertSame([$Now + 5], array_column(array_filter($Events, fn (array $Event): bool => $Event['Camera'] === 'cam3'), 'End'));

        $Form = json_decode($Instance->GetConfigurationForm(), true)['elements'][0];
        $this->assertSame([[], [], [], ['Match' => 'true', 'rowColor' => '#FFC0C0']], $Form['values']);
        // Jedes Feld des Dialogs braucht eine gespeicherte Spalte, sonst geht der Wert beim Übernehmen verloren.
        $Columns = array_column($Form['columns'], null, 'name');
        foreach (json_decode($Instance->UITriggerForm($Trigger, TriggerMode::Value), true) as $Element) {
            $this->assertTrue(isset($Columns[$Element['name']]['edit']) || ($Columns[$Element['name']]['save'] ?? false), $Element['name']);
            $this->assertArrayHasKey('add', $Columns[$Element['name']]);
            if ($Element['name'] === 'Match') {
                $this->assertNotNull(json_decode($Columns['Match']['add']));
                $this->assertSame([$Trigger, true], [$Element['variableID'], $Element['visible']]);
            }
        }
        $this->assertFalse(array_column(json_decode($Instance->UITriggerForm(1, 0), true), null, 'name')['Match']['visible']);
    }

    private function row(int $VariableID, string $Camera): array
    {
        return ['VariableID' => $VariableID, 'Name' => 'Test', 'Camera' => $Camera, 'Lead' => 10, 'Trail' => 20];
    }
}
