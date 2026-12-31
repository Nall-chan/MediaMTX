[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-mediamtx-kameras-aufzeichnen-und-ereignisse-abspielen/145387)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v81-v90-q1-2026/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![Check Style](https://github.com/Nall-chan/MediaMTX/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)
[![Run Tests](https://github.com/Nall-chan/MediaMTX/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# MediaMTX IO <!-- omit in toc -->

Stellt die Verbindung zu einem Medienserver MediaMTX her.  

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)
  - [In Symcon anlegen und verbinden](#in-symcon-anlegen-und-verbinden)
  - [Status der Instanz](#status-der-instanz)
- [5. Statusvariablen](#5-statusvariablen)
- [6. Visualisierung](#6-visualisierung)
- [7. PHP-Befehlsreferenz](#7-php-befehlsreferenz)
- [8. Aktionen](#8-aktionen)
- [9. Anhang](#9-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
- [10. Lizenz](#10-lizenz)

## 1. Funktionsumfang

- Verbindung zur Steuerung (API) und zur Wiedergabe (Playback) von MediaMTX.  
- Regelmäßige Abfrage aller Kameras.  
- Lädt Ausschnitte für die [MediaMTX Ereignisse](../MediaMTX%20Events/README.md) und löscht sie wieder.  

## 2. Voraussetzungen

- Symcon ab Version 9.0  
- MediaMTX, eingerichtet wie unter [Vorbereitung von MediaMTX](../README.md#vorbereitung-von-mediamtx) beschrieben  

## 3. Software-Installation

Dieses Modul ist Bestandteil der [MediaMTX Library](../README.md#3-software-installation).  

## 4. Einrichten der Instanzen in Symcon

### In Symcon anlegen und verbinden

Die Instanz entsteht automatisch zusammen mit dem [MediaMTX Konfigurator](../MediaMTX%20Configurator/README.md). Unter „Instanz hinzufügen“ ist sie beim Hersteller `MediaMTX` zu finden.  

![Konfiguration](imgs/config.png)  

| Eigenschaft                | Name         | Typ     | Standardwert | Beschreibung                                                                                        |
| -------------------------- | ------------ | ------- | ------------ | --------------------------------------------------------------------------------------------------- |
| Öffnen                     | Open         | boolean | false        | Verbindung herstellen                                                                               |
| Hostname oder IP-Adresse   | Host         | string  |              | Adresse des Servers ohne `http://` und ohne Port, z. B. `192.168.1.20`; auch IPv6                    |
| TLS verwenden (https)      | UseTLS       | boolean | false        | Steuerung und Wiedergabe verschlüsselt abfragen. MediaMTX muss dafür mit einem Zertifikat eingerichtet sein. Gilt nicht für das Livebild |
| SSL-Zertifikat prüfen      | VerifySSL    | boolean | false        | Nur Verbindungen mit gültigem Zertifikat zulassen. Bei selbst erstellten Zertifikaten ausschalten    |
| Benutzername               | Username     | string  |              | Benutzer in MediaMTX mit den Rechten `api`, `playback` und `read`                                   |
| Passwort                   | Password     | string  |              | Passwort des Benutzers                                                                              |
| API-Port                   | ApiPort      | integer | 9997         | Port der Steuerung (`apiAddress`)                                                                   |
| Playback-Port              | PlaybackPort | integer | 9996         | Port der Wiedergabe (`playbackAddress`)                                                             |
| RTSP-Port                  | RtspPort     | integer | 8554         | Port für das Livebild (`rtspAddress`)                                                               |
| Abfrageintervall           | Interval     | integer | 10           | Abstand der Abfragen in Sekunden, 5 bis 3600                                                        |

Bei bestehender Verbindung zeigt das Formular die Version von MediaMTX und den Zeitpunkt des letzten Starts.  

Beispiel:  

```php
IPS_SetProperty(12345, 'Host', '192.168.1.20');
IPS_SetProperty(12345, 'Open', true);
IPS_ApplyChanges(12345);
```

### Status der Instanz

| Status | Bedeutung                                                                    |
| ------ | ---------------------------------------------------------------------------- |
| 102    | Verbunden                                                                    |
| 104    | Schnittstelle geschlossen                                                    |
| 106    | StandBy: Dieses System ist Slave einer Replikation und sendet nichts         |
| 201    | MediaMTX nicht erreichbar                                                    |
| 202    | Zugriff verweigert, Benutzername, Passwort und Berechtigungen prüfen         |
| 203    | Host fehlt                                                                   |

Nach einem Verbindungsfehler verbindet Symcon die Instanz von selbst neu.  

## 5. Statusvariablen

Dieses Modul erzeugt keine Statusvariablen.  

## 6. Visualisierung

Dieses Modul ist nicht für die Darstellung in einer Visualisierung vorgesehen.  

## 7. PHP-Befehlsreferenz

Dieses Modul stellt keine Befehle bereit.  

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
