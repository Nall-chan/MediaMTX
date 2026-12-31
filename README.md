[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-mediamtx-kameras-aufzeichnen-und-ereignisse-abspielen/145387)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v81-v90-q1-2026/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#6-lizenz)
[![Check Style](https://github.com/Nall-chan/MediaMTX/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)
[![Run Tests](https://github.com/Nall-chan/MediaMTX/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#3-spenden)[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#3-spenden)  

# MediaMTX <!-- omit in toc -->

Verbindet Symcon mit dem Medienserver [MediaMTX](https://mediamtx.org/): MediaMTX zeichnet die Kameras auf, Symcon zeigt zu jedem Ereignis den passenden Ausschnitt.  

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
  - [Zur Library](#zur-library)
  - [Vorbereitung von MediaMTX](#vorbereitung-von-mediamtx)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Enthaltene Module](#4-enthaltene-module)
- [5. Anhang](#5-anhang)
  - [1. GUID der Module](#1-guid-der-module)
  - [2. Changelog](#2-changelog)
  - [3. Spenden](#3-spenden)
- [6. Lizenz](#6-lizenz)
- [7. Rechtliche Hinweise](#7-rechtliche-hinweise)

## 1. Funktionsumfang

- Zustand der Kameras: erreichbar, Aufnahme, Datenrate und letzter Ausfall.  
- Aufnahme je Kamera schalten.  
- Livebild als Medienobjekt.  
- Ereignisse aus beliebigen Variablen in Symcon, z. B. Bewegungsmelder, Türkontakt oder Klingel. Woher die Variable kommt, spielt keine Rolle.  
- Zusatzwerte zu den Ereignissen, z. B. das erkannte Kennzeichen.  
- Eigene Kachel mit Zeitleiste, Ereignissen und Aufnahmelücken. Ausschnitte lassen sich ansehen und herunterladen.  

### Zur Library

Die Aufzeichnung übernimmt vollständig MediaMTX. Dort wird auch festgelegt, wie lange Aufnahmen erhalten bleiben. Symcon speichert nur die Liste der Ereignisse.  
Die Library erkennt selbst keine Bewegung. Das übernehmen die Kameras oder Sensoren, deren Variablen als Auslöser dienen.  

Ausschnitte laufen durch Symcon. Der Browser braucht daher keinen Zugriff auf MediaMTX und erhält keine Zugangsdaten. Symcon legt einen Ausschnitt dafür vorübergehend im Temp-Verzeichnis des Systems ab und löscht ihn rund 10 Minuten nach dem letzten Abruf. Ein Ausschnitt darf höchstens 300 MB groß sein, alle zusammen belegen höchstens 1 GB je IO-Instanz.  

### Vorbereitung von MediaMTX

In der Datei `mediamtx.yml` müssen die Steuerung (`api`) und die Wiedergabe (`playback`) eingeschaltet sein. Symcon bekommt am besten einen eigenen Benutzer:  

```yaml
api: true
apiAddress: :9997
playback: true
playbackAddress: :9996
rtsp: true
rtspAddress: :8554

authInternalUsers:
  - user: symcon
    pass: EigenesPasswort
    permissions:
      - action: api
      - action: playback
      - action: read

pathDefaults:
  record: true
  recordFormat: fmp4
  recordDeleteAfter: 7d

paths:
  einfahrt:
    source: rtsp://benutzer:passwort@192.168.1.50/stream1
```

`authInternalUsers` ersetzt die Vorgabe von MediaMTX. Weitere Benutzer, z. B. für Kameras, die ihr Bild selbst an MediaMTX senden, müssen dort ebenfalls stehen.  

> [!IMPORTANT]
> - Die Wiedergabe funktioniert nur mit dem Aufnahmeformat `fmp4`.
> - Die Uhren von Symcon und MediaMTX müssen übereinstimmen, sonst zeigen die Ausschnitte den falschen Zeitpunkt.
> - Schaltbar ist die Aufnahme nur bei Kameras mit eigenem Eintrag unter `paths`, nicht bei Kameras, die über `all_others` angenommen werden.

> [!WARNING]
> MediaMTX sollte nur im eigenen Netz erreichbar sein. Für den Zugriff von unterwegs reicht die Visualisierung von Symcon.

H.264 ist als Videoformat zu empfehlen. H.265 zeichnet MediaMTX ebenfalls auf, aber nicht jeder Browser kann es abspielen. Herunterladen lassen sich auch diese Ausschnitte.  

## 2. Voraussetzungen

- Symcon ab Version 9.0  
- MediaMTX, geprüft mit Version 1.23.0  

## 3. Software-Installation

Über den Module Store in Symcon das Modul `MediaMTX` hinzufügen.  

![Module Store](imgs/install.png)  

## 4. Enthaltene Module

> [!TIP]
> Die Einrichtung beginnt mit dem [MediaMTX Konfigurator](MediaMTX%20Configurator/README.md). Symcon legt dabei die [MediaMTX IO](MediaMTX%20IO/README.md) mit an.

### [MediaMTX IO](MediaMTX%20IO/README.md) <!-- omit in toc -->

Verbindung zu MediaMTX. Fragt den Zustand der Kameras ab und lädt die Ausschnitte.  

### [MediaMTX Konfigurator](MediaMTX%20Configurator/README.md) <!-- omit in toc -->

Listet die Kameras in MediaMTX auf und legt die Instanzen dafür an.  

### [MediaMTX Kamera](MediaMTX%20Camera/README.md) <!-- omit in toc -->

Zustand, Livebild und Aufnahme einer Kamera.  

### [MediaMTX Ereignisse](MediaMTX%20Events/README.md) <!-- omit in toc -->

Speichert Ereignisse und zeigt sie mit den Aufnahmen aller Kameras in einer eigenen Kachel.  

## 5. Anhang

### 1. GUID der Module

| Modul                 | Typ          | Präfix | GUID                                     |
| --------------------- | ------------ | ------ | ---------------------------------------- |
| MediaMTX IO           | I/O          | MTX    | `{1AC14264-FAB9-02DB-AA31-B8715C3673C0}` |
| MediaMTX Configurator | Konfigurator | MTX    | `{BD610D23-9673-3E28-939F-BB15490839DD}` |
| MediaMTX Camera       | Gerät        | MTX    | `{20C8B82F-50A9-7E56-3F3C-75AC53451692}` |
| MediaMTX Events       | Gerät        | MTX    | `{0DB93313-5FDB-C81A-AF48-5890AA4A742D}` |

### 2. Changelog

Version 0.11:  

- Auf dem Slave einer Replikation im StandBy sendet die IO nichts an MediaMTX (neuer Status 106), und es werden keine eigenen Ereignisse gespeichert  

Version 0.10:  

- Erste Version  

### 3. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 6. Lizenz

[Custom NC-SA](LICENSE)  

## 7. Rechtliche Hinweise

Diese Library ist ein privates, unabhängiges Projekt. Es besteht keine Verbindung zum Projekt MediaMTX (bluenviron) und seinen Autoren. Die Library wird von ihnen weder unterstützt noch geprüft oder freigegeben. MediaMTX ist nicht Bestandteil der Library und muss getrennt installiert werden.  

Die Kenntnisse über die Schnittstellen stammen aus der frei verfügbaren Dokumentation von MediaMTX.  

Der Name MediaMTX wird hier nur verwendet, um die kompatible Software zu bezeichnen.
