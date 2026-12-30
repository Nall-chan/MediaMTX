<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
include_once __DIR__ . '/stubs/Validator.php';

/**
 * Prüft library.json, module.json, form.json und locale.json sowie Datenfluss und Übersetzungen.
 */
class LibraryTest extends TestCaseSymconValidation
{
    private const Modules = ['MediaMTX IO', 'MediaMTX Configurator', 'MediaMTX Camera', 'MediaMTX Events'];

    public function testValidateLibrary(): void
    {
        $this->validateLibrary(__DIR__ . '/..');
    }

    public function testValidateModules(): void
    {
        foreach (self::Modules as $Module) {
            $this->validateModule(__DIR__ . '/../' . $Module);
        }
    }

    public function testDataFlowMatches(): void
    {
        require_once __DIR__ . '/../libs/MediaMTXLib.php';
        $IO = $this->read('MediaMTX IO/module.json');
        $this->assertSame(\MediaMTX\GUID::IO, $IO['id']);
        $this->assertSame([\MediaMTX\GUID::SendToIO], $IO['implemented']);
        $this->assertSame([\MediaMTX\GUID::SendToChildren], $IO['childRequirements']);
        foreach (['MediaMTX Configurator' => \MediaMTX\GUID::Configurator, 'MediaMTX Camera' => \MediaMTX\GUID::Camera, 'MediaMTX Events' => \MediaMTX\GUID::Events] as $Module => $Id) {
            $Json = $this->read($Module . '/module.json');
            $this->assertSame($Id, $Json['id']);
            $this->assertSame($IO['implemented'], $Json['parentRequirements']);
            $this->assertSame($IO['childRequirements'], $Json['implemented']);
        }
    }

    public function testEveryTextIsTranslated(): void
    {
        foreach (self::Modules as $Module) {
            $Locale = $this->read($Module . '/locale.json')['translations']['de'];
            $Texts = [$Module];
            $Form = $this->read($Module . '/form.json');
            array_walk_recursive($Form, function (mixed $Value, int|string $Key) use (&$Texts): void
            {
                if (($Key === 'caption') && ($Value !== '')) {
                    $Texts[] = $Value;
                }
            });
            $Code = file_get_contents(__DIR__ . '/../' . $Module . '/module.php');
            preg_match_all('/Translate\(\'((?:[^\'\\\\]|\\\\.)+)\'\)/', $Code, $Match);
            $Texts = array_merge($Texts, $Match[1]);
            if ($Module === 'MediaMTX IO') {
                preg_match_all('/Exception\(\'([^\']+)\'/', file_get_contents(__DIR__ . '/../libs/MediaMTXApi.php'), $Match);
                $Texts = array_merge($Texts, $Match[1]);
            } else {
                $Texts = array_merge($Texts, ['Instance has no active parent.', 'Invalid answer from IO.']);
            }
            foreach ($Texts as $Text) {
                $this->assertArrayHasKey($Text, $Locale, $Module . ': ' . $Text);
            }
        }
    }

    /**
     * Jeder Text der Kachel steht in TileTexts und in der Übersetzung; color-scheme gilt nur für Eingabefelder.
     */
    public function testTileTexts(): void
    {
        $Code = file_get_contents(__DIR__ . '/../MediaMTX Events/module.php');
        preg_match('/const TileTexts = \[(.*?)\];/s', $Code, $Match);
        preg_match_all('/\'([^\']+)\'/', $Match[1], $Texts);
        $Locale = $this->read('MediaMTX Events/locale.json')['translations']['de'];
        foreach ($Texts[1] as $Text) {
            $this->assertArrayHasKey($Text, $Locale);
        }
        $Script = file_get_contents(__DIR__ . '/../MediaMTX Events/tile.js');
        preg_match_all('/\bT\(\'([^\']+)\'\)/', $Script, $Match);
        $Used = array_merge($Match[1], ['Reachable', 'Not reachable']);
        $this->assertSame([], array_values(array_diff($Used, $Texts[1])));
        $Style = file_get_contents(__DIR__ . '/../libs/tile/tile.css') . file_get_contents(__DIR__ . '/../MediaMTX Events/tile.css');
        $this->assertSame(1, substr_count($Style, 'color-scheme'));
    }

