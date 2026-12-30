[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-mediamtx-kameras-aufzeichnen-und-ereignisse-abspielen/145387)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FMediaMTX%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/v81-v90-q1-2026/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![Check Style](https://github.com/Nall-chan/MediaMTX/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)
[![Run Tests](https://github.com/Nall-chan/MediaMTX/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/MediaMTX/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# MediaMTX Konfigurator <!-- omit in toc -->

Listet die Kameras in MediaMTX auf und legt die Instanzen dafür an.  

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in Symcon](#4-einrichten-der-instanzen-in-symcon)
- [5. Statusvariablen](#5-statusvariablen)
- [6. Visualisierung](#6-visualisierung)
- [7. PHP-Befehlsreferenz](#7-php-befehlsreferenz)
- [8. Aktionen](#8-aktionen)
- [9. Anhang](#9-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
- [10. Lizenz](#10-lizenz)

## 1. Funktionsumfang

- Liste aller Kameras (Pfade) in MediaMTX mit Zustand, Videoformat und Auflösung.  
- Anlegen der [MediaMTX Kamera](../MediaMTX%20Camera/README.md)-Instanzen.  
- Zeigt Instanzen, deren Kamera es in MediaMTX nicht mehr gibt.  

## 2. Voraussetzungen

- Symcon ab Version 9.0  
- MediaMTX, eingerichtet wie unter [Vorbereitung von MediaMTX](../README.md#vorbereitung-von-mediamtx) beschrieben  

## 3. Software-Installation

Dieses Modul ist Bestandteil der [MediaMTX Library](../README.md#3-software-installation).  

## 4. Einrichten der Instanzen in Symcon

Unter „Instanz hinzufügen“ ist der `MediaMTX Konfigurator` beim Hersteller `MediaMTX` zu finden.  

![Instanz hinzufügen](../imgs/create.png)  

Symcon legt dabei auch eine [MediaMTX IO](../MediaMTX%20IO/README.md) an. Dort zuerst Adresse und Zugangsdaten eintragen und die Verbindung öffnen, danach zeigt der Konfigurator die Kameras.  

![Konfiguration](imgs/config.png)  

| Spalte  | Bedeutung                                                                                             |
| ------- | ----------------------------------------------------------------------------------------------------- |
| Name    | Name der Instanz, bei neuen Kameras der Name in MediaMTX                                              |
| Kamera  | Name der Kamera (Pfad) in MediaMTX                                                                    |
| Zustand | Erreichbar, Aufnahme läuft, nicht erreichbar oder in MediaMTX nicht gefunden                          |
| Video   | Videoformat und Auflösung, solange die Kamera erreichbar ist                                          |

Der Konfigurator hat keine eigenen Einstellungen.  

> [!NOTE]
> Kameras, die über `all_others` angenommen werden, erscheinen erst, wenn sie ein Bild an MediaMTX senden.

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
