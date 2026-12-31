[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-mediamtx-kameras-aufzeichnen-und-ereignisse-abspielen/145387)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v81-v90-q1-2026/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![Check Style](https://github.com/Nall-chan/MediaMTX/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)
[![Run Tests](https://github.com/Nall-chan/MediaMTX/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# MediaMTX Ereignisse <!-- omit in toc -->

Speichert Ereignisse aus beliebigen Variablen und zeigt dazu den passenden Ausschnitt der Aufnahme.  

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)
  - [Auslöser](#auslöser)
  - [Wann ein Ereignis beginnt und endet](#wann-ein-ereignis-beginnt-und-endet)
  - [Zusatzwerte](#zusatzwerte)
- [5. Statusvariablen](#5-statusvariablen)
- [6. Visualisierung](#6-visualisierung)
  - [Kachel Visualisierung](#kachel-visualisierung)
  - [WebFront Visualisierung](#webfront-visualisierung)
- [7. PHP-Befehlsreferenz](#7-php-befehlsreferenz)
- [8. Aktionen](#8-aktionen)
- [9. Anhang](#9-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
- [10. Lizenz](#10-lizenz)

## 1. Funktionsumfang

- Beliebige Variablen in Symcon als Auslöser, jeweils mit Kamera, Vorlauf und Nachlauf.  
- Zusatzwerte zu jedem Ereignis, z. B. das erkannte Kennzeichen oder die Temperatur.  
- Eigene Kachel für alle Kameras mit Zeitleiste, Aufnahmelücken und Ereignissen.  
- Ausschnitte ansehen und herunterladen.  
- Befehle, um Ereignisse, Aufnahmen und Ausschnitte in Skripten zu nutzen.  

## 2. Voraussetzungen

- Symcon ab Version 9.0  
- Eine verbundene [MediaMTX IO](../MediaMTX%20IO/README.md)  
- In MediaMTX eingeschaltete Aufnahme und Wiedergabe, siehe [Vorbereitung von MediaMTX](../README.md#vorbereitung-von-mediamtx)  

## 3. Software-Installation

Dieses Modul ist Bestandteil der [MediaMTX Library](../README.md#3-software-installation).  

## 4. Einrichten der Instanzen in Symcon

Unter „Instanz hinzufügen“ ist das Modul `MediaMTX Ereignisse` beim Hersteller `MediaMTX` zu finden. Eine Instanz genügt für alle Kameras einer [MediaMTX IO](../MediaMTX%20IO/README.md).  

![Konfiguration](imgs/config.png)  

| Eigenschaft              | Name      | Typ     | Standardwert | Beschreibung                                                                    |
| ------------------------ | --------- | ------- | ------------ | ------------------------------------------------------------------------------- |
| Auslöser                 | Triggers  | string  | `[]`         | Liste der Auslöser als JSON, siehe unten                                        |
| Ereignisse aufbewahren   | Days      | integer | 7            | Alter in Tagen, nach dem Ereignisse gelöscht werden, 1 bis 365                  |
| Höchstzahl der Ereignisse | MaxEvents | integer | 2000         | Darüber hinaus werden die ältesten Ereignisse gelöscht, 100 bis 3000             |

`Ereignisse aufbewahren` sollte zur Aufbewahrung in MediaMTX (`recordDeleteAfter`) passen. Die Einstellung betrifft nur die Ereignisse, nicht die Aufnahmen.  

### Auslöser

![Auslöser](imgs/dialog.png)  

| Spalte      | Name       | Typ     | Standardwert | Beschreibung                                                             |
| ----------- | ---------- | ------- | ------------ | ------------------------------------------------------------------------ |
| Variable    | VariableID | integer | 1            | Variable, die das Ereignis auslöst (1 = keine Auswahl)                    |
| Bezeichnung | Name       | string  |              | Text in der Kachel. Bleibt das Feld leer, gilt der Name der Variable      |
| Kamera      | Camera     | string  |              | Kamera (Pfad in MediaMTX), deren Aufnahme gezeigt wird                   |
| Auslösen bei | Mode      | integer | 0            | 0 = Automatisch, 1 = Jeder Änderung, 2 = Jeder Aktualisierung, 3 = Bestimmtem Wert |
| Wert        | Match      | string  | true         | Nur bei `Bestimmtem Wert`: der Wert als JSON, z. B. `true`, `2` oder `"offen"` |
| Vorlauf     | Lead       | integer | 10           | Sekunden vor dem Ereignis, 0 bis 120                                     |
| Nachlauf    | Trail      | integer | 20           | Sekunden nach dem Ende des Ereignisses, 1 bis 170                        |
| Zusatzwerte | Values     | array   | `[]`         | Weitere Variablen, siehe [Zusatzwerte](#zusatzwerte)                     |

Eine Variable darf mehrfach vorkommen, z. B. um ein Ereignis mit zwei Kameras zu verbinden.  

Beispiel:  

```php
$Triggers = [
    [
        'VariableID' => 23456, 'Name' => 'Bewegung', 'Camera' => 'einfahrt', 'Mode' => 3, 'Match' => 'true', 'Lead' => 10, 'Trail' => 20,
        'Values' => [['VariableID' => 34567, 'Name' => 'Kennzeichen', 'Mode' => 0]]
    ]
];
IPS_SetProperty(12345, 'Triggers', json_encode($Triggers));
IPS_ApplyChanges(12345);
```

### Wann ein Ereignis beginnt und endet

Das legt `Auslösen bei` fest:  

| Auswahl              | Beginn                                                      | Ende                             |
| -------------------- | ----------------------------------------------------------- | -------------------------------- |
| Automatisch, Boolean | Wechsel auf `true`                                          | Wechsel auf `false`              |
| Automatisch, Zahlen  | Wechsel auf einen Wert über 0                               | Wechsel auf 0 oder darunter      |
| Automatisch, String  | Jeder neue, nicht leere Text                                | Leerer Text                      |
| Jeder Änderung       | Jeder geänderte Wert                                        | Sofort, das Ereignis hat keine Dauer |
| Jeder Aktualisierung | Jede Aktualisierung, auch mit gleichem Wert                 | Sofort, das Ereignis hat keine Dauer |
| Bestimmtem Wert      | Wechsel auf den eingestellten Wert                          | Wechsel auf einen anderen Wert   |

Bei `Automatisch` gilt für Variablen mit einem umgekehrten Profil (z. B. `~Window.Reversed`) `false` als ausgelöst. `Jeder Aktualisierung` passt zu Sensoren, die immer denselben Wert melden und nie zurückfallen.  

Der Ausschnitt beginnt um den Vorlauf vor dem Ereignis und endet um den Nachlauf nach dessen Ende. Er ist höchstens 300 Sekunden lang. Da eine Aufnahme nur an bestimmten Bildern beginnen kann, startet das Video je nach Kamera etwas früher.  

Ereignisse werden auch gespeichert, während MediaMTX nicht erreichbar ist.  
Auf dem Slave einer Replikation im StandBy speichert die Instanz keine eigenen Ereignisse, sie kommen vom Master.  

### Zusatzwerte

Zu jedem Auslöser lassen sich weitere Variablen angeben, deren Werte mit dem Ereignis gespeichert werden.  

| Spalte      | Name       | Typ     | Standardwert | Beschreibung                                                          |
| ----------- | ---------- | ------- | ------------ | --------------------------------------------------------------------- |
| Variable    | VariableID | integer | 1            | Variable mit dem Zusatzwert (1 = keine Auswahl)                       |
| Bezeichnung | Name       | string  |              | Text vor dem Wert. Bleibt das Feld leer, gilt der Name der Variable   |
| Erfassen    | Mode       | integer | 0            | 0 = Während des Ereignisses, 1 = Bei Beginn                           |

- `Während des Ereignisses` übernimmt einen neuen Wert. Das passt zu Werten, die erst etwas später eintreffen, z. B. ein erkanntes Kennzeichen. Es zählt nur, was zwischen Vorlauf und Nachlauf aktualisiert wird. Bei mehreren Werten gilt der letzte. Kommt keiner, bleibt der Zusatzwert leer.  
- `Bei Beginn` übernimmt den aktuellen Wert. Das passt zu Werten, die immer gültig sind, z. B. die Temperatur.  

Beginnt derselbe Auslöser ein neues Ereignis, gehören neue Werte nur noch zu diesem. Texte werden auf 200 Zeichen gekürzt.  

Alle Ereignisse zusammen belegen höchstens 1 MB. Bei vielen Ereignissen mit langen Zusatzwerten werden die ältesten deshalb schon vor der eingestellten Höchstzahl gelöscht.  

## 5. Statusvariablen

Dieses Modul erzeugt keine Statusvariablen.  

## 6. Visualisierung

### Kachel Visualisierung

![Kachel 1 × 1](imgs/tile_instance_1x1.png)  
![Kachel 3 × 2](imgs/tile_instance_3x2.png)  
![Kachel 7 × 4](imgs/tile_instance_7x4.png)  

Der Inhalt richtet sich nach der Größe der Kachel. Die kleinste zeigt die Zahl der Ereignisse von heute. Größere Kacheln zeigen dazu die Liste der Ereignisse, die Zeitleiste und das Video.  

- Oben werden Kamera und Tag gewählt.  
- Die Zeitleiste zeigt Aufnahmen, Lücken und Ereignisse des Tages.  
- Zusatzwerte stehen in der Liste unter dem Ereignis und beim Video.  
- Das Suchfeld über der Liste filtert die Ereignisse des gewählten Tages und der gewählten Kamera nach Bezeichnung, Zusatzwerten und Uhrzeit. Leerzeichen und Bindestriche spielen keine Rolle, `hhab123` findet auch `HH-AB 123`.  
- Ein Ereignis antippen spielt dessen Ausschnitt ab. Auch jede andere Stelle der Zeitleiste lässt sich antippen.  
- Das Mausrad vergrößert die Zeitleiste stufenlos um den Zeitpunkt unter der Maus, bis auf 15 Minuten. Umschalt und Mausrad verschieben sie. Auf dem Touchscreen vergrößert Auseinanderziehen mit zwei Fingern.  
- Liegt die Stelle in einer Lücke, nennt eine Meldung den Zeitraum ohne Aufnahme.  
- Unter dem Video geht es zum vorherigen und nächsten Ereignis (bei einer Suche nur zu den Treffern), weiter nach dem Ausschnitt und zum Herunterladen.  

> [!NOTE]
> Ausschnitte in H.265 kann nicht jeder Browser abspielen. Die Kachel weist darauf hin, herunterladen lassen sie sich trotzdem.

### WebFront Visualisierung

Die Kachel gibt es nur in der Kachel Visualisierung.  

## 7. PHP-Befehlsreferenz

Alle Zeitpunkte sind Unix-Zeiten, wie sie `time()` liefert. Als Kamera wird der Name des Pfades in MediaMTX erwartet, wie er im [MediaMTX Konfigurator](../MediaMTX%20Configurator/README.md) steht.  

```php
array MTX_GetEvents(integer $InstanzID, string $Day);
```

Liefert die Ereignisse eines Tages für alle Kameras. `$Day` ist das Datum im Format `JJJJ-MM-TT`. Bei einem ungültigen Datum erscheint eine Fehlermeldung.  

| Schlüssel  | Typ     | Beschreibung                                               |
| ---------- | ------- | ---------------------------------------------------------- |
| ID         | string  | Kennung des Ereignisses für `MTX_GetEventClip`             |
| VariableID | integer | Variable, die das Ereignis ausgelöst hat                   |
| Name       | string  | Bezeichnung                                                |
| Camera     | string  | Kamera                                                     |
| Start      | integer | Beginn                                                     |
| End        | integer | Ende, 0 solange das Ereignis andauert                      |
| Lead       | integer | Vorlauf in Sekunden                                        |
| Trail      | integer | Nachlauf in Sekunden                                       |
| Values     | array   | Liste der Zusatzwerte mit `VariableID`, `Name`, `Text` (wie in Symcon angezeigt), `Value` (Rohwert) und `Time`. Ohne Wert ist `Text` leer und `Time` 0 |

Beispiel:  

```php
foreach (MTX_GetEvents(12345, date('Y-m-d')) as $Event) {
    echo date('H:i:s', $Event['Start']) . ' ' . $Event['Name'] . PHP_EOL;
}
```

----------

```php
array MTX_GetRecordings(integer $InstanzID, string $Camera, string $Day);
```

Liefert die zusammenhängenden Aufnahmen einer Kamera an einem Tag als Liste mit `Start` und `End` (float). Zwischen zwei Einträgen liegt eine Lücke.  

Beispiel:  

```php
print_r(MTX_GetRecordings(12345, 'einfahrt', date('Y-m-d')));
```

----------

```php
array MTX_GetEventClip(integer $InstanzID, string $EventID);
```

Lädt den Ausschnitt zu einem Ereignis. `$EventID` ist die `ID` aus `MTX_GetEvents`.  

| Schlüssel | Typ     | Beschreibung                                                                     |
| --------- | ------- | -------------------------------------------------------------------------------- |
| Url       | string  | Adresse des Videos (MP4) ohne den Server, z. B. `/hook/MediaMTX/12345?…`          |
| Start     | integer | Beginn des Ausschnitts                                                           |
| End       | integer | Ende des Ausschnitts                                                             |
| Complete  | boolean | `false`, wenn ein Teil des gewünschten Zeitraums nicht aufgezeichnet wurde       |

Die Adresse gilt eine Stunde und lässt sich in dieser Zeit ohne Anmeldung öffnen. Bei einem Fehler, z. B. ohne Aufnahme in diesem Zeitraum, erscheint eine Fehlermeldung.  

> [!NOTE]
> Der WebHook liefert ein Video in Stücken von höchstens 512 KB, wie es Browser beim Abspielen anfordern. Programme, die eine Datei nur mit einer einzigen Anfrage laden, erhalten deshalb nur den Anfang.

----------

```php
array MTX_GetClip(integer $InstanzID, string $Camera, integer $Start, integer $Duration);
```

Lädt einen beliebigen Ausschnitt einer Kamera. `$Duration` ist die Dauer in Sekunden, 1 bis 300. Die Rückgabe entspricht `MTX_GetEventClip`.  

Beispiel, die letzten zwei Minuten bis vor einer Minute:  

```php
$Clip = MTX_GetClip(12345, 'einfahrt', time() - 180, 120);
```

## 8. Aktionen

Dieses Modul stellt keine Aktionen bereit.  

## 9. Anhang

### 1. Changelog

[Changelog der Library](../README.md#2-changelog)  

### 2. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 10. Lizenz

[Custom NC-SA](../LICENSE)