    /**
     * Die READMEs nennen alle Eigenschaften mit Standardwert, alle Befehle, Statusvariablen und GUIDs, die es im Code gibt.
     */
    public function testReadmesMatchCode(): void
    {
        $Main = file_get_contents(__DIR__ . '/../README.md');
        foreach (self::Modules as $Module) {
            $Json = $this->read($Module . '/module.json');
            $this->assertMatchesRegularExpression('/\| ' . $Module . ' +\|.*`' . preg_quote($Json['id'], '/') . '`/', $Main);

            $Code = file_get_contents(__DIR__ . '/../' . $Module . '/module.php');
            $Readme = file_get_contents(__DIR__ . '/../' . $Module . '/README.md');
            preg_match_all('/RegisterProperty(Boolean|Integer|String)\(Property::(\w+), (.+)\);/', $Code, $Properties, PREG_SET_ORDER);
            foreach ($Properties as [, $Type, $Name, $Default]) {
                $Default = trim($Default, '\'');
                if (str_starts_with($Default, '[')) {
                    $Default = '`' . $Default . '`';
                }
                $this->assertMatchesRegularExpression('/\| ' . $Name . ' +\| ' . strtolower($Type) . ' +\| ' . preg_quote($Default, '/') . ' *\|/', $Readme, $Module . ': ' . $Name);
            }

            // Öffentliche Methoden ohne die des SDK und des Formulars (UI…)
            preg_match_all('/public function ((?!UI)\w+)\(/', $Code, $Methods);
            $Functions = array_values(array_diff($Methods[1], ['Create', 'Destroy', 'ApplyChanges', 'MessageSink', 'RequestAction', 'GetConfigurationForm', 'GetCompatibleParents', 'GetVisualizationTile', 'ForwardData', 'ReceiveData']));
            preg_match_all('/^\w+ MTX_(\w+)\(integer \$InstanzID/m', $Readme, $Documented);
            $this->assertEqualsCanonicalizing($Functions, $Documented[1], $Module);
        }

        require_once __DIR__ . '/../libs/MediaMTXLib.php';
        $Readme = file_get_contents(__DIR__ . '/../MediaMTX Camera/README.md');
        $Locale = $this->read('MediaMTX Camera/locale.json')['translations']['de'];
        foreach (\MediaMTX\Camera\Variable::Definitions(fn (string $Text): string => $Text) as $Ident => [$Name]) {
            $this->assertMatchesRegularExpression('/\| ' . $Ident . ' +\| ' . preg_quote($Locale[$Name], '/') . ' +\|/', $Readme);
        }
    }

    public function testReadmeLinks(): void
    {
        foreach (['', ...array_map(fn (string $Module): string => $Module . '/', self::Modules)] as $Folder) {
            $Readme = file_get_contents(__DIR__ . '/../' . $Folder . 'README.md');
            preg_match_all('/\]\((?!http)([^)]+)\)/', $Readme, $Links);
            foreach ($Links[1] as $Link) {
                [$File, $Anchor] = array_pad(explode('#', rawurldecode($Link), 2), 2, '');
                // install.png gibt es erst nach der ersten Veröffentlichung im Module Store.
                if ($File === 'imgs/install.png') {
                    continue;
                }
                $Path = __DIR__ . '/../' . $Folder . ($File === '' ? 'README.md' : $File);
                $this->assertFileExists($Path, $Folder . ': ' . $Link);
                if ($Anchor !== '') {
                    preg_match_all('/^#+ (.+?)(?: *<!--.*)?\s*$/m', file_get_contents($Path), $Headings);
                    $Anchors = array_map(fn (string $Text): string => str_replace(' ', '-', preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower($Text))), $Headings[1]);
                    $this->assertContains($Anchor, $Anchors, $Folder . ': ' . $Link);
                }
            }
        }
    }

    private function read(string $File): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../' . $File), true);
    }
}
