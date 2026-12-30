@.claude-rules/symcon-module-rules.md
@STATUS.md

# Diese Library: MediaMTX

- Anbindung des Medienservers MediaMTX an Symcon: MediaMTX zeichnet die Kameras auf, die Library verbindet Ereignisse beliebiger Symcon-Variablen mit dem passenden Ausschnitt.
- Protokollcode (HTTP, Zeiträume, Lücken) steht ohne Symcon-Abhängigkeit in `libs` und wird mit echten Antworten aus `tests/fixtures` getestet.
- Quellen: `api/openapi.yaml` und `api/playback.openapi.yaml` im Repository `bluenviron/mediamtx`, passend zur eingesetzten Version.
