[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-mediamtx-kameras-aufzeichnen-und-ereignisse-abspielen/145387)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v81-v90-q1-2026/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![Check Style](https://github.com/Nall-chan/MediaMTX/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)
[![Run Tests](https://github.com/Nall-chan/MediaMTX/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# MediaMTX Kamera <!-- omit in toc -->

Zustand, Livebild und Aufnahme einer Kamera in MediaMTX.  

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)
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

- Zeigt, ob die Kamera erreichbar ist und ob sie aufgezeichnet wird.  
- Schaltet die Aufnahme.  
- Zeigt Datenrate und letzten Ausfall.  
- Livebild als Medienobjekt.  

## 2. Voraussetzungen

- Symcon ab Version 9.0  
- Eine verbundene [MediaMTX IO](../MediaMTX%20IO/README.md)  

## 3. Software-Installation

Dieses Modul ist Bestandteil der [MediaMTX Library](../README.md#3-software-installation).  

## 4. Einrichten der Instanzen in Symcon

Die Instanzen werden am einfachsten über den [MediaMTX Konfigurator](../MediaMTX%20Configurator/README.md) angelegt. Unter „Instanz hinzufügen“ ist die `MediaMTX Kamera` beim Hersteller `MediaMTX` zu finden.  

![Konfiguration](imgs/config.png)  

| Eigenschaft               | Name   | Typ    | Standardwert | Beschreibung                                                                                   |
| ------------------------- | ------ | ------ | ------------ | ---------------------------------------------------------------------------------------------- |
| Kamera (Pfad in MediaMTX) | Camera | string |              | Name der Kamera, wie er in `mediamtx.yml` unter `paths` steht, z. B. `einfahrt` oder `haus/tuer` |

Beispiel:  

```php
IPS_SetProperty(12345, 'Camera', 'einfahrt');
IPS_ApplyChanges(12345);
```

## 5. Statusvariablen

Die Statusvariablen und das Medienobjekt werden automatisch angelegt. Das Löschen einzelner kann zu Fehlfunktionen führen.  

| Ident      | Name            | Typ          | Beschreibung                                                                                          |
| ---------- | --------------- | ------------ | ----------------------------------------------------------------------------------------------------- |
| Reachable  | Erreichbar      | boolean      | MediaMTX empfängt das Bild der Kamera                                                                 |
| Recording  | Aufnahme        | boolean      | Es wird gerade aufgezeichnet. Schaltbar                                                               |
| DataRate   | Datenrate       | float        | Empfangene Datenmenge in Mbit/s, gemittelt über ein Abfrageintervall                                   |
| LastOutage | Letzter Ausfall | integer      | Zeitpunkt, zu dem Symcon den letzten Ausfall der Kamera bemerkt hat                                   |
| STREAM     | Livebild        | Medienobjekt | Stream mit der RTSP-Adresse der Kamera in MediaMTX                                                    |

`Aufnahme` zeigt, ob wirklich aufgezeichnet wird. Ist die Kamera nicht erreichbar, steht die Variable deshalb auch bei eingeschalteter Aufnahme auf `Aus`.  

Einen Ausfall bemerkt Symcon mit der nächsten Abfrage. Hat sich die Kamera zwischen zwei Abfragen neu verbunden, gilt der Zeitpunkt der neuen Verbindung als letzter Ausfall.  

MediaMTX vergisst eine über Symcon geschaltete Aufnahme beim Neustart. Symcon stellt sie danach wieder her. Kameras, deren Aufnahme nie über Symcon geschaltet wurde, folgen weiter der Einstellung in MediaMTX.  

> [!NOTE]
> Die Adresse im Medienobjekt enthält die Zugangsdaten für MediaMTX. Der dort verwendete Benutzer sollte deshalb nur die beschriebenen Rechte haben.

## 6. Visualisierung

### Kachel Visualisierung

![Kachel](imgs/tile_list.png)  

### WebFront Visualisierung

Die Statusvariablen und das Livebild lassen sich auch im WebFront anzeigen. Die Symbole erscheinen dort nicht.  

## 7. PHP-Befehlsreferenz

```php
bool MTX_SetRecording(integer $InstanzID, bool $Record);
```

Schaltet die Aufnahme der Kamera ein (`true`) oder aus (`false`). Der Befehl liefert `true`, wenn MediaMTX die Einstellung übernommen hat, sonst `false` mit einer Fehlermeldung. Bei Kameras, die in MediaMTX nur über `all_others` angenommen werden, ist das Schalten nicht möglich.  

Beispiel:  

```php
MTX_SetRecording(12345, true);
```

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**  

## 9. Anhang

### 1. Changelog

[Changelog der Library](../README.md#2-changelog)  

### 2. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 10. Lizenz

[Custom NC-SA](../LICENSE)
